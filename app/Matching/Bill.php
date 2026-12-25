<?php

namespace App\Matching;

/** An invoice that still has a balance. */
final readonly class Bill
{
    public function __construct(
        public int $id,
        public string $number,
        public string $customer,
        public string $date,
        public int $balanceSen,
    ) {}
}
