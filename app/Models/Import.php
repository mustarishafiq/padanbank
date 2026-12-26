<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Import extends Model
{
    protected $guarded = [];

    protected $casts = ['row_errors' => 'array', 'proof' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Drops a file that is waiting for its columns. @return bool false if someone else already dealt with it */
    public function discard(string $why): bool
    {
        $path = $this->path;
        if (! self::whereKey($this->id)->where('status', 'columns')->update(['status' => 'failed', 'failure' => $why, 'question' => null, 'path' => null])) {
            return false;
        }

        return Storage::delete($path);
    }
}
