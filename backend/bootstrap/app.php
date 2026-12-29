<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;



return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function () {
            foreach (glob(base_path('routes/api/v1/*.php')) as $file) {

                Route::middleware('api')
                    ->prefix('api/v1')
                    ->group($file);
            }

        }

    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        // WAFFRLI (2026-11-17): the admin's browser timezone is written by the
        // panel's own script (not secret; validated against the IANA list).
        $middleware->encryptCookies(except: [\App\Support\Time\AdminTimezone::COOKIE]);
        $middleware->alias([
            'role'               => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission'         => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,

            // Phase 2A (2026-10-25): see App\Http\Middleware\EnsureGuardIdentity.
            'guard.identity'     => \App\Http\Middleware\EnsureGuardIdentity::class,

            // WAFFRLI driver API (2026-11-02).
            'driver.active'      => \App\Http\Middleware\EnsureDriverIsActive::class,
            'driver.session'     => \App\Http\Middleware\EnsureDriverSessionIsBound::class,

            // WAFFRLI customer API (2026-11-03).
            'customer.active'    => \App\Http\Middleware\EnsureCustomerIsActive::class,

            // WAFFRLI Store Application (2026-12-26, phase 6).
            'store.usable'       => \App\Http\Middleware\EnsureStoreAccountIsUsable::class,

        ]);


        // WAFFRLI (2026-11-16): correlation id (log context, error monitor,
        // X-Request-Id response header). First, so every layer sees it.
        $middleware->prepend(\App\Http\Middleware\AssignRequestId::class);

        $middleware->append(\App\Http\Middleware\ForceJsonResponse::class);

        // WAFFRLI P0 (2026-10-30): ar/en locale from Accept-Language for API
        // routes; without the header the configured locale is unchanged.
        $middleware->appendToGroup('api', \App\Http\Middleware\SetRequestLocale::class);

    })
    ->withExceptions(function (Exceptions $exceptions) {

        return new \App\Exceptions\Handler(app());
    })
    ->withProviders([
        \App\Providers\ApiExceptionServiceProvider::class,
        // Phase 2B (2026-10-25): fills in guard/provider config for any
        // auth module that doesn't have one hand-written in config/auth.php.
        \App\Providers\AuthModulesServiceProvider::class,
        // OwenIt\Auditing\AuditingServiceProvider::class,
    ])
    ->withCommands([

    ])
    ->create();
