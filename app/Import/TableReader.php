<?php

namespace App\Import;

use App\Support\Money;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Turns the rows of a bank statement or invoice list into payments or invoices.
 * Bad rows are reported with their row number, never dropped silently.
 */
final class TableReader
{
    /** Column names that need no question. */
    private const NAMES = [
        'bank' => [
            'date' => ['tarikh', 'date', 'transaction date', 'tarikh transaksi', 'posting date'],
            'description' => ['keterangan', 'description', 'transaction description', 'transaction details', 'butiran', 'details'],
            'amount' => ['kredit', 'credit', 'credit amount', 'duit masuk', 'wang masuk', 'money in', 'paid in', 'deposit', 'deposits', 'jumlah', 'amount'],
            'reference' => ['rujukan', 'reference', 'ref no', 'no rujukan'],
        ],
        'invoice' => [
            'number' => ['no invois', 'nombor invois', 'invoice no', 'invoice number', 'invoice', 'invois'],
            'customer' => ['pelanggan', 'nama pelanggan', 'customer', 'customer name', 'nama'],
            'date' => ['tarikh', 'tarikh invois', 'date', 'invoice date'],
            'amount' => ['jumlah', 'amount', 'total', 'jumlah invois'],
        ],
    ];

    /** These hold money in and money out together, so something else must tell them apart. */
    private const MIXED = ['jumlah', 'amount'];

    /** Parts of a name that hint at a field. Used only to fill in the first guess that a person then checks. */
    private const HINTS = [
        'amount' => '/credit|kredit|deposit|masuk|\bin\b|amount|amt|jumlah|total/',
        'reference' => '/\bref|rujukan|cheque/',
        'number' => '/inv|\bbil|\bno\b|number|doc/',
        'customer' => '/cust|client|pelanggan|nama|name|bill/',
        'description' => '/desc|particular|detail|keterangan|butir|narrat|remark|payer|sender/',
    ];

    private const FIELD = ['date' => 'Date', 'description' => 'Description', 'number' => 'Invoice No', 'customer' => 'Customer'];

    /**
     * Finds the tables that can be read, by a saved format first, then by known column names.
     *
     * @param  list<list<Table>>  $readings
     * @param  array<string, Layout>  $saved  signature => layout
     */
    public static function find(array $readings, string $kind, array $saved = []): ?Found
    {
        foreach ($readings as $tables) {
            foreach ($tables as $table) {
                foreach ($table->top() as $header) {
                    if ($layout = $saved[$signature = Layout::signature($header)] ?? null) {
                        return self::gather($tables, $layout, $signature);
                    }
                }
            }
        }
        foreach ($readings as $tables) {
            foreach ($tables as $table) {
                foreach ($table->top() as $n => $header) {
                    $layout = self::known($header, $kind);
                    if ($layout->missing() === []) {
                        $found = self::gather($tables, $layout, Layout::signature($header));

                        return self::doubt($found, $header);
                    }
                }
            }
        }

        return null;
    }

    /** A workbook can hold one sheet per month. Every sheet with the same columns is read. */
    private static function gather(array $tables, Layout $layout, string $signature): Found
    {
        $use = $ignored = [];
        foreach ($tables as $table) {
            foreach ($table->top() as $n => $header) {
                if (Layout::signature($header) === $signature) {
                    $use[] = [$table, $n];

                    continue 2;
                }
            }
            if ($table->rows !== []) {
                $ignored[] = $table->name;
            }
        }

        return new Found($use, $layout, $signature, $ignored);
    }

    private static function known(array $header, string $kind): Layout
    {
        $header = array_map(self::plain(...), $header);
        $columns = [];
        foreach (self::NAMES[$kind] as $field => $names) {
            foreach ($names as $name) {
                if (($at = array_search($name, $header, true)) !== false) {
                    $columns[$field] = [$at];
                    break;
                }
            }
        }

        return new Layout($kind, $columns);
    }

