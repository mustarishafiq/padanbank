<?php

namespace App\Matching;

use App\Support\Money;

/**
 * Matches money in with invoices.
 *
 * 1. For each transaction, collect candidates by invoice number, amount and name.
 * 2. Score every candidate, and keep the reasons.
 * 3. Allocate from the highest score down. An invoice is only ever suggested once.
 *
 * No database here. The same input always gives the same output.
 */
final class MatchingEngine
{
    /** $judge is an optional model. It only fills in where the rules found nothing, and never answers "certain". */
    public function __construct(private readonly Weights $w = new Weights, private readonly ?Judge $judge = null) {}

    /**
     * @param  list<Txn>  $txns
     * @param  list<Bill>  $bills
     * @param  array<string, list<string>>  $aliases  payer key -> customer names (PayerName::customer) confirmed before
     * @param  array<int, list<string>>  $rejected  transaction id -> sets of invoices rejected before ("3,7")
     * @param  list<string>  $settled  numbers of fully paid invoices, to spot double payments
     * @param  null|callable(int): void  $progress
     * @return array<int, Proposal> by transaction id
     */
    public function match(array $txns, array $bills, array $aliases = [], array $rejected = [], array $settled = [], ?callable $progress = null): array
    {
        $candidates = $this->candidates($txns, $bills, $aliases, $rejected, $settled, $progress, all: $this->judge !== null);
        $result = $this->assign(array_values(array_filter($candidates, fn ($c) => $c['score'] >= $this->w->yellow)));

        return $this->judge ? $result + $this->fillGaps($candidates, $result) : $result;
    }

    /**
     * A second opinion: for payments still without a suggestion, ask the model. A person must review all of these.
     *
     * @param  array<int, Proposal>  $result
     * @return array<int, Proposal>
     */
    private function fillGaps(array $candidates, array $result): array
    {
        $taken = array_fill_keys(array_merge([], ...array_map(fn (Proposal $p) => $p->billIds, array_values($result))), true);
        $left = [];
        foreach (self::addRivals($candidates) as $c) {
            if (! isset($result[$c['txn']]) && array_intersect_key(array_flip($c['bills']), $taken) === []) {
                $chance = $this->judge->probability($c['facts']);
                if ($chance >= $this->w->modelFloor) {
                    $left[] = [...$c, 'score' => $chance * 100];
                }
            }
        }

        return array_map(fn (Proposal $p) => new Proposal($p->txnId, $p->billIds, min(99, $p->score), Band::Review, self::explain($p, $left), $p->differenceSen, byModel: true), $this->assign($left));
    }

    /** The facts behind a model suggestion. No points, because the model does not add points one by one. */
    private static function explain(Proposal $p, array $candidates): array
    {
        foreach ($candidates as $c) {
            if ($c['txn'] === $p->txnId && $c['bills'] === $p->billIds) {
                $labels = array_column($c['reasons'], 'label');
                if ($c['facts']['name'] < 0.6) {
                    $labels[] = $c['facts']['name'] > 0 ? 'Name is only '.(int) round($c['facts']['name'] * 100).'% similar' : 'Payer name is not known';
                }
                if ($c['facts']['choices'] == 0) {
                    $labels[] = 'No other invoice fits this payment';
                }

                return array_map(fn ($label) => ['label' => $label, 'points' => 0], $labels);
            }
        }

        return [];
    }

