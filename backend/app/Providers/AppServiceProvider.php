<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // I-10: a token works only while its owner is active, so disabling an account
        // locks it out at once (tokens are also deleted when it is disabled).
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $isValid) => $isValid && (bool) $token->tokenable?->active);

        // I-21: uploads are expensive; cap them per user.
        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(10)->by('upload:'.($r->user()?->id ?: $r->ip())));
    }
}
