<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every /api request.
 *
 * - Forces `Accept: application/json`, so a client that forgets the header gets a JSON
 *   401 / 422 instead of an HTML redirect to the login page.
 * - Marks responses as non-cacheable: they contain tokens and private stock data that a
 *   shared proxy or browser cache must never keep.
 */
class ApiResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
