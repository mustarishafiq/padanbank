<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Sets the company for this request. Membership is checked every time, so withdrawn access ends at once. */
class UseCompany
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $mine = $user->memberships()->where('active', true)->orderBy('id')->pluck('company_id');
        if ($mine->isEmpty()) {
            Tenant::use(null);
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->withErrors(['email' => 'This account was turned off. Contact your admin.']);
        }

        $chosen = $request->session()->get('company_id');
        $company = $mine->contains($chosen) ? $chosen : $mine->first();
        $request->session()->put('company_id', $company);
        Tenant::use($company);
        $user->unsetRelation('membership');

        // An old tab still shows another company. Work meant for one must not be saved in the other.
        $page = $request->header('X-Company');
        if ($page !== null && $page !== (string) $company && ! $request->is('companies/*', 'logout')) {
            $request->session()->reflash();

            return $request->isMethod('GET')
                ? Inertia::location($request->fullUrl())
                : back()->with('problem', 'You switched company in another tab, so that action was not saved.');
        }

        if ($user->must_change_password && ! $request->is('password', 'logout')) {
            return redirect('/password');
        }

        return $next($request);
    }
}
