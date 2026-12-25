<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * API requests authenticate with a Passport token, so $request->user() must read the
 * "api" guard from the start of the request. Without this the rate limiter ran before
 * auth:api, saw no user, and counted every logged-in user by IP: everyone on the same
 * network shared one limit and got "Too Many Attempts".
 */
class UseApiGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse('api');

        return $next($request);
    }
}
