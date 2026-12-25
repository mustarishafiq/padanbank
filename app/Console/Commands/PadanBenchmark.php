<?php

namespace App\Console\Commands;

use App\Demo\Benchmark;
use Illuminate\Console\Command;

class PadanBenchmark extends Command
{
    protected $signature = 'padan:benchmark {--tune : Use seeds 1-20 (for tuning scores) instead of the test seeds 101-140}';

    protected $description = 'Measure matching accuracy on generated data with known answers';

    public function handle(): int
    {
        $seeds = $this->option('tune') ? range(1, 20) : range(101, 140);
        $start = microtime(true);
        $rows = [];
        foreach (['Nothing remembered' => false, 'After a month of confirming' => true] as $name => $remember) {
            $n = Benchmark::run($seeds, $remember);
            $rows[] = [
                $name, $n['txns'],
                self::pct($n['green'], $n['txns']), self::pct($n['green_right'], $n['green']), $n['green'] - $n['green_right'],
                self::pct($n['yellow'], $n['txns']), self::pct($n['yellow_right'], $n['yellow']),
                self::pct($n['none'], $n['txns']),
            ];
        }
        $this->table(['Setting', 'Payments', 'Certain', 'Certain and right', 'Certain but wrong', 'To review', 'Review and right', 'No match'], $rows);
        $this->line(sprintf('Seeds %d-%d, %.1f seconds', $seeds[0], end($seeds), microtime(true) - $start));

        return self::SUCCESS;
    }

    private static function pct(int $part, int $whole): string
    {
        return $whole ? number_format($part / $whole * 100, 1).'%' : '-';
    }
}
