<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\EnsureSecurityDashboardReadAccess;
use App\Http\Middleware\EnsureSecurityDashboardWriteAccess;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\RecordSecurityTelemetry;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

$append = static function (mixed $value): array {
    if (is_array($value)) {
        return $value;
    }

    if (is_string($value) && trim($value) !== '') {
        return preg_split('/[\s,]+/', trim($value)) ?: [];
    }

    return [];
};

$appUrl = (string) env('APP_URL', 'http://localhost');
$frontendUrl = (string) env('FRONTEND_URL', 'http://localhost:5173');

$trustedProxies = array_values(array_unique(array_filter(array_merge(
    ['127.0.0.1', '::1'],
    $append(env('TRUSTED_PROXIES')),
    $append(env('RENDER')),
    $append(env('APP_URL') ? parse_url($appUrl, PHP_URL_HOST) : null),
    $append(env('FRONTEND_URL') ? parse_url($frontendUrl, PHP_URL_HOST) : null),
    $append(Str::of($appUrl)->contains('onrender.com') ? '*.onrender.com' : null),
), static fn (mixed $value): bool => is_string($value) && trim($value) !== '')));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies): void {
        $middleware->trustProxies(at: $trustedProxies ?: null);
        $middleware->api(prepend: [
            RecordSecurityTelemetry::class,
            CheckBlockedIp::class,
        ]);
        $middleware->alias([
            'isAdmin' => EnsureUserIsAdmin::class,
            'isSuperAdmin' => EnsureIsSuperAdmin::class,
            'security.read' => EnsureSecurityDashboardReadAccess::class,
            'security.write' => EnsureSecurityDashboardWriteAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })->create();
