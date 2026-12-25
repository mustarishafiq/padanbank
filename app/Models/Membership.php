<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Peranan seseorang dalam satu syarikat. Orang yang sama boleh jadi admin di sini dan staff di tempat lain. */
class Membership extends Model
{
    protected $guarded = [];

    protected $casts = ['role' => Role::class, 'active' => 'boolean'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
