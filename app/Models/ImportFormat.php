<?php

namespace App\Models;

use App\Import\Layout;
use Illuminate\Database\Eloquent\Model;

/** Which column holds what, for one kind of file. Found again by its header row. */
class ImportFormat extends Model
{
    protected $guarded = [];

    protected $casts = ['columns' => 'array', 'headers' => 'array', 'month_first' => 'boolean'];

    public function layout(): Layout
    {
        return new Layout($this->kind, $this->columns, $this->month_first);
    }

    /** @return list<array{field: string, names: string}> */
    public function summary(): array
    {
        return array_values(array_map(fn (string $field) => [
            'field' => $field,
            'names' => implode(' + ', array_map(fn (int $c) => trim($this->headers[$c] ?? '') ?: 'Column '.($c + 1), $this->columns[$field])),
        ], array_filter(Layout::fields($this->kind), fn ($f) => ($this->columns[$f] ?? []) !== [])));
    }
}
