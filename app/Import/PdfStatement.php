<?php

namespace App\Import;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Rebuilds the table of a bank statement from the position of each word, because a PDF has no columns or rows.
 *
 * A line with a date and an amount is a payment. Lines under it without either continue its description.
 * Nothing here decides what is money in: the result is a Table, read by the same code as CSV and Excel.
 */
final class PdfStatement
{
    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'mac' => 3, 'apr' => 4, 'may' => 5, 'mei' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'ogo' => 8, 'ogs' => 8, 'sep' => 9, 'oct' => 10, 'okt' => 10, 'nov' => 11, 'dec' => 12, 'dis' => 12];

    private const MONEY = '/^[-+(]?(RM|MYR)?[-+]?(\d{1,3}(,\d{3})+|\d+)?\.\d{2}\)?([-+]|CR|DR|OD)?$/i';

    private const SIGN = '/^([-+]|CR|DR|OD|C|D)$/i';

    /** A day and month, with or without a year, at the start of the text. 31.01 without a year is an amount, not a date. */
    private const DATE = '~^(\d{4}-\d{2}-\d{2}|\d{1,2}[/-]\d{1,2}([/-](\d{4}|\d{2}))?|\d{1,2}\.\d{1,2}\.(\d{4}|\d{2})|\d{1,2}[ -]?[a-z]{3,9}\.?([ -]?(\d{4}|\d{2}))?)(?=\s|$)~i';

    private const HEADER = ['date' => '/\b(date|tarikh)\b/i', 'money' => '/amount|amaun|debit|kredit|credit|jumlah|withdraw|deposit|pengeluaran|\bmoney\b|\bpaid\b|\bwang\b|\bduit\b|masuk|keluar/i', 'balance' => '/balance|baki/i', 'text' => '/desc|detail|particular|butir|keterangan|narrat|transa|urus|reference|rujukan|remark/i'];

    /** Lines such as totals. They repeat money that was already listed. */
    private const SUMMARY = '/\b(total|jumlah|balance|baki|brought|carried|[bc]\/[fd]|opening|closing|summary|ringkasan)\b/i';

    /** @var list<array{x0: float, x1: float, name: string, kind: string}> */
    private array $columns = [];

    /** @var list<float> places where many payments start a cell */
    private array $starts = [];

    /** @param list<list<array{x0: float, x1: float, y0: float, y1: float, text: string}>> $pages */
    public static function table(array $pages): Table
    {
        return (new self)->build(array_map(self::lines(...), $pages));
    }

    /** @param list<list<array{y0: float, y1: float, cells: list<array{x0: float, x1: float, text: string}>}>> $pages */
    private function build(array $pages): Table
    {
        [$first, $from, $to] = $this->header($pages) ?? throw new InvalidArgumentException('No list of payments with column names was found in this PDF. Upload the statement as CSV or Excel instead.');
        $names = array_map(self::text(...), array_slice($pages[$first], $from, $to - $from + 1));
        $year = $this->statementDate($pages, $first, $from);

        // Body lines only: on every page, what comes after the column names if they are repeated there.
        $body = [];
        foreach (array_slice($pages, $first, null, true) as $p => $lines) {
            $start = 0;
            foreach ($lines as $n => $line) {
                if (in_array(self::text($line), $names, true) && count($line['cells']) > 1) {
                    $start = $n + 1;
                }
            }
            $body[$p] = array_slice($lines, $start);
        }
        $edges = $this->moneyEdges($body);

        $width = count($this->columns);
        $rows = [1 => array_column($this->columns, 'name')];
        $places = [1 => 'Column names'];
        $balance = array_search('balance', array_column($this->columns, 'kind'), true);
        $balance = $balance === false ? null : $balance;
        $texts = array_keys(array_filter($this->columns, fn ($c) => $c['kind'] === 'text'));
        $dates = array_keys(array_filter($this->columns, fn ($c) => $c['kind'] === 'date'));
        $left = null; // where descriptions start
        $lastDate = '';
        $open = null; // the row that a following line can continue
        $undated = false;

        foreach ($body as $p => $lines) {
            $count = 0;
            $near = $open !== null ? -INF : null; // a description can go on at the top of the next page
            foreach ($lines as $line) {
                $cells = array_fill(0, $width, '');
                $money = $dated = false;
                $start = null;
                foreach ($this->splitText(self::split($line['cells']), $texts) as $cell) {
                    $c = $this->column($cell, $edges, $dates, $texts, $dated);
                    if (in_array($c, $dates, true)) {
                        $dated = true;
                    } elseif ($this->columns[$c]['kind'] === 'text') {
                        $start ??= $cell['x0'];
                    } else {
                        $money = true;
                    }
                    $cells[$c] = trim($cells[$c].' '.$cell['text']);
                }
                $words = implode(' ', array_intersect_key($cells, array_flip($texts)));
                $listed = implode('', array_diff_key($cells, array_flip([...$texts, ...$dates, ...($balance === null ? [] : [$balance])])));

                if ($money && ($dated || $listed === '' || ! preg_match(self::SUMMARY, $words))) {
                    if (! $dated && $listed !== '' && $balance !== null) {
                        $cells[$dates[0]] = $lastDate; // some banks print the date once for all payments of a day
                    }
                    foreach ($dates as $d) {
                        $cells[$d] = $this->fullDate($cells[$d], $year, $undated);
                    }
                    if ($dated) {
                        $lastDate = $cells[$dates[0]] ?: $lastDate;
                    }
                    $rows[] = $cells;
                    $places[] = 'Page '.($p + 1).', payment '.(++$count);
                    if (count($rows) > SheetFile::MAX_ROWS) {
                        throw SheetFile::tooLong();
                    }
                    $open = $listed === '' ? null : array_key_last($rows);
                    $near = $line['y1'];
                    $left = $start === null ? $left : min($left ?? INF, $start);

                    continue;
                }
                // In a narrow column the "DR" of an amount can fall to the next line.
                $end = end($line['cells']);
                if ($open !== null && ! $money && ! $dated && isset($edges[0]) && $end['x0'] > $this->columns[max($texts)]['x0'] && preg_match(self::SIGN, $end['text'])) {
                    usort($edges, fn ($a, $b) => abs($a['at'] - $end['x1']) <=> abs($b['at'] - $end['x1']));
                    $rows[$open][$edges[0]['column']] .= $end['text'];
                    array_pop($line['cells']);
                    foreach ($texts as $t) {
                        $cells[$t] = trim(preg_replace('/(^|\s)'.preg_quote($end['text'], '/').'$/', '', $cells[$t]));
                    }
                    if ($line['cells'] === []) {
                        $near = $line['y1'];

                        continue;
                    }
                }
                $close = $near !== null && ($near === -INF || 0.9 * ($line['y1'] - $line['y0']) > $line['y0'] - $near);
                if ($open !== null && $close && ! $money && ! $dated && $left !== null && $line['cells'][0]['x0'] >= $left - 3 && $this->inText($line, $texts)) {
                    foreach ($texts as $t) {
                        $rows[$open][$t] = trim($rows[$open][$t].' '.$cells[$t]);
                    }
                    $near = $line['y1'];
                } else {
                    $open = null;
                    $near = null;
                }
            }
        }
        if ($undated) {
            throw new InvalidArgumentException('The payments in this PDF have no year, and no statement date was found. Upload the statement as CSV or Excel instead.');
        }
        if (count($rows) < 2) {
            throw new InvalidArgumentException('No payments were found in this PDF.');
        }

        return new Table('', $rows, places: $places, balance: $balance);
    }

    /**
     * Words on the same height form a line. A wide gap starts a new cell.
     *
     * @return list<array{y0: float, y1: float, cells: list<array{x0: float, x1: float, text: string}>}>
     */
    private static function lines(array $words): array
    {
        usort($words, fn ($a, $b) => [$a['y0'] + $a['y1'], $a['x0']] <=> [$b['y0'] + $b['y1'], $b['x0']]);
        $lines = [];
        foreach ($words as $w) {
            $last = array_key_last($lines);
            $middle = ($w['y0'] + $w['y1']) / 2;
            if ($last !== null && $middle < $lines[$last]['y1'] - 0.25 * ($lines[$last]['y1'] - $lines[$last]['y0'])) {
                $lines[$last]['words'][] = $w;
                $lines[$last]['y1'] = max($lines[$last]['y1'], min($w['y1'], $lines[$last]['y0'] + 1.3 * ($lines[$last]['y1'] - $lines[$last]['y0'])));
            } else {
                $lines[] = ['y0' => $w['y0'], 'y1' => $w['y1'], 'words' => [$w]];
            }
        }

        return array_map(function (array $line) {
            usort($line['words'], fn ($a, $b) => $a['x0'] <=> $b['x0']);
            // In a typewriter font a space is as wide as a letter, so the width of the letters counts too.
            $letters = array_sum(array_map(fn ($w) => mb_strlen($w['text']), $line['words']));
            $gap = max(0.6 * ($line['y1'] - $line['y0']), 1.35 * array_sum(array_map(fn ($w) => $w['x1'] - $w['x0'], $line['words'])) / max(1, $letters));
            $cells = [];
            foreach ($line['words'] as $w) {
                $last = array_key_last($cells);
                if ($last !== null && $gap > $w['x0'] - $cells[$last]['x1']) {
                    $cells[$last]['words'][] = $w;
                    $cells[$last]['x1'] = max($w['x1'], $cells[$last]['x1']);
                } else {
                    $cells[] = ['x0' => $w['x0'], 'x1' => $w['x1'], 'words' => [$w]];
                }
            }

            return ['y0' => $line['y0'], 'y1' => $line['y1'], 'cells' => array_map(fn ($c) => [...$c, 'text' => implode(' ', array_column($c['words'], 'text'))], $cells)];
        }, $lines);
    }

    private static function text(array $line): string
    {
        return implode(' ', array_column($line['cells'], 'text'));
    }

    /** Narrow columns can touch, so dates and amounts are always cells of their own. */
    private static function split(array $cells): array
    {
        $out = [];
        foreach ($cells as $cell) {
            $words = $cell['words'];
            while ($words !== [] && preg_match(self::DATE, implode(' ', array_column($words, 'text')), $m) && self::day($m[1])) {
                $take = substr_count($m[1], ' ') + 1;
                $out[] = self::cell(array_splice($words, 0, $take));
            }
            $plain = [];
            for ($i = 0; $i < count($words); $i++) {
                if (! preg_match(self::MONEY, $words[$i]['text'])) {
                    $plain[] = $words[$i];

                    continue;
                }
                if ($plain !== []) {
                    // "RM 50.00" and "- 50.00"
                    $sign = preg_match('/^(RM|MYR|[-+])$/i', end($plain)['text']) ? array_pop($plain) : null;
                    if ($plain !== []) {
                        $out[] = self::cell($plain);
                    }
                    $plain = $sign ? [$sign] : [];
                }
                $plain[] = $words[$i];
                if (isset($words[$i + 1]) && preg_match(self::SIGN, $words[$i + 1]['text'])) {
                    $plain[] = $words[++$i];
                }
                $out[] = ['money' => true] + self::cell($plain, '');
                $plain = [];
            }
            if ($plain !== []) {
                $out[] = self::cell($plain);
            }
        }

        return $out;
    }

    /** A long description can reach the next text column. A word that starts exactly where that column starts belongs to it. */
    private function splitText(array $cells, array $texts): array
    {
        $out = [];
        foreach ($cells as $cell) {
            $from = 0;
            foreach (isset($cell['money']) ? [] : $cell['words'] as $i => $w) {
                $gap = $i ? $w['x0'] - $cell['words'][$i - 1]['x1'] : 0;
                if ($i > $from && $gap > 0.4 * ($w['y1'] - $w['y0']) && array_filter($texts, fn ($t) => abs($this->columns[$t]['x0'] - $w['x0']) < 1.5)) {
                    $out[] = self::cell(array_slice($cell['words'], $from, $i - $from));
                    $from = $i;
                }
            }
            $out[] = $from ? self::cell(array_slice($cell['words'], $from)) : $cell;
        }

        return $out;
    }

    private static function cell(array $words, string $glue = ' '): array
    {
        return ['x0' => $words[0]['x0'], 'x1' => end($words)['x1'], 'words' => $words, 'text' => implode($glue, array_column($words, 'text'))];
    }

    /** Finds the column names: the last line above the first payment that names a date and an amount. They can take several lines. */
    private function header(array $pages): ?array
    {
        foreach ($pages as $p => $lines) {
            foreach ($lines as $n => $line) {
                $cells = self::split($line['cells']);
                if (! isset($cells[1]) || array_filter($cells, fn ($c) => isset($c['money'])) === [] || ! array_filter(array_slice($cells, 0, 2), fn ($c) => self::day($c['text']) !== null)) {
                    continue;
                }
                for ($h = $n - 1; $h >= 0; $h--) {
                    $kinds = array_unique(array_filter(array_map(self::kind(...), array_column($lines[$h]['cells'], 'text')), fn ($k) => $k !== null));
                    if (! in_array('money', $kinds, true) || count($kinds) < 2 || ! self::onlyNames($lines[$h])) {
                        continue;
                    }
                    $from = $to = $h;
                    $joins = fn (int $a, int $b) => $lines[$b]['y0'] - $lines[$a]['y1'] < 0.7 * ($lines[$a]['y1'] - $lines[$a]['y0']) && count($lines[$a]['cells']) > 1 && count($lines[$b]['cells']) > 1;
                    while ($from > 0 && $h - $from < 2 && self::onlyNames($lines[$from - 1]) && $joins($from - 1, $from)) {
                        $from--;
                    }
                    while ($to + 1 < $n && $to - $h < 2 && self::onlyNames($lines[$to + 1]) && $joins($to, $to + 1)) {
                        $to++;
                    }
                    $this->columns = self::columns($this->splitNames(array_slice($lines, $from, $to - $from + 1), $pages));
                    $found = array_column($this->columns, 'kind');
                    if (in_array('date', $found, true) && in_array('text', $found, true) && in_array('money', $found, true)) {
                        return [$p, $from, $to];
                    }
                }
            }
        }

        return null;
    }

    private static function onlyNames(array $line): bool
    {
        return ! preg_match('/\d[\d,]*\.\d{2}|\d{1,2}[\/-]\d{1,2}|:\s/', self::text($line));
    }

    /** Names of narrow columns can stand as close as two words. They are cut where many payments start a cell. */
    private function splitNames(array $names, array $pages): array
    {
        $starts = $this->starts = [];
        $payments = 0;
        foreach (array_merge(...$pages) as $line) {
            $cells = self::split($line['cells']);
            if (self::day($cells[0]['text']) !== null && array_filter($cells, fn ($c) => isset($c['money']))) {
                $payments++;
                foreach ($cells as $c) {
                    $starts[] = $c['x0'];
                }
            }
        }
        $places = array_count_values(array_map(fn ($x) => (string) round($x, 1), $starts));
        foreach (array_keys($places) as $x) {
            $times = array_sum(array_filter($places, fn ($other) => abs((float) $other - (float) $x) < 1.5, ARRAY_FILTER_USE_KEY));
            if ($times > max(1, 0.3 * $payments)) {
                $this->starts[] = (float) $x;
            }
        }

        return array_map(function (array $line) {
            $cells = [];
            foreach ($line['cells'] as $cell) {
                $from = 0;
                foreach ($cell['words'] as $i => $w) {
                    if ($i > 0 && 0.4 * ($w['y1'] - $w['y0']) < $w['x0'] - $cell['words'][$i - 1]['x1'] && $this->isStart($w['x0'])) {
                        $cells[] = self::cell(array_slice($cell['words'], $from, $i - $from));
                        $from = $i;
                    }
                }
                $cells[] = self::cell(array_slice($cell['words'], $from));
            }

            return [...$line, 'cells' => $cells];
        }, $names);
    }

    private function isStart(float $x): bool
    {
        return array_filter($this->starts, fn ($s) => abs($s - $x) < 1.5) !== [];
    }

    private static function columns(array $lines): array
    {
        $columns = [];
        foreach ($lines as $line) {
            foreach ($line['cells'] as $cell) {
                foreach ($columns as &$c) {
                    if ($cell['x0'] < $c['x1'] && $cell['x1'] > $c['x0']) {
                        $c = ['x0' => min($c['x0'], $cell['x0']), 'x1' => max($c['x1'], $cell['x1']), 'name' => "{$c['name']} {$cell['text']}"];

                        continue 2;
                    }
                }
                unset($c);
                $columns[] = ['x0' => $cell['x0'], 'x1' => $cell['x1'], 'name' => $cell['text']];
            }
        }
        usort($columns, fn ($a, $b) => $a['x0'] <=> $b['x0']);

        return array_map(fn ($c) => [...$c, 'kind' => self::kind($c['name']) ?? 'text'], $columns);
    }

    private static function kind(string $name): ?string
    {
        foreach (['date', 'balance', 'money', 'text'] as $kind) {
            // "Transaction Amount" is money, and "Transaction Date" is a date.
            if (preg_match(self::HEADER[$kind], $name)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Amounts line up on the right, but their column names may not. So the right edges are grouped first,
     * and then each group is given to a column in order, with the most even distance between name and amounts.
     *
     * @return list<array{at: float, column: int}>
     */
    private function moneyEdges(array $body): array
    {
        $names = array_filter($this->columns, fn ($c) => in_array($c['kind'], ['money', 'balance'], true));
        $start = min(array_column($names, 'x0'));
        $rights = [];
        $height = 10;
        foreach ($body as $lines) {
            foreach ($lines as $line) {
                $cells = self::split($line['cells']);
                if (self::day($cells[0]['text']) === null && self::day($cells[1]['text'] ?? '') === null) {
                    continue;
                }
                foreach ($cells as $c) {
                    if (isset($c['money']) && $c['x1'] > $start) {
                        // "1,250.00 CR" ends further right than "1,250.00", so the sign is left out.
                        $rights[] = $c['x1'];
                        $height = $line['y1'] - $line['y0'];
                    }
                }
            }
        }
        sort($rights);
        $groups = [];
        foreach ($rights as $x) {
            $last = array_key_last($groups);
            if ($last !== null && $x - end($groups[$last]) < 1.2 * $height) {
                $groups[$last][] = $x;
            } else {
                $groups[] = [$x];
            }
        }
        if (count($groups) > count($names)) { // stray amounts inside descriptions
            usort($groups, fn ($a, $b) => count($b) <=> count($a));
            $groups = array_slice($groups, 0, count($names));
            usort($groups, fn ($a, $b) => $a[0] <=> $b[0]);
        }
        $centres = array_map(fn ($g) => array_sum($g) / count($g), $groups);
        $best = null;
        foreach (self::choose(array_keys($names), count($centres)) as $pick) {
            $away = array_map(fn ($x, $c) => $x - $names[$c]['x1'], $centres, $pick);
            $mean = array_sum($away) / max(1, count($away));
            $cost = array_sum(array_map(fn ($a) => ($a - $mean) ** 2, $away)) + 0.05 * $mean ** 2;
            if ($best === null || $cost < $best[0]) {
                $best = [$cost, $pick];
            }
        }

        return array_map(fn ($at, $column) => compact('at', 'column'), $centres, $best[1] ?? []);
    }

    /** Every way to take $n of the columns without changing their order. @return list<list<int>> */
    private static function choose(array $from, int $n): array
    {
        if ($n === 0) {
            return [[]];
        }
        $out = [];
        foreach ($from as $i => $first) {
            foreach (self::choose(array_slice($from, $i + 1), $n - 1) as $rest) {
                $out[] = [$first, ...$rest];
            }
            array_shift($from);
        }

        return $out;
    }

    private function column(array $cell, array $edges, array $dates, array $texts, bool $dated): int
    {
        if (isset($cell['money']) && $edges !== []) {
            usort($edges, fn ($a, $b) => abs($a['at'] - $cell['x1']) <=> abs($b['at'] - $cell['x1']));
            $money = array_filter($this->columns, fn ($c) => ! in_array($c['kind'], ['date', 'text'], true));
            if ($cell['x1'] > min(array_column($money, 'x0'))) {
                return $edges[0]['column'];
            }
        }
        $near = function (array $among) use ($cell) {
            usort($among, fn ($a, $b) => $this->distance($cell, $a) <=> $this->distance($cell, $b));

            return $among[0];
        };
        if (self::day($cell['text']) !== null && (! $dated || $this->distance($cell, $near($dates)) <= 0)) {
            return $near($dates);
        }
        // Text that starts at an odd place, under no column name, goes on from the column to its left.
        $left = array_filter($texts, fn ($t) => $this->columns[$t]['x0'] <= $cell['x0']);
        if ($left !== [] && ! $this->isStart($cell['x0']) && $this->distance($cell, $near($texts)) > 0) {
            return max($left);
        }

        return $near($texts);
    }

    /** Below zero when they overlap. Then the column that starts closest to the text wins. */
    private function distance(array $cell, int $column): float
    {
        $c = $this->columns[$column];
        $gap = max($c['x0'] - $cell['x1'], $cell['x0'] - $c['x1']);

        return $gap > 0 ? $gap : -1 / (1 + abs($c['x0'] - $cell['x0']));
    }

    /** A continued description stays left of the amounts. A sentence across the page is not part of it. */
    private function inText(array $line, array $texts): bool
    {
        $last = max(array_map(fn ($t) => $this->columns[$t]['x0'], $texts));
        $after = array_filter($this->columns, fn ($c) => $c['x0'] > $last);

        return $after === [] || end($line['cells'])['x1'] < min(array_column($after, 'x0')) + 3;
    }

    /** @return array{int, int, int|null}|null day, month, year */
    private static function day(string $text): ?array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('~^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{4}|\d{2}))?$~', $text, $m)) {
            if (! isset($m[3]) && str_contains($text, '.')) {
                return null;
            }
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], isset($m[3]) ? (int) $m[3] : null];
            if ($mo > 12 && $d <= 12 && $y !== null) {
                [$d, $mo] = [$mo, $d]; // month first; the reader decides that for the whole file
            }
        } elseif (preg_match('/^(\d{1,2})[ -]?([a-z]{3})[a-z]*\.?(?:[ -]?(\d{4}|\d{2}))?$/i', $text, $m) && isset(self::MONTHS[strtolower($m[2])])) {
            [$d, $mo, $y] = [(int) $m[1], self::MONTHS[strtolower($m[2])], isset($m[3]) ? (int) $m[3] : null];
        } else {
            return null;
        }
        $y = $y !== null && $y < 100 ? 2000 + $y : $y;

        return checkdate($mo, $d, $y ?? 2024) && ($y === null || ($y >= 2000 && $y < 2100)) ? [$d, $mo, $y] : null;
    }

    /** Statements often print "05 OCT" and leave the year to the statement date. */
    private function fullDate(string $text, ?DateTimeImmutable $statement, bool &$undated): string
    {
        $day = self::day($text);
        if ($day === null || ($day[2] !== null && ! preg_match('/[a-z]/i', $text))) {
            return $text;
        }
        [$d, $m, $y] = $day;
        if ($y === null) {
            if ($statement === null) {
                $undated = true;

                return $text;
            }
            $y = (int) $statement->format('Y');
            // A January statement can list payments from December.
            $date = sprintf('%d-%02d-%02d', $y, $m, $d);
            $y += match (true) {
                $date > $statement->modify('+60 days')->format('Y-m-d') => -1,
                $date < $statement->modify('-300 days')->format('Y-m-d') => 1,
                default => 0,
            };
        }

        return sprintf('%02d/%02d/%d', $d, $m, $y);
    }

    /** The latest date above the payments, preferring lines that say it is the statement date or period. */
    private function statementDate(array $pages, int $page, int $header): ?DateTimeImmutable
    {
        $named = $any = [];
        foreach (array_slice($pages, 0, $page + 1, true) as $p => $lines) {
            foreach ($p === $page ? array_slice($lines, 0, $header) : $lines as $line) {
                $text = self::text($line);
                preg_match_all('~\b(\d{4}-\d{2}-\d{2}|\d{1,2}[/.-]\d{1,2}[/.-](?:\d{4}|\d{2})|\d{1,2}[ -]?[a-z]{3,9}[ -](?:\d{4}|\d{2}))\b~i', $text, $m);
                foreach ($m[1] as $found) {
                    if (($day = self::day($found)) && $day[2]) {
                        $date = new DateTimeImmutable(sprintf('%d-%02d-%02d', $day[2], $day[1], $day[0]));
                        $any[] = $date;
                        if (preg_match('/statement|penyata|period|tempoh|as at|sehingga|until/i', $text)) {
                            $named[] = $date;
                        }
                    }
                }
                if ($m[1] === [] && preg_match('/\b([a-z]{3})[a-z]*\.? (20\d{2})\b/i', $text, $n) && isset(self::MONTHS[strtolower($n[1])])) {
                    $named[] = (new DateTimeImmutable("{$n[2]}-".self::MONTHS[strtolower($n[1])].'-1'))->modify('last day of this month');
                }
            }
        }
        $dates = $named ?: $any;

        return $dates === [] ? null : max($dates);
    }
}
