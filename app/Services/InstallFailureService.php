<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\FailurePartRule;
use App\Models\InstallFailureRequest;
use App\Models\Spk;
use App\Models\User;
use App\Support\SensitiveFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Alur gagal pasang PPF/WF (Fase 2c rombakan alur, 2026-11-28). Installer mengajukan; leader installer memverifikasi; store manager menyetujui
 * (boleh mengganti penanggung jawab); direksi diberi tahu. Pengajuan tidak memuat meter: meter dicatat saat pengambilan lewat Catat Pemakaian roll
 * yang ditautkan ke pengajuan (markFulfilled). Setiap perpindahan status dikunci (lockForUpdate di dalam transaksi) dan divalidasi dari data terkunci.
 */
class InstallFailureService
{
    /** Pengaju atas nama sendiri: installer yang memegang SPK; leader, store manager, dan akses penuh boleh atas nama installer lain. */
    public function canSubmitFor(User $user, Spk $spk): bool
    {
        if ($user->isFullAccess()) {
            return true;
        }

        if ($user->hasAnyRole(['store_manager', 'installer_leader'])) {
            return (int) $user->store_id === (int) $spk->store_id;
        }

        return $user->hasRole('installer') && $spk->isAccessibleToInstaller($user);
    }

    /** Bagian yang boleh diajukan untuk sebuah booking: aturan aktif yang jenis produknya dipesan di booking. */
    public function partsFor(Booking $booking)
    {
        $types = array_filter([$booking->product_ppf ? 'ppf' : null, $booking->product_kaca_film ? 'window_film' : null]);

        return FailurePartRule::where('is_active', true)->whereIn('product_type', $types)->orderBy('sort_order')->get();
    }

    /**
     * @param  array{part: string, cause: string, cause_note?: ?string, responsible_user_id?: ?int}  $data
     *
     * @throws RuntimeException pesan siap tampil.
     */
    public function submit(User $by, Spk $spk, array $data, UploadedFile $photo): InstallFailureRequest
    {
        if (! $this->canSubmitFor($by, $spk)) {
            throw new RuntimeException('Akun ini tidak boleh mengajukan gagal pasang untuk SPK ini.');
        }

        $booking = $spk->booking_id ? Booking::withoutGlobalScopes()->find($spk->booking_id) : null;

        if (! $booking || $booking->status !== 'confirmed') {
            throw new RuntimeException('Gagal pasang hanya bisa diajukan selama booking dikerjakan.');
        }

        $rule = $this->partsFor($booking)->firstWhere('part', $data['part']);

        if (! $rule) {
            throw new RuntimeException('Bagian "' . $data['part'] . '" tidak bisa diajukan gagal pasang untuk booking ini.');
        }

        if (! array_key_exists($data['cause'], InstallFailureRequest::CAUSES)) {
            throw new RuntimeException('Penyebab tidak dikenal.');
        }

        $responsibleId = $by->id;

        if (! empty($data['responsible_user_id']) && (int) $data['responsible_user_id'] !== (int) $by->id) {
            if (! $by->isFullAccess() && ! $by->hasAnyRole(['store_manager', 'installer_leader'])) {
                throw new RuntimeException('Hanya leader installer atau atasannya yang boleh memilih penanggung jawab lain.');
            }

            $responsibleId = $this->validResponsible((int) $data['responsible_user_id'], (int) $spk->store_id);
        }

        $status = $rule->requires_approval ? InstallFailureRequest::STATUS_DIAJUKAN : InstallFailureRequest::STATUS_DISETUJUI;

        $path = null;

        try {
            $request = DB::transaction(function () use ($booking, $spk, $rule, $data, $photo, $responsibleId, $by, $status, &$path) {
                // Kunci baris booking: dua pengajuan bagian yang sama yang tiba hampir bersamaan (ketuk ganda) tidak boleh sama-sama lolos.
                // Dua pengajuan terbuka untuk bagian yang sama berarti dua kali hak mengambil roll (audit Stok 2026-11-30).
                Booking::withoutGlobalScopes()->whereKey($booking->id)->lockForUpdate()->first();

                $open = InstallFailureRequest::where('booking_id', $booking->id)
                    ->where('part', $rule->part)
                    ->whereIn('status', [InstallFailureRequest::STATUS_DIAJUKAN, InstallFailureRequest::STATUS_DIVERIFIKASI, InstallFailureRequest::STATUS_DISETUJUI])
                    ->exists();

                if ($open) {
                    throw new RuntimeException('Sudah ada pengajuan gagal pasang "' . $rule->part . '" untuk booking ini yang masih diproses atau belum diambil. Selesaikan atau batalkan itu dulu.');
                }

                $path = SensitiveFiles::store($photo, 'install-failure-photos');

                return InstallFailureRequest::create([
                    'booking_id' => $booking->id,
                    'spk_id' => $spk->id,
                    'store_id' => $spk->store_id,
                    'part' => $rule->part,
                    'product_type' => $rule->product_type,
                    'cause' => $data['cause'],
                    'cause_note' => $data['cause_note'] ?? null,
                    'photo' => $path,
                    'responsible_user_id' => $responsibleId,
                    'requested_by' => $by->id,
                    'status' => $status,
                ]);
            });
        } catch (\Throwable $e) {
            // Gagal setelah berkas tersimpan: jangan tinggalkan berkas yatim.
            SensitiveFiles::delete($path);

            throw $e;
        }

        $this->notifyNext($request);

        return $request;
    }

