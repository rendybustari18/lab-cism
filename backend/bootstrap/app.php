<?php

use App\Http\Middleware\EnsureTrainingLabEnabled;
use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TokenFromCookie;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: ['127.0.0.1', '::1', '172.16.0.0/12']);
        $middleware->append(SecurityHeaders::class);
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: TokenFromCookie::class,
        );
        $middleware->alias([
            'active' => EnsureUserActive::class,
            'token.cookie' => TokenFromCookie::class,
            'security.headers' => SecurityHeaders::class,
            'lab.enabled' => EnsureTrainingLabEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
