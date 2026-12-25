<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Checklist Selesai di aplikasi staf (Fase 4 rombakan alur, 2026-11-29): memperlihatkan apa yang menahan sebuah booking baru dari Selesai (SPK keluar,
 * memo ditutup, invoice terbit). Pengecualian "serah terima dulu, invoice menyusul" dihapus 2026-12-22.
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

    /** @return array<string, mixed> */
    private function present(Booking $booking, User $user): array
    {
        $checklist = $booking->completionChecklist();

        return [
            'applies' => $booking->completionChecklistApplies(),
            'items' => collect($checklist)->map(fn ($item) => ['key' => $item['key'], 'label' => $item['label'], 'done' => $item['done'], 'detail' => $item['detail']])->values(),
            'awaiting_invoice' => $booking->awaiting_invoice_at !== null,
            'awaiting_invoice_reason' => $booking->awaiting_invoice_reason,
        ];
    }

    /** GET /api/staff/bookings/{id}/completion-checklist */
    public function show(Request $request, int $id)
    {
        $booking = $this->find($request, $id);

        return response()->json(['success' => true, 'data' => $this->present($booking, $request->user('api'))]);
    }
}
