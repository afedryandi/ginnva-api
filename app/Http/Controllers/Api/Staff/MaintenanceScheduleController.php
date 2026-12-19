<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\WarrantyMaintenanceSchedule;
use App\Services\MaintenanceBookingService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Maintenance PPF dari sisi staf (2026-12-18): daftar jadwal tokonya yang belum diproses dan aksi Buatkan Booking untuk pelanggan yang sudah
 * dihubungi dan setuju datang. Aturan pembuatan booking ada di MaintenanceBookingService (sama dengan jalur pelanggan dan panel).
 */
class MaintenanceScheduleController extends Controller
{
    private function denied(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $user = $request->user('api');

        if ($user->hasAnyRole(['partner', 'installer']) || ! $user->hasBookingAccess()) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak bisa membuatkan booking maintenance.'], 403);
        }

        return null;
    }

    private function open(Request $request)
    {
        $user = $request->user('api');

        return WarrantyMaintenanceSchedule::query()
            ->whereIn('status', ['pending', 'confirmation_sent'])
            ->whereHas('warranty', fn ($w) => $w->where('status', '!=', 'revoked')
                ->when(! $user->isFullAccess(), fn ($q) => $q->where('store_id', $user->store_id)));
    }

    /** GET /api/staff/maintenance-schedules: jadwal yang belum diproses (terdekat dulu). */
    public function index(Request $request)
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $rows = $this->open($request)->with('warranty:id,warranty_code,customer_name,phone_number,car_plate,car_type,store_id,maintenance_quota')
            ->orderBy('scheduled_date')->limit(200)->get()
            ->map(fn (WarrantyMaintenanceSchedule $s) => [
                'id' => $s->id,
                'sequence' => $s->sequence,
                'quota' => $s->warranty->maintenance_quota,
                'scheduled_date' => $s->scheduled_date->format('Y-m-d'),
                'valid_until' => $s->validUntil()->format('Y-m-d'),
                'status' => $s->status,
                'warranty_code' => $s->warranty->warranty_code,
                'customer_name' => $s->warranty->customer_name,
                'phone_number' => $s->warranty->phone_number,
                'car_plate' => $s->warranty->car_plate,
                'car_type' => $s->warranty->car_type,
            ])->values();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** POST /api/staff/maintenance-schedules/{id}/book  Body: {"preferred_date": "Y-m-d"}. */
    public function book(Request $request, int $id, MaintenanceBookingService $service)
    {
        if ($denied = $this->denied($request)) {
            return $denied;
        }

        $request->validate(['preferred_date' => 'required|date_format:Y-m-d']);

        $schedule = $this->open($request)->findOrFail($id);
        $result = $service->bookForStaff($schedule, Carbon::parse($request->input('preferred_date')));

        if (! $result['ok']) {
            return response()->json(['success' => false, 'message' => $result['message']], 422);
        }

        return response()->json(['success' => true, 'message' => 'Booking maintenance dibuat.', 'data' => ['booking' => $result['booking']->fresh()]], 201);
    }
}
