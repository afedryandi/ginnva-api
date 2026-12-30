<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingRework;
use App\Models\Technician;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Mutu pekerjaan per installer untuk PEMBINAAN (Karyawan Fase 4, 2026-10-31): dari booking selesai pada rentang tanggal, berapa
 * pekerjaannya dan berapa yang dicatat sebagai Pekerjaan Ulang. Bukan dasar potongan gaji atau komisi. Pada booking tim, tiap
 * installer bertugas dihitung sama. Angka lulus/gagal QC dihapus 2026-12-29: QC sekarang tahap biasa tanpa hasil periksa.
 */
class InstallerQualityService
{
    /**
     * Rincian booking selesai milik satu installer pada periode itu (aturan sama dengan forPeriod()), yang perlu perhatian (ada catatan
     * pekerjaan ulang) di urutan atas.
     *
     * @return Collection<int, array{booking_id: int, booking_number: ?string, date: Carbon, reworks: list<string>, attention: bool}>
     */
    public function jobsFor(int $userId, Carbon $from, Carbon $to, ?int $storeId = null): Collection
    {
        $bookings = Booking::query()
            ->where('status', 'completed')
            ->whereDate('preferred_date', '>=', $from->toDateString())
            ->whereDate('preferred_date', '<=', $to->toDateString())
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereHas('installers', fn ($q) => $q->where('users.id', $userId))
            ->get(['id', 'booking_number', 'preferred_date']);

        if ($bookings->isEmpty()) {
            return collect();
        }

        $reworks = BookingRework::withoutGlobalScopes()->whereIn('booking_id', $bookings->pluck('id'))->orderBy('id')->get(['booking_id', 'source', 'reason'])->groupBy('booking_id');

        return $bookings->map(function (Booking $booking) use ($reworks) {
            $notes = $reworks->get($booking->id, collect())
                ->map(fn ($r) => (BookingRework::SOURCES[$r->source] ?? $r->source) . ': ' . $r->reason)->values()->all();

            return [
                'booking_id' => $booking->id,
                'booking_number' => $booking->booking_number,
                'date' => Carbon::parse($booking->preferred_date),
                'reworks' => $notes,
                'attention' => $notes !== [],
            ];
        })
            ->sortBy([['attention', 'desc'], ['date', 'desc']])
            ->values();
    }

    /**
     * @return Collection<int, array{user_id: int, name: string, store: ?string, is_active: bool, jobs: int, rework_recorded: int}>
     */
    public function forPeriod(Carbon $from, Carbon $to, ?int $storeId = null): Collection
    {
        $bookings = Booking::query()
            ->where('status', 'completed')
            ->whereDate('preferred_date', '>=', $from->toDateString())
            ->whereDate('preferred_date', '<=', $to->toDateString())
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->whereHas('installers')
            ->with('installers:id,name')
            ->get(['id', 'store_id', 'preferred_date', 'status']);

        if ($bookings->isEmpty()) {
            return collect();
        }

        // Booking dengan catatan Pekerjaan Ulang: keluhan pelanggan dan temuan internal ikut terhitung.
        $reworkBookingIds = BookingRework::withoutGlobalScopes()->whereIn('booking_id', $bookings->pluck('id'))->pluck('booking_id')->flip();

        // Hanya installer terdaftar (punya data teknisi): akun lain yang kebetulan ditugaskan di booking, mis. store manager, tidak ikut.
        // Installer nonaktif ikut bila punya pekerjaan di periode ini dan diberi penanda, supaya laporan lama tetap lengkap.
        $technicians = Technician::query()
            ->whereIn('user_id', $bookings->flatMap(fn (Booking $b) => $b->installers->pluck('id'))->unique()->all())
            ->with('store:id,name')
            ->get()
            ->keyBy('user_id');

        $rows = [];

        foreach ($bookings as $booking) {
            foreach ($booking->installers as $installer) {
                $technician = $technicians->get($installer->id);

                if (! $technician) {
                    continue;
                }

                $row = $rows[$installer->id] ?? [
                    'user_id' => $installer->id,
                    'name' => $technician->name,
                    'store' => $technician->store?->name,
                    'is_active' => $technician->status !== 'inactive',
                    'jobs' => 0, 'rework_recorded' => 0,
                ];

                $row['jobs']++;
                $row['rework_recorded'] += $reworkBookingIds->has($booking->id) ? 1 : 0;
                $rows[$installer->id] = $row;
            }
        }

        return collect($rows)
            ->sortBy('name')
            ->values();
    }
}
