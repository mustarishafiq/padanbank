<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Tetapkan syarikat untuk permintaan ini. Keahlian disemak setiap kali, jadi akses yang ditarik terus terputus. */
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

            return redirect('/masuk')->withErrors(['email' => 'Akaun ini dah dinyahaktifkan. Hubungi admin.']);
        }

        $chosen = $request->session()->get('company_id');
        $company = $mine->contains($chosen) ? $chosen : $mine->first();
        $request->session()->put('company_id', $company);
        Tenant::use($company);
        $user->unsetRelation('membership');

        // Tab lama masih menunjukkan syarikat lain. Jangan simpan kerja untuk Kedai Ali ke dalam Butik Siti.
        $page = $request->header('X-Company');
        if ($page !== null && $page !== (string) $company && ! $request->is('syarikat/*', 'keluar')) {
            $request->session()->reflash();

            return $request->isMethod('GET')
                ? Inertia::location($request->fullUrl())
                : back()->with('problem', 'Kau dah bertukar syarikat dalam tab lain, jadi tindakan tadi tak disimpan.');
        }

        if ($user->must_change_password && ! $request->is('kata-laluan', 'keluar')) {
            return redirect('/kata-laluan');
        }

        return $next($request);
    }
}
