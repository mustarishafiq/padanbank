<?php

namespace Tests\Unit;

use App\Learning\Experiment;
use App\Learning\LogisticModel;
use App\Learning\TreeModel;
use App\Matching\Band;
use App\Matching\Bill;
use App\Matching\Judge;
use App\Matching\MatchingEngine;
use App\Matching\Txn;
use App\Matching\Weights;
use PHPUnit\Framework\TestCase;

class LearningTest extends TestCase
{
    private function saved(): MatchingEngine
    {
        $m = json_decode(file_get_contents(__DIR__.'/../../resources/model/model.json'), true);

        return new MatchingEngine(new Weights(modelFloor: $m['floor']), new TreeModel($m['trees'], $m['bias']));
    }

    /** @return array{list<array<string, float>>, list<int>} true only when a and b differ (XOR), while c carries a linear clue */
    private function puzzle(bool $xor): array
    {
        $rows = $labels = [];
        for ($i = 0; $i < 800; $i++) {
            [$a, $b] = [(float) ($i % 2), (float) (intdiv($i, 2) % 2)];
            $rows[] = ['a' => $a, 'b' => $b];
            // 1 in 16 labels is flipped on purpose, so a perfect answer does not exist.
            $labels[] = (int) (($xor ? $a !== $b : $a === 1.0) !== ($i % 16 > 11 && $i % 4 === 0));
        }

        return [$rows, $labels];
    }

    public function test_logistic_model_learns_a_straight_clue(): void
    {
        $m = LogisticModel::train(...$this->puzzle(false));
        $this->assertGreaterThan(0.9, $m->probability(['a' => 1.0, 'b' => 0.0]));
        $this->assertLessThan(0.3, $m->probability(['a' => 0.0, 'b' => 0.0]));
    }

    public function test_trees_learn_what_a_straight_line_cannot(): void
    {
        [$rows, $labels] = $this->puzzle(true);
        // Slightly unbalanced, otherwise the first tree has no reason to pick any clue.
        array_splice($rows, 0, 30);
        array_splice($labels, 0, 30);
        $tree = TreeModel::train($rows, $labels);
        $line = LogisticModel::train($rows, $labels);
        $this->assertGreaterThan(0.85, $tree->probability(['a' => 1.0, 'b' => 0.0]));
        $this->assertLessThan(0.15, $tree->probability(['a' => 1.0, 'b' => 1.0]));
        $this->assertLessThan(0.7, $line->probability(['a' => 1.0, 'b' => 0.0]));
    }

    public function test_model_finds_what_the_rules_miss_and_only_suggests(): void
    {
        $bills = [new Bill(1, 'INV-1001', 'Kedai Maju Enterprise', '2026-10-01', 123_456), new Bill(2, 'INV-1002', 'Bakeri Seri Trading', '2026-10-02', 70_000)];
        $txns = [new Txn(1, '2026-10-10', 'IBG SITI ROSNAH', 123_456)]; // unknown name, no number, exact amount
        $this->assertSame([], (new MatchingEngine)->match($txns, $bills));

        $p = $this->saved()->match($txns, $bills)[1];
        $this->assertSame([[1], Band::Review, true], [$p->billIds, $p->band, $p->byModel]);
        $this->assertContains('Payer name is not known', array_column($p->reasons, 'label'));
    }

    public function test_model_stays_quiet_when_two_invoices_fit_equally(): void
    {
        $bills = [new Bill(1, 'INV-1001', 'Kedai Maju Enterprise', '2026-10-01', 50_000), new Bill(2, 'INV-1002', 'Bakeri Seri Trading', '2026-10-01', 50_000)];
        $this->assertSame([], $this->saved()->match([new Txn(1, '2026-10-10', 'IBG SITI ROSNAH', 50_000)], $bills));
    }

    public function test_even_an_overconfident_model_cannot_change_what_the_rules_decided(): void
    {
        $sure = new class implements Judge
        {
            public function probability(array $facts): float
            {
                return 1.0;
            }
        };
        foreach (Experiment::months([301, 303], 'fees', false) as [$txns, $bills, $aliases]) {
            $rules = (new MatchingEngine)->match($txns, $bills, $aliases);
            $both = (new MatchingEngine(judge: $sure))->match($txns, $bills, $aliases);
            $used = array_merge(...array_map(fn ($p) => $p->billIds, array_values($both)));
            $this->assertSame($used, array_unique($used)); // one invoice, one suggestion
            foreach ($both as $id => $p) {
                $p->byModel ? $this->assertSame(Band::Review, $p->band) : $this->assertEquals($rules[$id], $p);
            }
            $this->assertGreaterThan(count($rules), count($both));
        }
    }

    /** Seeds never used for training, choosing limits or the report. */
    public function test_saved_model_still_earns_its_place(): void
    {
        $normal = Experiment::count([401, 412], 'normal', false, $this->saved()->match(...));
        $this->assertGreaterThan(40, $normal['added_right']);
        $this->assertGreaterThan(0.85, $normal['added_right'] / ($normal['added_right'] + $normal['added_wrong']));

        $fees = Experiment::count([401, 412], 'fees', false, $this->saved()->match(...));
        $this->assertLessThan(10, $fees['added_wrong']);
    }
}
