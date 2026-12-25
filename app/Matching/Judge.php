<?php

namespace App\Matching;

/** A model that judges one candidate match from the same facts the rules use. */
interface Judge
{
    /** @param array<string, float> $facts @return float probability that this candidate is right, 0.0 - 1.0 */
    public function probability(array $facts): float;
}
