<?php

namespace Tests\Unit;

use App\Demo\Benchmark;
use PHPUnit\Framework\TestCase;

/** Kalau perubahan pada markah merosakkan ketepatan, CI gagal. */
class BenchmarkTest extends TestCase
{
    public function test_green_stays_trustworthy_and_memory_helps(): void
    {
        $cold = Benchmark::run(range(201, 215), false);
        $warm = Benchmark::run(range(201, 215), true);

        $this->assertGreaterThanOrEqual(0.995, $cold['green_right'] / $cold['green']);
        $this->assertGreaterThanOrEqual(0.995, $warm['green_right'] / $warm['green']);
        $this->assertGreaterThan($cold['green'] * 1.3, $warm['green']);
    }
}
