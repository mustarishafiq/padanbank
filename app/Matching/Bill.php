<?php

namespace App\Matching;

/** Satu invois yang masih ada baki. */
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
