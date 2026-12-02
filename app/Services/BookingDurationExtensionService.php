<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingDurationExtension;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Perpanjangan pengerjaan yang melewati hari penuh (keputusan pemilik 2026-11-28): lama sebenarnya baru diketahui di SPK; bila hari tambahannya sudah penuh,
 * sistem melewati hari itu (pekerjaan menunggu, mobil tetap di toko, hari itu tidak memakai kapasitas booking ini) dan menghitung tanggal selesai baru.
 * Installer mengusulkan, store manager (atau akses penuh) menyetujui; store manager dan akses penuh yang memperpanjang sendiri langsung berlaku dan tercatat.
 * Tanpa batas jumlah hari yang dilewati. Saat disetujui, hitungannya diulang di bawah kunci toko dan booking: bila kapasitas sudah berubah, usulan kedaluwarsa.
 */
class BookingDurationExtensionService
{
    /**
     * Hitung hari tambahan untuk lama baru: dari hari sesudah hari terakhir saat ini, hari buka yang masih ada kapasitas diambil, hari penuh dilewati.
     * Dipanggil di dalam transaksi dengan toko terkunci.
     *
     * @return array{end: \Illuminate\Support\Carbon, paused: list<string>, taken: list<string>}
     */
    public function plan(Booking $booking, int $toDays): array
    {
        $store = Store::find($booking->store_id);
        $paused = $booking->pausedDateList();
        $currentDays = (int) ($booking->duration_days ?? $booking->effective_duration_days);
        $extra = $toDays - $currentDays;

        $day = Booking::nthWorkingDay($store, $booking->preferred_date->copy(), $currentDays, $paused)->addDay();
        $newPaused = [];
        $taken = [];

        for ($i = 0; $i < 120 && count($taken) < $extra; $i++, $day->addDay()) {
            $key = $day->toDateString();

            if ($store?->isClosedOn($day) || in_array($key, $paused, true)) {
                continue;
            }

            $full = Booking::confirmedOverlapCount((int) $booking->store_id, $day, $booking->id) >= Booking::capacityForDate((int) $booking->store_id, $day);

            if ($full) {
                $newPaused[] = $key;
            } else {
                $taken[] = $key;
            }
        }

        if (count($taken) < $extra) {
            throw new RuntimeException('Tidak ada hari dengan kapasitas dalam 120 hari ke depan. Atur Kalender Kapasitas dulu.');
        }

        return ['end' => \Illuminate\Support\Carbon::parse(end($taken)), 'paused' => $newPaused, 'taken' => $taken];
    }

    public function canDecide(User $by, BookingDurationExtension $request): bool
    {
        if ((int) $request->requested_by === (int) $by->id) {
            return false;
        }

        return $by->isFullAccess() || ($by->hasRole('store_manager') && (int) $by->store_id === (int) $request->store_id);
    }

    /** Store manager toko itu dan akses penuh boleh memperpanjang langsung (mereka juga pihak yang menyetujui). */
    public function canApplyDirectly(User $by, Booking $booking): bool
    {
        return $by->isFullAccess() || ($by->hasRole('store_manager') && (int) $by->store_id === (int) $booking->store_id);
    }

    /**
     * Memperpanjang melewati hari penuh: langsung berlaku bila yang melakukannya store manager atau akses penuh, selain itu menjadi usulan.
     *
     * @return array{status: 'applied'|'proposed', request: BookingDurationExtension}
     */
    public function extend(Booking $booking, int $toDays, User $by, ?string $reason = null): array
    {
        $result = DB::transaction(function () use ($booking, $toDays, $by, $reason) {
            Store::whereKey($booking->store_id)->lockForUpdate()->first();
            $locked = Booking::withoutGlobalScopes()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'confirmed') {
                throw new RuntimeException('Perpanjangan hanya untuk booking yang sedang dikerjakan.');
            }

            if ($locked->isLightOnly()) {
                throw new RuntimeException('Lama pengerjaan hanya bisa diatur untuk PPF dan Kaca Film.');
            }

            $current = (int) ($locked->duration_days ?? $locked->effective_duration_days);

            if ($toDays <= $current || $toDays > BookingDurationService::MAX_DAYS) {
                throw new RuntimeException('Lama baru harus lebih dari lama sekarang dan paling lama ' . BookingDurationService::MAX_DAYS . ' hari kerja.');
            }

            if (BookingDurationExtension::where('booking_id', $locked->id)->where('status', BookingDurationExtension::STATUS_PENDING)->exists()) {
                throw new RuntimeException('Sudah ada usulan perpanjangan yang menunggu persetujuan untuk booking ini.');
            }

            $plan = $this->plan($locked, $toDays);

            $request = BookingDurationExtension::create([
                'booking_id' => $locked->id,
                'store_id' => $locked->store_id,
                'requested_by' => $by->id,
                'from_days' => $current,
                'to_days' => $toDays,
                'paused_dates' => $plan['paused'],
                'proposed_end_date' => $plan['end']->toDateString(),
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'status' => BookingDurationExtension::STATUS_PENDING,
            ]);

            if ($this->canApplyDirectly($by, $locked)) {
                $this->apply($request, $locked, $by, 'Diperpanjang langsung oleh ' . $by->name);

                return ['status' => 'applied', 'request' => $request->fresh()];
            }

            return ['status' => 'proposed', 'request' => $request];
        });

        if ($result['status'] === 'proposed') {
            $this->notifyApprovers($result['request']);
        }

