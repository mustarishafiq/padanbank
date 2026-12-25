<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Akaun yang dinyahaktifkan terus terkeluar, dan kata laluan sementara mesti ditukar dahulu. */
class CheckAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/masuk')->withErrors(['email' => 'Akaun ini dah dinyahaktifkan. Hubungi admin.']);
        }
        if ($user?->must_change_password && ! $request->is('kata-laluan', 'keluar')) {
            return redirect('/kata-laluan');
        }

        return $next($request);
    }
}
