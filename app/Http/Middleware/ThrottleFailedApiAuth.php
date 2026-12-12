<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits how often one address may FAIL authentication against the API.
 *
 * The `throttle:api` limiter runs after `auth:sanctum` (Laravel orders it that way), so a
 * request with a bad or missing token is rejected before it is ever counted. Without this,
 * one machine could try tokens, or flood the database with token look-ups, without limit.
 *
 * Only 401 responses are counted, so normal use with a valid token is never affected
 * until that address has already piled up failures. Must sit in the `api` group ahead of
 * the authentication middleware so that it sees the 401.
 */
class ThrottleFailedApiAuth
{
    public const MAX_FAILURES_PER_MINUTE = 30;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'api-auth-failures:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES_PER_MINUTE)) {
            return response()->json(
                ['message' => 'Too many failed authentication attempts. Try again later.'],
                429,
                ['Retry-After' => RateLimiter::availableIn($key)]
            );
        }

        $response = $next($request);

        if ($response->getStatusCode() === 401) {
            RateLimiter::hit($key, 60);
        }

        return $response;
    }
}
