<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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
}
