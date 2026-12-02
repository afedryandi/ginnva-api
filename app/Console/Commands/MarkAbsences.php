<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Jalan tiap dini hari (lihat routes/console.php) untuk HARI KEMARIN (yang
 * sudah pasti selesai penuh) — supaya hari tanpa kehadiran SELALU punya 1
 * baris Attendance, tidak dibiarkan kosong tanpa keterangan:
 * - Ada LeaveRequest disetujui yang mencakup tanggal itu -> entry_type
 *   'leave'.
 * - Tidak ada -> entry_type 'alpha' (mangkir tanpa keterangan).
 * Karyawan yang SUDAH punya baris hari itu (clock/manual/field_duty)
 * dilewati — command ini cuma mengisi yang kosong, tidak pernah menimpa.
 *
 * Karyawan yang dilewati SAMA SEKALI (tidak dibuatkan baris apa pun):
 * - is_active = false (resign/dinonaktifkan admin, lihat UserResource
 *   "Nonaktifkan") — kalau tidak dicek, mantan karyawan akan terus
 *   ditandai Alpha setiap hari selamanya walau sudah tidak bekerja.
 * - join_date > $yesterday (belum mulai kerja pada tanggal yang
 *   diproses) — kalau tidak dicek, karyawan baru bisa langsung kena
 *   Alpha untuk hari-hari sebelum tanggal mulai kerjanya.
 */
class MarkAbsences extends Command
{
    protected $signature = 'attendance:mark-absences {--date= : Tanggal (Y-m-d) yang diproses; kosong = kemarin. Dipakai untuk mengisi hari yang terlewat saat server mati}';

    protected $description = 'Buat baris Attendance otomatis (Alpha/Izin) untuk karyawan yang kemarin tidak punya catatan kehadiran sama sekali';

    public function handle(): int
    {
        $yesterday = Carbon::yesterday();

        if ($this->option('date')) {
            try {
                $yesterday = Carbon::createFromFormat('Y-m-d', (string) $this->option('date'))->startOfDay();
            } catch (\Throwable) {
                $this->error('Format tanggal harus Y-m-d, mis. 2026-11-12.');

                return self::FAILURE;
            }

            // Hari ini belum selesai: menandai Alpha sebelum hari berakhir akan salah.
            if (! $yesterday->lt(Carbon::today())) {
                $this->error('Hanya tanggal sebelum hari ini yang bisa diproses.');

                return self::FAILURE;
            }
        }

        // Dinas luar sebagian hari yang berlangsung sampai jam tutup: absen keluar yang masih kosong ditutup otomatis (karyawan tidak kembali ke toko).
        $closedByFieldDuty = app(\App\Services\FieldDutyRequestService::class)->closeCoveredRows($yesterday);

        // Dinas luar sehari penuh tanpa foto di lokasi tidak dianggap hadir: barisnya dibatalkan dulu supaya hari itu terbaca Alpha di bawah.
        $voidedFieldDuty = app(\App\Services\FieldDutyRequestService::class)->voidUnprovenDuty($yesterday);

        $alphaCount = 0;
        $leaveCount = 0;

        foreach (Store::where('is_active', true)->get() as $store) {
            if ($store->isClosedOn($yesterday)) {
                continue;
            }

            $employees = User::where('store_id', $store->id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('join_date')->orWhereDate('join_date', '<=', $yesterday))
                // Sudah lewat Hari Kerja Terakhir: tidak ada lagi Alpha.
                ->where(fn ($q) => $q->whereNull('last_work_date')->orWhereDate('last_work_date', '>=', $yesterday))
                ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'partner'))
                // Direksi tidak wajib absen, jadi tidak pernah ditandai Alpha.
                ->requiresAttendance()
                // Sebelum Mulai Wajib Absen tidak ada Alpha.
                ->attendanceStarted($yesterday)
                ->get();

            // Per karyawan, bukan per toko: karyawan yang pindah toko bisa punya baris hari itu di toko lama. Satu baris per karyawan per hari
            // dijamin unique index, jadi membuat baris kedua di toko baru menggagalkan seluruh perintah dan karyawan lain tidak terisi.
            $alreadyRecorded = Attendance::withoutGlobalScopes()
                ->where('date', $yesterday->toDateString())
                ->whereIn('user_id', $employees->pluck('id'))
                ->pluck('user_id');

            foreach ($employees as $user) {
                if ($alreadyRecorded->contains($user->id)) {
                    continue;
                }

                $onApprovedLeave = LeaveRequest::where('user_id', $user->id)
                    ->where('status', 'approved')
                    ->whereDate('start_date', '<=', $yesterday)
                    ->whereDate('end_date', '>=', $yesterday)
                    ->exists();

                Attendance::create([
                    'user_id'    => $user->id,
                    'store_id'   => $store->id,
                    'date'       => $yesterday->toDateString(),
                    'entry_type' => $onApprovedLeave ? 'leave' : 'alpha',
                ]);

                $onApprovedLeave ? $leaveCount++ : $alphaCount++;
            }
        }

        $this->info("Selesai untuk {$yesterday->translatedFormat('d F Y')}: {$alphaCount} ditandai Alpha, {$leaveCount} ditandai Izin/Cuti, {$closedByFieldDuty} absen keluar ditutup otomatis (dinas luar), {$voidedFieldDuty} dinas luar tanpa foto di lokasi dibatalkan.");

        return self::SUCCESS;
    }
}
