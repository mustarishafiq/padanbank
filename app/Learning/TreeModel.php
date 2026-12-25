<?php

namespace App\Learning;

use App\Matching\Judge;

/** Gradient boosting: many small decision trees, each one correcting the mistakes of those before it. */
final readonly class TreeModel implements Judge
{
    /** @param list<array> $trees nodes [name, limit, left, right], or a float value at a leaf */
    public function __construct(public array $trees, public float $bias) {}

    public function probability(array $facts): float
    {
        $z = $this->bias;
        foreach ($this->trees as $node) {
            while (is_array($node)) {
                $node = $facts[$node[0]] <= $node[1] ? $node[2] : $node[3];
            }
            $z += $node;
        }

        return 1 / (1 + exp(-$z));
    }

    /** @param list<array<string, float>> $rows @param list<int> $labels */
    public static function train(array $rows, array $labels, int $trees = 80, int $depth = 3, float $rate = 0.15, int $minRows = 40): self
    {
        $names = array_keys($rows[0]);
        $edges = $bins = [];
        foreach ($names as $name) {
            // Each clue is split into at most 32 buckets, which keeps the search for limits fast.
            $values = array_column($rows, $name);
            sort($values);
            $cut = [];
            for ($i = 1, $n = count($values); $i < 32; $i++) {
                $cut[(string) $values[intdiv($i * $n, 32)]] = $values[intdiv($i * $n, 32)];
            }
            // Rare values (for example a full reference) still need a limit of their own.
            $unique = array_unique($values);
            $edges[$name] = array_values(count($unique) <= 32 ? $unique : $cut);
            foreach ($rows as $n => $row) {
                $low = 0;
                $high = count($edges[$name]);
                while ($low < $high) {
                    $mid = ($low + $high) >> 1;
                    $row[$name] <= $edges[$name][$mid] ? $high = $mid : $low = $mid + 1;
                }
                $bins[$name][$n] = $low;
            }
        }

        $share = array_sum($labels) / count($labels);
        $bias = log($share / (1 - $share));
        $z = array_fill(0, count($rows), $bias);
        $built = [];
        $all = range(0, count($rows) - 1);

        for ($t = 0; $t < $trees; $t++) {
            $g = $h = [];
            foreach ($z as $n => $v) {
                $p = 1 / (1 + exp(-$v));
                $g[$n] = $labels[$n] - $p;
                $h[$n] = $p * (1 - $p);
            }
            $grow = function (array $ids, int $left) use (&$grow, &$z, $g, $h, $bins, $edges, $names, $rate, $minRows) {
                $sumG = $sumH = 0.0;
                foreach ($ids as $n) {
                    $sumG += $g[$n];
                    $sumH += $h[$n];
                }
                $best = [1e-6, null, 0];
                if ($left > 0 && count($ids) >= 2 * $minRows) {
                    foreach ($names as $name) {
                        $bin = $bins[$name];
                        $size = count($edges[$name]) + 1;
                        $binG = $binH = array_fill(0, $size, 0.0);
                        $binN = array_fill(0, $size, 0);
                        foreach ($ids as $n) {
                            $b = $bin[$n];
                            $binG[$b] += $g[$n];
                            $binH[$b] += $h[$n];
                            $binN[$b]++;
                        }
                        $lg = $lh = 0.0;
                        $ln = 0;
                        for ($b = 0; $b < $size - 1; $b++) {
                            $lg += $binG[$b];
                            $lh += $binH[$b];
                            $ln += $binN[$b];
                            if ($ln < $minRows || count($ids) - $ln < $minRows) {
                                continue;
                            }
                            $gain = $lg ** 2 / ($lh + 1) + ($sumG - $lg) ** 2 / ($sumH - $lh + 1) - $sumG ** 2 / ($sumH + 1);
                            if ($gain > $best[0]) {
                                $best = [$gain, $name, $b];
                            }
                        }
                    }
                }
                if ($best[1] === null) {
                    $value = round($rate * $sumG / ($sumH + 1), 5);
                    foreach ($ids as $n) {
                        $z[$n] += $value;
                    }

                    return $value;
                }
                [, $name, $b] = $best;
                $sides = [[], []];
                foreach ($ids as $n) {
                    $sides[$bins[$name][$n] <= $b ? 0 : 1][] = $n;
                }

                return [$name, $edges[$name][$b], $grow($sides[0], $left - 1), $grow($sides[1], $left - 1)];
            };
            $built[] = $grow($all, $depth);
        }

        return new self($built, $bias);
    }
}
