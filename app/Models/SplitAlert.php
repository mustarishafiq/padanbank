<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Payments under the approval limit that may really be one large payment. */
class SplitAlert extends Model
{
    protected $guarded = [];

    protected $casts = ['total_sen' => 'integer', 'limit_sen' => 'integer', 'checked_at' => 'datetime'];

    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(BankTransaction::class, 'split_alert_payments')->orderBy('date')->orderBy('bank_transactions.id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function scopeOpen(Builder $q): void
    {
        $q->whereNull('checked_at');
    }

    /** Open, and at least one payment was not yet approved by a second person. */
    public function scopeWaiting(Builder $q): void
    {
        // Written out without the payments table: this runs on every page, for the badge.
        $q->open()->whereRaw("EXISTS (SELECT 1 FROM split_alert_payments s WHERE s.split_alert_id = split_alerts.id AND NOT EXISTS (
            SELECT 1 FROM pairings p WHERE p.bank_transaction_id = s.bank_transaction_id AND p.status = 'confirmed' AND p.requested_by IS NOT NULL))");
    }

    /** Whether this person needs someone else to approve the payments in it. */
    public function holds(User $user): bool
    {
        return $this->checked_at === null || $this->checked_by === $user->id;
    }

    /** The same rule as holds(), for a query. */
    public function scopeHolding(Builder $q, User $user): void
    {
        $q->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_by', $user->id));
    }

    /** Alerts this person may check: a supervisor who did not decide any of the payments. */
    public function scopeCheckableBy(Builder $q, User $user): void
    {
        $user->role->canApprove()
            ? $q->waiting()->whereDoesntHave('payments', fn ($p) => $p->decidedBy($user))
            : $q->whereRaw('false');
    }

    public function why(): string
    {
        return $this->reason === 'near'
            ? 'At least two payments are within '.(100 - Company::current()->split_near_percent).'% of the approval limit.'
            : 'Several payments are for the same invoice.';
    }
}
