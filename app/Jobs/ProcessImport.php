<?php

namespace App\Jobs;

use App\Actions\RefreshSuggestions;
use App\Import\BalanceCheck;
use App\Import\SheetFile;
use App\Import\TableReader;
use App\Models\BankTransaction;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/** Safe to repeat: the same row is never added twice. */
class ProcessImport implements ShouldQueue
{
    use Queueable;

    // One attempt only. If it fails, the user sees why and can safely upload again.
    public int $tries = 1;

    public int $timeout = 600;

    /** @param bool $checked a person has just looked at the result, so do not ask again */
    public function __construct(public Import $import, public bool $checked = false) {}

    public function handle(RefreshSuggestions $refresh): void
    {
        $import = $this->import;
        $import->update(['status' => 'reading']);

        try {
            $formats = ImportFormat::where('kind', $import->kind)->get()->keyBy('signature');
            $found = TableReader::find(SheetFile::open(Storage::path($import->path)), $import->kind, $formats->map->layout()->all());
            [$table, $header] = $found->tables[0] ?? [null, 0];
            $proof = $table?->pdf() ? BalanceCheck::run($table, $header, $found->layout) : null;
            $question = $found === null ? 'The column names in this file are new.' : ($found->question ?? ($table->pdf() && ! $this->checked ? $this->doubt($proof, $formats->has($found->signature)) : null));
            if ($question !== null) {
                // The file is kept until a person has checked the columns, for one day at most.
                $import->update(['status' => 'columns', 'question' => $question]);
                DropWaitingFile::later($import);

                return;
            }
            $file = TableReader::read($found->tables, $found->layout);
        } catch (InvalidArgumentException $e) {
            $this->finish(['status' => 'failed', 'failure' => $e->getMessage()]);

            return;
        }

        if ($format = $formats->get($found->signature)) {
            $format->increment('uses');
        }
        $ignored = $found->ignored === [] ? null : 'Sheets not read, because their columns are different: '.implode(', ', $found->ignored).'.';
        $import->update(['format' => $format?->name, 'proof' => $proof ? ['rows' => $proof['rows'], 'proved' => $proof['proved'], 'wrong' => array_slice($proof['wrong'], 0, 20)] : null, 'note' => trim("{$file['note']} {$ignored}") ?: null]);

        $errors = $file['errors'];
        $rows = $import->kind === 'bank' ? $this->bankRows($file['rows']) : $this->invoiceRows($file['rows'], $errors);
        $added = 0;
        $done = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $added += ($import->kind === 'bank' ? BankTransaction::query() : Invoice::query())->insertOrIgnore($chunk);
            $done += count($chunk);
            $import->update(['progress' => (int) (50 * $done / count($rows))]);
        }

        $import->update([
            'status' => 'matching', 'progress' => 50, 'added' => $added, 'skipped' => $file['skipped'],
            'duplicates' => count($file['rows']) - $added - (count($errors) - count($file['errors'])),
            'row_errors' => array_slice($errors, 0, 100),
        ]);

        $last = 50;
        $refresh->run(function (float $part) use (&$last, $import) {
            $now = 50 + (int) (49 * $part);
            if ($now >= $last + 5) {
                $import->update(['progress' => $last = $now]);
            }
        });

        $this->finish(['status' => 'done', 'progress' => 100]);
    }

    /** A PDF is put together from positions on a page. It is trusted when the balances add up, or when a person has checked this kind before. */
    private function doubt(?array $proof, bool $saved): ?string
    {
        return match (true) {
            ($proof['wrong'] ?? []) !== [] => 'Some payments do not agree with the running balance.',
            $saved || ($proof && $proof['proved'] > 0 && $proof['proved'] >= $proof['rows'] - 1) => null,
            default => 'This PDF has no running balance to compare with, so check the result once.',
        };
    }

    public function failed(Throwable $e): void
    {
        $this->finish(['status' => 'failed', 'failure' => 'The file could not be processed. Upload it again. Rows already added will not be duplicated.']);
    }

    /** The raw file holds bank data, so it is deleted as soon as it is done. */
    private function finish(array $state): void
    {
        if ($this->import->path) {
            Storage::delete($this->import->path);
        }
        $this->import->update([...$state, 'path' => null]);
    }

    private function bankRows(array $rows): array
    {
        $seen = [];

        return array_map(function ($row) use (&$seen) {
            $content = json_encode([$row['date'], $row['description'], $row['reference'], $row['amount_sen']]);
            // Two genuinely identical payments in one file get different sequence numbers, so both are kept.
            $seen[$content] = ($seen[$content] ?? 0) + 1;

            return [...$row, ...$this->stamps(), 'fingerprint' => hash('sha256', $content.'#'.$seen[$content])];
        }, $rows);
    }

    private function invoiceRows(array $rows, array &$errors): array
    {
        $known = Invoice::whereIn('number', array_column($rows, 'number'))->get()
            ->mapWithKeys(fn ($i) => [$i->number => [$i->amount_sen, $i->customer]])->all();
        $out = [];
        foreach ($rows as $row) {
            $now = [$row['amount_sen'], $row['customer']];
            if (($known[$row['number']] ?? $now) !== $now) {
                $errors[] = ['row' => null, 'message' => "Invoice {$row['number']} already exists with a different amount or customer. The first record was kept."];

                continue;
            }
            $known[$row['number']] = $now;
            $out[] = [...$row, ...$this->stamps()];
        }

        return $out;
    }

    private function stamps(): array
    {
        return ['import_id' => $this->import->id, 'created_at' => now(), 'updated_at' => now()];
    }
}
