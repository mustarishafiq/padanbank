<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    protected $guarded = [];

    protected $casts = ['approval_limit_sen' => 'integer'];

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
