<?php

namespace App\Learning;

use App\Matching\Judge;

/** Logistic regression. Each clue has one weight, so a result can be explained like an ordinary score. */
final readonly class LogisticModel implements Judge
{
    /** @param array<string, float> $weights */
    public function __construct(public array $weights, public float $bias) {}

    public function probability(array $facts): float
    {
        $z = $this->bias;
        foreach ($this->weights as $name => $weight) {
            $z += $weight * $facts[$name];
        }

        return 1 / (1 + exp(-$z));
    }

    /**
     * Newton's method (IRLS) with L2 regularisation. No random numbers, so the same data gives the same model.
     *
     * @param  list<array<string, float>>  $rows
     * @param  list<int>  $labels  1 if the candidate is the true answer
     */
    public static function train(array $rows, array $labels, float $l2 = 1.0, int $rounds = 15): self
    {
        $names = array_keys($rows[0]);
        $size = count($names) + 1; // the last one is the bias
        $x = array_map(fn ($r) => [...array_values($r), 1.0], $rows);
        $w = array_fill(0, $size, 0.0);

        for ($round = 0; $round < $rounds; $round++) {
            $gradient = array_map(fn ($i) => $i === $size - 1 ? 0.0 : -$l2 * $w[$i], range(0, $size - 1));
            $curve = array_fill(0, $size, array_fill(0, $size, 0.0));
            for ($i = 0; $i < $size; $i++) {
                $curve[$i][$i] = $i === $size - 1 ? 1e-9 : $l2;
            }
            foreach ($x as $n => $row) {
                $z = 0.0;
                $used = [];
                foreach ($row as $i => $v) {
                    if ($v != 0) {
                        $z += $w[$i] * $v;
                        $used[$i] = $v;
                    }
                }
                $p = 1 / (1 + exp(-$z));
                $error = $labels[$n] - $p;
                $spread = $p * (1 - $p);
                foreach ($used as $i => $v) {
                    $gradient[$i] += $error * $v;
                    foreach ($used as $j => $u) {
                        $curve[$i][$j] += $spread * $v * $u;
                    }
                }
            }
            $step = self::solve($curve, $gradient);
            foreach ($step as $i => $d) {
                $w[$i] += $d;
            }
            if (max(array_map(abs(...), $step)) < 1e-6) {
                break;
            }
        }
        $bias = array_pop($w);

        return new self(array_combine($names, $w), $bias);
    }

    /** Solves Ax = b by Gaussian elimination. */
    private static function solve(array $a, array $b): array
    {
        $n = count($b);
        for ($c = 0; $c < $n; $c++) {
            $best = $c;
            for ($r = $c + 1; $r < $n; $r++) {
                if (abs($a[$r][$c]) > abs($a[$best][$c])) {
                    $best = $r;
                }
            }
            [$a[$c], $a[$best], $b[$c], $b[$best]] = [$a[$best], $a[$c], $b[$best], $b[$c]];
            for ($r = $c + 1; $r < $n; $r++) {
                $f = $a[$r][$c] / $a[$c][$c];
                for ($k = $c; $k < $n; $k++) {
                    $a[$r][$k] -= $f * $a[$c][$k];
                }
                $b[$r] -= $f * $b[$c];
            }
        }
        for ($r = $n - 1; $r >= 0; $r--) {
            for ($k = $r + 1; $k < $n; $k++) {
                $b[$r] -= $a[$r][$k] * $b[$k];
            }
            $b[$r] /= $a[$r][$r];
        }

        return $b;
    }
}
