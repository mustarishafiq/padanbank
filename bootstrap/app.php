<?php

use App\Actions\LedgerConflict;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class]);
        $middleware->redirectGuestsTo('/masuk');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(LedgerConflict::class);
        $exceptions->render(fn (LedgerConflict $e) => back()->with('problem', $e->getMessage()));
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) => $request->user() ? redirect('/')->with('problem', 'Peranan kau tak ada akses ke halaman itu.') : null);
    })->create();
