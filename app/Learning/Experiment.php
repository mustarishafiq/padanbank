<?php

namespace App\Learning;

use App\Demo\Benchmark;
use App\Demo\DemoDataset;
use App\Matching\Band;
use App\Matching\Bill;
use App\Matching\Judge;
use App\Matching\MatchingEngine;
use App\Matching\Txn;
use App\Matching\Weights;
use Generator;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Bandingkan peraturan dengan model secara adil.
 *
 * Latih, pilih tetapan, dan uji guna seed yang berasingan. Tiada tetapan dipilih selepas melihat data ujian.
 * Model dilatih pada data biasa sahaja; dua keadaan lain menguji apa jadi bila dunia berubah.
 */
final class Experiment
{
    public const TRAIN = [1001, 1060];

    public const CHOOSE = [2001, 2020];

    public const TEST = [101, 140];

    /** nama => [gandaan silap, yuran tetap] */
    public const WORLDS = ['biasa' => [1, false], 'kotor' => [3, false], 'yuran' => [1, true]];

    /** Sekurang-kurangnya 9 daripada 10 cadangan tambahan mesti betul semasa memilih had. */
    private const GOAL = 0.9;

    /** @return Generator<array{list<Txn>, list<Bill>, array, array<int, list<int>>}> transaksi, invois, nama dikenali, jawapan */
    public static function months(array $seeds, string $world, bool $remember): Generator
    {
        [$mess, $fees] = self::WORLDS[$world];
        for ($seed = $seeds[0]; $seed <= $seeds[1]; $seed++) {
            $aliases = $remember ? Benchmark::learn(new DemoDataset($seed, 1, 120, $mess, $fees)) : [];
            $data = new DemoDataset($seed, 2, 120, $mess, $fees);
            $bills = $txns = $truth = [];
            foreach ($data->invoices as $i => $v) {
                $bills[] = new Bill($i, $v['number'], $v['customer'], $v['date'], $v['amount']);
            }
            $id = array_flip(array_column($data->invoices, 'number'));
            foreach ($data->transactions as $i => $t) {
                $txns[] = new Txn($i, $t['date'], $t['description'], $t['amount']);
                $truth[$i] = array_map(fn ($number) => $id[$number], $t['truth']);
                sort($truth[$i]);
            }
            yield [$txns, $bills, $aliases, $truth];
        }
    }

    /** @return array{list<array<string, float>>, list<int>} fakta setiap calon, dan 1 kalau ia jawapan sebenar */
    public static function examples(array $seeds): array
    {
        $rows = $labels = [];
        foreach ([false, true] as $remember) {
            foreach (self::months($seeds, 'biasa', $remember) as [$txns, $bills, $aliases, $truth]) {
                foreach (MatchingEngine::addRivals((new MatchingEngine)->candidates($txns, $bills, $aliases, all: true)) as $c) {
                    $rows[] = $c['facts'];
                    $labels[] = (int) ($c['bills'] === $truth[$c['txn']]);
                }
            }
        }

        return [$rows, $labels];
    }

    /**
     * Had terendah yang masih mencapai GOAL dalam semua keadaan pengesahan digabung.
     *
     * @return array{floor: float, right: int}|null null kalau tiada had yang cukup selamat
     */
    public static function chooseFloor(Judge $judge): ?array
    {
        // Agihan bermula dari markah tertinggi, jadi satu larian pada had terendah cukup untuk semua had di atasnya.
        $engine = new MatchingEngine(new Weights(modelFloor: 0.5), $judge);
        $added = [];
        foreach (array_keys(self::WORLDS) as $world) {
            foreach ([false, true] as $remember) {
                foreach (self::months(self::CHOOSE, $world, $remember) as [$txns, $bills, $aliases, $truth]) {
                    foreach ($engine->match($txns, $bills, $aliases) as $p) {
                        if ($p->byModel) {
                            $added[] = [$p->score, self::correct($p->billIds, $truth[$p->txnId])];
                        }
                    }
                }
            }
        }
        foreach (range(50, 95, 5) as $percent) {
            $kept = array_column(array_filter($added, fn ($a) => $a[0] >= $percent), 1);
            $right = count(array_filter($kept));
            if ($right > 0 && $right / count($kept) >= self::GOAL) {
                return ['floor' => $percent / 100, 'right' => $right];
            }
        }

        return null;
    }

