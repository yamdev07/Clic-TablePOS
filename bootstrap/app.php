<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\EnsureTenantUser;
use App\Http\Middleware\GzipResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Autorisation des canaux privés temps réel : POST /api/broadcasting/auth (token Sanctum)
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->api(append: [
            GzipResponse::class,
        ]);

        // Avant la résolution des routes, qui filtre par restaurant
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\Impersonate::class);

        $middleware->alias([
            'impersonate' => \App\Http\Middleware\Impersonate::class,
            'active' => EnsureAccountIsActive::class,
            'tenant' => EnsureTenantUser::class,
            'super_admin' => EnsureSuperAdmin::class,
            'platform' => \App\Http\Middleware\EnsurePlatformUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
