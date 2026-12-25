<?php

namespace App\Http\Controllers;

use App\Models\Pairing;
use Inertia\Inertia;
use Inertia\Response;

class AccuracyController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Accuracy', [
            // Produced by `php artisan padan:train`, so this page never has to train anything.
            'report' => self::report(),
            'live' => fn () => array_map(fn (bool $byModel) => [
                'accepted' => Pairing::whereNotNull('band')->where('by_model', $byModel)->whereIn('status', ['confirmed', 'pending'])->count(),
                'rejected' => Pairing::whereNotNull('band')->where('by_model', $byModel)->where('status', 'rejected')->count(),
            ], ['rules' => false, 'model' => true]),
        ]);
    }

    /** Of 10 model suggestions in the test data, how many were right. Measured, not the model's own estimate. */
    public static function rate(): int
    {
        $right = $wrong = 0;
        foreach (['normal', 'messy'] as $world) {
            foreach (self::report()['results'][$world] as $ways) {
                $right += $ways['combined']['added_right'];
                $wrong += $ways['combined']['added_wrong'];
            }
        }

        return (int) floor($right / ($right + $wrong) * 10);
    }

    private static function report(): array
    {
        return json_decode(file_get_contents(resource_path('model/report.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
