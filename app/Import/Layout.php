<?php

namespace App\Import;

/** Which column holds what. Columns are positions, counted from 0. */
final readonly class Layout
{
    public const NEEDED = ['bank' => ['date', 'description', 'amount'], 'invoice' => ['number', 'customer', 'date', 'amount']];

    public const OPTIONAL = ['bank' => ['direction', 'reference'], 'invoice' => []];

    /**
     * @param  array<string, list<int>>  $columns  field => columns. Only a description can use more than one: they are joined.
     * @param  bool  $monthFirst  03/04/2026 is 4 March, not 3 April
     */
    public function __construct(public string $kind, public array $columns, public bool $monthFirst = false) {}

    public static function fields(string $kind): array
    {
        return [...self::NEEDED[$kind], ...self::OPTIONAL[$kind]];
    }

    /** @return list<string> */
    public function missing(): array
    {
        return array_values(array_filter(self::NEEDED[$this->kind], fn ($f) => ($this->columns[$f] ?? []) === []));
    }

    public function value(array $cells, string $field): string
    {
        return implode(' ', array_filter(array_map(fn (int $c) => trim($cells[$c] ?? ''), $this->columns[$field] ?? []), fn ($v) => $v !== ''));
    }

    /** The same header row always gives the same signature. Digits are ignored, because some banks put a date in it. */
    public static function signature(array $header): string
    {
        $names = array_map(fn ($c) => trim(preg_replace('/[\s\d]+/u', ' ', mb_strtolower($c))), $header);
        while ($names !== [] && end($names) === '') {
            array_pop($names);
        }

        return hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }
}
