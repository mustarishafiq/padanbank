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

    protected $description = 'Train the models, choose limits on validation data, and test once on test data';

    public function handle(): int
    {
        ini_set('memory_limit', '1G');
        $start = microtime(true);
        [$rows, $labels] = Experiment::examples(Experiment::TRAIN);
        $this->line(sprintf('Training: %d candidates, %d right', count($rows), array_sum($labels)));

        $models = ['logistic' => LogisticModel::train($rows, $labels), 'trees' => TreeModel::train($rows, $labels)];
        $floors = array_map(Experiment::chooseFloor(...), $models);
        foreach ($floors as $name => $f) {
            $this->line($f ? "{$name}: limit {$f['floor']}, {$f['right']} extra right on validation data" : "{$name}: no limit is safe enough");
        }
        // The app can only load trees. If they ever stop passing, do not write an unsafe model.
        if (! $floors['trees'] || ($floors['logistic']['right'] ?? 0) > $floors['trees']['right']) {
            $this->error('The tree model is no longer the best choice. No files written.');

            return self::FAILURE;
        }
        $floor = $floors['trees']['floor'];
        // The "certain" limit is tuned the same way for every method, so none wins just because its limit is relaxed.
        $certain = [
            'relaxed' => Experiment::chooseCertain((new MatchingEngine(new Weights(green: 0)))->match(...)),
            ...array_map(fn ($m) => Experiment::chooseCertain(Experiment::alone($m, 0)), $models),
        ];

        $ways = [
            'rules' => (new MatchingEngine)->match(...),
            'combined' => (new MatchingEngine(new Weights(modelFloor: $floor), $models['trees']))->match(...),
            'relaxed' => (new MatchingEngine(new Weights(green: $certain['relaxed'])))->match(...),
            'trees' => Experiment::alone($models['trees'], $certain['trees']),
            'logistic' => Experiment::alone($models['logistic'], $certain['logistic']),
        ];
        $results = $table = [];
        foreach (array_keys(Experiment::WORLDS) as $world) {
            foreach (['first' => false, 'later' => true] as $memory => $remember) {
                foreach ($ways as $way => $match) {
                    $n = $results[$world][$memory][$way] = Experiment::count(Experiment::TEST, $world, $remember, $match);
                    $table[] = [$world, $memory, $way, $n['total'], $n['auto_right'], $n['auto_wrong'], $n['review_right'], $n['review_wrong'], $n['none'], "+{$n['added_right']} / {$n['added_wrong']}"];
                }
            }
        }
        $this->table(['Data', 'Memory', 'Method', 'Payments', 'Certain and right', 'Certain but WRONG', 'Review and right', 'Review but wrong', 'None', 'Added by model'], $table);

        $write = fn (string $file, array $data, int $flags = 0) => file_put_contents(resource_path("model/{$file}.json"), json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | $flags)."\n");
        $write('model', ['floor' => $floor, 'bias' => $models['trees']->bias, 'trees' => $models['trees']->trees]);
        $write('report', [
            'floor' => $floor, 'certain' => $certain, 'examples' => count($rows), 'trees' => count($models['trees']->trees),
            'importance' => Experiment::importance($models['trees']), 'results' => $results,
        ], JSON_PRETTY_PRINT);
        $this->info(sprintf('Model and report written to resources/model. %.1f seconds', microtime(true) - $start));

        return self::SUCCESS;
    }
}
