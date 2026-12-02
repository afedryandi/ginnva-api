<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\SensitiveFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Pengajuan Izin/Cuti/Sakit oleh karyawan untuk dirinya sendiri (2026-11-22). Aturannya DIPINDAH dari StaffAttendanceController::leaveRequestsStore
 * tanpa diubah, supaya aplikasi staf dan halaman Absen Saya di panel memakai jalur yang sama: izin dan cuti boleh diajukan susulan tanpa
 * batas hari ke belakang (2026-11-30), sakit hanya sampai LeaveRequest::SICK_BACKDATE_DAYS hari; batas hari per jenis; tidak tumpang tindih; jatah cuti tahunan cukup.
 * Penjaga sebenarnya untuk tumpang tindih dan jatah tetap LeaveRequest::createLocked() (cek di dalam kunci baris).
 */
class LeaveSubmissionService
{
    /**
     * @param int|null    $leaveTypeId jenis dari daftar LeaveType (aplikasi baru dan panel)
     * @param string|null $category    kategori lama ('izin','sakit','cuti') untuk aplikasi lama yang belum mengirim leave_type_id
     *
     * @throws ValidationException soal tanggal susulan (agar aplikasi tetap menerima galat per kolom seperti sebelumnya)
     * @throws RuntimeException    aturan lain; pesannya langsung boleh ditampilkan ke karyawan
     */
    public function submit(User $user, ?int $leaveTypeId, ?string $category, string $startDate, string $endDate, string $reason, ?UploadedFile $document = null): LeaveRequest
    {
        if (! $user->store_id) {
            throw new RuntimeException('Akun ini belum terhubung ke toko mana pun, tidak bisa mengajukan izin.');
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            throw new RuntimeException('Tanggal selesai tidak boleh sebelum tanggal mulai.');
        }

        // Izin dan cuti susulan tanpa batas (2026-11-30), jadi tanggal sebelum karyawan mulai bekerja harus ditolak: tidak ada yang bisa
        // diizinkan atau dicutikan di hari itu, dan cuti akan memotong jatah tanpa dasar.
        if ($user->join_date && $start->lt($user->join_date->copy()->startOfDay())) {
            throw ValidationException::withMessages(['start_date' => 'Tanggal mulai tidak boleh sebelum tanggal mulai bekerja (' . $user->join_date->translatedFormat('d M Y') . ').']);
        }

        $dayCount = $start->diffInDays($end) + 1;

        $leaveType =$leaveTypeId ? LeaveType::find($leaveTypeId) : LeaveType::forCategory((string) $category);
        $maxDays = $leaveType?->max_days ?: LeaveRequest::MAX_DURATION_DAYS;

        if ($start->lt(today())) {
            $kind = $leaveType?->category ?? (string) $category;

            // Izin dan cuti boleh susulan tanpa batas (keputusan pemilik 2026-11-30): tetap diperiksa atasan, dan cuti tetap memotong jatah
            // tahunan. Hanya sakit yang dibatasi mundur.
            if ($kind === 'sakit' && $start->lt(today()->subDays(LeaveRequest::SICK_BACKDATE_DAYS))) {
                throw ValidationException::withMessages(['start_date' => 'Sakit hanya bisa diajukan di hari H atau sehari sesudahnya. Untuk yang lebih lama, hubungi admin.']);
            }
        }

        if ($dayCount > $maxDays) {
            throw new RuntimeException(
                $leaveType?->max_days
                    ? "{$leaveType->name} maksimal {$leaveType->max_days} hari."
                    : 'Durasi pengajuan maksimal ' . LeaveRequest::MAX_DURATION_DAYS . ' hari. Hubungi admin untuk kasus khusus di luar itu.'
            );
        }

        if (LeaveRequest::hasOverlap($user, $startDate, $endDate)) {
            throw new RuntimeException('Sudah ada pengajuan izin/cuti lain yang tanggalnya tumpang tindih dengan rentang ini.');
        }

        if ($leaveType ? $leaveType->deducts_annual_quota : $category === 'cuti') {
            $remaining = LeaveRequest::remainingCutiFor($user, $start->year);
            // Hari toko tutup (Minggu mingguan, Tanggal Tidak Tersedia) tidak memotong jatah (keputusan pemilik 2026-11-30).
            $charged = LeaveRequest::chargeableDaysBetween($user->store, $start, $end);

            if ($charged > $remaining) {
                throw new RuntimeException("Sisa jatah cuti tahun ini tinggal {$remaining} hari, tidak cukup untuk {$charged} hari yang dipotong dari jatah.");
            }
        }

        $documentPath = $document ? SensitiveFiles::store($document, 'leave-requests') : null;

        try {
            $leaveRequest = LeaveRequest::createLocked([
                'user_id' => $user->id,
                'store_id' => $user->store_id,
                'type' => $category,
                'leave_type_id' => $leaveTypeId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'reason' => $reason,
                'document' => $documentPath,
                'status' => 'pending',
            ]);
        } catch (RuntimeException $e) {
            // Lampiran yang sudah terlanjur terunggah dihapus supaya tidak jadi berkas yatim bila ternyata gagal (balapan tumpang tindih atau jatah).
            if ($documentPath) {
                SensitiveFiles::delete($documentPath);
            }

            throw $e;
        }

        $leaveRequest->notifyApprovers();

        return $leaveRequest;
    }

    /** Karyawan menarik kembali pengajuannya sendiri selama masih menunggu keputusan. */
    public function cancel(LeaveRequest $leaveRequest, User $user): void
    {
        if ((int) $leaveRequest->user_id !== (int) $user->id) {
            throw new RuntimeException('Pengajuan tidak ditemukan.');
        }

        if ($leaveRequest->status !== 'pending') {
            throw new RuntimeException('Cuma pengajuan yang masih menunggu persetujuan yang bisa dibatalkan.');
        }

        $leaveRequest->update(['status' => 'cancelled']);
    }
}