    /**
     * Candidates with their rule score and raw facts. Those below the review limit are dropped, unless $all.
     *
     * @return list<array{txn: int, bills: list<int>, score: int, reasons: list<array{label: string, points: int}>, diff: int, conflict: bool, facts: array<string, float>}>
     */
    public function candidates(array $txns, array $bills, array $aliases = [], array $rejected = [], array $settled = [], ?callable $progress = null, bool $all = false): array
    {
        $byId = $byAmount = $byCustomer = [];
        foreach ($bills as $bill) {
            $byId[$bill->id] = $bill;
            $byAmount[$bill->balanceSen][] = $bill;
            $byCustomer[PayerName::customer($bill->customer)][] = $bill;
        }
        ksort($byAmount);
        $index = new ReferenceIndex($bills);
        $settledIndex = new ReferenceIndex(array_map(
            fn (int $i, string $number) => new Bill($i, $number, '', '', 0), array_keys($settled), $settled,
        ));
        $customerKeys = [];
        foreach (array_keys($byCustomer) as $customer) {
            $customerKeys[$customer] = PayerName::key((string) $customer);
        }

        $candidates = [];
        foreach ($txns as $n => $txn) {
            foreach ($this->candidatesFor($txn, $byId, $byAmount, $byCustomer, $customerKeys, $index, $settledIndex, $aliases, $all) as $candidate) {
                if (! in_array(implode(',', $candidate['bills']), $rejected[$txn->id] ?? [], true)) {
                    $candidates[] = $candidate;
                }
            }
            $progress && $progress($n + 1);
        }

        return $candidates;
    }

    /** Compares each candidate with its strongest rival: for the same payment, and for the same invoice. */
    public static function addRivals(array $candidates): array
    {
        $perTxn = $perBill = [];
        foreach ($candidates as $i => $c) {
            $perTxn[$c['txn']][$i] = $c['score'];
            foreach ($c['bills'] as $id) {
                if (! isset($perBill[$id][$c['txn']]) || $perBill[$id][$c['txn']] < $c['score']) {
                    $perBill[$id][$c['txn']] = $c['score'];
                }
            }
        }
        foreach ($candidates as $i => $c) {
            $own = array_diff_key($perTxn[$c['txn']], [$i => 1]);
            $other = 0;
            foreach ($c['bills'] as $id) {
                $other = max([$other, ...array_values(array_diff_key($perBill[$id], [$c['txn'] => 1]))]);
            }
            $candidates[$i]['facts']['lead_txn'] = ($c['score'] - ($own ? max($own) : 0)) / 100;
            $candidates[$i]['facts']['lead_bill'] = ($c['score'] - $other) / 100;
            $candidates[$i]['facts']['choices'] = log(count($own) + 1);
        }

        return $candidates;
    }

    private function candidatesFor(Txn $txn, array $byId, array $byAmount, array $byCustomer, array $customerKeys, ReferenceIndex $index, ReferenceIndex $settled, array $aliases, bool $all): array
    {
        $refs = $index->find($txn->description);
        $refs['settled'] = $settled->find($txn->description)['full'] !== [];
        $payer = PayerName::key($txn->description);
        $known = $aliases[$payer] ?? [];

        // Similarity is worked out once per customer, not once per invoice.
        $similar = [];
        foreach ($customerKeys as $customer => $key) {
            $similar[$customer] = in_array($customer, $known, true) ? 1.0 : PayerName::similarity($payer, $key);
        }

        $sets = [];
        $add = function (array $bills) use (&$sets) {
            $ids = array_map(fn (Bill $b) => $b->id, $bills);
            sort($ids);
            $sets[implode(',', $ids)] = $ids;
        };

        if ($refs['full'] !== []) {
            $add(array_map(fn ($id) => $byId[$id], $refs['full']));
        }
        foreach ([...$refs['full'], ...$refs['loose']] as $id) {
            $add([$byId[$id]]);
        }
        foreach ($byAmount[$txn->amountSen] ?? [] as $bill) {
            $add([$bill]);
        }
        foreach ($similar as $customer => $similarity) {
            if ($similarity < $this->w->nameFloor) {
                continue;
            }
            $open = $byCustomer[$customer];
            foreach ($open as $bill) {
                if (abs($bill->balanceSen - $txn->amountSen) <= $this->w->closeSen) {
                    $add([$bill]);
                }
            }
            foreach ($this->combinations($open, $txn->amountSen) as $combo) {
                $add($combo);
            }
        }

        $out = [];
        foreach ($sets as $ids) {
            $scored = $this->score($txn, array_map(fn ($id) => $byId[$id], $ids), $refs, $similar, $known);
            if ($all || $scored['score'] >= $this->w->yellow) {
                $out[] = $scored;
            }
        }

        return $out;
    }

