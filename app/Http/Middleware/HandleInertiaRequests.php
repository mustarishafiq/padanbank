<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'user' => fn () => $request->user()?->only('id', 'name'),
            // Id baru setiap kali, supaya mesej yang sama dua kali tetap dipaparkan dua kali.
            'flash' => fn () => $request->session()->hasAny(['notice', 'problem']) ? [
                'id' => Str::random(8), 'notice' => $request->session()->get('notice'), 'problem' => $request->session()->get('problem'),
            ] : null,
        ];
    }
}