    /** Known names can still hide two traps: money out counted as money in, and dates with the month first. */
    private static function doubt(Found $found, array $header): Found
    {
        $layout = $found->layout;
        $columns = $layout->columns;
        $rows = array_merge(...array_map(fn ($t) => array_values($t[0]->below($t[1])), $found->tables));
        $question = null;

        if ($layout->kind === 'bank' && in_array(self::plain($header[$columns['amount'][0]]), self::MIXED, true)) {
            $amounts = self::filled($rows, $columns['amount'][0]);
            if (($at = self::directionColumn($rows)) !== null) {
                $columns['direction'] = [$at];
            } elseif ($amounts !== [] && ! preg_grep('/^[-+(]|([-+)]|[CD]R?)$/i', $amounts)) {
                $question = 'It is not clear which rows are money in and which are money out.';
            }
        }
        $monthFirst = self::mustBeMonthFirst(self::filled($rows, $columns['date'][0]));
        if ($monthFirst) {
            $question = 'Some dates only make sense with the month first.';
        }

        return new Found($found->tables, new Layout($layout->kind, $columns, $monthFirst), $found->signature, $found->ignored, $question);
    }

    /** The best first guess for a header that nobody has explained yet. A person checks it before anything is saved. */
    public static function guess(Table $table, int $header, string $kind): Layout
    {
        $names = array_map(self::plain(...), $table->rows[$header] ?? []);
        $columns = self::known($table->rows[$header] ?? [], $kind)->columns;
        $rows = array_values(array_slice($table->below($header), 0, 100));
        $used = fn () => array_merge([], ...array_values($columns));
        $free = fn () => array_diff(range(0, max(0, $table->width() - 1)), $used());
        $share = fn (int $c, callable $test) => ($v = self::filled($rows, $c)) === [] ? 0 : count(array_filter($v, $test)) / count($v);

        $columns['date'] ??= array_slice(array_values(array_filter($free(), fn ($c) => $share($c, self::isDate(...)) > 0.6)), 0, 1);
        if ($kind === 'bank' && ($at = self::directionColumn($rows)) !== null) {
            $columns['direction'] = [$at];
        }
        if (! isset($columns['amount'])) {
            $money = array_values(array_filter($free(), fn ($c) => $share($c, fn ($v) => preg_match('/^[-+(]?(RM)?\s*[\d,]+(\.\d{1,2})?\s*([-+)]|[CD]R?)?$/i', $v) === 1) > 0.8
                && $share($c, fn ($v) => preg_match('/[.,]/', $v) === 1) > 0));
            $named = array_values(array_filter($money, fn ($c) => preg_match(self::HINTS['amount'], $names[$c] ?? '') === 1));
            $columns['amount'] = array_slice($named ?: $money, 0, 1);
        }
        $letters = fn ($c) => ($v = self::filled($rows, $c)) === [] ? 0 : array_sum(array_map(fn ($t) => strlen(preg_replace('/[^a-z]/i', '', $t)), $v)) / count($v);
        foreach ($kind === 'bank' ? ['reference', 'description'] : ['number', 'customer'] as $field) {
            if (isset($columns[$field])) {
                continue;
            }
            $named = array_values(array_filter($free(), fn ($c) => preg_match(self::HINTS[$field], $names[$c] ?? '') === 1));
            if ($named === [] && in_array($field, ['description', 'customer'], true)) {
                $wordy = array_filter($free(), fn ($c) => $letters($c) >= 4);
                usort($wordy, fn ($a, $b) => $letters($b) <=> $letters($a));
                $named = array_values($wordy);
            }
            $columns[$field] = array_slice($named, 0, $field === 'description' ? 3 : 1);
        }
        $dates = $columns['date'] === [] ? [] : self::filled($rows, $columns['date'][0]);

        return new Layout($kind, array_filter($columns, fn ($c) => $c !== []), self::mustBeMonthFirst($dates));
    }

