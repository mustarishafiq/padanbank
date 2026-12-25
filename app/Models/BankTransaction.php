<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BankTransaction extends Model
{
    protected $guarded = [];

    public function pairings(): HasMany
    {
        return $this->hasMany(Pairing::class);
    }

    /** Cadangan atau padanan yang sah. Yang ditolak tak dikira. */
    public function pairing(): HasOne
    {
        return $this->hasOne(Pairing::class)->whereIn('status', ['suggested', 'confirmed']);
    }

    public function scopeUnconfirmed(Builder $q): void
    {
        $q->whereDoesntHave('pairings', fn ($p) => $p->where('status', 'confirmed'));
    }
}
