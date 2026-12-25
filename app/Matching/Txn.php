<?php

namespace App\Matching;

/** One payment in on the bank statement. */
final readonly class Txn
{
    public function __construct(
        public int $id,
        public string $date,
        public string $description,
        public int $amountSen,
    ) {}
}