    /** @param list<Bill> $bills */
    private function score(Txn $txn, array $bills, array $refs, array $similar, array $known): array
    {
        $w = $this->w;
        $ids = array_map(fn (Bill $b) => $b->id, $bills);
        $reasons = [];
        $conflict = false;

        // Invoice numbers
        if (array_diff($ids, $refs['full']) === []) {
            $reasons[] = ['label' => count($ids) > 1 ? 'All invoice numbers are on the statement' : 'Invoice number is on the statement', 'points' => $w->reference];
            $conflict = count($refs['full']) > count($ids);
        } elseif (array_diff($ids, [...$refs['full'], ...$refs['loose']]) === []) {
            $reasons[] = ['label' => 'Part of the invoice number is on the statement', 'points' => $w->looseReference];
        } elseif ($refs['full'] !== []) {
            $reasons[] = ['label' => 'Statement mentions another invoice number', 'points' => 0];
            $conflict = true;
        }

        if ($refs['settled']) {
            $reasons[] = ['label' => 'Statement mentions an invoice already paid. This may be a double payment', 'points' => 0];
            $conflict = true;
        }

        // Amount
        $total = array_sum(array_map(fn (Bill $b) => $b->balanceSen, $bills));
        $diff = $txn->amountSen - $total;
        if ($diff === 0) {
            $reasons[] = ['label' => count($bills) > 1 ? 'Total of '.count($bills).' invoices is exactly the payment' : 'Amount is exactly the same', 'points' => $w->amountExact];
        } else {
            $close = abs($diff) <= $w->closeSen;
            $reasons[] = ['label' => 'Payment is '.Money::format(abs($diff)).($diff < 0 ? ' short' : ' over'), 'points' => $close ? $w->amountClose : 0];
        }

        // Name: use the least similar customer, so a mix of different customers earns no points.
        $keys = array_unique(array_map(fn (Bill $b) => PayerName::customer($b->customer), $bills));
        if (array_diff($keys, $known) === []) {
            $reasons[] = ['label' => 'This payer name was confirmed for the same customer before', 'points' => $w->nameRemembered];
        } else {
            $worst = min(array_map(fn ($k) => $similar[$k], $keys));
            if ($worst >= $w->nameFloor) {
                $reasons[] = ['label' => 'Name is '.(int) round($worst * 100).'% similar', 'points' => (int) round($w->nameMax * ($worst - $w->nameFloor) / (1 - $w->nameFloor))];
            }
        }

        // Date: distance from the newest invoice in the set.
        $latest = max(array_map(fn (Bill $b) => $b->date, $bills));
        $days = (int) round((strtotime($txn->date.' UTC') - strtotime($latest.' UTC')) / 86400);
        if ($days < 0) {
            $reasons[] = ['label' => 'Paid '.abs($days).(abs($days) === 1 ? ' day' : ' days').' before the invoice date', 'points' => $w->paidBeforeInvoice];
        } else {
            $points = (int) round($w->dateMax * max(0, 1 - max(0, $days - 30) / 60));
            $reasons[] = ['label' => $days === 0 ? 'Paid on the invoice date' : "Paid {$days} ".($days === 1 ? 'day' : 'days').' after the invoice', 'points' => $points];
        }

        $names = array_map(fn ($k) => $similar[$k], $keys);
        $remembered = array_diff($keys, $known) === [];
        $facts = [
            'ref_full' => (float) (array_diff($ids, $refs['full']) === []),
            'ref_loose' => (float) (array_diff($ids, $refs['full']) !== [] && array_diff($ids, [...$refs['full'], ...$refs['loose']]) === []),
            'ref_other' => (float) (array_diff([...$refs['full'], ...$refs['loose']], $ids) !== []),
            'exact' => (float) ($diff === 0),
            'close' => (float) ($diff !== 0 && abs($diff) <= $w->closeSen),
            'short' => $diff < 0 ? min(1, -$diff / $total) : 0.0,
            'over' => $diff > 0 ? min(1, $diff / $total) : 0.0,
            'name' => $remembered ? 1.0 : min($names),
            'remembered' => (float) $remembered,
            'days' => max(0, min(90, $days)) / 30,
            'early' => (float) ($days < 0),
            'several' => (float) (count($ids) - 1),
        ];

        $score = max(0, min(100, array_sum(array_column($reasons, 'points'))));

        return ['txn' => $txn->id, 'bills' => $ids, 'score' => $score, 'reasons' => $reasons, 'diff' => $diff, 'conflict' => $conflict, 'facts' => $facts];
    }

