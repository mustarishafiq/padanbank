<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu baris sahaja. */
class Setting extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['approval_limit_sen' => 'integer'];

    /** Bayaran sebesar ini atau lebih perlu dua orang. */
    public static function approvalLimit(): int
    {
        return self::findOrFail(1)->approval_limit_sen;
    }
}
