<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds defensive HTTP response headers to every response (web and API).
 *
 * - X-Frame-Options / frame-ancestors  -> clickjacking: the site cannot be shown in an
 *                                         invisible iframe on a hostile page that tricks
 *                                         the user into clicking "Delete".
 * - X-Content-Type-Options: nosniff    -> the browser must trust our Content-Type (an
 *                                         uploaded file cannot be re-interpreted as script).
 * - Referrer-Policy                    -> full URLs (which may hold tokens) are not leaked.
 * - Permissions-Policy                 -> camera, microphone, etc. are switched off.
 * - Strict-Transport-Security (HTTPS)  -> the browser refuses to downgrade to plain HTTP.
 * - Content-Security-Policy            -> limits where scripts/styles/images may load from,
 *                                         reducing the damage of any XSS bug.
 *
 * The CSP still allows 'unsafe-inline' / 'unsafe-eval' for scripts because Livewire and
 * Alpine.js inject inline code; tightening it needs a nonce-based setup (see docs/SECURITY.md).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        ];

        // `npm run dev` serves assets from the Vite dev server (public/hot); a strict CSP would block it.
        if (!file_exists(public_path('hot'))) {
            $headers['Content-Security-Policy'] = $this->contentSecurityPolicy();
        }

        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            // Never overwrite a header a controller set on purpose.
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function contentSecurityPolicy(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://fonts.googleapis.com",
            "font-src 'self' data: https://fonts.bunny.net https://fonts.gstatic.com",
            "img-src 'self' data: blob: https://res.cloudinary.com",
            "connect-src 'self'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ]);
    }
}
