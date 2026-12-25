<?php

namespace App\Actions;

use App\Matching\PayerName;
use App\Models\AuditLog;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Import;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\PayerAlias;
use App\Models\User;
use App\Support\Money;
use App\Support\PaymentFilter;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Every change to a match goes through here. Each one runs in one transaction,
 * locks the rows involved, and writes the audit log together with the change.
 */
final class Ledger
{
    public function __construct(private readonly Announce $announce, private readonly SplitAlerts $splits) {}

    public const LOCK = 7201;

    private const SPLIT_LOCK = 7202;

    private const STALE = 'This match has changed or someone else already decided it. The list is now up to date.';

    /** @return bool false if it needs a second person, and the match now waits for someone else's approval */
    public function confirm(Pairing $pairing, User $user, bool $closeBalance = false): bool
    {
        return $this->write(function () use ($pairing, $user, $closeBalance) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'suggested') {
                throw new LedgerConflict(self::STALE);
            }

            return $this->decide($pairing, $user, $closeBalance, 'confirm', 'Confirmed ');
        });
    }

    /** A second person approves a request. Balances are checked again because they may have changed since the request. */
    public function approve(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lockPending($pairing);
            $this->mustApprove($user);
            if ($pairing->requested_by === $user->id) {
                throw new LedgerConflict('You requested this payment. Someone else must approve it.');
            }
            $this->settle($pairing, $pairing->invoices()->pluck('invoices.id')->all(), $user);
            $this->log($user, 'approve', 'Approved '.$this->describe($pairing)." (requested by {$pairing->requester->name})");
            if ($pairing->close_balance) {
                $this->writeOff($pairing, $user);
            }
        });
    }

    /** The supervisor disagrees. The same match is not suggested again, and the reason is shown on the payment. */
    public function sendBack(Pairing $pairing, string $note, User $user): void
    {
        $this->write(function () use ($pairing, $note, $user) {
            $pairing = $this->lockPending($pairing);
            $this->mustApprove($user);
            if ($pairing->requested_by === $user->id) {
                throw new LedgerConflict('This is your own request. Use "Withdraw request".');
            }
            $pairing->update(['status' => 'rejected', 'return_note' => $note, 'decided_by' => $user->id, 'decided_at' => now()]);
            $this->log($user, 'send back', 'Sent back '.$this->describe($pairing)." (requested by {$pairing->requester->name}): {$note}");
        });
    }

    public function withdraw(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lockPending($pairing);
            if ($pairing->requested_by !== $user->id) {
                throw new LedgerConflict('Only the person who made this request can withdraw it.');
            }
            $this->log($user, 'withdraw', 'Withdrew the request for '.$this->describe($pairing));
            $pairing->delete();
        });
    }

    /** Confirms every certain match in the current filter. Large ones wait for approval, failed ones are skipped. @return array{int, int, int} */
    public function confirmAllCertain(User $user, PaymentFilter $filter): array
    {
        $done = $waiting = $failed = 0;
        $payments = $filter->apply(BankTransaction::query())->select('bank_transactions.id');
        foreach (Pairing::where(['status' => 'suggested', 'band' => 'certain'])->whereIn('bank_transaction_id', $payments)->orderBy('id')->get() as $pairing) {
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
            $this->log($user, 'reject', 'Rejected '.$this->describe($pairing));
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
                'reasons' => [['label' => "Matched by hand by {$user->name}", 'points' => 0]],
            ]);
            $pairing->invoices()->attach($invoiceIds);

            return $this->decide($pairing, $user, $closeBalance, 'match', 'Matched by hand ');
        });
    }

    /** Closes a small balance on a match that is already confirmed. */
    public function closeBalance(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'confirmed') {
                throw new LedgerConflict('This match was already undone. The list is now up to date.');
            }
            $this->writeOff($pairing, $user);
        });
    }

    public function setAside(BankTransaction $txn, string $reason, ?string $note, User $user): void
    {
        $this->write(function () use ($txn, $reason, $note, $user) {
            $this->lockRows($txn->id, []);
            $this->mustBeUndecided($txn);
            $this->mustHandle($txn, $user, 'set aside');
            $txn->pairings()->where('status', 'suggested')->delete();
            $txn->update(['set_aside_reason' => $reason, 'set_aside_note' => $note, 'set_aside_by' => $user->id, 'set_aside_at' => now()]);
            $this->log($user, 'set aside', 'Set aside '.Money::format($txn->amount_sen)." \"{$txn->description}\": {$reason}".($note ? ". {$note}" : ''));
        });
    }

    public function restore(BankTransaction $txn, User $user): void
    {
        $this->write(function () use ($txn, $user) {
            $this->lockRows($txn->id, []);
            if ($txn->refresh()->set_aside_at === null) {
                throw new LedgerConflict('This payment was already returned. The list is now up to date.');
            }
            $txn->update(['set_aside_reason' => null, 'set_aside_note' => null, 'set_aside_by' => null, 'set_aside_at' => null]);
            $this->log($user, 'restore', 'Returned '.Money::format($txn->amount_sen)." \"{$txn->description}\" to review");
        });
    }

    public function undo(Pairing $pairing, User $user): void
    {
        $this->write(function () use ($pairing, $user) {
            $pairing = $this->lock($pairing);
            if ($pairing?->status !== 'confirmed') {
                throw new LedgerConflict('This match was already undone. The list is now up to date.');
            }
            $this->mustHandle($pairing->transaction, $user, 'undo');
            $summary = 'Undid '.$this->describe($pairing);
            foreach ($pairing->invoices as $invoice) {
                Invoice::whereKey($invoice->id)->decrementEach(['paid_sen' => $invoice->pivot->allocated_sen, 'written_off_sen' => $invoice->pivot->written_off_sen]);
            }
            $this->announce->reopened($pairing->invoices->filter(fn (Invoice $i) => $i->balanceSen() === 0)->pluck('id')->all());
            $this->forget($pairing);
            $pairing->delete(); // its history stays in the audit log
            $this->log($user, 'undo', $summary);
        });
    }

    /**
     * The lock order never changes: transaction, invoices by id, then the match.
     * Two people reaching for the same row wait in line instead of deadlocking.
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

        return $pairing?->status === 'pending' ? $pairing : throw new LedgerConflict('This request was already decided or withdrawn. The list is now up to date.');
    }

    /** The role is read from the database again, because it may have just been changed. */
    private function mustApprove(User $user): void
    {
        if (! $user->refresh()->active || ! $user->role->canApprove()) {
            throw new LedgerConflict('Only a supervisor or admin can approve payments.');
        }
    }

    private function mustHandle(BankTransaction $txn, User $user, string $verb): void
    {
        $company = Company::current();
        if ($txn->load('splitAlerts')->needsSecond($user, $company) && ! $user->refresh()->role->canApprove()) {
            throw new LedgerConflict("Only a supervisor or admin can {$verb} ".($txn->amount_sen >= $company->approval_limit_sen
                ? 'payments of '.Money::format($company->approval_limit_sen).' or more.' : 'part of a possible split payment.'));
        }
    }

    /** A certain match from a finished import was already judged by the last refresh. Anything else is judged now. */
    private function needsSecond(Pairing $pairing, array $invoiceIds, User $user): bool
    {
        $txn = $pairing->transaction->load('splitAlerts');
        $company = Company::current();

        return $txn->needsSecond($user, $company) || ($company->split_needs_approval
            && ($pairing->band !== 'certain' || Import::whereKey($txn->import_id)->value('status') !== 'done')
            && $this->splits->wouldSplit($txn, $invoiceIds));
    }

    /** Confirms at once, or holds for a second person if the payment needs one. The rows must already be locked. */
    private function decide(Pairing $pairing, User $user, bool $closeBalance, string $action, string $verb): bool
    {
        $invoiceIds = $pairing->invoices()->pluck('invoices.id')->all();
        if (! $this->needsSecond($pairing, $invoiceIds, $user)) {
            $this->settle($pairing, $invoiceIds, $user);
            $this->log($user, $action, $verb.$this->describe($pairing));
            if ($closeBalance) {
                $this->writeOff($pairing, $user);
            }

            return true;
        }

        $this->plan($pairing, $invoiceIds); // refuse an impossible choice now, not at approval time
        $pairing->update(['status' => 'pending', 'requested_by' => $user->id, 'requested_at' => now(), 'close_balance' => $closeBalance]);
        $this->dropSuggestionsFor($invoiceIds);
        $this->log($user, 'request', 'Requested approval for '.$this->describe($pairing));

        return false;
    }

    /** Invoices held by another request cannot be touched. The invoice rows must already be locked. */
    private function mustBeFree(array $invoiceIds, Pairing $except): void
    {
        $held = Invoice::whereIn('id', $invoiceIds)
            ->whereHas('pairings', fn ($p) => $p->where('status', 'pending')->whereKeyNot($except->id))->pluck('number');
        if ($held->isNotEmpty()) {
            throw new LedgerConflict($held->implode(', ').($held->count() > 1 ? ' are' : ' is').' already waiting for approval under another payment.');
        }
    }

    private function dropSuggestionsFor(array $invoiceIds): void
    {
        Pairing::where('status', 'suggested')->whereHas('invoices', fn ($q) => $q->whereIn('invoices.id', $invoiceIds))->delete();
    }

    /** The transaction row must already be locked. */
    private function mustBeUndecided(BankTransaction $txn): void
    {
        if ($txn->refresh()->set_aside_at !== null) {
            throw new LedgerConflict('This payment was set aside. Return it to review first.');
        }
        if ($txn->pairings()->where('status', 'pending')->exists()) {
            throw new LedgerConflict('This payment is waiting for approval. The list is now up to date.');
        }
        if ($txn->pairings()->where('status', 'confirmed')->exists()) {
            throw new LedgerConflict('Someone else already matched this payment. The list is now up to date.');
        }
    }

    private function writeOff(Pairing $pairing, User $user): void
    {
        $open = $pairing->invoices()->get()->filter(fn (Invoice $i) => $i->balanceSen() > 0);
        $sen = $open->sum(fn (Invoice $i) => $i->balanceSen());
        $limit = Company::current()->write_off_limit_sen;
        if ($sen < 1 || $sen > $limit) {
            throw new LedgerConflict('This balance cannot be closed. '.($limit ? 'Only balances up to '.Money::format($limit).' are allowed.' : 'Closing small balances is turned off.'));
        }
        $this->mustBeFree($open->pluck('id')->all(), $pairing);
        foreach ($open as $invoice) {
            $balance = $invoice->balanceSen();
            Invoice::whereKey($invoice->id)->increment('written_off_sen', $balance);
            $pairing->invoices()->updateExistingPivot($invoice->id, ['written_off_sen' => $invoice->pivot->written_off_sen + $balance]);
        }
        $this->dropSuggestionsFor($open->pluck('id')->all());
        $this->announce->settled($open->pluck('id')->all());
        $this->log($user, 'close balance', 'Closed a balance of '.Money::format($sen).' on '.$open->pluck('number')->implode(', '));
    }

    /** Works out the allocation without saving it, and records the difference. @return array<int, int> invoice id => sen */
    private function plan(Pairing $pairing, array $invoiceIds): array
    {
        $this->mustBeFree($invoiceIds, $pairing);
        $invoices = Invoice::whereIn('id', $invoiceIds)->orderBy('id')->get();
        $left = $pairing->transaction->amount_sen;
        $difference = $left - $invoices->sum(fn (Invoice $i) => $i->balanceSen());

        if (($pairing->band !== null || $pairing->status === 'pending') && $difference !== (int) $pairing->difference_sen) {
            throw new LedgerConflict('The invoice balance changed after this match was made. The list is now up to date.');
        }

        $plan = [];
        foreach ($invoices as $invoice) {
            $allocated = min($left, $invoice->balanceSen());
            if ($allocated <= 0) {
                throw new LedgerConflict("No money or balance is left for invoice {$invoice->number}. Remove it from your choice.");
            }
            $plan[$invoice->id] = $allocated;
            $left -= $allocated;
        }
        $pairing->difference_sen = $difference;

        return $plan;
    }

    /** Allocates the money to invoices, marks the match confirmed, and remembers the payer's name. */
    private function settle(Pairing $pairing, array $invoiceIds, User $user): void
    {
        foreach ($this->plan($pairing, $invoiceIds) as $invoiceId => $allocated) {
            Invoice::whereKey($invoiceId)->increment('paid_sen', $allocated);
            $pairing->invoices()->updateExistingPivot($invoiceId, ['allocated_sen' => $allocated]);
        }

        $pairing->update(['status' => 'confirmed', 'decided_by' => $user->id, 'decided_at' => now()]);

        // Other suggestions using these invoices are no longer valid.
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

    /** @return array{string, string}|null null if there is no name, or the invoices belong to several customers */
    private function alias(Pairing $pairing): ?array
    {
        $payer = PayerName::key($pairing->transaction->description);
        $customers = $pairing->invoices()->pluck('customer')->map(PayerName::customer(...))->unique();

        return $payer !== '' && $customers->count() === 1 ? [$payer, $customers->first()] : null;
    }

    private function describe(Pairing $pairing): string
    {
        $txn = $pairing->transaction;

        return Money::format($txn->amount_sen)." \"{$txn->description}\" with ".$pairing->invoices()->pluck('number')->implode(', ');
    }

    private function log(User $user, string $action, string $summary): void
    {
        AuditLog::create(['user_id' => $user->id, 'action' => $action, 'summary' => $summary]);
    }

    private function write(callable $work): mixed
    {
        return DB::transaction(function () use ($work) {
            // A shared lock: staff can decide at the same time, but never while new suggestions are being written.
            DB::select('SELECT pg_advisory_xact_lock_shared(?, ?)', [self::LOCK, Tenant::id()]);
            if (Company::current()->split_needs_approval) {
                // Two parts of one split, confirmed at the same moment, must see each other. Taken before any row lock.
                DB::select('SELECT pg_advisory_xact_lock(?, ?)', [self::SPLIT_LOCK, Tenant::id()]);
            }

            return $work();
        });
    }
}