    /**
     * Had "pasti" terendah tanpa satu pun silap pada data pengesahan biasa.
     *
     * @param  callable(list<Txn>, list<Bill>, array): array  $match  dengan had "pasti" 0
     */
    public static function chooseCertain(callable $match): int
    {
        $worst = 0;
        foreach ([false, true] as $remember) {
            foreach (self::months(self::CHOOSE, 'biasa', $remember) as [$txns, $bills, $aliases, $truth]) {
                foreach ($match($txns, $bills, $aliases) as $p) {
                    if ($p->band === Band::Certain && ! self::correct($p->billIds, $truth[$p->txnId])) {
                        $worst = max($worst, $p->score);
                    }
                }
            }
        }

        return $worst + 1;
    }

    /** Model memberi semua markah, tanpa peraturan. Untuk perbandingan sahaja. */
    public static function alone(Judge $judge, float $certain): callable
    {
        $engine = new MatchingEngine(new Weights(green: $certain, yellow: 50, clearLead: 0));

        return function (array $txns, array $bills, array $aliases) use ($engine, $judge) {
            $candidates = [];
            foreach (MatchingEngine::addRivals($engine->candidates($txns, $bills, $aliases, all: true)) as $c) {
                $c['score'] = $judge->probability($c['facts']) * 100;
                if ($c['score'] >= 50) {
                    $candidates[] = $c;
                }
            }

            return $engine->assign($candidates);
        };
    }

    /**
     * @param  callable(list<Txn>, list<Bill>, array): array  $match
     * @return array{total: int, payable: int, auto_right: int, auto_wrong: int, review_right: int, review_wrong: int, none: int, added_right: int, added_wrong: int}
     */
    public static function count(array $seeds, string $world, bool $remember, callable $match): array
    {
        $n = array_fill_keys(['total', 'payable', 'auto_right', 'auto_wrong', 'review_right', 'review_wrong', 'none', 'added_right', 'added_wrong'], 0);
        foreach (self::months($seeds, $world, $remember) as [$txns, $bills, $aliases, $truth]) {
            $result = $match($txns, $bills, $aliases);
            foreach ($truth as $id => $want) {
                $n['total']++;
                $n['payable'] += (int) ($want !== []);
                $p = $result[$id] ?? null;
                if (! $p) {
                    $n['none']++;

                    continue;
                }
                $right = self::correct($p->billIds, $want) ? 'right' : 'wrong';
                $n[($p->band === Band::Certain ? 'auto_' : 'review_').$right]++;
                $n['added_'.$right] += (int) $p->byModel;
            }
        }

        return $n;
    }

    /**
     * Seberapa teruk model kalau satu petunjuk dikocok sehingga tak bermakna. 1.0 bermaksud tak berubah.
     *
     * @return array<string, float>
     */
    public static function importance(Judge $judge): array
    {
        [$rows, $labels] = self::examples(self::CHOOSE);
        $loss = function (array $rows) use ($judge, $labels) {
            $sum = 0.0;
            foreach ($rows as $i => $row) {
                $p = min(max($judge->probability($row), 1e-6), 1 - 1e-6);
                $sum -= log($labels[$i] ? $p : 1 - $p);
            }

            return $sum;
        };
        $base = $loss($rows);
        $random = new Randomizer(new Mt19937(1));
        $out = [];
        foreach (array_keys($rows[0]) as $name) {
            $values = $random->shuffleArray(array_column($rows, $name));
            $mixed = $rows;
            foreach ($values as $i => $v) {
                $mixed[$i][$name] = $v;
            }
            $out[$name] = round($loss($mixed) / $base, 2);
        }
        arsort($out);

        return $out;
    }

    private static function correct(array $got, array $want): bool
    {
        sort($got);

        return $got === $want;
    }
}
