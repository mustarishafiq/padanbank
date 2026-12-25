<?php

namespace App\Models;

use App\Support\SetAsideReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BankTransaction extends Model
{
    protected $guarded = [];

    protected $casts = ['set_aside_reason' => SetAsideReason::class, 'set_aside_at' => 'datetime'];

    public function setAsideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_aside_by');
    }

    public function pairings(): HasMany
    {
        return $this->hasMany(Pairing::class);
    }

    /** A live suggestion, request or match. Rejected ones do not count. */
    public function pairing(): HasOne
    {
        return $this->hasOne(Pairing::class)->whereIn('status', ['suggested', 'pending', 'confirmed']);
    }

    /** The last request a supervisor sent back, with the reason. */
    public function returned(): HasOne
    {
        return $this->hasOne(Pairing::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('status', 'rejected')->whereNotNull('return_note'));
    }

    /** Confirmed, requested or set aside by this person. */
    public function scopeDecidedBy(Builder $q, User $user): void
    {
        $q->where(fn ($q) => $q->where('set_aside_by', $user->id)->orWhereHas('pairings', fn ($p) => $p
            ->whereIn('status', ['confirmed', 'pending'])->where(fn ($p) => $p->where('decided_by', $user->id)->orWhere('requested_by', $user->id))));
    }

    public function splitAlerts(): BelongsToMany
    {
        return $this->belongsToMany(SplitAlert::class, 'split_alert_payments');
    }

    /** Still needs a decision: not confirmed, not waiting for approval and not set aside. */
    public function scopeUndecided(Builder $q): void
    {
        $q->whereNull('set_aside_at')->whereDoesntHave('pairings', fn ($p) => $p->whereIn('status', ['confirmed', 'pending']));
    }
}
