<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Invoice;
use Illuminate\Http\Request;

/**
 * Status invoice sebuah booking di aplikasi staf, HANYA baca (Fase 3 rombakan alur, 2026-11-28): invoice dikelola di panel admin oleh spv finance
 * dan akses penuh (harga dihitung di Accurate 5 dan diisi manual di panel). Aplikasi hanya perlu tahu apa yang menahan booking: invoice belum
 * ada, masih draf, terbit, atau lunas. Angka tagihan hanya diperlihatkan ke yang boleh mengelola invoice.
 */
class InvoiceController extends Controller
{
    /** GET /api/staff/bookings/{id}/invoice */
    public function forBooking(Request $request, int $id)
    {
        $user = $request->user('api');

        abort_if(! $user || $user->hasRole('partner'), 403, 'Akun ini tidak punya akses.');
        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        // Booking dibaca lewat cakupan toko biasa (staf toko lain mendapat 404).
        $booking = Booking::with('installers:id')->findOrFail($id);

        if ($user->hasRole('installer')) {
            abort_unless($booking->installers->contains('id', $user->id), 403, 'Booking ini tidak ditugaskan ke akun ini.');
        }

        $invoice = Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->where('status', '!=', 'void')->orderByDesc('id')->first();

        $data = ['exists' => $invoice !== null, 'status' => $invoice?->status, 'status_label' => $invoice ? (Invoice::STATUS_LABELS[$invoice->status] ?? $invoice->status) : 'Belum ada'];

        if ($invoice && $user->canManageInvoices()) {
            $data += ['invoice_number' => $invoice->invoice_number, 'total' => (float) $invoice->total, 'amount_paid' => (float) $invoice->amount_paid, 'remaining' => $invoice->remainingAmount()];
        }

        return response()->json(['success' => true, 'data' => $data]);
    }
}
