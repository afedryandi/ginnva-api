<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Atur lama pengerjaan booking setelah SPK (keputusan pemilik 2026-11-27): lama PPF/Kaca Film baru diketahui sesudah kondisi kendaraan
 * diperiksa, jadi angka saat booking hanyalah perkiraan awal. Siapa pun yang memegang SPK (installer, staf toko, akses penuh) boleh
 * mengubahnya tanpa membuka kunci data inti booking. Satu tempat untuk aturannya, dipakai panel (SpkResource) dan API staf.
 *
 * Pelanggan tidak melihat angka hari sebelum SPK menetapkannya (kolom duration_set_at, keputusan 2026-12-01). Penetapan pertama dan perubahan sesudahnya
 * dikabarkan lewat BookingObserver (push), termasuk perubahan dari form Ubah di panel.
 */
class BookingDurationService
{
    public const MAX_DAYS = 14;

    /**
     * @throws RuntimeException pesan siap tampil ke pengguna.
     */
    public function change(Booking $booking, int $days, ?string $reason = null): Booking
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new RuntimeException('Lama pengerjaan harus antara 1 dan ' . self::MAX_DAYS . ' hari kerja.');
        }

        return DB::transaction(function () use ($booking, $days, $reason) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if (! in_array($locked->status, ['pending', 'confirmed'], true)) {
                throw new RuntimeException("Booking berstatus \"{$locked->status}\" tidak bisa diubah lama pengerjaannya.");
            }

            // Layanan ringan (Detailing, Premium Wash) berharga dan berdurasi tetap: tidak ikut aturan ini.
            if ($locked->isLightOnly()) {
                throw new RuntimeException('Lama pengerjaan hanya bisa diatur untuk PPF dan Kaca Film.');
            }

            // Angka yang sama boleh ditetapkan sekali: itulah cara SPK menyatakan perkiraan awal sudah benar, dan pelanggan baru dikabari saat itu.
            if ((int) $locked->duration_days === $days && $locked->duration_set_at !== null) {
                throw new RuntimeException('Lama pengerjaan sama dengan yang sekarang.');
            }

            // Memperpanjang menggeser hari terakhir ke hari yang mungkin sudah penuh: dicek ulang dengan lock toko (booking ini
            // dikecualikan dari hitungan). Memperpendek selalu aman. Booking pending belum memakai slot, jadi tidak dicek.
            if ($locked->status === 'confirmed' && $days > (int) $locked->duration_days) {
                \App\Models\Store::whereKey($locked->store_id)->lockForUpdate()->first();
                $plan = app(BookingDurationExtensionService::class)->plan($locked, $days);

                // Hari tambahan yang penuh dilewati (pekerjaan menunggu); itu butuh persetujuan store manager (BookingDurationExtensionService).
                if ($plan['paused'] !== []) {
                    throw new DurationNeedsApproval('Kapasitas toko penuh di tanggal: ' . implode(', ', $plan['paused']) . '. Hari itu dilewati dan pekerjaan selesai sekitar ' . $plan['end']->toDateString() . '; perpanjangan ini butuh persetujuan store manager.');
                }
            }

            // Memperpendek: hari yang dilewati sesudah hari terakhir yang baru tidak berlaku lagi.
            if ($days < (int) $locked->duration_days && ! empty($locked->paused_dates)) {
                $end = Booking::nthWorkingDay(\App\Models\Store::find($locked->store_id), $locked->preferred_date->copy(), $days, $locked->pausedDateList());
                $locked->paused_dates = array_values(array_filter($locked->pausedDateList(), fn (string $d) => $d <= $end->toDateString())) ?: null;
            }

            $locked->rescheduleReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            $locked->forceFill(['duration_days' => $days, 'duration_set_at' => $locked->duration_set_at ?? now()])->save();

            return $locked->fresh();
        });
    }
}
