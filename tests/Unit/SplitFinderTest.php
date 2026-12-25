<?php

namespace Tests\Unit;

use App\Demo\DemoDataset;
use App\Matching\SplitFinder;
use PHPUnit\Framework\TestCase;

class SplitFinderTest extends TestCase
{
    /** @param list<array{string, int, 2?: list<string>, 3?: list<int>}> $rows date, ringgit, who, invoices */
    private function find(array $rows, int $limit = 1000): array
    {
        return SplitFinder::find(array_map(fn ($r, $i) => [
            'id' => $i + 1, 'date' => $r[0], 'sen' => $r[1] * 100, 'who' => $r[2] ?? ['A'], 'invoices' => $r[3] ?? [],
        ], $rows, array_keys($rows)), $limit * 100);
    }

    public function test_two_payments_just_under_the_limit_are_a_group(): void
    {
        $this->assertSame([['who' => 'A', 'ids' => [1, 2, 3], 'sen' => 200_000, 'first' => '2026-10-01', 'last' => '2026-10-07', 'reason' => 'near']],
            $this->find([['2026-10-01', 900], ['2026-10-03', 800], ['2026-10-07', 300]]));
    }

    public function test_the_edges_of_the_rule(): void
    {
        $this->assertSame([], $this->find([['2026-10-01', 900], ['2026-10-08', 900]]), 'eight days apart');
        $this->assertCount(1, $this->find([['2026-02-26', 900], ['2026-03-04', 900]]), 'seven days, across a month');
        $this->assertSame([], $this->find([['2026-10-01', 900], ['2026-10-02', 799]]), 'one is not close to the limit');
        $this->assertSame([], $this->find([['2026-10-01', 900], ['2026-10-02', 1000]]), 'at the limit, two people decide anyway');
        $this->assertSame([], $this->find([['2026-10-01', 900], ['2026-10-02', 900, ['B']]]), 'different payers');
    }

    public function test_small_parts_of_one_invoice_are_a_group_only_when_that_invoice_reaches_the_limit(): void
    {
        $this->assertSame('invoice', $this->find([['2026-10-01', 400, ['A'], [7]], ['2026-10-02', 300, ['A'], [7]], ['2026-10-03', 300, ['A'], [7]]])[0]['reason']);
        $this->assertSame([], $this->find([['2026-10-01', 400, ['A'], [7]], ['2026-10-02', 300, ['A'], [7]], ['2026-10-03', 700, ['A'], [8]]]));
    }

    public function test_the_same_payments_found_by_two_identities_are_one_group(): void
    {
        $found = $this->find([['2026-10-01', 900, ['A', 'B']], ['2026-10-02', 900, ['A', 'B']], ['2026-10-03', 900, ['A']]]);
        $this->assertCount(1, $found);
        $this->assertSame([1, 2, 3], $found[0]['ids']);
    }

    /** A warning that cries wolf is ignored. The figure in the README comes from here. */
    public function test_ordinary_trade_rarely_looks_like_a_split(): void
    {
        $payments = $groups = 0;
        for ($seed = 101; $seed <= 140; $seed++) {
            $data = new DemoDataset($seed);
            $customer = array_column($data->invoices, 'customer', 'number');
            $rows = [];
            foreach ($data->transactions as $i => $t) {
                $rows[] = ['id' => $i, 'date' => $t['date'], 'sen' => $t['amount'], 'invoices' => array_map(crc32(...), $t['truth']), 'who' => [$t['truth'] ? $customer[$t['truth'][0]] : $t['description']]];
            }
            $payments += count($rows);
            $groups += count(SplitFinder::find($rows, 400_000));
        }
        $this->assertGreaterThan(3900, $payments);
        $this->assertSame(15, $groups);
    }
}
