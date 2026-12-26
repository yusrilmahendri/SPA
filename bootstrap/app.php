<?php

use App\Http\Middleware\ActiveUser;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecureTransport;
use App\Http\Middleware\SelectWorkspace;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SecureTransport::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SelectWorkspace::class);
        $middleware->validateCsrfTokens(except: ['hooks/*']);
        $middleware->web(append: [
            ActiveUser::class, SelectWorkspace::class, HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['token', 'secret', 'verify', 'code']);
        //
    })->create();
