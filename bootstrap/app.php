<?php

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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Transbank devuelve al cliente con un POST desde otro dominio.
        $middleware->validateCsrfTokens(except: ['webpay/return']);

        $middleware->alias([
            'site.token' => \App\Http\Middleware\AuthenticateSiteToken::class,
            'etag' => \App\Http\Middleware\ConditionalEtag::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // La API pública siempre responde JSON (también en 404 y errores), aunque no pidan JSON.
        $exceptions->shouldRenderJsonWhen(fn ($request, $e) => $request->is('api/*') || $request->expectsJson());
    })->create();
