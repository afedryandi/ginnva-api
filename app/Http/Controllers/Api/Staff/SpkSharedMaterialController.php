<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Spk;
use App\Models\User;
use App\Services\SharedMaterialCycleService;
use Illuminate\Http\Request;

/**
 * Bahan pakai bersama (kemasan tidak dibagi, mis. tabung semprot dan clay) yang dipakai sebuah pekerjaan: installer mencentang di SPK, dan booking-nya
 * tertaut ke kemasan yang sedang dipakai di toko (permintaan pemilik 2026-11-30). Biaya dibagi saat kemasan habis; lihat SharedMaterialCycleService.
 */
class SpkSharedMaterialController extends Controller
{
    private function find(Request $request, int $id): ?Spk
    {
        $user = $request->user('api');

        if (! $user || $user->hasRole('partner') || ! $user->hasSpkAccess()) {
            abort(403, 'Akun ini tidak punya akses ke SPK.');
        }

        $spk = Spk::withoutGlobalScopes()->find($id);

        if (! $spk) {
            return null;
        }

        $allowed = $user->hasRole('installer') ? $spk->isAccessibleToInstaller($user) : ($user->isFullAccess() || (int) $spk->store_id === (int) $user->store_id);

        return $allowed ? $spk : null;
    }

    private function editable(User $user, Spk $spk): bool
    {
        $status = Booking::withoutGlobalScopes()->whereKey($spk->booking_id)->value('status');

        return $status === 'confirmed' || ($status === 'completed' && $user->isFullAccess());
    }

    /** GET /api/staff/spks/{id}/shared-materials */
    public function show(Request $request, int $id, SharedMaterialCycleService $service)
    {
        $spk = $this->find($request, $id);

        if (! $spk) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'data' => ['editable' => $this->editable($request->user('api'), $spk), 'items' => $service->forSpk($spk)]]);
    }

    /** PUT /api/staff/spks/{id}/shared-materials  body: material_ids (daftar bahan yang dipakai pekerjaan ini) */
    public function update(Request $request, int $id, SharedMaterialCycleService $service)
    {
        $data = $request->validate(['material_ids' => 'present|array|max:50', 'material_ids.*' => 'integer']);
        $spk = $this->find($request, $id);

        if (! $spk || ! $spk->booking_id) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $user = $request->user('api');

        if (! $this->editable($user, $spk)) {
            return response()->json(['success' => false, 'message' => 'Bahan bersama hanya bisa diubah selama booking dikerjakan.'], 422);
        }

        $booking = Booking::withoutGlobalScopes()->findOrFail($spk->booking_id);
        $problems = $service->mark($booking, array_map('intval', $data['material_ids']), $user);

        if ($problems !== []) {
            return response()->json(['success' => false, 'message' => implode(' ', $problems)], 422);
        }

        return response()->json(['success' => true, 'message' => 'Bahan bersama disimpan.', 'data' => ['editable' => true, 'items' => $service->forSpk($spk)]]);
    }
}
