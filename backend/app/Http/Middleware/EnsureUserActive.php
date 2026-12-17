<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->active) {
            $request->user()?->currentAccessToken()?->delete();
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
