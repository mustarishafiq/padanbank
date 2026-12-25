<?php

namespace App\Jobs;

use App\Models\Import;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A file that waits for its columns holds bank data. If nobody answers within a day, it is deleted. */
class DropWaitingFile implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $importId) {}

    public static function later(Import $import): void
    {
        self::dispatch($import->id)->delay(now()->addDay());
    }

    public function handle(): void
    {
        $import = Import::find($this->importId);
        if ($import?->updated_at->lte(now()->subHours(23))) {
            $import->discard('Nobody chose the columns within a day, so the file was deleted. Upload it again.');
        }
    }
}
