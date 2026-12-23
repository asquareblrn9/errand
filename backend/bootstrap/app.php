<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private channel auth for API clients: POST /api/broadcasting/auth
    // with the Sanctum bearer token.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a load balancer / reverse proxy, trust it to report the
        // client IP (X-Forwarded-For). Without this every request appears to
        // come from the proxy and per-IP rate limits become global.
        // TRUSTED_PROXIES: '*' (PaaS / proxy you can't enumerate) or a
        // comma-separated list of proxy IPs/CIDRs. Leave unset when the app
        // is reached directly — trusting '*' there lets clients spoof IPs.
        $trusted = env('TRUSTED_PROXIES');
        if (is_string($trusted) && trim($trusted) !== '') {
            $middleware->trustProxies(
                at: trim($trusted) === '*' ? '*' : array_map('trim', explode(',', $trusted)),
            );
        }

        $middleware->api(prepend: [
            \App\Http\Middleware\CorrelationIdMiddleware::class,
        ]);

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
