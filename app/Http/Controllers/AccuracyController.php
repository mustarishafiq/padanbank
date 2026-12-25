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
            // Dijana oleh `php artisan padan:train`, jadi halaman ini tak perlu melatih apa-apa.
            'report' => self::report(),
            'live' => fn () => array_map(fn (bool $byModel) => [
                'accepted' => Pairing::whereNotNull('band')->where('by_model', $byModel)->whereIn('status', ['confirmed', 'pending'])->count(),
                'rejected' => Pairing::whereNotNull('band')->where('by_model', $byModel)->where('status', 'rejected')->count(),
            ], ['rules' => false, 'model' => true]),
        ]);
    }

    /** Daripada 10 cadangan model dalam data ujian, berapa yang betul. Diukur, bukan anggaran model sendiri. */
    public static function rate(): int
    {
        $right = $wrong = 0;
        foreach (['biasa', 'kotor'] as $world) {
            foreach (self::report()['results'][$world] as $ways) {
                $right += $ways['gabungan']['added_right'];
                $wrong += $ways['gabungan']['added_wrong'];
            }
        }

        return (int) floor($right / ($right + $wrong) * 10);
    }

    private static function report(): array
    {
        return json_decode(file_get_contents(resource_path('model/report.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
