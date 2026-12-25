<?php

use App\Actions\LedgerConflict;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UseApiToken;
use App\Http\Middleware\UseCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class]);
        // Syarikat mesti ditetapkan sebelum Laravel mencari {transaction}, kalau tidak RLS menyembunyikan semuanya.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: UseCompany::class);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: UseApiToken::class); // had kadar dikira setiap kunci
        $middleware->redirectGuestsTo('/masuk');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReport(LedgerConflict::class);
        $exceptions->render(fn (LedgerConflict $e) => back()->with('problem', $e->getMessage()));
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) => $request->user() ? redirect('/')->with('problem', 'Peranan kau tak ada akses ke halaman itu.') : null);
    })->create();
