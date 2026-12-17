<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TokenFromCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            $token = $request->cookie(config('cism.token_cookie', 'cism_token'));
            if (is_string($token) && $token !== '') {
                $request->headers->set('Authorization', 'Bearer '.rawurldecode($token));
            }
        }

        return $next($request);
    }
}
