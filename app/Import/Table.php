<?php

namespace App\Import;

/** One sheet of a workbook, a whole CSV file, or the payments of a PDF statement, as text. Keys are the row numbers a person sees in the file. */
final readonly class Table
{
    /**
     * @param  array<int, list<string>>  $rows
     * @param  array<int, string>  $places  PDF only: where each row stands, because a PDF has no row numbers
     * @param  int|null  $balance  PDF only: the column with the running balance
     */
    public function __construct(public string $name, public array $rows, public bool $excel = false, public array $places = [], public ?int $balance = null) {}

    /** The rows that can hold the column names. Bank statements often start with a few lines of account details. */
    public function top(): array
    {
        // In a PDF the header was already found, by its position on the page.
        return array_slice($this->rows, 0, $this->pdf() ? 1 : 20, true);
    }

    public function pdf(): bool
    {
        return $this->places !== [];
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
