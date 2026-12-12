<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        Mail::extend('brevo', function () {
            return (new BrevoTransportFactory(null, HttpClient::create()))->create(
                new Dsn('brevo+api', 'default', config('services.brevo.key'))
            );
        });

        $this->configureApiRateLimiting();
    }

    /**
     * - api-login: slows password guessing. Limited per e-mail+IP (one account cannot be
     *   hammered from one place) AND per IP (one place cannot try many accounts).
     * - api:       every other API call, per token owner (or per IP if unauthenticated).
     */
    protected function configureApiRateLimiting(): void
    {
        RateLimiter::for('api-login', function (Request $request) {
            // `email` can arrive as an array; and MySQL treats "ádmin@" like "admin@", so fold
            // accents too, or each spelling would get its own allowance.
            $input = $request->input('email');
            $email = is_string($input) ? Str::transliterate(Str::lower(trim($input))) : '';

            return [
                Limit::perMinute(5)->by($email . '|' . $request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->id ?: $request->ip());
        });
    }
}