    /** Leader installer memverifikasi pengajuan toko yang sama; tidak boleh memverifikasi pengajuan sendiri. */
    public function verify(InstallFailureRequest $request, User $by): InstallFailureRequest
    {
        return DB::transaction(function () use ($request, $by) {
            $locked = $this->lock($request);

            if ($locked->status !== InstallFailureRequest::STATUS_DIAJUKAN) {
                throw new RuntimeException('Pengajuan ini tidak menunggu verifikasi.');
            }

            if (! $this->canVerify($by, $locked)) {
                throw new RuntimeException('Hanya leader installer toko ini yang boleh memverifikasi, dan bukan untuk pengajuan sendiri.');
            }

            $locked->update(['status' => InstallFailureRequest::STATUS_DIVERIFIKASI, 'verified_by' => $by->id, 'verified_at' => now()]);
            $this->notifyNext($locked);

            return $locked;
        });
    }

    /** Store manager (atau akses penuh) menyetujui; boleh mengganti penanggung jawab. Direksi diberi tahu. */
    public function approve(InstallFailureRequest $request, User $by, ?int $responsibleUserId = null): InstallFailureRequest
    {
        return DB::transaction(function () use ($request, $by, $responsibleUserId) {
            $locked = $this->lock($request);

            if ($locked->status !== InstallFailureRequest::STATUS_DIVERIFIKASI) {
                throw new RuntimeException('Pengajuan ini belum diverifikasi leader installer atau sudah diputuskan.');
            }

            if (! $this->canApprove($by, $locked)) {
                throw new RuntimeException('Hanya store manager toko ini yang boleh menyetujui, dan bukan untuk pengajuan sendiri.');
            }

            $update = ['status' => InstallFailureRequest::STATUS_DISETUJUI, 'approved_by' => $by->id, 'approved_at' => now()];

            if ($responsibleUserId !== null && $responsibleUserId !== (int) $locked->responsible_user_id) {
                $update['responsible_user_id'] = $this->validResponsible($responsibleUserId, (int) $locked->store_id);
            }

            $locked->update($update);
            $this->notifyNext($locked);

            return $locked;
        });
    }

    /** Leader menolak saat verifikasi, store manager saat persetujuan; alasan wajib. */
    public function reject(InstallFailureRequest $request, User $by, string $reason): InstallFailureRequest
    {
        return DB::transaction(function () use ($request, $by, $reason) {
            $locked = $this->lock($request);

            $allowed = ($locked->status === InstallFailureRequest::STATUS_DIAJUKAN && $this->canVerify($by, $locked))
                || ($locked->status === InstallFailureRequest::STATUS_DIVERIFIKASI && $this->canApprove($by, $locked));

            if (! $allowed) {
                throw new RuntimeException('Pengajuan ini tidak bisa ditolak sekarang.');
            }

            if (trim($reason) === '') {
                throw new RuntimeException('Alasan penolakan wajib diisi.');
            }

            $locked->update(['status' => InstallFailureRequest::STATUS_DITOLAK, 'rejected_by' => $by->id, 'rejected_at' => now(), 'reject_reason' => trim($reason)]);
            $this->notifyRequester($locked, 'Gagal pasang ditolak', "Pengajuan {$locked->part} ditolak: {$locked->reject_reason}");

            return $locked;
        });
    }

    /** Pengaju membatalkan selama belum diverifikasi. */
    public function cancel(InstallFailureRequest $request, User $by): InstallFailureRequest
    {
        return DB::transaction(function () use ($request, $by) {
            $locked = $this->lock($request);

            if ($locked->status !== InstallFailureRequest::STATUS_DIAJUKAN || (int) $locked->requested_by !== (int) $by->id) {
                throw new RuntimeException('Hanya pengaju yang bisa membatalkan, dan hanya sebelum diverifikasi.');
            }

            $locked->update(['status' => InstallFailureRequest::STATUS_DIBATALKAN]);

            return $locked;
        });
    }

