<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\User;
use App\Services\StaffNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Checklist Selesai di aplikasi staf (Fase 4 rombakan alur, 2026-11-29): memperlihatkan apa yang menahan sebuah booking baru dari Selesai (SPK keluar,
 * memo ditutup, invoice terbit) dan mencatat pengecualian "serah terima dulu, bayar menyusul" oleh store manager.
 */
class BookingCompletionController extends Controller
{
    private function find(Request $request, int $id): Booking
    {
        $user = $request->user('api');

        abort_if(! $user || $user->hasRole('partner'), 403, 'Akun ini tidak punya akses.');
        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        // Booking dibaca lewat cakupan toko biasa (staf toko lain mendapat 404).
        $booking = Booking::with('installers:id')->findOrFail($id);

        if ($user->hasRole('installer')) {
            abort_unless($booking->installers->contains('id', $user->id), 403, 'Booking ini tidak ditugaskan ke akun ini.');
        }

        return $booking;
    }

    private function canRecordHandover(User $user, Booking $booking): bool
    {
        return $user->isFullAccess() || ($user->hasRole('store_manager') && (int) $user->store_id === (int) $booking->store_id);
    }

    /** @return array<string, mixed> */
    private function present(Booking $booking, User $user): array
    {
        $checklist = $booking->completionChecklist();
        $missing = collect($checklist)->filter(fn ($item) => $item['applicable'] && ! $item['done']);

        return [
            'applies' => $booking->completionChecklistApplies(),
            'items' => collect($checklist)->map(fn ($item) => ['key' => $item['key'], 'label' => $item['label'], 'done' => $item['done'], 'detail' => $item['detail']])->values(),
            'awaiting_invoice' => $booking->awaiting_invoice_at !== null,
            'awaiting_invoice_reason' => $booking->awaiting_invoice_reason,
            // Pengecualian hanya bila satu-satunya yang menahan adalah invoice, dan belum dicatat.
            'can_record_handover_without_invoice' => $booking->status === 'confirmed'
                && $booking->completionChecklistApplies()
                && $booking->awaiting_invoice_at === null
                && $missing->count() > 0
                && $missing->every(fn ($item) => $item['key'] === 'invoice')
                && $this->canRecordHandover($user, $booking),
        ];
    }

    /** GET /api/staff/bookings/{id}/completion-checklist */
    public function show(Request $request, int $id)
    {
        $booking = $this->find($request, $id);

        return response()->json(['success' => true, 'data' => $this->present($booking, $request->user('api'))]);
    }

    /**
     * POST /api/staff/bookings/{id}/handover-without-invoice (reason wajib)
     * Store manager (atau akses penuh) mencatat serah terima saat invoice belum terbit. Booking menunggu invoice; spv finance diberi tahu.
     */
    public function handoverWithoutInvoice(Request $request, int $id)
    {
        $request->validate(['reason' => 'required|string|min:5|max:500']);

        $user = $request->user('api');
        $booking = $this->find($request, $id);

        if (! $this->canRecordHandover($user, $booking)) {
            return response()->json(['success' => false, 'message' => 'Hanya store manager toko ini yang boleh mencatat serah terima tanpa invoice.'], 403);
        }

        $result = DB::transaction(function () use ($booking, $user, $request) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'confirmed') {
                return 'Serah terima hanya bisa dicatat selama booking dikerjakan.';
            }

            if (! $locked->completionChecklistApplies()) {
                return 'Aturan ini hanya untuk booking baru.';
            }

            if (\App\Services\InvoiceSaleSync::sourceInvoice($locked->id)) {
                return 'Invoice sudah terbit; tidak perlu pengecualian.';
            }

            if ($locked->awaiting_invoice_at !== null) {
                return 'Booking ini sudah tercatat menunggu invoice.';
            }

            $locked->forceFill([
                'awaiting_invoice_at' => now(),
                'awaiting_invoice_reason' => trim((string) $request->input('reason')),
                'awaiting_invoice_by' => $user->id,
            ])->saveQuietly();

            activity('booking')->performedOn($locked)->causedBy($user)->log('Serah terima dicatat sebelum invoice terbit (menunggu invoice): ' . trim((string) $request->input('reason')));

            return null;
        });

        if ($result !== null) {
            return response()->json(['success' => false, 'message' => $result], 422);
        }

        try {
            $financeIds = User::where('is_active', true)->role('spv_finance')->pluck('id');
            app(StaffNotifier::class)->toUsers($financeIds, 'Terbitkan invoice: unit sudah diserahkan', "Booking {$booking->booking_number} diserahkan sebelum invoice terbit. Mohon diterbitkan.", ['type' => 'invoice_ready', 'booking_id' => $booking->id]);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['success' => true, 'message' => 'Serah terima dicatat. Booking menunggu invoice.', 'data' => $this->present($booking->fresh(), $user)]);
    }
}
