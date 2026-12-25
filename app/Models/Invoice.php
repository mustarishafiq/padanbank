<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    protected $guarded = [];

    public function balanceSen(): int
    {
        return $this->amount_sen - $this->paid_sen;
    }

    public function scopeOpen(Builder $q): void
    {
        $q->whereColumn('paid_sen', '<', 'amount_sen');
    }
}
