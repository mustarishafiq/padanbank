<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A reminder that a person said they sent, or a pause because the customer promised to pay. */
class Reminder extends Model
{
    public const TONES = [1 => 'Friendly', 2 => 'Firm', 3 => 'Final'];

    protected $guarded = [];

    protected $casts = ['invoices' => 'array', 'total_sen' => 'integer', 'tone' => 'integer', 'until' => 'date:Y-m-d'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
