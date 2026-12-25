<?php

namespace App\Matching;

final readonly class Proposal
{
    /**
     * @param  list<int>  $billIds
     * @param  list<array{label: string, points: int}>  $reasons
     */
    public function __construct(
        public int $txnId,
        public array $billIds,
        public int $score,
        public Band $band,
        public array $reasons,
        public int $differenceSen,
        public bool $byModel = false,
    ) {}
}
