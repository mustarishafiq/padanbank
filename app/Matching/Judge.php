<?php

namespace App\Matching;

/** Model yang menilai satu calon padanan daripada fakta yang sama dengan peraturan. */
interface Judge
{
    /** @param array<string, float> $facts @return float kebarangkalian calon ini betul, 0.0 - 1.0 */
    public function probability(array $facts): float;
}
