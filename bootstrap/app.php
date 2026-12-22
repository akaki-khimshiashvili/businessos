<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\CompressResponse;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureBusinessType;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureShopMember;
use App\Http\Middleware\EnsureWebsiteBuilderUnlocked;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordRequestMetrics;
use App\Http\Middleware\ResolveCurrentShop;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Services\Health\ErrorRecorder;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // Webhooks from Meta and other services: outside the web group (no session/CSRF), verified by signature.
        then: function (): void {
            Route::group([], __DIR__.'/../routes/webhooks.php');
            // Shop websites: public catalog, photos and the /s/{name} pages.
            Route::group([], __DIR__.'/../routes/storefront.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every request (web and webhooks) gets an id for its log lines, and counts toward the health page's traffic.
        $middleware->prepend(AssignRequestId::class);
        $middleware->append(RecordRequestMetrics::class);
        $middleware->append(CompressResponse::class);

        // Written by the calendar in the browser: which data its view needs.
        $middleware->encryptCookies(except: ['calendar_view']);

        $middleware->web(append: [
            SecurityHeaders::class,
            SetLocale::class,
            ResolveCurrentShop::class,
            HandleInertiaRequests::class,
        ]);

        // A tunnel or reverse proxy (ngrok locally, Caddy in production) terminates HTTPS; trust its forwarded scheme/host.
        // TRUSTED_PROXIES lists the proxy's address or network (comma-separated) when it is not on this machine.
        // X-Forwarded-Prefix is not among the trusted headers: a forged one could rewrite generated links, password
        // reset links included.
        $middleware->trustProxies(
            at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1'))),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Only this app's own host may be asked for: a forged Host header would otherwise decide the address in every
        // generated link, password reset and invite emails included. TRUSTED_HOSTS adds more hosts (comma-separated).
        $middleware->trustHosts(at: function (): array {
            $hosts = ['localhost', '127.0.0.1', '[::1]', ...array_map(trim(...), explode(',', (string) env('TRUSTED_HOSTS', '')))];
            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

            if (is_string($appHost) && $appHost !== '') {
                $hosts[] = $appHost;
            }

            return array_map(fn (string $host): string => preg_quote($host, '/'), array_values(array_filter($hosts)));
        });

        // Tenant scope must exist before route-model binding loads shop-owned models.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveCurrentShop::class);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'business' => EnsureBusinessType::class,
            'shop' => EnsureShopMember::class,
            'verified.email' => EnsureEmailVerified::class,
            'website.unlocked' => EnsureWebsiteBuilderUnlocked::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route(app(CurrentShop::class)->startRoute()));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reported errors are also grouped for the admin health page (logging is unchanged).
        $exceptions->report(function (Throwable $exception): void {
            app(ErrorRecorder::class)->record($exception);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
