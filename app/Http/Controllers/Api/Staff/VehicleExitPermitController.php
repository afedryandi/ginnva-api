<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\VehicleExitPermit;
use App\Services\VehicleExitCodeDelivery;
use App\Services\VehicleExitPermitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Surat izin keluar kendaraan (rancangan 2026-12-15).
 *
 *  GET  /api/staff/bookings/{id}/exit-permit          surat terakhir yang berlaku + hak akun ini
 *  POST /api/staff/bookings/{id}/exit-permit          terbitkan (kasir/admin); kode dikirim ke pemilik
 *  POST /api/staff/bookings/{id}/exit-permit/void     batalkan
 *  POST /api/staff/bookings/{id}/exit-permit/verify   penjaga memasukkan kode dari pengambil
 *
 * Kode TIDAK pernah ada di respons, kecuali tautan WhatsApp manual untuk kasir bila pemilik tidak punya email maupun akun aplikasi.
 */
class VehicleExitPermitController extends Controller
{
    /** Daftar surat yang masih berlaku di toko penjaga (akses penuh: semua toko), supaya penjaga memilih mobil tanpa membuka halaman booking. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user('api');
        abort_unless($user->canVerifyAnyExitPermit(), 403, 'Akun ini tidak boleh memeriksa surat izin keluar.');

        $permits = VehicleExitPermit::active()
            ->with(['booking' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'store_id', 'booking_number', 'vehicle_plate', 'vehicle_brand', 'vehicle_model')])
            ->when(! $user->isFullAccess(), fn ($q) => $q->whereHas('booking', fn ($b) => $b->withoutGlobalScopes()->where('store_id', $user->store_id)))
            ->orderBy('expires_at')
            ->get();

        return response()->json(['success' => true, 'data' => $permits->map(fn (VehicleExitPermit $p) => [
            'booking_id' => $p->booking_id,
            'permit_number' => $p->permit_number,
            'vehicle_plate' => $p->booking?->vehicle_plate,
            'vehicle_name' => trim(($p->booking?->vehicle_brand ?? '') . ' ' . ($p->booking?->vehicle_model ?? '')) ?: null,
            'pickup_name' => $p->pickup_name,
            'pickup_relation_label' => $p->relationLabel(),
            'expires_at' => $p->expires_at?->toIso8601String(),
        ])->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $request->user('api');
        $booking = Booking::findOrFail($id);
        $canIssue = $user->canIssueExitPermit($booking);
        $canVerify = $user->canVerifyExitPermit($booking);

        abort_unless($canIssue || $canVerify, 403, 'Akun ini tidak punya akses ke surat izin keluar booking ini.');

        $permit = VehicleExitPermit::where('booking_id', $booking->id)->whereNull('voided_at')->latest('id')->first();

        return response()->json(['success' => true, 'data' => [
            'permit' => $permit ? $this->transform($permit) : null,
            'can_issue' => $canIssue,
            'can_verify' => $canVerify,
            'booking_ready' => $booking->isReadyForExit(),
            'vehicle_plate' => $booking->vehicle_plate,
        ]]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $user = $request->user('api');
        $booking = Booking::findOrFail($id);
        abort_unless($user->canIssueExitPermit($booking), 403, 'Akun ini tidak boleh menerbitkan surat izin keluar untuk booking ini.');

        $data = $request->validate([
            'pickup_name' => 'required|string|max:120',
            'pickup_relation' => ['required', Rule::in(array_keys(VehicleExitPermit::RELATIONS))],
        ]);

        try {
            $issued = app(VehicleExitPermitService::class)->issue($booking, $user, $data['pickup_name'], $data['pickup_relation']);
        } catch (RuntimeException $e) {
            return $this->fail($e);
        }

        $delivery = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        return response()->json([
            'success' => true,
            'message' => match (true) {
                $delivery['channels'] !== [] && $delivery['whatsapp_url'] !== null => 'Surat diterbitkan. Kode sudah dikirim ke pemilik mobil. Kirim juga lewat WhatsApp supaya cepat sampai.',
                $delivery['channels'] !== [] => 'Surat diterbitkan. Kode sudah dikirim ke pemilik mobil.',
                default => 'Surat diterbitkan. Kirim kode ke pemilik lewat WhatsApp.',
            },
            'data' => ['permit' => $this->transform($issued['permit']), 'channels' => $delivery['channels'], 'whatsapp_url' => $delivery['whatsapp_url']],
        ], 201);
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $user = $request->user('api');
        $booking = Booking::findOrFail($id);
        abort_unless($user->canIssueExitPermit($booking), 403, 'Akun ini tidak boleh membatalkan surat izin keluar untuk booking ini.');

        $permit = VehicleExitPermit::where('booking_id', $booking->id)->whereNull('voided_at')->latest('id')->first();
        abort_unless($permit, 404, 'Booking ini belum punya surat izin keluar yang berlaku.');

        try {
            $permit = app(VehicleExitPermitService::class)->void($permit, $user);
        } catch (RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'message' => 'Surat dibatalkan.', 'data' => ['permit' => $this->transform($permit)]]);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        $user = $request->user('api');
        $booking = Booking::findOrFail($id);
        abort_unless($user->canVerifyExitPermit($booking), 403, 'Akun ini tidak boleh memverifikasi surat izin keluar untuk booking ini.');

        $data = $request->validate(['code' => 'required|string|max:20']);

        try {
            $permit = app(VehicleExitPermitService::class)->verify($booking, $user, $data['code']);
        } catch (RuntimeException $e) {
            return $this->fail($e);
        }

        return response()->json(['success' => true, 'message' => 'Kode cocok. Mobil boleh keluar.', 'data' => ['permit' => $this->transform($permit)]]);
    }

    private function fail(RuntimeException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    }

    private function transform(VehicleExitPermit $permit): array
    {
        $permit->loadMissing('issuer:id,name', 'usedBy:id,name');

        return [
            'permit_number' => $permit->permit_number,
            'status' => $permit->status(),
            'pickup_name' => $permit->pickup_name,
            'pickup_relation' => $permit->pickup_relation,
            'pickup_relation_label' => $permit->relationLabel(),
            'expires_at' => $permit->expires_at?->toIso8601String(),
            'issued_by' => $permit->issuer?->name,
            'issued_at' => $permit->created_at?->toIso8601String(),
            'used_at' => $permit->used_at?->toIso8601String(),
            'used_by' => $permit->usedBy?->name,
            'pdf_url' => $permit->pdfUrl(),
        ];
    }
}
