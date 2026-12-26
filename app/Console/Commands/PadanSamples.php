<?php

namespace App\Console\Commands;

use App\Demo\DemoDataset;
use Illuminate\Console\Command;

class PadanSamples extends Command
{
    protected $signature = 'padan:samples {--seed=7}';

    protected $description = 'Generate the example files in samples/';

    public function handle(): int
    {
        @mkdir(base_path('samples'));
        foreach ([1 => 'september', 2 => 'october'] as $month => $name) {
            $data = new DemoDataset((int) $this->option('seed'), $month);
            $month === 2 && $data->withSplitPayment();
            file_put_contents(base_path("samples/invoices-{$name}.csv"), $data->invoicesCsv());
            file_put_contents(base_path("samples/bank-{$name}.csv"), $data->bankCsv());
        }
        $data->bankXlsx(base_path('samples/bank-october.xlsx'));
        file_put_contents(base_path('samples/bank-october.pdf'), $data->bankPdf());
        $this->info('Six files written to samples/.');

        return self::SUCCESS;
    }
}
