<?php

namespace App\Actions;

use App\Jobs\RefreshSuggestionsJob;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Reminder;
use App\Models\User;
use App\Support\Money;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/** The rules a company chooses for itself. Every change is recorded with the old and the new value. */
final class Settings
{
    /** The defaults and limits are also held by the database. */
    public const MAX_WRITE_OFF = 10_000;

    public const DAYS = [2, 31];

    public const NEAR = [50, 99];

    public const TERMS = [0, 180];

    public const GAP = [1, 60];

    /** Words in a reminder that are replaced. */
    public const PLACES = ['{customer}', '{invoices}', '{total}', '{date}', '{company}'];

    /** @param array<string, mixed> $new company columns to change */
    public function save(array $new, User $by): void
    {
        $changed = DB::transaction(function () use ($new, $by) {
            $company = Company::lockForUpdate()->findOrFail(Tenant::id());
            $changed = array_filter($new, fn ($value, $key) => $value !== $company->$key, ARRAY_FILTER_USE_BOTH);
            foreach ($changed as $key => $value) {
                AuditLog::create([
                    'user_id' => $by->id, 'action' => $key === 'approval_limit_sen' ? 'limit' : 'settings',
                    'summary' => $this->describe($key, $company->$key, $value),
                ]);
            }
            $company->update($changed);

            return $changed;
        });
        if (array_intersect_key($changed, array_flip(['approval_limit_sen', 'split_days', 'split_near_percent']))) {
            RefreshSuggestionsJob::dispatch(); // split payments are judged by these
        }
    }

    private function describe(string $key, mixed $old, mixed $new): string
    {
        return match ($key) {
            'approval_limit_sen' => 'Changed the approval limit from '.Money::format($old).' to '.Money::format($new),
            'write_off_limit_sen' => 'Changed the largest small balance from '.Money::format($old).' to '.Money::format($new),
            'split_needs_approval' => 'Turned '.($new ? 'on' : 'off').' approval for possible split payments',
            'split_days' => "Changed the split payment period from {$old} to {$new} days",
            'split_near_percent' => "Changed \"just under the limit\" from {$old}% to {$new}%",
            'payment_terms_days' => "Changed the payment terms from {$old} to {$new} days",
            'reminder_gap_days' => "Changed the days between reminders from {$old} to {$new}",
            'reminder_messages' => 'Changed the reminder messages: '.implode(', ', array_filter(Reminder::TONES, fn ($tone) => $old[$tone - 1] !== $new[$tone - 1], ARRAY_FILTER_USE_KEY)),
            'set_aside_reasons' => 'Changed the set-aside reasons. '.implode('. ', array_filter([
                ($gone = array_diff($old, $new)) ? 'Removed: '.implode(', ', $gone) : null,
                ($added = array_diff($new, $old)) ? 'Added: '.implode(', ', $added) : null,
                $gone || $added ? null : 'New order',
            ])),
        };
    }
}
