<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        // Percayai header proxy hanya dari reverse proxy internal (Nginx/Docker/localhost), bukan IP publik acak
        $trustedProxiesEnv = env('TRUSTED_PROXIES', '');
        $trustedProxies = !empty($trustedProxiesEnv)
            ? array_values(array_filter(array_map('trim', explode(',', $trustedProxiesEnv))))
            : ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->use([
            \Illuminate\Http\Middleware\HandleCors::class,
            \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class,
            \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
            \App\Http\Middleware\SecureHeaders::class,
        ]);

        // Redirection untuk guest tanpa login di web agar selalu ke admin.login
        $middleware->redirectGuestsTo(fn (Request $request) => route('admin.login'));

        $middleware->alias([
            'super-admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'admin-lpk' => \App\Http\Middleware\EnsureAdminLpk::class,
            'tenant' => \App\Http\Middleware\EnsureTenantContext::class,

            // 🔥 TAMBAHAN
            'approved' => \App\Http\Middleware\CheckUserApproved::class,

            // Spatie
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        // Tangkap error 401 (Unauthenticated) khusus API
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthenticated. Sesi login telah berakhir atau token tidak valid.',
                ], 401);
            }
        });

        // Tangkap ModelNotFoundException khusus API
        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data tidak ditemukan.',
                ], 404);
            }
        });

        // Tangkap error 403 (Akses Ditolak)
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() == 403) {
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'status' => 'error',
                        'message' => $e->getMessage() ?: 'Akses ditolak (Forbidden).',
                    ], 403);
                }
                return response()->view('errors.403', [], 403);
            }
        });

        // Tangkap error 403 khusus Spatie
        $exceptions->render(function (UnauthorizedException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Anda tidak memiliki hak akses (Role/Permission) yang diperlukan.',
                ], 403);
            }
            return response()->view('errors.403', [], 403);
        });

        // Biarkan error lainnya dihandle Laravel secara default 
        // agar pesan merah login muncul kembali.
    
    })->create();