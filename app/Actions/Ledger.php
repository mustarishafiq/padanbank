<?php

namespace App\Actions;

use App\Matching\PayerName;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\User;
use App\Support\Money;
use App\Support\PaymentFilter;
use App\Support\SetAsideReason;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Semua perubahan pada padanan lalu di sini. Setiap satu berjalan dalam satu transaction,
 * kunci baris yang terlibat, dan tulis audit log bersama-sama perubahannya.
 */
final class Ledger
{
    public function __construct(private readonly Announce $announce) {}

    public const LOCK = 7201;

    private const STALE = 'Padanan ini dah berubah atau dah diputuskan orang lain. Senarai telah dikemas kini.';

    /** Baki terbesar yang boleh ditutup tanpa bayaran: RM2.00. Melebihi ini ialah hutang, bukan caj bank. */
    public const MAX_WRITE_OFF = 200;

    /** @return bool false kalau jumlahnya besar, dan padanan kini menunggu kelulusan orang lain */
    public function confirm(Pairing $pairing, User $user, bool $closeBalance = false): bool
    {
        return $this->write(function () use ($pairing, $user, $closeBalance) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'suggested') {
                throw new LedgerConflict(self::STALE);
            }

            return $this->decide($pairing, $user, $closeBalance, 'sahkan', 'Sahkan ');
        });
    }

    /** Orang kedua meluluskan bayaran besar. Baki disemak semula sebab ia mungkin dah berubah sejak dimohon. */
    public function approve(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lockPending($pairing);
            $this->mustApprove($user);
            if ($pairing->requested_by === $user->id) {
                throw new LedgerConflict('Kau yang memohon bayaran ini. Orang lain perlu meluluskannya.');
            }
            $this->settle($pairing, $pairing->invoices()->pluck('invoices.id')->all(), $user);
            $this->log($user, 'lulus', 'Luluskan '.$this->describe($pairing)." (dimohon {$pairing->requester->name})");
            if ($pairing->close_balance) {
                $this->writeOff($pairing, $user);
            }
        });
    }

    /** Penyelia tak setuju. Padanan yang sama tak akan dicadangkan lagi, dan sebabnya ditunjukkan pada bayaran. */
    public function sendBack(Pairing $pairing, string $note, User $user): void
    {
        $this->write(function () use ($pairing, $note, $user) {
            $pairing = $this->lockPending($pairing);
            $this->mustApprove($user);
            if ($pairing->requested_by === $user->id) {
                throw new LedgerConflict('Ini permohonan kau sendiri. Guna "Tarik balik".');
            }
            $pairing->update(['status' => 'rejected', 'return_note' => $note, 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->log($user, 'pulangkan', 'Pulangkan '.$this->describe($pairing)." (dimohon {$pairing->requester->name}): {$note}");
        });
    }

    public function withdraw(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lockPending($pairing);
            if ($pairing->requested_by !== $user->id) {
                throw new LedgerConflict('Hanya pemohon boleh menarik balik permohonan ini.');
            }
            $this->log($user, 'tarik balik', 'Tarik balik permohonan '.$this->describe($pairing));
            $pairing->delete();
        });
    }

    /** Sahkan semua hijau dalam tapisan semasa. Yang besar menunggu kelulusan, yang gagal dilangkau. @return array{int, int, int} */
    public function confirmAllCertain(User $user, PaymentFilter $filter): array
    {
        $done = $waiting = $failed = 0;
        $payments = $filter->apply(BankTransaction::query())->select('bank_transactions.id');
        foreach (Pairing::where(['status' => 'suggested', 'band' => 'hijau'])->whereIn('bank_transaction_id', $payments)->orderBy('id')->get() as $pairing) {
            try {
                $this->confirm($pairing, $user) ? $done++ : $waiting++;
            } catch (LedgerConflict) {
                $failed++;
            }
        }

        return [$done, $waiting, $failed];
    }

    public function reject(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'suggested') {
                throw new LedgerConflict(self::STALE);
            }
            $pairing->update(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->log($user, 'tolak', 'Tolak '.$this->describe($pairing));
        });
    }

    /** @param list<int> $invoiceIds */
    public function pairManually(BankTransaction $txn, array $invoiceIds, User $user, bool $closeBalance = false): bool
    {
        return $this->write(function () use ($txn, $invoiceIds, $user, $closeBalance) {
            $this->lockRows($txn->id, $invoiceIds);
            $this->mustBeUndecided($txn);
            $txn->pairings()->where('status', 'suggested')->delete();
            $pairing = $txn->pairings()->create([
                'status' => 'suggested', 'difference_sen' => 0,
                'reasons' => [['label' => "Dipadankan sendiri oleh {$user->name}", 'points' => 0]],
            ]);
            $pairing->invoices()->attach($invoiceIds);

            return $this->decide($pairing, $user, $closeBalance, 'padan manual', 'Padankan sendiri ');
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
            $this->mustHandle($txn, $user, 'mengasingkan');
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
            $this->mustHandle($pairing->transaction, $user, 'membatalkan');
            $summary = 'Batalkan '.$this->describe($pairing);
            foreach ($pairing->invoices as $invoice) {
                Invoice::whereKey($invoice->id)->decrementEach(['paid_sen' => $invoice->pivot->allocated_sen, 'written_off_sen' => $invoice->pivot->written_off_sen]);
            }
            $this->announce->reopened($pairing->invoices->filter(fn (Invoice $i) => $i->balanceSen() === 0)->pluck('id')->all());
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

    private function lockPending(Pairing $pairing): Pairing
    {
        $pairing = $this->lock($pairing);

        return $pairing?->status === 'pending' ? $pairing : throw new LedgerConflict('Permohonan ini dah diputuskan atau ditarik balik. Senarai telah dikemas kini.');
    }

    /** Peranan dibaca semula dari database, sebab ia mungkin baru sahaja ditukar. */
    private function mustApprove(User $user): void
    {
        if (! $user->refresh()->active || ! $user->role->canApprove()) {
            throw new LedgerConflict('Hanya penyelia atau admin boleh meluluskan bayaran.');
        }
    }

    private function mustHandle(BankTransaction $txn, User $user, string $verb): void
    {
        if ($txn->amount_sen >= Company::approvalLimit() && ! $user->refresh()->role->canApprove()) {
            throw new LedgerConflict("Hanya penyelia atau admin boleh {$verb} bayaran ".Money::format(Company::approvalLimit()).' ke atas.');
        }
    }

    /** Sahkan terus, atau tahan untuk orang kedua kalau jumlahnya mencapai had. Baris mesti dah dikunci. */
    private function decide(Pairing $pairing, User $user, bool $closeBalance, string $action, string $verb): bool
    {
        $invoiceIds = $pairing->invoices()->pluck('invoices.id')->all();
        if ($pairing->transaction->amount_sen < Company::approvalLimit()) {
            $this->settle($pairing, $invoiceIds, $user);
            $this->log($user, $action, $verb.$this->describe($pairing));
            if ($closeBalance) {
                $this->writeOff($pairing, $user);
            }

            return true;
        }

        $this->plan($pairing, $invoiceIds); // tolak pilihan yang mustahil sekarang, bukan semasa kelulusan
        $pairing->update(['status' => 'pending', 'requested_by' => $user->id, 'requested_at' => now(), 'close_balance' => $closeBalance]);
        $this->dropSuggestionsFor($invoiceIds);
        $this->log($user, 'mohon', 'Mohon kelulusan '.$this->describe($pairing));

        return false;
    }

    /** Invois yang ditahan oleh permohonan lain tak boleh disentuh. Baris invois mesti dah dikunci. */
    private function mustBeFree(array $invoiceIds, Pairing $except): void
    {
        $held = Invoice::whereIn('id', $invoiceIds)
            ->whereHas('pairings', fn ($p) => $p->where('status', 'pending')->whereKeyNot($except->id))->pluck('number');
        if ($held->isNotEmpty()) {
            throw new LedgerConflict($held->implode(', ').' sedang menunggu kelulusan untuk bayaran lain.');
        }
    }

    private function dropSuggestionsFor(array $invoiceIds): void
    {
        Pairing::where('status', 'suggested')->whereHas('invoices', fn ($q) => $q->whereIn('invoices.id', $invoiceIds))->delete();
    }

    /** Baris transaksi mesti dah dikunci. */
    private function mustBeUndecided(BankTransaction $txn): void
    {
        if ($txn->refresh()->set_aside_at !== null) {
            throw new LedgerConflict('Bayaran ini dah diasingkan. Kembalikan ke semakan dahulu.');
        }
        if ($txn->pairings()->where('status', 'pending')->exists()) {
            throw new LedgerConflict('Bayaran ini sedang menunggu kelulusan. Senarai telah dikemas kini.');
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
        $this->mustBeFree($open->pluck('id')->all(), $pairing);
        foreach ($open as $invoice) {
            $balance = $invoice->balanceSen();
            Invoice::whereKey($invoice->id)->increment('written_off_sen', $balance);
            $pairing->invoices()->updateExistingPivot($invoice->id, ['written_off_sen' => $invoice->pivot->written_off_sen + $balance]);
        }
        $this->dropSuggestionsFor($open->pluck('id')->all());
        $this->announce->settled($open->pluck('id')->all());
        $this->log($user, 'tutup baki', 'Tutup baki '.Money::format($sen).' pada '.$open->pluck('number')->implode(', '));
    }

    /** Kira agihan tanpa menyimpannya, dan simpan bezanya. @return array<int, int> id invois => sen */
    private function plan(Pairing $pairing, array $invoiceIds): array
    {
        $this->mustBeFree($invoiceIds, $pairing);
        $invoices = Invoice::whereIn('id', $invoiceIds)->orderBy('id')->get();
        $left = $pairing->transaction->amount_sen;
        $difference = $left - $invoices->sum(fn (Invoice $i) => $i->balanceSen());

        if (($pairing->band !== null || $pairing->status === 'pending') && $difference !== (int) $pairing->difference_sen) {
            throw new LedgerConflict('Baki invois dah berubah sejak padanan ini dibuat. Senarai telah dikemas kini.');
        }

        $plan = [];
        foreach ($invoices as $invoice) {
            $allocated = min($left, $invoice->balanceSen());
            if ($allocated <= 0) {
                throw new LedgerConflict("Tiada duit atau baki untuk invois {$invoice->number}. Buang invois itu daripada pilihan.");
            }
            $plan[$invoice->id] = $allocated;
            $left -= $allocated;
        }
        $pairing->difference_sen = $difference;

        return $plan;
    }

    /** Agih duit pada invois, tandakan sah, dan ingat nama pembayar. */
    private function settle(Pairing $pairing, array $invoiceIds, User $user): void
    {
        foreach ($this->plan($pairing, $invoiceIds) as $invoiceId => $allocated) {
            Invoice::whereKey($invoiceId)->increment('paid_sen', $allocated);
            $pairing->invoices()->updateExistingPivot($invoiceId, ['allocated_sen' => $allocated]);
        }

        $pairing->update(['status' => 'confirmed', 'decided_by' => $user->id, 'decided_at' => now()]);

        // Cadangan lain yang guna invois ini dah tak sah.
        $this->dropSuggestionsFor($invoiceIds);
        $this->remember($pairing);
        $this->announce->settled($invoiceIds);
    }

    private function remember(Pairing $pairing): void
    {
        if ([$payer, $customer] = $this->alias($pairing)) {
            DB::statement(
                'INSERT INTO payer_aliases (payer_key, customer, times, created_at, updated_at) VALUES (?, ?, 1, now(), now())
                 ON CONFLICT (company_id, payer_key, customer) DO UPDATE SET times = payer_aliases.times + 1, updated_at = now()',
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

    private function write(callable $work): mixed
    {
        return DB::transaction(function () use ($work) {
            // Kunci kongsi: keputusan staff boleh serentak, tapi tak bertindih dengan penulisan cadangan baru.
            DB::select('SELECT pg_advisory_xact_lock_shared(?, ?)', [self::LOCK, Tenant::id()]);

            return $work();
        });
    }
}