    /** Allocates from the highest score down. @return array<int, Proposal> */
    public function assign(array $candidates): array
    {
        // A total order, so the result is the same every time.
        usort($candidates, fn ($a, $b) => [$b['score'], abs($a['diff']), $a['txn'], $a['bills']] <=> [$a['score'], abs($b['diff']), $b['txn'], $b['bills']]);

        $perTxn = $perBill = [];
        foreach ($candidates as $i => $c) {
            $perTxn[$c['txn']][] = $i;
            foreach ($c['bills'] as $id) {
                $perBill[$id][] = $i;
            }
        }

        $taken = $result = [];
        foreach ($candidates as $i => $c) {
            if (isset($result[$c['txn']]) || array_intersect_key(array_flip($c['bills']), $taken) !== []) {
                continue;
            }

            // Rivals: another candidate for this transaction, or another transaction that wants the same invoice.
            $rival = -1;
            foreach ([$perTxn[$c['txn']], ...array_map(fn ($id) => $perBill[$id], $c['bills'])] as $group) {
                foreach ($group as $j) {
                    if ($j !== $i) {
                        $rival = max($rival, $candidates[$j]['score']);
                        break; // already sorted, so the first is the highest
                    }
                }
            }
            $unclear = $rival >= 0 && $this->w->clearLead > $c['score'] - $rival;

            $reasons = $c['reasons'];
            if ($unclear) {
                $reasons[] = ['label' => 'Another candidate is almost as strong', 'points' => 0];
            }

            // Certain only if the amount is exact, nothing conflicts, and there is no close rival.
            $green = $c['score'] >= $this->w->green && $c['diff'] === 0 && ! $c['conflict'] && ! $unclear;

            $result[$c['txn']] = new Proposal($c['txn'], $c['bills'], (int) floor($c['score']), $green ? Band::Certain : Band::Review, $reasons, $c['diff']);
            foreach ($c['bills'] as $id) {
                $taken[$id] = true;
            }
        }

        return $result;
    }

    /**
     * Combinations of 2 to N invoices of the same customer whose total is exact.
     *
     * @param  list<Bill>  $bills
     * @return list<list<Bill>>
     */
    private function combinations(array $bills, int $target): array
    {
        $pool = array_values(array_filter($bills, fn (Bill $b) => $b->balanceSen < $target));
        usort($pool, fn ($a, $b) => [$a->date, $a->id] <=> [$b->date, $b->id]);
        $pool = array_slice($pool, 0, $this->w->maxPool); // work limit: oldest invoices first
        $found = [];

        $walk = function (int $start, int $left, array $picked) use (&$walk, &$found, $pool) {
            if ($left === 0 && count($picked) >= 2) {
                $found[] = $picked;

                return;
            }
            if ($left <= 0 || count($picked) >= $this->w->maxCombination) {
                return;
            }
            for ($i = $start, $n = count($pool); $i < $n; $i++) {
                $walk($i + 1, $left - $pool[$i]->balanceSen, [...$picked, $pool[$i]]);
            }
        };
        $walk(0, $target, []);

        return $found;
    }
}
