<?php

namespace App\Providers;

use App\Http\Middleware\SetLocaleAndTheme;
use App\Services\SharedPageCache;
use App\Support\LocalUrl;
use App\Support\WakingMySqlConnector;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind('db.connector.mysql', WakingMySqlConnector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        SharedPageCache::registerInvalidation();
        $this->registerRateLimits();
    }

    private function registerRateLimits(): void
    {
        // Nginx fills CLIENT_IP from Railway's X-Real-IP. A visitor can put anything in X-Forwarded-For.
        $ip = static fn (Request $request): string => (string) ($request->server('CLIENT_IP') ?: $request->ip());

        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(10)
                ->by('email|'.$ip($request).'|'.strtolower(trim((string) $request->input('email'))))
                ->response($this->tooManyAttempts('auth.login')),
            Limit::perMinute(60)->by('ip|'.$ip($request))->response($this->tooManyAttempts('auth.login')),
        ]);
        RateLimiter::for('register', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($ip($request))
            ->response($this->tooManyAttempts('auth.register')));
        RateLimiter::for('locale', static fn (Request $request): Limit => Limit::perMinute(30)->by($ip($request)));
    }

    /** Shows the form again with the typed input and the waiting time. */
    private function tooManyAttempts(string $view): Closure
    {
        // The throttle runs before SetLocaleAndTheme, so the language is not set yet.
        return static fn (Request $request, array $headers): Response => app(SetLocaleAndTheme::class)->handle(
            $request,
            static function (Request $request) use ($view, $headers): Response {
                $request->flashExcept('password', 'password_confirmation');

                return response()->view($view, [
                    'returnUrl' => LocalUrl::path($request->input('returnurl'), ''),
                    'errors' => (new ViewErrorBag)->put('default', new MessageBag([
                        'email' => __('academy.auth.too_many_attempts', ['seconds' => $headers['Retry-After']]),
                    ])),
                ], 429, $headers);
            }
        );
    }
}
