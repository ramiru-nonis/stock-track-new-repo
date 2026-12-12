<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A token stays valid until it expires, but the person behind it may have been
 * deactivated since. Checked on every request, so deactivation takes effect immediately
 * (and the token is revoked so it cannot come back if the account is re-activated).
 */
class EnsureApiUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_active) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => 'This account is deactivated.'], 403);
        }

        return $next($request);
    }
}
