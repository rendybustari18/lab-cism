<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // General API limiter: per authenticated user, otherwise per client IP.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user('sanctum')?->id ?: $request->ip()));
    }
}
