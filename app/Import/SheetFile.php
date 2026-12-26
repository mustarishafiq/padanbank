<?php

namespace App\Import;

use InvalidArgumentException;

/**
 * Opens a CSV or Excel file. The type is decided by the content, not by the file name.
 * A PDF is turned into rows when it is uploaded, and only those rows are kept.
 */
final class SheetFile
{
    public const MAX_ROWS = 50_000;

    /** Our own files, with rows taken from a PDF. An upload never has this name on disk. */
    public const FROM_PDF = '.pdf-rows';

    public static function isPdf(string $path): bool
    {
        return str_contains((string) file_get_contents($path, length: 1024), '%PDF-');
    }

    /** What is kept of a PDF. */
    public static function pack(Table $table): string
    {
        return json_encode(['rows' => $table->rows, 'places' => $table->places, 'balance' => $table->balance], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * A CSV file does not say what separates its columns, so there is one reading for each possibility.
     *
     * @param  int|null  $only  stop after this many rows, for a preview
     * @return list<list<Table>> the possible readings, each with one table per sheet
     */
    public static function open(string $path, ?int $only = null): array
    {
        if (str_ends_with($path, self::FROM_PDF)) {
            $kept = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

            return [[new Table('', $kept['rows'], places: $kept['places'], balance: $kept['balance'])]];
        }
        $start = (string) file_get_contents($path, length: 1024);
        if (str_starts_with($start, "PK\x03\x04")) {
            return [Xlsx::read($path, $only)];
        }
        if (str_starts_with($start, "\xD0\xCF\x11\xE0")) {
            throw new InvalidArgumentException('This is an old Excel file (.xls) or it has a password. Open it in Excel, save it as .xlsx without a password, then upload it again.');
        }
        if (preg_match('/^\s*(\xEF\xBB\xBF)?\s*<(!doctype|html|table|\?xml)/i', $start)) {
            throw new InvalidArgumentException('This file is a web page with an Excel name. Open it in Excel, save it as .xlsx, then upload it again.');
        }

        return self::csv((string) file_get_contents($path), $only);
    }

    /** @return list<list<Table>> */
    public static function csv(string $contents, ?int $only = null): array
    {
        if (str_starts_with($contents, "\xFF\xFE")) {
            $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE'); // "Unicode text" from Excel
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'); // older CSV files from Excel
        }
        $h = fopen('php://temp', 'r+');
        fwrite($h, str_replace("\0", '', $contents));

        $readings = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            rewind($h);
            $rows = [];
            for ($n = 1; ($only === null || $n <= $only) && ($cells = fgetcsv($h, null, $delimiter, escape: '')) !== false; $n++) {
                if ($n > self::MAX_ROWS) {
                    throw self::tooLong();
                }
                $rows[$n] = array_map(fn ($c) => (string) $c, $cells);
            }
            $readings[] = [new Table('', $rows)];
        }
        fclose($h);

        return $readings;
    }

    public static function tooLong(): InvalidArgumentException
    {
        return new InvalidArgumentException('The file has more than '.number_format(self::MAX_ROWS).' rows. Split it by month, then try again.');
    }
}
