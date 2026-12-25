<?php

namespace App\Console\Commands;

use App\Demo\Benchmark;
use Illuminate\Console\Command;

class PadanBenchmark extends Command
{
    protected $signature = 'padan:benchmark {--tune : Guna seed 1-20 (untuk laras markah) dan bukan seed ujian 101-140}';

    protected $description = 'Ukur ketepatan padanan dengan data rekaan yang jawapannya diketahui';

    public function handle(): int
    {
        $seeds = $this->option('tune') ? range(1, 20) : range(101, 140);
        $start = microtime(true);
        $rows = [];
        foreach (['Tanpa ingatan' => false, 'Selepas sebulan pengesahan' => true] as $name => $remember) {
            $n = Benchmark::run($seeds, $remember);
            $rows[] = [
                $name, $n['txns'],
                self::pct($n['green'], $n['txns']), self::pct($n['green_right'], $n['green']), $n['green'] - $n['green_right'],
                self::pct($n['yellow'], $n['txns']), self::pct($n['yellow_right'], $n['yellow']),
                self::pct($n['none'], $n['txns']),
            ];
        }
        $this->table(['Keadaan', 'Transaksi', 'Hijau', 'Hijau betul', 'Hijau salah', 'Kuning', 'Kuning betul', 'Merah'], $rows);
        $this->line(sprintf('Seed %d-%d, %.1f saat', $seeds[0], end($seeds), microtime(true) - $start));

        return self::SUCCESS;
    }

    private static function pct(int $part, int $whole): string
    {
        return $whole ? number_format($part / $whole * 100, 1).'%' : '-';
    }
}
