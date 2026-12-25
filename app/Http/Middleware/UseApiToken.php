<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Kunci menentukan syarikat. Permintaan tak boleh memilih syarikat sendiri. */
class UseApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = ApiToken::where('hash', ApiToken::hash((string) $request->bearerToken()))->whereNull('revoked_at')->first();
        if (! $token) {
            return response()->json(['message' => 'Missing, invalid or revoked API key.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (! $token->last_used_at?->isAfter(now()->subMinute())) {
            $token->update(['last_used_at' => now()]);
        }
        Tenant::use($token->company_id);
        $request->attributes->set('token', $token);

        return $next($request);
    }
}
