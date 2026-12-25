<?php

namespace App\Matching;

/** Markah setiap petunjuk. Ubah di sini, lepas tu jalankan `php artisan padan:benchmark`. */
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
        /** Jurang minimum dengan calon kedua. Kalau lebih rapat, manusia yang pilih. */
        public float $clearLead = 10,
        /** Beza sehingga RM2.00 dikira "hampir sama" (caj bank, pembundaran). */
        public int $closeSen = 200,
        public float $nameFloor = 0.6,
        /** Model hanya mencadang bila anggarannya sekurang-kurangnya setinggi ini. Dipilih oleh padan:train, disimpan dalam model.json. */
        public float $modelFloor = 0.7,
        public int $maxCombination = 4,
        public int $maxPool = 14,
    ) {}
}
