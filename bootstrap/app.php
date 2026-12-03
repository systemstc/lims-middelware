<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'swift.auth'   => \App\Http\Middleware\ValidateSwiftBearerToken::class,
            'swift.client' => \App\Http\Middleware\VerifySwiftClientId::class,
            'swift.audit'  => \App\Http\Middleware\AuditLogMiddleware::class,
        ]);
        
        // Exclude SWIFT webhook endpoints from CSRF verification
        $middleware->validateCsrfTokens(except: [
            'api/v1/pga/*',
            'api/v1/internal/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
