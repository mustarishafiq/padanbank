<?php

namespace App\Matching;

/** Satu duit masuk dalam penyata bank. */
final readonly class Txn
{
    public function __construct(
        public int $id,
        public string $date,
        public string $description,
        public int $amountSen,
    ) {}
}
