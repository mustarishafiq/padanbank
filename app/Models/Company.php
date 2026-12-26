<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    protected $guarded = [];

    protected $casts = ['approval_limit_sen' => 'integer', 'split_needs_approval' => 'boolean', 'split_days' => 'integer', 'split_near_percent' => 'integer', 'write_off_limit_sen' => 'integer', 'set_aside_reasons' => 'array', 'reminder_messages' => 'array', 'payment_terms_days' => 'integer', 'reminder_gap_days' => 'integer'];

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public static function current(): self
    {
        return self::findOrFail(Tenant::id());
    }

    /** Payments of this size or more need two people. */
    public static function approvalLimit(): int
    {
        return self::current()->approval_limit_sen;
    }
}
