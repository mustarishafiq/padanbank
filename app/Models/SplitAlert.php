<?php

namespace App\Models;

use App\Matching\SplitFinder;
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

    /** Alerts this person may check: a supervisor who did not decide any of the payments. */
    public function scopeCheckableBy(Builder $q, User $user): void
    {
        $user->role->canApprove()
            ? $q->open()->whereDoesntHave('payments', fn ($p) => $p->decidedBy($user))
            : $q->whereRaw('false');
    }

    public function why(): string
    {
        return $this->reason === 'near'
            ? 'At least two payments are within '.(100 - SplitFinder::NEAR).'% of the approval limit.'
            : 'Several payments are for the same invoice.';
    }
}
