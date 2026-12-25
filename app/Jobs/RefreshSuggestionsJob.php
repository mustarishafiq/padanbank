<?php

namespace App\Jobs;

use App\Actions\RefreshSuggestions;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sepuluh klik berturut-turut cukup dengan satu larian, untuk setiap syarikat. */
class RefreshSuggestionsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public string $uniqueId;

    public function __construct()
    {
        $this->uniqueId = (string) Tenant::id();
    }

    public function handle(RefreshSuggestions $refresh): void
    {
        $refresh->run();
    }
}
