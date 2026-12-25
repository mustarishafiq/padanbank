<?php

namespace App\Actions;

use App\Jobs\RefreshSuggestionsJob;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;

/** Invois daripada sistem luar. Selamat diulang: nombor yang sama tak akan masuk dua kali. */
final class AddInvoices
{
    /**
     * @param  list<array{number: string, customer: string, date: string, amount_sen: int}>  $rows
     * @return list<array{number: string, result: string}>
     */
    public function run(array $rows, ApiToken $token): array
    {
        return DB::transaction(function () use ($rows, $token) {
            $numbers = array_column($rows, 'number');
            $before = Invoice::whereIn('number', $numbers)->pluck('id', 'number');
            $added = Invoice::query()->insertOrIgnore(array_map(fn ($r) => [
                ...$r, 'api_token_id' => $token->id, 'created_at' => now(), 'updated_at' => now(),
            ], $rows));
            if ($added > 0) {
                AuditLog::create(['action' => 'api', 'summary' => "{$added} invois baru diterima daripada \"{$token->name}\""]);
                RefreshSuggestionsJob::dispatch();
            }

            // Dibaca selepas menulis, supaya permintaan serentak pun mendapat jawapan yang benar.
            $now = Invoice::whereIn('number', $numbers)->get()->keyBy('number');

            return array_map(fn ($r) => ['number' => $r['number'], 'result' => match (true) {
                [$now[$r['number']]->amount_sen, $now[$r['number']]->customer] !== [$r['amount_sen'], $r['customer']] => 'conflict',
                isset($before[$r['number']]) => 'exists',
                default => 'created',
            }], $rows);
        });
    }
}
