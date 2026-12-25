<?php

namespace App\Console\Commands;

use App\Learning\Experiment;
use App\Learning\LogisticModel;
use App\Learning\TreeModel;
use App\Matching\MatchingEngine;
use App\Matching\Weights;
use Illuminate\Console\Command;

class PadanTrain extends Command
{
    protected $signature = 'padan:train';

    protected $description = 'Latih model, pilih had pada data pengesahan, dan uji sekali pada data ujian';

    public function handle(): int
    {
        ini_set('memory_limit', '1G');
        $start = microtime(true);
        [$rows, $labels] = Experiment::examples(Experiment::TRAIN);
        $this->line(sprintf('Latih: %d calon, %d betul', count($rows), array_sum($labels)));

        $models = ['logistik' => LogisticModel::train($rows, $labels), 'pokok' => TreeModel::train($rows, $labels)];
        $floors = array_map(Experiment::chooseFloor(...), $models);
        foreach ($floors as $name => $f) {
            $this->line($f ? "{$name}: had {$f['floor']}, {$f['right']} tambahan betul pada data pengesahan" : "{$name}: tiada had yang cukup selamat");
        }
        // Aplikasi hanya tahu memuatkan pokok. Kalau suatu hari ia tak lagi lulus, jangan tulis model yang tak selamat.
        if (! $floors['pokok'] || ($floors['logistik']['right'] ?? 0) > $floors['pokok']['right']) {
            $this->error('Model pokok bukan lagi pilihan terbaik. Tiada fail ditulis.');

            return self::FAILURE;
        }
        $floor = $floors['pokok']['floor'];
        // Had "pasti" setiap cara dilaras sama rata, supaya tiada yang menang hanya sebab hadnya longgar.
        $certain = [
            'longgar' => Experiment::chooseCertain((new MatchingEngine(new Weights(green: 0)))->match(...)),
            ...array_map(fn ($m) => Experiment::chooseCertain(Experiment::alone($m, 0)), $models),
        ];

        $ways = [
            'peraturan' => (new MatchingEngine)->match(...),
            'gabungan' => (new MatchingEngine(new Weights(modelFloor: $floor), $models['pokok']))->match(...),
            'longgar' => (new MatchingEngine(new Weights(green: $certain['longgar'])))->match(...),
            'pokok' => Experiment::alone($models['pokok'], $certain['pokok']),
            'logistik' => Experiment::alone($models['logistik'], $certain['logistik']),
        ];
        $results = $table = [];
        foreach (array_keys(Experiment::WORLDS) as $world) {
            foreach (['baru' => false, 'ingat' => true] as $memory => $remember) {
                foreach ($ways as $way => $match) {
                    $n = $results[$world][$memory][$way] = Experiment::count(Experiment::TEST, $world, $remember, $match);
                    $table[] = [$world, $memory, $way, $n['total'], $n['auto_right'], $n['auto_wrong'], $n['review_right'], $n['review_wrong'], $n['none'], "+{$n['added_right']} / {$n['added_wrong']}"];
                }
            }
        }
        $this->table(['Data', 'Ingatan', 'Cara', 'Bayaran', 'Pasti betul', 'Pasti SALAH', 'Semak betul', 'Semak salah', 'Tiada', 'Tambahan model'], $table);

        $write = fn (string $file, array $data, int $flags = 0) => file_put_contents(resource_path("model/{$file}.json"), json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | $flags)."\n");
        $write('model', ['floor' => $floor, 'bias' => $models['pokok']->bias, 'trees' => $models['pokok']->trees]);
        $write('report', [
            'floor' => $floor, 'certain' => $certain, 'examples' => count($rows), 'trees' => count($models['pokok']->trees),
            'importance' => Experiment::importance($models['pokok']), 'results' => $results,
        ], JSON_PRETTY_PRINT);
        $this->info(sprintf('Model dan laporan ditulis dalam resources/model. %.1f saat', microtime(true) - $start));

        return self::SUCCESS;
    }
}
