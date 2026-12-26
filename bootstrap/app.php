<?php

use App\Actions\LedgerConflict;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\UseApiToken;
use App\Http\Middleware\UseCompany;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession as BaseStartSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [HandleInertiaRequests::class], replace: [BaseStartSession::class => StartSession::class]);
        // The company must be set before Laravel looks up {transaction}, otherwise RLS hides everything.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: UseCompany::class);
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: UseApiToken::class); // the rate limit is counted per key
        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReport(LedgerConflict::class);
        $exceptions->render(fn (LedgerConflict $e) => back()->with('problem', $e->getMessage()));
        $exceptions->render(fn (AccessDeniedHttpException $e, Request $request) => $request->user() ? redirect('/')->with('problem', 'Your role has no access to that page.') : null);
        // The keys are the fields of the forms with a limit: sign-in and upload.
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->is('api/*') || $request->expectsJson() ? null
            : back()->with('problem', 'Too many tries. Wait a minute, then try again.')->withErrors(array_fill_keys(['email', 'file'], 'Too many tries. Wait a minute, then try again.')));
    })->create();
