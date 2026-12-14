<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use App\Models\AuditLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$rawTrustedProxies = trim((string) env('TRUSTED_PROXIES', '127.0.0.1,::1'));
$trustedProxies = $rawTrustedProxies === '*'
    ? '*'
    : array_values(array_filter(array_map('trim', explode(',', $rawTrustedProxies))));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies): void {
        $middleware->trustProxies(at: $trustedProxies !== [] ? $trustedProxies : ['127.0.0.1', '::1']);

        $middleware->appendToGroup('web', [
            SecurityHeaders::class,
            EnsureUserIsActive::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->renderable(function (Throwable $e, Request $request) {
            $isForbidden = $e instanceof UnauthorizedException
                || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403);

            if ($isForbidden && Auth::check()) {
                try {
                    if (Schema::hasTable('audit_logs')) {
                        AuditLog::create([
                            'user_id' => Auth::id(),
                            'aktivitas' => 'Percobaan akses ilegal (HTTP 403 Forbidden) ke /'.ltrim($request->path(), '/'),
                            'ip_address' => $request->ip(),
                            'timestamp' => now(),
                        ]);
                    }
                } catch (Throwable) {
                    // Jangan ganggu render halaman 403 jika pencatatan audit log gagal
                }
            }

            return null;
        });
    })->create();
