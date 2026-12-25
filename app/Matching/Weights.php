<?php

namespace App\Matching;

/** Points for each clue. Change them here, then run `php artisan padan:benchmark`. */
final readonly class Weights
{
    public function __construct(
        public int $reference = 50,
        public int $looseReference = 25,
        public int $amountExact = 30,
        public int $amountClose = 15,
        public int $nameMax = 25,
        public int $nameRemembered = 45,
        public int $dateMax = 5,
        public int $paidBeforeInvoice = -15,
        public float $green = 80,
        public float $yellow = 45,
        /** Smallest lead over the second candidate. Any closer, and a person decides. */
        public float $clearLead = 10,
        /** A difference of up to RM2.00 counts as "nearly the same" (bank fees, rounding). */
        public int $closeSen = 200,
        public float $nameFloor = 0.6,
        /** The model only suggests when its estimate is at least this high. Chosen by padan:train, stored in model.json. */
        public float $modelFloor = 0.7,
        public int $maxCombination = 4,
        public int $maxPool = 14,
    ) {}
}
