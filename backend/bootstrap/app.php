<?php

use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only the nginx container (private Docker ranges) may supply X-Forwarded-* headers,
        // so audit-log IPs and rate limits use the real client address and cannot be spoofed.
        $middleware->trustProxies(
            at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->throttleApi();
        $middleware->api(append: [SecurityHeaders::class]);
        $middleware->alias(['active' => EnsureUserActive::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always answer API calls with JSON (never redirect to a non-existent login route / HTML error page).
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson());
    })->create();
