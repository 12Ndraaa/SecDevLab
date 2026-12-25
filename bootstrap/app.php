<?php

use App\Http\Middleware\DropArrayInput;
use App\Http\Middleware\EnsureOwner;
use App\Http\Middleware\LabSecurityHeaders;
use App\Http\Middleware\PlatformSecurityHeaders;
use App\Http\Middleware\ResolveSubdomainLab;
use App\Http\Middleware\SetLocaleAndTheme;
use App\Support\LocalUrl;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware([LabSecurityHeaders::class])
                ->group(base_path('routes/lab.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->prepend([ResolveSubdomainLab::class, PlatformSecurityHeaders::class]);

        $middleware->web(append: [
            SetLocaleAndTheme::class,
        ], prepend: [
            DropArrayInput::class,
        ]);

        $middleware->alias([
            'owner' => EnsureOwner::class,
        ]);

        $middleware->redirectGuestsTo(
            fn (Request $request): string => '/users?returnurl='.urlencode($request->getRequestUri())
        );

        $middleware->validateCsrfTokens(except: [
            'lab/*',
            'api/widgets',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel wraps TokenMismatchException in an HttpException (419) before it calls render callbacks.
        $exceptions->render(function (HttpException $e, Request $request): ?Response {
            if (! $e->getPrevious() instanceof TokenMismatchException || $request->expectsJson()) {
                return null;
            }

            // The CSRF check runs before SetLocaleAndTheme, so the language is not set yet.
            return app(SetLocaleAndTheme::class)->handle($request, static fn (): RedirectResponse => redirect(LocalUrl::previous('/'))
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('error', __('academy.auth.session_expired')));
        });
    })->create();