    /**
     * Dipanggil Catat Pemakaian roll: memeriksa pengajuan yang disetujui dan sejenis dengan roll, lalu menandainya diambil. Dikembalikan
     * pengajuan terkunci untuk ditautkan ke baris pemakaian. Harus dipanggil di dalam transaksi pemakaian.
     *
     * @throws RuntimeException
     */
    public function claimForUsage(int $requestId, string $rollProductType, ?int $bookingId): InstallFailureRequest
    {
        $locked = InstallFailureRequest::whereKey($requestId)->lockForUpdate()->first();

        if (! $locked || $locked->status !== InstallFailureRequest::STATUS_DISETUJUI) {
            throw new RuntimeException('Pengajuan gagal pasang belum disetujui atau sudah diambil.');
        }

        if ($locked->product_type !== $rollProductType) {
            throw new RuntimeException('Jenis roll tidak sesuai dengan pengajuan gagal pasang (' . ($locked->product_type === 'ppf' ? 'PPF' : 'Kaca Film') . ').');
        }

        if ($bookingId !== null && (int) $bookingId !== (int) $locked->booking_id) {
            throw new RuntimeException('Booking pemakaian tidak sama dengan booking pengajuan gagal pasang.');
        }

        $locked->update(['status' => InstallFailureRequest::STATUS_DIAMBIL, 'fulfilled_at' => now()]);

        return $locked;
    }

    public function canVerify(User $by, InstallFailureRequest $request): bool
    {
        if ((int) $request->requested_by === (int) $by->id || (int) $request->responsible_user_id === (int) $by->id) {
            return false;
        }

        return $by->hasRole('installer_leader') && (int) $by->store_id === (int) $request->store_id;
    }

    public function canApprove(User $by, InstallFailureRequest $request): bool
    {
        if ((int) $request->requested_by === (int) $by->id) {
            return false;
        }

        return $by->isFullAccess() || ($by->hasRole('store_manager') && (int) $by->store_id === (int) $request->store_id);
    }

    private function lock(InstallFailureRequest $request): InstallFailureRequest
    {
        return InstallFailureRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
    }

    private function validResponsible(int $userId, int $storeId): int
    {
        $user = User::where('id', $userId)->where('is_active', true)->where('store_id', $storeId)->first();

        if (! $user || ! $user->hasAnyRole(['installer', 'installer_leader'])) {
            throw new RuntimeException('Penanggung jawab harus installer aktif dari toko ini.');
        }

        return $user->id;
    }

    /** Pemberitahuan ke pihak berikutnya; gagal kirim tidak menggagalkan pengajuan (dilaporkan ke Sentry). */
    private function notifyNext(InstallFailureRequest $request): void
    {
        try {
            $label = "{$request->part} (booking #{$request->booking_id})";

            if ($request->status === InstallFailureRequest::STATUS_DIAJUKAN) {
                $ids = User::where('is_active', true)->where('store_id', $request->store_id)->role('installer_leader')->pluck('id');
                app(StaffNotifier::class)->toUsers($ids, 'Gagal pasang menunggu verifikasi', "Pengajuan {$label}", ['type' => 'install_failure', 'id' => $request->id]);
            } elseif ($request->status === InstallFailureRequest::STATUS_DIVERIFIKASI) {
                $ids = User::where('is_active', true)->where('store_id', $request->store_id)->role('store_manager')->pluck('id');
                app(StaffNotifier::class)->toUsers($ids, 'Gagal pasang menunggu persetujuan', "Pengajuan {$label} sudah diverifikasi leader installer", ['type' => 'install_failure', 'id' => $request->id]);
            } elseif ($request->status === InstallFailureRequest::STATUS_DISETUJUI) {
                // Bahan diambil petugas gudang toko itu (menu PPF/WF atau Barang); penanggung jawab hanya diberi tahu pengajuannya disetujui.
                $warehouse = User::where('is_active', true)->where('store_id', $request->store_id)->get()
                    ->filter(fn (User $u) => ! $u->isFullAccess() && $u->isWarehouseStaff())->pluck('id');
                app(StaffNotifier::class)->toUsers($warehouse, 'Gagal pasang disetujui', "{$label}: siapkan bahan lewat Catat Pemakaian roll", ['type' => 'install_failure', 'id' => $request->id]);
                app(StaffNotifier::class)->toUsers([$request->responsible_user_id], 'Gagal pasang disetujui', "{$label} disetujui. Bahan disiapkan petugas gudang.", ['type' => 'install_failure', 'id' => $request->id]);
                $direksi = User::where('is_active', true)->role('direksi')->pluck('id');
                app(StaffNotifier::class)->toUsers($direksi, 'Info: gagal pasang disetujui', "Pengajuan {$label} disetujui store manager", ['type' => 'install_failure', 'id' => $request->id]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyRequester(InstallFailureRequest $request, string $title, string $body): void
    {
        try {
            app(StaffNotifier::class)->toUsers([$request->requested_by], $title, $body, ['type' => 'install_failure', 'id' => $request->id]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
