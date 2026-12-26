<?php

namespace App\Import;

use App\Support\Money;
use InvalidArgumentException;

/**
 * A statement proves itself: each balance is the one before it, plus money in, minus money out.
 * If a PDF was read wrongly, or the wrong column was chosen as money in, this does not add up.
 */
final class BalanceCheck
{
    /** @return array{rows: int, proved: int, wrong: list<string>}|null null when the statement has no balance to compare with */
    public static function run(Table $table, int $header, Layout $layout): ?array
    {
        if ($table->balance === null) {
            return null;
        }
        $steps = [];
        foreach ($table->below($header) as $n => $cells) {
            $others = self::others($table, $layout, $cells);
            $empty = $layout->value($cells, 'amount') === '' && $others === [];
            $steps[] = ['place' => $table->places[$n] ?? "Row {$n}", 'payment' => ! $empty, 'sen' => $empty ? 0 : TableReader::signed($cells, $layout, $others), 'balance' => self::balance($cells[$table->balance] ?? '')];
        }
        // Some banks list the newest payment first.
        $down = self::follow($steps);
        $up = self::follow(array_reverse($steps));

        return count($up['wrong']) < count($down['wrong']) ? $up : $down;
    }

    /** Amounts in columns that nobody gave a job, such as the debit column. @return list<string> */
    public static function others(Table $table, Layout $layout, array $cells): array
    {
        $used = [$table->balance, ...array_merge([], ...array_values($layout->columns))];
        $left = array_filter($cells, fn ($v, $c) => ! in_array($c, $used, true) && preg_match('/^[-+(]?(RM)?[-+]?[\d,]*\.\d{2}\)?\s*([-+]|[CD]R?)?$/i', trim($v)) && ! preg_match('/^0*\.00$/', trim($v)), ARRAY_FILTER_USE_BOTH);

        return array_values($left);
    }

    private static function follow(array $steps): array
    {
        $before = null;
        $moved = 0;
        $waiting = []; // payments since the last balance: some banks print it once a day
        $rows = $proved = 0;
        $wrong = [];
        foreach ($steps as $s) {
            if ($s['payment']) {
                $rows++;
                $waiting[] = $s['place'];
                $moved = $moved === null || $s['sen'] === null ? null : $moved + $s['sen'];
            }
            if ($s['balance'] === null) {
                continue;
            }
            if ($before !== null) {
                if ($moved !== null && $before + $moved === $s['balance']) {
                    $proved += count($waiting);
                } else {
                    array_push($wrong, ...($waiting ?: [$s['place']]));
                }
            }
            $before = $s['balance'];
            $moved = 0;
            $waiting = [];
        }

        return compact('rows', 'proved', 'wrong');
    }

    private static function balance(string $text): ?int
    {
        $text = trim($text);
        try {
            $sen = Money::parse(trim(preg_replace('/^[-+(]|[-+)]$|\s*(CR?|DR?|OD)$/i', '', $text)));
        } catch (InvalidArgumentException) {
            return null;
        }

        return preg_match('/^[-(]|(-|DR?|OD)$/i', $text) ? -$sen : $sen;
    }
}
