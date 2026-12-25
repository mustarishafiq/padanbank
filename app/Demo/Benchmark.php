<?php

namespace App\Demo;

use App\Matching\Band;
use App\Matching\Bill;
use App\Matching\MatchingEngine;
use App\Matching\PayerName;
use App\Matching\Txn;
use App\Matching\Weights;

/** Ukur enjin dengan data yang jawapannya diketahui. */
final class Benchmark
{
    /**
     * @param  iterable<int>  $seeds
     * @return array<string, int|float>
     */
    public static function run(iterable $seeds, bool $remember, Weights $weights = new Weights): array
    {
        $n = ['txns' => 0, 'payable' => 0, 'green' => 0, 'green_right' => 0, 'yellow' => 0, 'yellow_right' => 0, 'none' => 0, 'none_right' => 0];

        foreach ($seeds as $seed) {
            // "Ingat nama": staff dah sahkan semua bayaran bulan 1 dengan betul.
            $aliases = $remember ? self::learn(new DemoDataset($seed, 1)) : [];
            $data = new DemoDataset($seed, 2);
            $bills = $numbers = [];
            foreach ($data->invoices as $i => $v) {
                $bills[] = new Bill($i, $v['number'], $v['customer'], $v['date'], $v['amount']);
                $numbers[$i] = $v['number'];
            }
            $txns = [];
            foreach ($data->transactions as $i => $t) {
                $txns[] = new Txn($i, $t['date'], $t['description'], $t['amount']);
            }
            $result = (new MatchingEngine($weights))->match($txns, $bills, $aliases);

            foreach ($data->transactions as $i => $t) {
                $n['txns']++;
                $n['payable'] += $t['truth'] !== [] ? 1 : 0;
                $p = $result[$i] ?? null;
                if (! $p) {
                    $n['none']++;
                    $n['none_right'] += $t['truth'] === [] ? 1 : 0;

                    continue;
                }
                $got = array_map(fn ($id) => $numbers[$id], $p->billIds);
                sort($got);
                $want = $t['truth'];
                sort($want);
                $band = $p->band === Band::Certain ? 'green' : 'yellow';
                $n[$band]++;
                $n[$band.'_right'] += $got === $want ? 1 : 0;
            }
        }

        return $n;
    }

    /** @return array<string, list<string>> */
    private static function learn(DemoDataset $data): array
    {
        $customer = array_column($data->invoices, 'customer', 'number');
        $aliases = [];
        foreach ($data->transactions as $t) {
            if ($t['truth'] !== [] && ($key = PayerName::key($t['description'])) !== '') {
                $aliases[$key][] = PayerName::customer($customer[$t['truth'][0]]);
            }
        }

        return array_map(fn ($c) => array_values(array_unique($c)), $aliases);
    }
}