    /** The reading with the most columns. Used when no reading has known names. @param list<list<Table>> $readings @return list<Table> */
    public static function widest(array $readings): array
    {
        $width = fn (array $tables) => max([0, ...array_map(function (Table $t) {
            $counts = array_count_values(array_map(count(...), $t->top()));
            $repeated = array_filter($counts, fn ($n) => $n > 1); // one odd line with many commas proves nothing

            return $counts === [] ? 0 : max(array_keys($repeated ?: $counts));
        }, $tables)]);
        usort($readings, fn ($a, $b) => $width($b) <=> $width($a));

        return array_values(array_filter($readings[0], fn (Table $t) => $t->rows !== []));
    }

    /** The row that most looks like column names: the widest one with only words, above the data. */
    public static function likelyHeader(Table $table): int
    {
        $best = array_key_first($table->rows) ?? 1;
        $most = 0;
        foreach ($table->top() as $n => $cells) {
            $filled = array_filter($cells, fn ($c) => trim($c) !== '');
            $words = array_filter($filled, fn ($c) => preg_match('/\pL/u', $c) && ! self::isDate(trim($c)));
            if (count($words) === count($filled) && count($words) > $most) {
                [$best, $most] = [$n, count($words)];
            }
        }

        return $best;
    }

    /**
     * @param  list<array{Table, int}>  $tables
     * @return array{rows: list<array<string, mixed>>, skipped: int, errors: list<array{row: int, sheet: string|null, message: string}>, note: string|null}
     */
    public static function read(array $tables, Layout $layout): array
    {
        $rows = $errors = [];
        $skipped = 0;
        $note = null;
        foreach ($tables as [$table, $header]) {
            $text = $real = false;
            foreach ($table->below($header) as $number => $cells) {
                if (trim(implode('', $cells)) === '' || self::isBalanceOnly($table, $layout, $cells)) {
                    continue;
                }
                try {
                    $row = self::row($cells, $layout);
                    $row === null ? $skipped++ : $rows[] = $row;
                    preg_match('/^\d{4}-/', $layout->value($cells, 'date')) ? $real = true : $text = true;
                } catch (InvalidArgumentException $e) {
                    $errors[] = ['row' => $number, 'sheet' => count($tables) > 1 ? $table->name : null, 'message' => $e->getMessage()]
                        + (isset($table->places[$number]) ? ['place' => $table->places[$number]] : []);
                }
            }
            if ($table->excel && $text && $real) {
                $note = 'Some dates in this file are real Excel dates and some are only text. Excel may have swapped the day and month in some rows, so check the dates.';
            }
        }

        return compact('rows', 'skipped', 'errors', 'note');
    }

    /** @return array<string, mixed>|null null = money out */
    private static function row(array $cells, Layout $layout): ?array
    {
        $amount = $layout->value($cells, 'amount');
        if ($layout->kind === 'bank' && ! self::isMoneyIn($amount, isset($layout->columns['direction']) ? $layout->value($cells, 'direction') : null)) {
            return null;
        }
        if ($layout->kind === 'bank') {
            $amount = trim(preg_replace('/^\+|\s*(\+|CR?)$/i', '', $amount));
        }
        $row = ['date' => self::date($layout->value($cells, 'date'), $layout->monthFirst), 'amount_sen' => Money::parse($amount)];
        if ($row['amount_sen'] === 0) {
            throw new InvalidArgumentException('An invoice amount cannot be empty or zero.');
        }
        foreach ($layout->kind === 'bank' ? ['description', 'reference'] : ['number', 'customer'] as $field) {
            $row[$field] = $layout->value($cells, $field);
            if ($row[$field] === '' && $field !== 'reference') {
                throw new InvalidArgumentException(self::FIELD[$field].' is empty.');
            }
            if (mb_strlen($row[$field]) > 255) {
                throw new InvalidArgumentException('The text is over 255 characters.');
            }
        }

        return $row;
    }

    /** "Opening balance" and the like: a line of the statement without a payment. */
    private static function isBalanceOnly(Table $table, Layout $layout, array $cells): bool
    {
        return $table->balance !== null && trim($cells[$table->balance] ?? '') !== '' && $layout->value($cells, 'amount') === '' && BalanceCheck::others($table, $layout, $cells) === [];
    }

