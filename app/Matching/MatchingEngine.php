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
    /** $judge ialah model pilihan. Ia hanya mengisi tempat yang peraturan tak jumpa apa-apa, dan tak pernah memberi "pasti". */
    public function __construct(private readonly Weights $w = new Weights, private readonly ?Judge $judge = null) {}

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
        $candidates = $this->candidates($txns, $bills, $aliases, $rejected, $settled, $progress, all: $this->judge !== null);
        $result = $this->assign(array_values(array_filter($candidates, fn ($c) => $c['score'] >= $this->w->yellow)));

        return $this->judge ? $result + $this->fillGaps($candidates, $result) : $result;
    }

    /**
     * Pandangan kedua: untuk bayaran yang masih tiada cadangan, tanya model. Semuanya perlu disemak manusia.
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

    /** Fakta di sebalik cadangan model. Tiada markah, sebab model tak menambah markah satu demi satu. */
    private static function explain(Proposal $p, array $candidates): array
    {
        foreach ($candidates as $c) {
            if ($c['txn'] === $p->txnId && $c['bills'] === $p->billIds) {
                $labels = array_column($c['reasons'], 'label');
                if ($c['facts']['name'] < 0.6) {
                    $labels[] = $c['facts']['name'] > 0 ? 'Nama hanya '.(int) round($c['facts']['name'] * 100).'% serupa' : 'Nama pembayar tak dikenali';
                }
                if ($c['facts']['choices'] == 0) {
                    $labels[] = 'Tiada invois lain yang sesuai dengan bayaran ini';
                }

                return array_map(fn ($label) => ['label' => $label, 'points' => 0], $labels);
            }
        }

        return [];
    }

    /**
     * Calon dengan markah peraturan dan fakta mentahnya. Yang bawah had kuning dibuang, kecuali $all.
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

    /** Bandingkan setiap calon dengan pesaing terkuatnya: bagi bayaran yang sama, dan bagi invois yang sama. */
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

    /** Agih dari markah tertinggi. @return array<int, Proposal> */
    public function assign(array $candidates): array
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

            $result[$c['txn']] = new Proposal($c['txn'], $c['bills'], (int) floor($c['score']), $green ? Band::Certain : Band::Review, $reasons, $c['diff']);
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
