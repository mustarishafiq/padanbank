<?php

namespace App\Import;

/** One sheet of a workbook, or a whole CSV file, as text. Keys are the row numbers a person sees in the file. */
final readonly class Table
{
    /** @param array<int, list<string>> $rows */
    public function __construct(public string $name, public array $rows, public bool $excel = false) {}

    /** The rows that can hold the column names. Bank statements often start with a few lines of account details. */
    public function top(): array
    {
        return array_slice($this->rows, 0, 20, true);
    }

    /** Everything under the header row. */
    public function below(int $header): array
    {
        return array_filter($this->rows, fn (int $n) => $n > $header, ARRAY_FILTER_USE_KEY);
    }

    public function width(): int
    {
        return $this->rows === [] ? 0 : max(array_map(count(...), $this->rows));
    }
}
