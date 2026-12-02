<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\BookingDurationExtension;
use App\Models\User;
use App\Services\BookingDurationExtensionService;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Usulan perpanjangan pengerjaan yang melewati hari penuh (keputusan pemilik 2026-11-28): installer mengusulkan, store manager menyetujui.
 * Daftar dan keputusan di aplikasi staf; usulan dibuat lewat PUT /api/staff/spks/{id}/duration.
 */
class BookingDurationExtensionController extends Controller
{
    public function __construct(private readonly BookingDurationExtensionService $service)
    {
    }

    private function denies(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $user = $request->user('api');

        if (! $user || $user->hasRole('partner') || ! ($user->isFullAccess() || $user->hasAnyRole(['installer', 'installer_leader', 'store_manager']))) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke usulan perpanjangan.'], 403);
        }

        return null;
    }

    private function scoped(Request $request)
    {
        $user = $request->user('api');
        $query = BookingDurationExtension::query()->with(['booking' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'booking_number', 'customer_name', 'preferred_date'), 'requester:id,name']);

        if (! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);

            if ($user->hasRole('installer') && ! $user->hasAnyRole(['installer_leader', 'store_manager'])) {
                $query->where('requested_by', $user->id);
            }
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function present(BookingDurationExtension $e, User $viewer): array
    {
        return [
            'id' => $e->id,
            'booking_id' => $e->booking_id,
            'booking_number' => $e->booking?->booking_number,
            'customer_name' => $e->booking?->customer_name,
            'from_days' => $e->from_days,
            'to_days' => $e->to_days,
            'paused_dates' => (array) $e->paused_dates,
            'proposed_end_date' => $e->proposed_end_date?->toDateString(),
            'reason' => $e->reason,
            'requested_by' => $e->requester?->name,
            'status' => $e->status,
            'decision_note' => $e->decision_note,
            'can_decide' => $e->status === BookingDurationExtension::STATUS_PENDING && $this->service->canDecide($viewer, $e),
            'can_cancel' => $e->status === BookingDurationExtension::STATUS_PENDING && (int) $e->requested_by === (int) $viewer->id,
        ];
    }

    /** GET /api/staff/duration-extensions?booking_id=&status= */
    public function index(Request $request)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $query = $this->scoped($request)->orderByDesc('id');

        if ($request->filled('booking_id')) {
            $query->where('booking_id', (int) $request->booking_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $user = $request->user('api');

        return response()->json(['success' => true, 'data' => $query->limit(50)->get()->map(fn ($e) => $this->present($e, $user))->values()]);
    }

    private function act(Request $request, int $id, callable $action, string $message)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $extension = $this->scoped($request)->whereKey($id)->first();

        if (! $extension) {
            return response()->json(['success' => false, 'message' => 'Usulan tidak ditemukan.'], 404);
        }

        try {
            $updated = $action($extension, $request->user('api'));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $this->present($this->scoped($request)->whereKey($updated->id)->first() ?? $updated, $request->user('api'))]);
    }

    public function approve(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($e, $u) => $this->service->approve($e, $u), 'Perpanjangan disetujui. Pelanggan diberi tahu.');
    }

    public function reject(Request $request, int $id)
    {
        $reason = (string) $request->input('reason', '');

        return $this->act($request, $id, fn ($e, $u) => $this->service->reject($e, $u, $reason), 'Usulan ditolak.');
    }

    public function cancel(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($e, $u) => $this->service->cancel($e, $u), 'Usulan dibatalkan.');
    }
}
