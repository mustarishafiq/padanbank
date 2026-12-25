<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone's role in one company. The same person can be an admin here and staff elsewhere. */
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