    /** The amount in sen, below zero for money out, or null when the row cannot be read. */
    public static function signed(array $cells, Layout $layout, array $others): ?int
    {
        try {
            $row = self::row($cells, $layout);
            if ($row !== null) {
                return $row['amount_sen'];
            }
            $out = $layout->value($cells, 'amount') ?: (count($others) === 1 ? $others[0] : '');

            return $out === '' ? null : -Money::parse(trim(preg_replace('/[-+()]|\s*[CD]R?$/i', '', $out)));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Banks mark money out in different ways: an empty credit, a minus, brackets, "500.00DR", or a D/C column. */
    private static function isMoneyIn(string $amount, ?string $direction): bool
    {
        $amount = preg_replace('/^(RM|MYR)\s*/i', '', $amount);
        if (preg_match('/^(|-|0+(\.0+)?)$/', $amount)) {
            return false;
        }
        if ($direction !== null && ! (self::direction($direction) ?? throw new InvalidArgumentException($direction === '' ? 'This row does not say money in or money out.' : "\"{$direction}\" does not say money in or money out."))) {
            return false;
        }

        return ! preg_match('/^(-|\()|(-|DR?)$/i', $amount);
    }

    private static function direction(string $value): ?bool
    {
        return match (trim(mb_strtolower($value), " .\t")) {
            'c', 'cr', 'credit', 'kredit', 'k', 'kr', 'in', 'masuk', '+' => true,
            'd', 'dr', 'debit', 'db', 'dt', 'out', 'keluar', '-' => false,
            default => null,
        };
    }

    private static function directionColumn(array $rows): ?int
    {
        for ($c = 0, $width = $rows === [] ? 0 : max(array_map(count(...), $rows)); $c < $width; $c++) {
            $values = self::filled($rows, $c);
            // The last rows can be totals, so a few cells without a value are fine, but every filled one must say in or out.
            if (count($values) > count($rows) / 2 && ! in_array(null, array_map(self::direction(...), $values), true)) {
                return $c;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function filled(array $rows, int $column): array
    {
        return array_values(array_filter(array_map(fn ($r) => trim($r[$column] ?? ''), $rows), fn ($v) => $v !== ''));
    }

    private static function plain(string $name): string
    {
        $name = trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower(preg_replace('/\(.*?\)/', '', $name))));

        return trim(preg_replace('/\b(rm|myr)$/', '', $name));
    }

    /** True if a day-first reading is impossible for some date, and a month-first reading works for all. */
    private static function mustBeMonthFirst(array $dates): bool
    {
        $dates = array_filter($dates, fn ($d) => preg_match('~^\d{1,2}[/-]\d{1,2}[/-]\d{2,4}\b~', $d) === 1);

        return $dates !== [] && array_filter($dates, fn ($d) => ! self::isDate($d)) !== [] && array_filter($dates, fn ($d) => ! self::isDate($d, true)) === [];
    }

    private static function isDate(string $value, bool $monthFirst = false): bool
    {
        try {
            return self::date($value, $monthFirst) !== '';
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function date(string $value, bool $monthFirst): string
    {
        $day = preg_replace('/[T ]\d{1,2}[:.]\d{2}([:.]\d{2})?(\.\d+)?( ?[ap]m)?$/i', '', $value); // the time is not needed
        // Malaysian format unless told otherwise: day first. 03/04/2026 is 3 April.
        $numbers = $monthFirst ? ['!m/d/Y', '!m-d-Y', '!m/d/y'] : ['!d/m/Y', '!d-m-Y', '!d.m.Y', '!d/m/y'];
        foreach ([...$numbers, '!Y-m-d', '!Y/m/d', '!d M Y', '!d-M-Y', '!d M y', '!d-M-y', '!M d, Y', ...(preg_match('/^20\d{6}$/', $day) ? ['!Ymd'] : [])] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $day);
            $problems = DateTimeImmutable::getLastErrors();
            if ($date && ! $problems && (int) $date->format('Y') >= 2000 && (int) $date->format('Y') < 2100) {
                return $date->format('Y-m-d');
            }
        }
        throw new InvalidArgumentException("The date \"{$value}\" cannot be read. Use the format 31/12/2026.");
    }
}
