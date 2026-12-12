<?php

use App\Http\Middleware\ApiResponseHeaders;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\RequireApiToken;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleFailedApiAuth;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        // Defensive response headers (clickjacking, MIME sniffing, HSTS, CSP) on web AND api.
        $middleware->append(SecurityHeaders::class);

        // Every /api request: JSON only and never cached. (Rate limits are applied per route
        // group in routes/api.php, after authentication, so they can key on the token owner.)
        // Failed authentication is throttled here because route-level throttles run after auth.
        $middleware->api(prepend: [ApiResponseHeaders::class, ThrottleFailedApiAuth::class]);

        $middleware->alias([
            // Token abilities: `abilities:a,b` needs ALL listed, `ability:a,b` needs ANY.
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'api.token' => RequireApiToken::class,
            'api.active' => EnsureApiUserIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API clients always get JSON, whatever headers they sent.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson()
        );

        // 401: tell the client *how* to authenticate (RFC 6750) instead of a bare "Unauthenticated.".
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Unauthenticated. Send a valid API token as "Authorization: Bearer <token>".',
                ], 401, ['WWW-Authenticate' => 'Bearer']);
            }
        });

        // 403: the token is valid but was not issued with the ability this route needs.
        // (Laravel has already turned the AuthorizationException into an AccessDeniedHttpException
        // by the time render callbacks run, so look at the original one.)
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            $missing = $e->getPrevious();

            if ($request->is('api/*') && $missing instanceof MissingAbilityException) {
                return response()->json([
                    'message' => 'This token is not allowed to perform this action.',
                    'required_abilities' => $missing->abilities(),
                ], 403);
            }
        });
    })->create();
