<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\EnsureSecurityDashboardAccess;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\RecordSecurityTelemetry;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

$trustedProxies = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('TRUSTED_PROXIES', '')),
)));

if (in_array('*', $trustedProxies, true)) {
    throw new \RuntimeException('TRUSTED_PROXIES must contain explicit proxy IPs or CIDRs; wildcard trust is unsafe.');
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies): void {
        $middleware->validateCsrfTokens(except: [
            'telegram/webhook',
        ]);
        $middleware->trustProxies(at: $trustedProxies ?: null);
        $middleware->api(prepend: [
            RecordSecurityTelemetry::class,
            CheckBlockedIp::class,
        ]);
        $middleware->alias([
            'isAdmin' => EnsureUserIsAdmin::class,
            'isSuperAdmin' => EnsureIsSuperAdmin::class,
            'security.access' => EnsureSecurityDashboardAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
