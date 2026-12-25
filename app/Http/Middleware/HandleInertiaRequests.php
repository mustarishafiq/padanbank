<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\Pairing;
use App\Support\Role;
use App\Support\Tenant;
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
            'user' => fn () => ($user = $request->user()) ? [
                ...$user->only('id', 'name'), 'role' => $user->role->label(),
                'can_approve' => $user->role->canApprove(), 'is_admin' => $user->role === Role::Admin,
            ] : null,
            'company' => fn () => $request->user() && Tenant::current() ? Company::current()->only('id', 'name') : null,
            // Permohonan yang boleh diputuskan oleh pengguna ini.
            'to_approve' => fn () => Tenant::current() && $request->user()?->role->canApprove()
                ? Pairing::where('status', 'pending')->where('requested_by', '!=', $request->user()->id)->count() : 0,
            // Id baru setiap kali, supaya mesej yang sama dua kali tetap dipaparkan dua kali.
            'flash' => fn () => $request->session()->hasAny(['notice', 'problem']) ? [
                'id' => Str::random(8), 'notice' => $request->session()->get('notice'), 'problem' => $request->session()->get('problem'),
            ] : null,
        ];
    }
}
