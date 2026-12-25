<?php

namespace App\Jobs;

use App\Actions\RefreshSuggestions;
use App\Import\CsvReader;
use App\Models\BankTransaction;
use App\Models\Import;
use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/** Selamat diulang: baris yang sama tak akan masuk dua kali. */
class ProcessImport implements ShouldQueue
{
    use Queueable;

    // Satu percubaan sahaja. Kalau gagal, pengguna nampak sebabnya dan boleh muat naik semula dengan selamat.
    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public Import $import) {}

    public function handle(RefreshSuggestions $refresh): void
    {
        $import = $this->import;
        $import->update(['status' => 'reading']);

        try {
            $file = CsvReader::read(Storage::get($import->path), $import->kind);
        } catch (InvalidArgumentException $e) {
            $this->finish(['status' => 'failed', 'failure' => $e->getMessage()]);

            return;
        }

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

    public function failed(Throwable $e): void
    {
        $this->finish(['status' => 'failed', 'failure' => 'Fail tak dapat diproses. Muat naik semula. Baris yang dah masuk tak akan berganda.']);
    }

    /** Fail mentah mengandungi data bank, jadi dibuang sebaik sahaja selesai. */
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
            // Dua bayaran yang memang serupa dalam satu fail dapat nombor giliran berbeza, jadi kedua-duanya disimpan.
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
                $errors[] = ['row' => null, 'message' => "Invois {$row['number']} dah ada dengan jumlah atau pelanggan lain. Rekod asal dikekalkan."];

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
