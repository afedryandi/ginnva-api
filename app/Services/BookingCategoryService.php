<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Satu-satunya pintu mengubah kategori booking (Penjualan, Giveaway, Maintenance; rancangan 2026-12-14).
 *
 * Aturan: hanya peran berwenang (User::canSetBookingCategory); kategori harus dikenal; tidak boleh diubah bila invoice aktifnya sudah punya
 * pembayaran; setelah booking selesai hanya akses penuh yang boleh mengubah. Perubahan tercatat di log aktivitas booking (booking_category
 * ada di logOnly).
 */
class BookingCategoryService
{
    /**
     * @throws RuntimeException berpesan Indonesia bila ditolak
     */
    public function change(Booking $booking, string $category, User $actor): Booking
    {
        if (! $actor->canSetBookingCategory()) {
            throw new RuntimeException('Akun ini tidak bisa mengubah kategori booking.');
        }

        if (! array_key_exists($category, Booking::CATEGORIES)) {
            throw new RuntimeException('Kategori booking tidak dikenal.');
        }

        return DB::transaction(function () use ($booking, $category, $actor) {
            $locked = Booking::withoutGlobalScopes()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->booking_category === $category) {
                return $locked;
            }

            if ($locked->status === 'completed' && ! $actor->isFullAccess()) {
                throw new RuntimeException('Booking sudah selesai: kategorinya hanya bisa diubah akses penuh.');
            }

            $invoiceIds = Invoice::withoutGlobalScopes()->where('booking_id', $locked->id)->where('status', '!=', 'void')->pluck('id');
            if ($invoiceIds->isNotEmpty() && InvoicePayment::query()->whereIn('invoice_id', $invoiceIds)->exists()) {
                throw new RuntimeException('Invoice booking ini sudah punya pembayaran: kategori tidak bisa diubah.');
            }

            // Invoice yang sudah terbit dengan harga tidak boleh tiba-tiba berlabel FREE: void dulu atau kosongkan harganya.
            if ($category !== Booking::CATEGORY_PENJUALAN
                && Invoice::withoutGlobalScopes()->where('booking_id', $locked->id)->whereIn('status', ['unpaid', 'paid'])->where('total', '>', 0)->exists()) {
                throw new RuntimeException('Invoice booking ini sudah terbit dengan harga: void invoice itu dulu sebelum mengubah kategori ke ' . Booking::CATEGORIES[$category] . '.');
            }

            $locked->update(['booking_category' => $category]);

            return $locked->refresh();
        });
    }
}
