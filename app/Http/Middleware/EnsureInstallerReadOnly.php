<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Installer dan leader installer hanya boleh MELIHAT booking dan SPK (keputusan pemilik 2026-12-21); mengubahnya hanya store manager
 * dan akses penuh. Ditegakkan di server supaya aplikasi mobile versi lama yang tombol ubahnya belum disembunyikan tetap ditolak.
 *
 * Yang dikecualikan sengaja: chat booking (teks dan foto; pesan tahap/Update Tahap tetap ditolak), laporan gagal pasang (/spks/{id}/failures), dan surat izin keluar (diperiksa oleh
 * akun yang diberi hak jaga), karena itu alur sendiri dan bukan mengubah data booking/SPK.
 */
class EnsureInstallerReadOnly
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const PROTECTED_PATHS = [
        '#^api/staff/bookings(/|$)#',
        '#^api/staff/spks(/|$)#',
    ];

    private const EXEMPT_PATHS = [
        '#^api/staff/bookings/[^/]+/messages$#',
        '#^api/staff/spks/[^/]+/failures$#',
        '#^api/staff/bookings/[^/]+/exit-permit(/|$)#',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), self::WRITE_METHODS, true) || ! ($this->isProtectedPath($request) || $this->isStageUpdate($request))) {
            return $next($request);
        }

        $user = $request->user('api');

        if ($user && $user->isBookingSpkReadOnly()) {
            return response()->json([
                'success' => false,
                'code' => 'read_only_role',
                'message' => 'Installer dan leader installer hanya bisa melihat booking dan SPK. Perubahan dilakukan oleh store manager.',
            ], 403);
        }

        return $next($request);
    }

    /** Update Tahap dikirim sebagai pesan bertipe stage lewat endpoint chat, jadi chat biasa (teks, foto) tetap lolos tetapi tahap tidak. */
    private function isStageUpdate(Request $request): bool
    {
        return preg_match('#^api/staff/bookings/[^/]+/messages$#', $request->path()) === 1 && $request->input('type') === 'stage';
    }

    private function isProtectedPath(Request $request): bool
    {
        $path = $request->path();

        foreach (self::EXEMPT_PATHS as $pattern) {
            if (preg_match($pattern, $path)) {
                return false;
            }
        }

        foreach (self::PROTECTED_PATHS as $pattern) {
            if (preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }
}
