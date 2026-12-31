<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\MaterialMemo;
use App\Models\SharedMaterialCycle;
use App\Models\User;
use App\Services\SharedMaterialCycleService;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Booking yang dilayani kemasan bahan pakai bersama, diatur admin langsung dari memo (keputusan pemilik 2026-12-19; sebelumnya dicentang di SPK).
 * Satu memo = satu atau beberapa kemasan (siklus); tiap kemasan melayani beberapa booking dan biayanya dibagi saat kemasan habis.
 */
class MemoSharedCycleController extends Controller
{
    private function memo(Request $request, int $id): ?MaterialMemo
    {
        $user = $request->user('api');
        $memo = MaterialMemo::withoutGlobalScopes()->find($id);

        if (! $memo || ! $user) {
            return null;
        }

        $allowed = $user->isFullAccess()
            || ((int) $memo->created_by === (int) $user->id)
            || ($user->hasMaterialAccess() && ($user->store_id === null || (int) $user->store_id === (int) $memo->store_id));

        return $allowed ? $memo : null;
    }

    /** Booking tujuan isian memo, bila akun ini boleh mencatat memo di tokonya. Null = tidak boleh. */
    private function bookingForMemo(Request $request): ?Booking
    {
        $user = $request->user('api');
        // Memo dari SPK mengirim spk_id: bookingnya diambil dari SPK.
        $bookingId = (int) $request->input('booking_id') ?: (int) \App\Models\Spk::withoutGlobalScopes()->whereKey((int) $request->input('spk_id'))->value('booking_id');
        $booking = $bookingId ? Booking::withoutGlobalScopes()->find($bookingId) : null;

        if (! $user || ! $booking || $booking->status === 'cancelled') {
            return null;
        }

        $allowed = $user->isFullAccess()
            || (($user->canRequestMemo() || $user->hasMaterialAccess()) && ($user->store_id === null || (int) $user->store_id === (int) $booking->store_id));

        return $allowed ? $booking : null;
    }

    /** Toko memo yang belum punya booking. Akun bertoko selalu tokonya sendiri. */
    private function storeForMemo(Request $request): ?int
    {
        $user = $request->user('api');

        if (! $user || $request->filled('booking_id') || $request->filled('spk_id') || ! ($user->isFullAccess() || $user->canRequestMemo() || $user->hasMaterialAccess())) {
            return null;
        }

        return (int) ($user->isFullAccess() || $user->store_id === null ? $request->input('store_id') : $user->store_id) ?: null;
    }

    private function openPackShape(?SharedMaterialCycle $cycle): ?array
    {
        return $cycle ? ['opened_at' => $cycle->opened_at?->toIso8601String(), 'booking_count' => $cycle->bookingCount()] : null;
    }

    /** GET /api/staff/shared-materials/{materialId}/open-pack?booking_id=|spk_id=|store_id= : kemasan yang masih terbuka di toko tujuan memo. */
    public function openPack(Request $request, int $materialId, SharedMaterialCycleService $service)
    {
        $booking = $this->bookingForMemo($request);

        $storeId = $booking ? (int) $booking->store_id : $this->storeForMemo($request);

        if (! $storeId) {
            return response()->json(['success' => false, 'message' => 'Booking tidak bisa dipakai akun ini.'], 403);
        }

        return response()->json(['success' => true, 'data' => ['open_pack' => $this->openPackShape($service->openCycle($materialId, $storeId))]]);
    }

    private function cycles(MaterialMemo $memo)
    {
        return SharedMaterialCycle::with('material:id,name,unit')->whereIn('material_memo_item_id', $memo->items()->select('id'))->orderBy('id')->get();
    }

    private function shape(SharedMaterialCycle $cycle): array
    {
        return [
            'id' => $cycle->id,
            'material' => $cycle->material?->name,
            'is_open' => $cycle->isOpen(),
            'bookings' => $cycle->bookings()->select('bookings.id', 'bookings.booking_number', 'bookings.customer_name', 'bookings.vehicle_plate')->orderBy('bookings.id')->get()
                ->map(fn ($b) => ['id' => $b->id, 'booking_number' => $b->booking_number, 'customer_name' => $b->customer_name, 'vehicle_plate' => $b->vehicle_plate])->all(),
        ];
    }

    /** GET /api/staff/memos/{id}/shared-cycles */
    public function show(Request $request, int $id)
    {
        $memo = $this->memo($request, $id);

        if (! $memo) {
            return response()->json(['success' => false, 'message' => 'Memo tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->cycles($memo)->map(fn ($c) => $this->shape($c))->values()]);
    }

    /** GET /api/staff/memos/{id}/shared-cycles/booking-options?search= : booking di toko memo yang bisa dilayani kemasan. */
    public function options(Request $request, int $id)
    {
        $memo = $this->memo($request, $id);

        if (! $memo) {
            return response()->json(['success' => false, 'message' => 'Memo tidak ditemukan.'], 404);
        }

        $search = trim((string) $request->query('search', ''));

        $rows = Booking::withoutGlobalScopes()->where('store_id', $memo->store_id)->whereIn('status', ['confirmed', 'completed'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('booking_number', 'like', "%{$search}%")->orWhere('customer_name', 'like', "%{$search}%")->orWhere('vehicle_plate', 'like', "%{$search}%")))
            ->orderByDesc('id')->limit(20)->get(['id', 'booking_number', 'customer_name', 'vehicle_plate']);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** PUT /api/staff/memos/{id}/shared-cycles/{cycleId}/bookings  body: booking_ids */
    public function update(Request $request, int $id, int $cycleId, SharedMaterialCycleService $service)
    {
        $data = $request->validate(['booking_ids' => 'present|array|max:100', 'booking_ids.*' => 'integer']);
        $memo = $this->memo($request, $id);
        $cycle = $memo ? $this->cycles($memo)->firstWhere('id', $cycleId) : null;

        if (! $cycle) {
            return response()->json(['success' => false, 'message' => 'Kemasan tidak ditemukan pada memo ini.'], 404);
        }

        /** @var User $user */
        $user = $request->user('api');

        try {
            $service->syncBookings($cycle, array_map('intval', $data['booking_ids']), $user);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Booking yang dilayani disimpan.', 'data' => $this->shape($cycle->fresh('material'))]);
    }
}
