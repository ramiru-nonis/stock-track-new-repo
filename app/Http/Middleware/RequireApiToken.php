<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API accepts bearer tokens only.
 *
 * `auth:sanctum` also lets a browser *session* through (Sanctum calls it a "transient
 * token") because the same guard protects the website. Cookie-based requests are exactly
 * what CSRF attacks ride on, so the API refuses them outright: authentication must come
 * from the `Authorization: Bearer` header, which a malicious page cannot make a browser add.
 */
class RequireApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token === null || $token instanceof TransientToken) {
            throw new AuthenticationException;
        }

        return $next($request);
    }
}
