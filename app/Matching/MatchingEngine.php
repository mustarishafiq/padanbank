<?php

namespace App\Matching;

use App\Support\Money;

/**
 * Padankan duit masuk dengan invois.
 *
 * 1. Untuk setiap transaksi, kumpul calon daripada nombor invois, jumlah dan nama.
 * 2. Beri markah pada setiap calon, dan simpan sebabnya.
 * 3. Agih dari markah tertinggi. Satu invois hanya boleh dicadangkan sekali.
 *
 * Tiada database di sini. Input sama sentiasa beri output sama.
 */
final class MatchingEngine
{
    public function __construct(private readonly Weights $w = new Weights) {}

    /**
     * @param  list<Txn>  $txns
     * @param  list<Bill>  $bills
     * @param  array<string, list<string>>  $aliases  kunci pembayar -> nama pelanggan (PayerName::customer) yang pernah disahkan
     * @param  array<int, list<string>>  $rejected  id transaksi -> set invois yang pernah ditolak ("3,7")
     * @param  list<string>  $settled  nombor invois yang dah habis dibayar, untuk kesan bayaran dua kali
     * @param  null|callable(int): void  $progress
     * @return array<int, Proposal> ikut id transaksi
     */
    public function match(array $txns, array $bills, array $aliases = [], array $rejected = [], array $settled = [], ?callable $progress = null): array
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
            foreach ($this->candidatesFor($txn, $byId, $byAmount, $byCustomer, $customerKeys, $index, $settledIndex, $aliases) as $candidate) {
                if (! in_array(implode(',', $candidate['bills']), $rejected[$txn->id] ?? [], true)) {
                    $candidates[] = $candidate;
                }
            }
            $progress && $progress($n + 1);
        }

        return $this->assign($candidates);
    }

    /** @return list<array{txn: int, bills: list<int>, score: int, reasons: list<array{label: string, points: int}>, diff: int, conflict: bool}> */
    private function candidatesFor(Txn $txn, array $byId, array $byAmount, array $byCustomer, array $customerKeys, ReferenceIndex $index, ReferenceIndex $settled, array $aliases): array
    {
        $refs = $index->find($txn->description);
        $refs['settled'] = $settled->find($txn->description)['full'] !== [];
        $payer = PayerName::key($txn->description);
        $known = $aliases[$payer] ?? [];

        // Keserupaan dikira sekali bagi setiap pelanggan, bukan setiap invois.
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
            if ($scored['score'] >= $this->w->yellow) {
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

        // Nombor invois
        if (array_diff($ids, $refs['full']) === []) {
            $reasons[] = ['label' => count($ids) > 1 ? 'Semua nombor invois ada dalam penyata' : 'Nombor invois ada dalam penyata', 'points' => $w->reference];
            $conflict = count($refs['full']) > count($ids);
        } elseif (array_diff($ids, [...$refs['full'], ...$refs['loose']]) === []) {
            $reasons[] = ['label' => 'Sebahagian nombor invois ada dalam penyata', 'points' => $w->looseReference];
        } elseif ($refs['full'] !== []) {
            $reasons[] = ['label' => 'Penyata sebut nombor invois lain', 'points' => 0];
            $conflict = true;
        }

        if ($refs['settled']) {
            $reasons[] = ['label' => 'Penyata sebut invois yang dah dibayar. Mungkin bayaran dua kali', 'points' => 0];
            $conflict = true;
        }

        // Jumlah
        $total = array_sum(array_map(fn (Bill $b) => $b->balanceSen, $bills));
        $diff = $txn->amountSen - $total;
        if ($diff === 0) {
            $reasons[] = ['label' => count($bills) > 1 ? 'Jumlah '.count($bills).' invois sama tepat dengan bayaran' : 'Jumlah sama tepat', 'points' => $w->amountExact];
        } else {
            $close = abs($diff) <= $w->closeSen;
            $reasons[] = ['label' => 'Bayaran '.($diff < 0 ? 'kurang ' : 'lebih ').Money::format(abs($diff)), 'points' => $close ? $w->amountClose : 0];
        }

        // Nama: guna pelanggan yang paling kurang serupa, supaya gabungan silang pelanggan tak dapat markah.
        $keys = array_unique(array_map(fn (Bill $b) => PayerName::customer($b->customer), $bills));
        if (array_diff($keys, $known) === []) {
            $reasons[] = ['label' => 'Nama pembayar ini pernah disahkan untuk pelanggan yang sama', 'points' => $w->nameRemembered];
        } else {
            $worst = min(array_map(fn ($k) => $similar[$k], $keys));
            if ($worst >= $w->nameFloor) {
                $reasons[] = ['label' => 'Nama '.(int) round($worst * 100).'% serupa', 'points' => (int) round($w->nameMax * ($worst - $w->nameFloor) / (1 - $w->nameFloor))];
            }
        }

        // Tarikh: jarak dari invois terbaru dalam set.
        $latest = max(array_map(fn (Bill $b) => $b->date, $bills));
        $days = (int) round((strtotime($txn->date.' UTC') - strtotime($latest.' UTC')) / 86400);
        if ($days < 0) {
            $reasons[] = ['label' => 'Dibayar '.abs($days).' hari sebelum tarikh invois', 'points' => $w->paidBeforeInvoice];
        } else {
            $points = (int) round($w->dateMax * max(0, 1 - max(0, $days - 30) / 60));
            $reasons[] = ['label' => $days === 0 ? 'Dibayar pada hari invois dikeluarkan' : "Dibayar {$days} hari selepas invois", 'points' => $points];
        }

        $score = max(0, min(100, array_sum(array_column($reasons, 'points'))));

        return ['txn' => $txn->id, 'bills' => $ids, 'score' => $score, 'reasons' => $reasons, 'diff' => $diff, 'conflict' => $conflict];
    }

    /** @return array<int, Proposal> */
    private function assign(array $candidates): array
    {
        // Susunan penuh supaya hasil tetap sama setiap kali.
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

            // Saingan: calon lain untuk transaksi ini, atau transaksi lain yang mahukan invois sama.
            $rival = -1;
            foreach ([$perTxn[$c['txn']], ...array_map(fn ($id) => $perBill[$id], $c['bills'])] as $group) {
                foreach ($group as $j) {
                    if ($j !== $i) {
                        $rival = max($rival, $candidates[$j]['score']);
                        break; // dah tersusun, yang pertama ialah tertinggi
                    }
                }
            }
            $unclear = $rival >= 0 && $this->w->clearLead > $c['score'] - $rival;

            $reasons = $c['reasons'];
            if ($unclear) {
                $reasons[] = ['label' => 'Ada calon lain yang hampir sama kuat', 'points' => 0];
            }

            // Hijau hanya kalau jumlah tepat, tiada percanggahan, dan tiada saingan rapat.
            $green = $c['score'] >= $this->w->green && $c['diff'] === 0 && ! $c['conflict'] && ! $unclear;

            $result[$c['txn']] = new Proposal($c['txn'], $c['bills'], $c['score'], $green ? Band::Certain : Band::Review, $reasons, $c['diff']);
            foreach ($c['bills'] as $id) {
                $taken[$id] = true;
            }
        }

        return $result;
    }

    /**
     * Gabungan 2 hingga N invois pelanggan yang sama yang jumlahnya tepat.
     *
     * @param  list<Bill>  $bills
     * @return list<list<Bill>>
     */
    private function combinations(array $bills, int $target): array
    {
        $pool = array_values(array_filter($bills, fn (Bill $b) => $b->balanceSen < $target));
        usort($pool, fn ($a, $b) => [$a->date, $a->id] <=> [$b->date, $b->id]);
        $pool = array_slice($pool, 0, $this->w->maxPool); // had kerja: invois paling lama dulu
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
