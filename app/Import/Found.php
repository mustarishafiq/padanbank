<?php

namespace App\Import;

/** The tables to read and how. A question means that a person should check the columns first. */
final readonly class Found
{
    /**
     * @param  list<array{Table, int}>  $tables  each table with its header row
     * @param  list<string>  $ignored  sheets with other columns
     */
    public function __construct(public array $tables, public Layout $layout, public string $signature, public array $ignored = [], public ?string $question = null) {}
}
