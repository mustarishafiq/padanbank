<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Invoice extends Model
{
    protected $guarded = [];

    public function balanceSen(): int
    {
        return $this->amount_sen - $this->paid_sen - $this->written_off_sen;
    }

    public function scopeOpen(Builder $q): void
    {
        $q->where('balance_sen', '>', 0);
    }

    /** Masih ada baki, dan tak ditahan oleh permohonan yang menunggu kelulusan. */
    public function scopeAvailable(Builder $q): void
    {
        $q->open()->whereDoesntHave('pairings', fn ($p) => $p->where('status', 'pending'));
    }

    /** Bentuk yang dilihat oleh sistem luar, melalui API dan webhook. */
    public function forApi(): array
    {
        $balance = $this->balanceSen();

        return [
            ...$this->only('number', 'customer', 'date', 'amount_sen', 'paid_sen', 'written_off_sen'), 'balance_sen' => $balance,
            'status' => match (true) {
                $balance === 0 => 'paid',
                $balance < $this->amount_sen => 'partial',
                default => 'open',
            },
        ];
    }

    public function pairings(): BelongsToMany
    {
        return $this->belongsToMany(Pairing::class);
    }
}
