<?php

namespace App\Actions;

use App\Matching\PayerName;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\User;
use App\Support\Money;
use App\Support\PaymentFilter;
use App\Support\SetAsideReason;
use Illuminate\Support\Facades\DB;

/**
 * Semua perubahan pada padanan lalu di sini. Setiap satu berjalan dalam satu transaction,
 * kunci baris yang terlibat, dan tulis audit log bersama-sama perubahannya.
 */
final class Ledger
{
    public const LOCK = 7201;

    /** Baki terbesar yang boleh ditutup tanpa bayaran: RM2.00. Melebihi ini ialah hutang, bukan caj bank. */
    public const MAX_WRITE_OFF = 200;

    public function confirm(Pairing $pairing, User $user, bool $closeBalance = false): void
    {
        $this->write(function () use ($pairing, $user, $closeBalance) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'suggested') {
                throw new LedgerConflict('Padanan ini dah berubah atau dah diputuskan orang lain. Senarai telah dikemas kini.');
            }
            $this->settle($pairing, $pairing->invoices()->pluck('invoices.id')->all(), $user);
            $this->log($user, 'sahkan', 'Sahkan '.$this->describe($pairing));
            if ($closeBalance) {
                $this->writeOff($pairing, $user);
            }
        });
    }

    /** Sahkan semua hijau dalam tapisan semasa. Yang gagal dilangkau dan dikira. @return array{int, int} */
    public function confirmAllCertain(User $user, PaymentFilter $filter): array
    {
        $done = $failed = 0;
        $payments = $filter->apply(BankTransaction::query())->select('bank_transactions.id');
        foreach (Pairing::where(['status' => 'suggested', 'band' => 'hijau'])->whereIn('bank_transaction_id', $payments)->orderBy('id')->get() as $pairing) {
            try {
                $this->confirm($pairing, $user);
                $done++;
            } catch (LedgerConflict) {
                $failed++;
            }
        }

        return [$done, $failed];
    }

    public function reject(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'suggested') {
                throw new LedgerConflict('Padanan ini dah berubah atau dah diputuskan orang lain. Senarai telah dikemas kini.');
            }
            $pairing->update(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->log($user, 'tolak', 'Tolak '.$this->describe($pairing));
        });
    }

    /** @param list<int> $invoiceIds */
    public function pairManually(BankTransaction $txn, array $invoiceIds, User $user, bool $closeBalance = false): void
    {
        $this->write(function () use ($txn, $invoiceIds, $user, $closeBalance) {
            $this->lockRows($txn->id, $invoiceIds);
            $this->mustBeUndecided($txn);
            $txn->pairings()->where('status', 'suggested')->delete();
            $pairing = $txn->pairings()->create([
                'status' => 'suggested', 'difference_sen' => 0,
                'reasons' => [['label' => "Dipadankan sendiri oleh {$user->name}", 'points' => 0]],
            ]);
            $pairing->invoices()->attach($invoiceIds);
            $this->settle($pairing, $invoiceIds, $user);
            $this->log($user, 'padan manual', 'Padankan sendiri '.$this->describe($pairing));
            if ($closeBalance) {
                $this->writeOff($pairing, $user);
            }
        });
    }

    /** Tutup baki kecil pada padanan yang dah disahkan. */
    public function closeBalance(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'confirmed') {
                throw new LedgerConflict('Padanan ini dah dibatalkan. Senarai telah dikemas kini.');
            }
            $this->writeOff($pairing, $user);
        });
    }

    public function setAside(BankTransaction $txn, SetAsideReason $reason, ?string $note, User $user): void
    {
        $this->write(function () use ($txn, $reason, $note, $user) {
            $this->lockRows($txn->id, []);
            $this->mustBeUndecided($txn);
            $txn->pairings()->where('status', 'suggested')->delete();
            $txn->update(['set_aside_reason' => $reason, 'set_aside_note' => $note, 'set_aside_by' => $user->id, 'set_aside_at' => now()]);
            $this->log($user, 'asingkan', 'Asingkan '.Money::format($txn->amount_sen)." \"{$txn->description}\": {$reason->label()}".($note ? ". {$note}" : ''));
        });
    }

    public function restore(BankTransaction $txn, User $user): void
    {
        $this->write(function () use ($txn, $user) {
            $this->lockRows($txn->id, []);
            if ($txn->refresh()->set_aside_at === null) {
                throw new LedgerConflict('Bayaran ini dah dikembalikan. Senarai telah dikemas kini.');
            }
            $txn->update(['set_aside_reason' => null, 'set_aside_note' => null, 'set_aside_by' => null, 'set_aside_at' => null]);
            $this->log($user, 'kembalikan', 'Kembalikan '.Money::format($txn->amount_sen)." \"{$txn->description}\" ke semakan");
        });
    }

    public function undo(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'confirmed') {
                throw new LedgerConflict('Padanan ini dah dibatalkan. Senarai telah dikemas kini.');
            }
            $summary = 'Batalkan '.$this->describe($pairing);
            foreach ($pairing->invoices as $invoice) {
                Invoice::whereKey($invoice->id)->decrementEach(['paid_sen' => $invoice->pivot->allocated_sen, 'written_off_sen' => $invoice->pivot->written_off_sen]);
            }
            $this->forget($pairing);
            $pairing->delete(); // sejarahnya kekal dalam audit log
            $this->log($user, 'batal', $summary);
        });
    }

    /**
     * Susunan kunci sentiasa sama: transaksi, invois ikut id, kemudian padanan.
     * Dua orang yang rebut baris sama akan beratur, bukan deadlock.
     */
    private function lock(Pairing $pairing): ?Pairing
    {
        $this->lockRows($pairing->bank_transaction_id, $pairing->invoices()->pluck('invoices.id')->all());

        return Pairing::lockForUpdate()->find($pairing->id);
    }

    private function lockRows(int $txnId, array $invoiceIds): void
    {
        BankTransaction::whereKey($txnId)->lockForUpdate()->first();
        Invoice::whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
    }

    /** Baris transaksi mesti dah dikunci. */
    private function mustBeUndecided(BankTransaction $txn): void
    {
        if ($txn->refresh()->set_aside_at !== null) {
            throw new LedgerConflict('Bayaran ini dah diasingkan. Kembalikan ke semakan dahulu.');
        }
        if ($txn->pairings()->where('status', 'confirmed')->exists()) {
            throw new LedgerConflict('Bayaran ini dah dipadankan oleh orang lain. Senarai telah dikemas kini.');
        }
    }

    private function writeOff(Pairing $pairing, User $user): void
    {
        $open = $pairing->invoices()->get()->filter(fn (Invoice $i) => $i->balanceSen() > 0);
        $sen = $open->sum(fn (Invoice $i) => $i->balanceSen());
        if ($sen < 1 || $sen > self::MAX_WRITE_OFF) {
            throw new LedgerConflict('Baki tak boleh ditutup. Hanya baki sehingga '.Money::format(self::MAX_WRITE_OFF).' dibenarkan.');
        }
        foreach ($open as $invoice) {
            $balance = $invoice->balanceSen();
            Invoice::whereKey($invoice->id)->increment('written_off_sen', $balance);
            $pairing->invoices()->updateExistingPivot($invoice->id, ['written_off_sen' => $invoice->pivot->written_off_sen + $balance]);
        }
        Pairing::where('status', 'suggested')->whereHas('invoices', fn ($q) => $q->whereIn('invoices.id', $open->pluck('id')))->delete();
        $this->log($user, 'tutup baki', 'Tutup baki '.Money::format($sen).' pada '.$open->pluck('number')->implode(', '));
    }

    /** Agih duit pada invois, tandakan sah, dan ingat nama pembayar. */
    private function settle(Pairing $pairing, array $invoiceIds, User $user): void
    {
        $invoices = Invoice::whereIn('id', $invoiceIds)->orderBy('id')->get();
        $left = $pairing->transaction->amount_sen;
        $difference = $left - $invoices->sum(fn (Invoice $i) => $i->balanceSen());

        if ($pairing->band !== null && $difference !== (int) $pairing->difference_sen) {
            throw new LedgerConflict('Baki invois dah berubah sejak cadangan ini dibuat. Senarai telah dikemas kini.');
        }

        foreach ($invoices as $invoice) {
            $allocated = min($left, $invoice->balanceSen());
            if ($allocated <= 0) {
                throw new LedgerConflict("Tiada duit atau baki untuk invois {$invoice->number}. Buang invois itu daripada pilihan.");
            }
            $invoice->increment('paid_sen', $allocated);
            $pairing->invoices()->updateExistingPivot($invoice->id, ['allocated_sen' => $allocated]);
            $left -= $allocated;
        }

        $pairing->update(['status' => 'confirmed', 'difference_sen' => $difference, 'decided_by' => $user->id, 'decided_at' => now()]);

        // Cadangan lain yang guna invois ini dah tak sah.
        Pairing::where('status', 'suggested')->whereHas('invoices', fn ($q) => $q->whereIn('invoices.id', $invoiceIds))->delete();
        $this->remember($pairing);
    }

    private function remember(Pairing $pairing): void
    {
        if ([$payer, $customer] = $this->alias($pairing)) {
            DB::statement(
                'INSERT INTO payer_aliases (payer_key, customer, times, created_at, updated_at) VALUES (?, ?, 1, now(), now())
                 ON CONFLICT (payer_key, customer) DO UPDATE SET times = payer_aliases.times + 1, updated_at = now()',
                [$payer, $customer],
            );
        }
    }

    private function forget(Pairing $pairing): void
    {
        if ([$payer, $customer] = $this->alias($pairing)) {
            $query = PayerAlias::where(['payer_key' => $payer, 'customer' => $customer]);
            $query->clone()->where('times', '<=', 1)->delete();
            $query->decrement('times');
        }
    }

    /** @return array{string, string}|null null kalau tiada nama, atau invois milik beberapa pelanggan */
    private function alias(Pairing $pairing): ?array
    {
        $payer = PayerName::key($pairing->transaction->description);
        $customers = $pairing->invoices()->pluck('customer')->map(PayerName::customer(...))->unique();

        return $payer !== '' && $customers->count() === 1 ? [$payer, $customers->first()] : null;
    }

    private function describe(Pairing $pairing): string
    {
        $txn = $pairing->transaction;

        return Money::format($txn->amount_sen)." \"{$txn->description}\" dengan ".$pairing->invoices()->pluck('number')->implode(', ');
    }

    private function log(User $user, string $action, string $summary): void
    {
        AuditLog::create(['user_id' => $user->id, 'action' => $action, 'summary' => $summary]);
    }

    private function write(callable $work): void
    {
        DB::transaction(function () use ($work) {
            // Kunci kongsi: keputusan staff boleh serentak, tapi tak bertindih dengan penulisan cadangan baru.
            DB::select('SELECT pg_advisory_xact_lock_shared(?)', [self::LOCK]);
            $work();
        });
    }
}
