<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Only the hash is stored. The key itself is shown once, when it is created. */
class ApiToken extends Model
{
    protected $guarded = [];

    protected $hidden = ['hash'];

    protected $casts = ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain); // 40 random characters, so a fast hash is enough
    }
}
