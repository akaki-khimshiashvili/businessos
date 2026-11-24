<?php

use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureShopMember;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ResolveCurrentShop;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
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
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SecurityHeaders::class,
            SetLocale::class,
            ResolveCurrentShop::class,
            HandleInertiaRequests::class,
        ]);

        // Tenant scope must exist before route-model binding loads shop-owned models.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveCurrentShop::class);

        $middleware->alias([
            'shop' => EnsureShopMember::class,
            'verified.email' => EnsureEmailVerified::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('orders.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
