<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Trust semua proxy — wajib saat deploy di balik nginx/load balancer
        // agar IP-based rate limiting membaca IP client asli, bukan IP proxy.
        $middleware->prepend(\Illuminate\Http\Middleware\TrustProxies::class);
        // Middleware CORS bawaan Laravel 11 — wajib supaya frontend Vercel
        // (domain berbeda) bisa fetch ke API ini tanpa diblok browser.
        $middleware->append(\Illuminate\Http\Middleware\HandleCors::class);
        // Alihkan HTTP -> HTTPS di production + header keamanan standar (lihat SecureTransport).
        $middleware->append(\App\Http\Middleware\SecureTransport::class);

        // Supaya spatie/laravel-activitylog tahu "siapa" yang melakukan
        // aksi lewat mobile app (guard 'api'), bukan cuma lewat Filament
        // (guard 'web', sudah otomatis ke-detect oleh package-nya).
        $middleware->api(append: [\App\Http\Middleware\SetActivityLogCauser::class]);

        // Paksa pembaruan aplikasi mobile yang terlalu lama (header X-App-Version) -- lihat EnforceMinimumAppVersion.
        $middleware->api(prepend: [\App\Http\Middleware\EnforceMinimumAppVersion::class]);

        // Ganti middleware 'auth' bawaan dengan versi yang tidak pernah
        // coba redirect ke route('login') — lihat App\Http\Middleware\
        // Authenticate untuk alasannya (project ini API-only).
        $middleware->alias([
            'auth' => \App\Http\Middleware\Authenticate::class,
            // Auth khusus API Price List Kaca Film — token HMAC stateless,
            // sama sekali terpisah dari guard 'auth:api'/'auth:customer'.
            'pricelist.auth' => \App\Http\Middleware\VerifyPricelistToken::class,
            // Idempotensi tindakan (header Idempotency-Key) -- lihat App\Http\Middleware\Idempotent.
            'idempotent' => \App\Http\Middleware\Idempotent::class,
            // Tolak (404) bila saklar fitur mati, mis. ->middleware('feature:finance') -- lihat App\Http\Middleware\RequireFeature.
            'feature' => \App\Http\Middleware\RequireFeature::class,
            // Tolak token akun nonaktif / sesi yang dicabut -- lihat App\Http\Middleware\EnsureActiveAccount.
            'account.active' => \App\Http\Middleware\EnsureActiveAccount::class,
            'installer.readonly' => \App\Http\Middleware\EnsureInstallerReadOnly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Kirim semua exception yang lolos ke Sentry (error tracking).
        // No-op otomatis kalau SENTRY_LARAVEL_DSN kosong di .env.
        Integration::handles($exceptions);

        // Catat setiap penolakan akses (403) supaya "kadang muncul 403 tiba-tiba" bisa ditelusuri: Laravel tidak mencatatnya bawaan. Hanya
        // alamat, rute, akun, dan asal permintaan (tanpa isi form atau token); tidak mengubah respons yang dikirim.
        $exceptions->render(function (\Throwable $e, Request $request) {
            $denied = $e instanceof \Illuminate\Auth\Access\AuthorizationException
                || ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() === 403);

            if ($denied) {
                \Illuminate\Support\Facades\Log::warning('Akses ditolak (403)', [
                    'url' => $request->path(),
                    'method' => $request->method(),
                    'route' => $request->route()?->getName(),
                    'user_id' => $request->user()?->getAuthIdentifier(),
                    'livewire' => $request->hasHeader('X-Livewire'),
                    'component' => $request->hasHeader('X-Livewire') ? (json_decode((string) $request->input('components.0.snapshot'), true)['memo']['name'] ?? null) : null,
                    'referer' => $request->headers->get('referer'),
                    'reason' => \Illuminate\Support\Str::limit($e->getMessage(), 160),
                    'exception' => class_basename($e),
                ]);
            }

            return null; // lanjutkan ke penanganan bawaan
        });

        // PENTING: project ini API-only, tidak ada route bernama 'login'.
        // Tanpa override ini, middleware auth bawaan Laravel (dipakai oleh
        // 'auth:customer' dan guard JWT lainnya) akan mencoba REDIRECT ke
        // route 'login' saat token tidak ada/tidak valid — dan karena
        // route itu tidak ada, malah melempar RouteNotFoundException
        // (bukan response 401 JSON yang seharusnya). Override ini
        // memaksa semua request ke /api/* selalu mendapat balasan JSON,
        // terlepas dari header Accept yang dikirim client.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }
        });

        // Format SEMUA error validasi dari endpoint /api/* jadi bentuk
        // konsisten { success: false, message, errors }. Sebelum ini,
        // beberapa controller (mis. warranty/claim, chat) tidak
        // membungkus $request->validate() dalam try/catch, jadi error
        // 422-nya lolos ke format default Laravel yang tidak punya field
        // `success` — frontend web & mobile selalu cek `!json.success`
        // lalu baca `json.message`, jadi field ini wajib selalu ada.
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], $e->status);
            }
        });

        // Jaring pengaman terakhir untuk SEMUA exception lain di /api/*
        // (404 route tidak ditemukan, 500 dari query/DB yang tidak
        // ter-catch di controller, dll) — supaya tidak ada endpoint yang
        // balik ke HTML error page atau JSON tanpa field `success`.
        // Pesan generik dipakai untuk error 500 saat APP_DEBUG=false,
        // supaya detail internal (stack trace, nama tabel, dst) tidak
        // bocor ke publik.
        $exceptions->render(function (\Throwable $e, Request $request) {
            if (!$request->is('api/*')) {
                return null;
            }

            $status = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? $e->getStatusCode()
                : 500;

            $message = ($status >= 500 && !config('app.debug'))
                ? 'Terjadi kesalahan pada server. Silakan coba lagi.'
                : $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $message,
            ], $status);
        });
    })->create();