        return $result;
    }

    public function approve(BookingDurationExtension $request, User $by): BookingDurationExtension
    {
        // Usulan kedaluwarsa dicatat dulu (transaksi selesai), baru galatnya dilempar; melempar di dalam transaksi akan membatalkan catatannya.
        $outcome = DB::transaction(function () use ($request, $by) {
            Store::whereKey($request->store_id)->lockForUpdate()->first();
            $locked = BookingDurationExtension::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== BookingDurationExtension::STATUS_PENDING) {
                throw new RuntimeException('Usulan ini sudah diputuskan.');
            }

            if (! $this->canDecide($by, $locked)) {
                throw new RuntimeException('Hanya store manager toko ini yang boleh menyetujui, dan bukan untuk usulannya sendiri.');
            }

            $booking = Booking::withoutGlobalScopes()->whereKey($locked->booking_id)->lockForUpdate()->firstOrFail();

            if ($booking->status !== 'confirmed' || (int) ($booking->duration_days ?? $booking->effective_duration_days) !== (int) $locked->from_days) {
                $locked->update(['status' => BookingDurationExtension::STATUS_STALE, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => 'Booking berubah sebelum usulan diputuskan.']);

                return 'Booking sudah berubah sejak diusulkan. Minta installer mengusulkan ulang.';
            }

            $plan = $this->plan($booking, (int) $locked->to_days);

            if ($plan['end']->toDateString() !== $locked->proposed_end_date->toDateString() || $plan['paused'] !== array_values((array) $locked->paused_dates)) {
                $locked->update(['status' => BookingDurationExtension::STATUS_STALE, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => 'Kapasitas berubah sebelum usulan diputuskan.']);

                return 'Kapasitas toko berubah sejak diusulkan (tanggal selesai baru: ' . $plan['end']->toDateString() . '). Minta installer mengusulkan ulang.';
            }

            $this->apply($locked, $booking, $by, null);

            return $locked->fresh();
        });

        if (is_string($outcome)) {
            throw new RuntimeException($outcome);
        }

        return $outcome;
    }

    public function reject(BookingDurationExtension $request, User $by, string $reason): BookingDurationExtension
    {
        return DB::transaction(function () use ($request, $by, $reason) {
            $locked = BookingDurationExtension::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== BookingDurationExtension::STATUS_PENDING || ! $this->canDecide($by, $locked)) {
                throw new RuntimeException('Usulan ini tidak bisa ditolak sekarang.');
            }

            if (trim($reason) === '') {
                throw new RuntimeException('Alasan penolakan wajib diisi.');
            }

            $locked->update(['status' => BookingDurationExtension::STATUS_REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => trim($reason)]);
            $this->notifyRequester($locked, 'Usulan perpanjangan ditolak', "Booking #{$locked->booking_id}: {$locked->decision_note}");

            return $locked;
        });
    }

    public function cancel(BookingDurationExtension $request, User $by): BookingDurationExtension
    {
        return DB::transaction(function () use ($request, $by) {
            $locked = BookingDurationExtension::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== BookingDurationExtension::STATUS_PENDING || (int) $locked->requested_by !== (int) $by->id) {
                throw new RuntimeException('Hanya pengusul yang bisa membatalkan, dan hanya selama belum diputuskan.');
            }

            $locked->update(['status' => BookingDurationExtension::STATUS_CANCELLED, 'decided_by' => $by->id, 'decided_at' => now()]);

            return $locked;
        });
    }

    /** Menerapkan usulan ke booking: lama baru dan hari yang dilewati. Booking dan toko sudah terkunci oleh pemanggil. */
    private function apply(BookingDurationExtension $request, Booking $booking, User $by, ?string $note): void
    {
        $booking->rescheduleReason = $request->reason;
        $booking->forceFill([
            'duration_days' => $request->to_days,
            'duration_set_at' => $booking->duration_set_at ?? now(),
            'paused_dates' => array_values(array_unique(array_merge($booking->pausedDateList(), (array) $request->paused_dates))),
        ])->save();

        $request->update(['status' => BookingDurationExtension::STATUS_APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

        activity('booking')->performedOn($booking)->causedBy($by)->log(
            'Perpanjangan pengerjaan ' . $request->from_days . ' menjadi ' . $request->to_days . ' hari kerja, selesai ' . $request->proposed_end_date->toDateString()
            . (! empty($request->paused_dates) ? ' (hari penuh dilewati: ' . implode(', ', $request->paused_dates) . ')' : '')
        );

        DB::afterCommit(fn () => $this->notifyRequester($request->fresh(), 'Perpanjangan disetujui', "Booking #{$request->booking_id} selesai sekitar {$request->proposed_end_date->toDateString()}."));
    }

    private function notifyApprovers(BookingDurationExtension $request): void
    {
        try {
            $ids = User::where('is_active', true)->where('store_id', $request->store_id)->role('store_manager')->pluck('id');
            app(StaffNotifier::class)->toUsers($ids, 'Usulan perpanjangan pengerjaan', "Booking #{$request->booking_id}: {$request->from_days} menjadi {$request->to_days} hari, selesai {$request->proposed_end_date->toDateString()}.", ['type' => 'duration_extension', 'id' => $request->id]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyRequester(BookingDurationExtension $request, string $title, string $body): void
    {
        try {
            app(StaffNotifier::class)->toUsers([$request->requested_by], $title, $body, ['type' => 'duration_extension', 'id' => $request->id]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
