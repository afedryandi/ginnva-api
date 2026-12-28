<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\User;
use App\Models\VehicleExitPermit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Surat izin keluar kendaraan (rancangan 2026-12-15): terbit, batalkan, dan verifikasi kode oleh penjaga.
 */
class VehicleExitPermitService
{
    public const VALID_HOURS = 48;

    /** @return array{permit: VehicleExitPermit, code: string} */
    public function issue(Booking $booking, User $issuer, string $pickupName, string $pickupRelation): array
    {
        if (! $issuer->canIssueExitPermit($booking)) {
            throw new RuntimeException('Akun ini tidak boleh menerbitkan surat izin keluar untuk booking ini.');
        }

        if (! array_key_exists($pickupRelation, VehicleExitPermit::RELATIONS)) {
            throw new RuntimeException('Hubungan pengambil tidak dikenal.');
        }

        if (trim($pickupName) === '') {
            throw new RuntimeException('Nama pengambil wajib diisi.');
        }

        return DB::transaction(function () use ($booking, $issuer, $pickupName, $pickupRelation) {
            $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isReadyForExit()) {
                throw new RuntimeException('Surat izin keluar hanya bisa diterbitkan setelah Quality Check lulus (Siap Diambil) atau booking selesai.');
            }

            $owner = $locked->ownerContact();

            if ($owner === null) {
                throw new RuntimeException('Akun pelanggan booking ini sudah dihapus, jadi surat izin keluar tidak bisa diterbitkan.');
            }

            if (blank($owner['email']) && blank($owner['phone'])) {
                throw new RuntimeException('Pelanggan belum punya email atau No. HP. Isi No. HP di booking dulu supaya kode izin bisa disampaikan.');
            }

            VehicleExitPermit::where('booking_id', $locked->id)->active()->get()->each(
                fn (VehicleExitPermit $old) => $old->update(['voided_at' => now(), 'voided_by_user_id' => $issuer->id])
            );

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $permit = VehicleExitPermit::create([
                'booking_id' => $locked->id,
                'permit_number' => $this->nextNumber(),
                'pickup_name' => trim($pickupName),
                'pickup_relation' => $pickupRelation,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addHours(self::VALID_HOURS),
                'issued_by_user_id' => $issuer->id,
            ]);

            return ['permit' => $permit, 'code' => $code];
        });
    }

    public function void(VehicleExitPermit $permit, User $actor): VehicleExitPermit
    {
        if (! $actor->canIssueExitPermit($permit->booking)) {
            throw new RuntimeException('Akun ini tidak boleh membatalkan surat izin keluar ini.');
        }

        return DB::transaction(function () use ($permit, $actor) {
            $locked = VehicleExitPermit::whereKey($permit->id)->lockForUpdate()->firstOrFail();

            if ($locked->used_at) {
                throw new RuntimeException('Surat ini sudah dipakai, tidak bisa dibatalkan.');
            }

            if (! $locked->voided_at) {
                $locked->update(['voided_at' => now(), 'voided_by_user_id' => $actor->id]);
            }

            return $locked;
        });
    }

    public function verify(Booking $booking, User $guard, string $code): VehicleExitPermit
    {
        if (! $guard->canVerifyExitPermit($booking)) {
            throw new RuntimeException('Akun ini tidak boleh memverifikasi surat izin keluar untuk booking ini.');
        }

        $failure = null;

        $result = DB::transaction(function () use ($booking, $guard, $code, &$failure) {
            Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $permit = VehicleExitPermit::where('booking_id', $booking->id)->whereNull('voided_at')->latest('id')->lockForUpdate()->first();

            if (! $permit) {
                $failure = 'Booking ini belum punya surat izin keluar yang berlaku. Minta kasir menerbitkan surat dulu.';

                return null;
            }

            if ((int) $permit->issued_by_user_id === (int) $guard->id) {
                $failure = 'Surat ini diterbitkan oleh akun yang sama, jadi harus diperiksa penjaga lain.';

                return null;
            }

            $failure = match ($permit->status()) {
                'used' => 'Surat ini sudah dipakai.',
                'locked' => 'Surat terkunci karena terlalu banyak kode salah. Minta kasir menerbitkan ulang.',
                'expired' => 'Surat sudah kedaluwarsa. Minta kasir menerbitkan ulang.',
                default => null,
            };

            if ($failure) {
                return null;
            }

            if (! Hash::check(trim($code), $permit->code_hash)) {
                $permit->increment('failed_attempts');
                $left = max(0, VehicleExitPermit::MAX_ATTEMPTS - $permit->failed_attempts);
                $failure = $left > 0 ? "Kode salah. Sisa {$left} kali percobaan." : 'Kode salah. Surat terkunci, minta kasir menerbitkan ulang.';

                return null;
            }

            // Kendaraan keluar = SPK ikut ditandai keluar (jam keluar + notifikasi "SPK Selesai"). Syarat roll dicek sebelum surat dipakai,
            // jadi kalau belum terpenuhi suratnya tetap berlaku dan bisa diperiksa lagi setelah roll dicatat.
            $spk = $booking->spk;

            if ($spk && $spk->checked_out_at === null) {
                try {
                    app(SpkService::class)->assertReadyToCheckOut($spk);
                } catch (RuntimeException $e) {
                    $failure = $e->getMessage();

                    return null;
                }
            }

            $permit->update(['used_at' => now(), 'used_by_user_id' => $guard->id]);

            if ($spk && $spk->checked_out_at === null) {
                $spk->update(['checked_out_at' => now()]);
            }

            return $permit;
        });

        if ($failure) {
            throw new RuntimeException($failure);
        }

        return $result;
    }

    private function nextNumber(): string
    {
        $prefix = 'SIK-' . now()->format('Ymd') . '-';
        $last = VehicleExitPermit::where('permit_number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('permit_number')->value('permit_number');
        $next = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
