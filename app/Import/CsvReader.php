<?php

namespace App\Import;

use App\Support\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Reads a CSV bank statement or invoice list.
 * Bad rows are reported with their row number, never dropped silently.
 */
final class CsvReader
{
    private const COLUMNS = [
        'bank' => [
            'date' => ['tarikh', 'date', 'transaction date', 'tarikh transaksi', 'posting date'],
            'description' => ['keterangan', 'description', 'transaction description', 'butiran', 'details'],
            'amount' => ['kredit', 'credit', 'credit amount', 'duit masuk', 'jumlah', 'amount'],
            'reference' => ['rujukan', 'reference', 'ref no', 'no rujukan'],
        ],
        'invoice' => [
            'number' => ['no invois', 'nombor invois', 'invoice no', 'invoice number', 'invoice', 'invois'],
            'customer' => ['pelanggan', 'nama pelanggan', 'customer', 'customer name', 'nama'],
            'date' => ['tarikh', 'tarikh invois', 'date', 'invoice date'],
            'amount' => ['jumlah', 'amount', 'total', 'jumlah invois'],
        ],
    ];

    private const NAMES = ['date' => 'Date', 'description' => 'Description', 'amount' => 'Credit or Amount', 'number' => 'Invoice No', 'customer' => 'Customer'];

    /** @return array{rows: list<array<string, mixed>>, skipped: int, errors: list<array{row: int, message: string}>} */
    public static function read(string $contents, string $kind): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'); // older CSV files from Excel
        }
        $contents = str_replace("\0", '', $contents);

        [$lines, $columns] = self::locateHeader($contents, $kind);
        $rows = $errors = [];
        $skipped = 0;

        foreach ($lines as $number => $cells) {
            if (trim(implode('', $cells)) === '') {
                continue;
            }
            $value = fn (string $field) => isset($columns[$field]) ? trim($cells[$columns[$field]] ?? '') : '';

            try {
                // Money going out: credit is empty, zero or negative.
                if ($kind === 'bank' && preg_match('/^(|-|-.+|\(.+\)|0+(\.0+)?)$/', $value('amount'))) {
                    $skipped++;

                    continue;
                }
                $row = ['date' => self::date($value('date')), 'amount_sen' => Money::parse($value('amount'))];
                if ($row['amount_sen'] === 0) {
                    throw new InvalidArgumentException('An invoice amount cannot be empty or zero.');
                }
                foreach ($kind === 'bank' ? ['description', 'reference'] : ['number', 'customer'] as $field) {
                    $row[$field] = $value($field);
                    if ($row[$field] === '' && $field !== 'reference') {
                        throw new InvalidArgumentException(self::NAMES[$field].' is empty.');
                    }
                    if (mb_strlen($row[$field]) > 255) {
                        throw new InvalidArgumentException('The text is over 255 characters.');
                    }
                }
                $rows[] = $row;
            } catch (InvalidArgumentException $e) {
                $errors[] = ['row' => $number, 'message' => $e->getMessage()];
            }
        }

        return compact('rows', 'skipped', 'errors');
    }

    /** Bank statements often have a few lines of account details before the header, so look in the first 20 rows. */
    private static function locateHeader(string $contents, string $kind): array
    {
        $best = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            $h = fopen('php://temp', 'r+');
            fwrite($h, $contents);
            rewind($h);
            $lines = [];
            for ($n = 1; ($cells = fgetcsv($h, null, $delimiter, escape: '')) !== false; $n++) {
                $lines[$n] = array_map(fn ($c) => (string) $c, $cells);
            }
            fclose($h);

            foreach (array_slice($lines, 0, 20, true) as $n => $cells) {
                $header = array_map(fn ($c) => trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower(preg_replace('/\(.*?\)/', '', $c)))), $cells);
                $columns = [];
                foreach (self::COLUMNS[$kind] as $field => $names) {
                    foreach ($names as $name) {
                        if (($at = array_search($name, $header, true)) !== false) {
                            $columns[$field] = $at;
                            break;
                        }
                    }
                }
                $missing = array_diff(array_keys(self::COLUMNS[$kind]), array_keys($columns), ['reference']);
                if ($missing === []) {
                    return [array_slice($lines, array_search($n, array_keys($lines), true) + 1, null, true), $columns];
                }
                if ($best === [] || count($missing) < count($best)) {
                    $best = $missing;
                }
            }
        }

        $names = implode(', ', array_map(fn ($f) => self::NAMES[$f], $best ?: ['date', 'amount']));
        throw new InvalidArgumentException("Columns not found: {$names}. Check the header row of your CSV file, then upload it again.");
    }

    private static function date(string $value): string
    {
        // Malaysian format: day first. 03/04/2026 is 3 April.
        foreach (['!d/m/Y', '!Y-m-d', '!d-m-Y', '!d M Y', '!d-M-Y', '!d/m/y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $problems = DateTimeImmutable::getLastErrors();
            if ($date && ! $problems && (int) $date->format('Y') >= 2000 && (int) $date->format('Y') < 2100) {
                return $date->format('Y-m-d');
            }
        }
        throw new InvalidArgumentException("The date \"{$value}\" cannot be read. Use the format 31/12/2026.");
    }
}
