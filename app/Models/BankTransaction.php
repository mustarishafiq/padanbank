<?php

namespace App\Models;

use App\Support\SetAsideReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    /** Cadangan atau padanan yang sah. Yang ditolak tak dikira. */
    public function pairing(): HasOne
    {
        return $this->hasOne(Pairing::class)->whereIn('status', ['suggested', 'confirmed']);
    }

    /** Masih menunggu keputusan: belum disahkan dan tak diasingkan. */
    public function scopeUndecided(Builder $q): void
    {
        $q->whereNull('set_aside_at')->whereDoesntHave('pairings', fn ($p) => $p->where('status', 'confirmed'));
    }
}
