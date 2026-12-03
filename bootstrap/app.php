<?php

use App\Domain\Inventory\InventoryException;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\Idempotent;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            EnsureUserIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        $middleware->append(SecurityHeaders::class);
        // di belakang Cloudflare Tunnel / reverse proxy: percayai header X-Forwarded-* agar https & IP pembeli terbaca benar
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'));
        $middleware->alias(['idempotent' => Idempotent::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Penolakan aturan bisnis (stok kurang, sesi kasir tutup, periode terkunci) bukan error sistem → tidak ditulis ke log error
        $exceptions->dontReport(InventoryException::class);

        // Aturan bisnis inventory (stok kurang, status berubah, periode terkunci) → pesan ramah, bukan error 500
        $exceptions->render(function (InventoryException $e, Request $request) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });
    })->create();
