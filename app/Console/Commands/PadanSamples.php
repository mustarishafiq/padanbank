<?php

namespace App\Console\Commands;

use App\Demo\DemoDataset;
use Illuminate\Console\Command;

class PadanSamples extends Command
{
    protected $signature = 'padan:samples {--seed=7}';

    protected $description = 'Jana fail CSV contoh dalam folder samples/';

    public function handle(): int
    {
        @mkdir(base_path('samples'));
        foreach ([1 => 'september', 2 => 'oktober'] as $month => $name) {
            $data = new DemoDataset((int) $this->option('seed'), $month);
            file_put_contents(base_path("samples/invois-{$name}.csv"), $data->invoicesCsv());
            file_put_contents(base_path("samples/bank-{$name}.csv"), $data->bankCsv());
        }
        $this->info('Empat fail ditulis dalam samples/.');

        return self::SUCCESS;
    }
}
