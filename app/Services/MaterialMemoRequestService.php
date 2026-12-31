<?php

namespace App\Services;

use App\Filament\Resources\ConsumableItemResource;
use App\Filament\Resources\InventoryItemResource;
use App\Filament\Resources\RawMaterialResource;
use App\Models\ConsumableItem;
use App\Models\InventoryItem;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Memo barang berpersetujuan (2026-11-17).
 *
 *   1. Installer / Installer Leader mengajukan "mau ambil barang" (kendaraan, SPK/booking, catatan), TANPA daftar barang dan jumlah:
 *      jumlah bahan dan meter gulungan belum tentu tetap, dan sering ada tambahan.
 *   2. Store manager toko itu (atau akses penuh) menyetujui atau menolak (alasan wajib bila ditolak).
 *   3. Staff gudang (akun yang punya menu Bahan Baku / Produk PPF-WF / Barang Habis Pakai) mencatat barang dan jumlah yang benar-benar
 *      diambil. STOK BERKURANG DI SINI, lewat MaterialMemoStockService yang sama dengan alur langsung. Gulungan PPF/WF dicatat tanpa meter
 *      (sisa gulungan belum berkurang); meternya diisi belakangan setelah pekerjaan (setMeters).
 *   4. Gudang menekan "Selesai diserahkan": memo TERKUNCI (barang dan jumlahnya tidak bisa diubah lagi, bahkan oleh akun berizin Ubah;
 *      hanya akses penuh yang bisa membuka) dan direksi diberi tahu. Pengembalian bahan dan pengisian meter tetap bisa dicatat.
 *   5. Minta tambahan: installer mengajukan lagi dengan catatan (resubmit), diputuskan dengan alur yang sama; memo terbuka kembali untuk
 *      gudang saat disetujui dan terkunci lagi saat selesai diserahkan.
 *
 * Akses penuh tetap memakai alur langsung (flow 'direct'); memo lama tidak berubah.
 */
class MaterialMemoRequestService
{
    private const ITEM_TYPES = ['raw_material', 'consumable_item', 'inventory_item'];

    // ------------------------------------------------------------- aturan siapa boleh apa

    public function canApprove(User $user, MaterialMemo $memo): bool
    {
        if ((int) $memo->created_by === (int) $user->id) {
            return false;
        }

        // Pengambilan pertama dan tambahan sama (2026-12-01): store manager tokonya atau akses penuh yang menyetujui; admin tidak.
        return $user->isFullAccess() || ($user->isStoreManager() && (int) $user->store_id === (int) $memo->store_id);
    }

    /** Admin (jabatan di memo.handover_roles) mencatat barang seperti staf gudang walau tanpa menu barangnya; akses penuh selalu boleh. */
    private function isOfficeRecorder(User $user): bool
    {
        return $user->isFullAccess() || $user->isMemoHandoverOffice();
    }

    public function hasStockAccess(User $user, string $type): bool
    {
        return match ($type) {
            'raw_material' => $user->hasMaterialAccess() && $user->hasModuleAction(RawMaterialResource::class, 'update', false),
            'consumable_item' => $user->hasConsumableAccess() && $user->hasModuleAction(ConsumableItemResource::class, 'update', false),
            'inventory_item' => $user->hasPpfWfAccess() && $user->hasModuleAction(InventoryItemResource::class, 'update', false),
            default => false,
        };
    }

    /** Pengembalian dicatat gudang (pemegang menu jenis barangnya, pengaju yang gudang pun boleh) atau akses penuh. */
    public function canRecordReturnFor(User $user, string $type): bool
    {
        return $this->isOfficeRecorder($user) || $this->hasStockAccess($user, $type);
    }

    public function hasAnyStockAccess(User $user): bool
    {
        if ($user->isMemoHandoverOffice()) {
            return true;
        }

        foreach (self::ITEM_TYPES as $type) {
            if ($this->hasStockAccess($user, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gudang = akun yang bisa mengubah stok minimal satu jenis barang (atau akses penuh). Staf gudang boleh mencatat barang di memo
     * pengajuannya sendiri setelah disetujui store manager (2026-11-24); pengaju tanpa menu barang (installer) tidak.
     */
    public function canHandOver(User $user, MaterialMemo $memo): bool
    {
        $isCreator = (int) $memo->created_by === (int) $user->id;

        // Akses penuh dan admin mencatat memo orang lain, bukan memo yang diajukannya sendiri. Berlaku sama untuk pengambilan tambahan.
        if ($this->isOfficeRecorder($user)) {
            return ! $isCreator;
        }

        foreach (self::ITEM_TYPES as $type) {
            if ($this->hasStockAccess($user, $type)) {
                return true;
            }
        }

        return false;
    }

    private function warehouseUsers(MaterialMemo $memo)
    {
        return User::query()->where('is_active', true)->get()
            // Hanya yang di toko memo (atau tanpa toko, mis. admin kantor): gudang/admin toko lain tidak perlu tahu (2026-12-18).
            ->filter(fn (User $u) => ! $u->isFullAccess() && ($u->store_id === null || (int) $u->store_id === (int) $memo->store_id) && $this->canHandOver($u, $memo));
    }

    // ------------------------------------------------------------- pengajuan

    /** Memo baru dari non-akses-penuh: langsung menunggu persetujuan. */
    public function submitNew(MaterialMemo $memo, ?string $note = null): MaterialMemo
    {
        $memo->update([
            'flow' => MaterialMemo::FLOW_REQUEST,
            'request_status' => MaterialMemo::REQ_PENDING,
            'request_note' => ($note !== null && trim($note) !== '') ? trim($note) : null,
            'submitted_at' => now(),
        ]);

        $this->notifySubmitted($memo);

        return $memo;
    }

    /** Untuk memo yang baru dibuat langsung dalam status menunggu (dibuat oleh pemanggil): beri tahu penyetuju. */
    public function notifyNewRequest(MaterialMemo $memo): void
    {
        $this->notifySubmitted($memo);
    }

    /**
     * Pengajuan memo alur admin: barang dan jumlah diisi admin saat mengajukan (rencana, belum menyentuh stok). Tanpa baris yang sah,
     * pengajuan ditolak dan tidak ada baris yang tersisa.
     *
     * @param  list<array{item_type: string, item_id: int, qty: float|int|string, note?: string|null}>  $lines
     *
     * @throws InvalidArgumentException
     */
    public function submitWithLines(MaterialMemo $memo, array $lines, ?string $note = null): MaterialMemo
    {
        $this->replaceLines($memo, $lines, (int) $memo->addition_round);

        return $this->submitNew($memo, $note);
    }

    /**
     * Ganti baris rencana putaran $round yang belum diserahkan dengan $lines (semua atau tidak sama sekali).
     *
     * @param  list<array{item_type: string, item_id: int, qty: float|int|string, note?: string|null}>  $lines
     *
     * @throws InvalidArgumentException
     */
    public function replaceLines(MaterialMemo $memo, array $lines, int $round): void
    {
        if ($lines === []) {
            throw new InvalidArgumentException('Isi minimal satu barang yang diminta.');
        }

        $allowed = \App\Support\HiddenInventoryTypes::allowed(['raw_material', 'consumable_item']);
        $prepared = [];
        $asked = [];

        foreach ($lines as $line) {
            $type = (string) ($line['item_type'] ?? '');
            $qty = $line['qty'] ?? null;

            if (! in_array($type, $allowed, true)) {
                throw new InvalidArgumentException('Jenis barang ini tidak bisa diminta lewat memo.');
            }

            $useOpened = filter_var($line['use_opened'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if (! $useOpened && (! is_numeric($qty) || (float) $qty <= 0)) {
                throw new InvalidArgumentException('Jumlah yang diminta harus lebih besar dari 0.');
            }

            $material = $this->material($type, (int) ($line['item_id'] ?? 0));
            if ($useOpened) {
                if (! ($material instanceof RawMaterial && $material->is_shared_pack && $memo->store_id && app(SharedMaterialCycleService::class)->openCycle((int) $material->id, (int) $memo->store_id))) {
                    throw new InvalidArgumentException('Tidak ada ' . $material->name . ' yang sudah dipakai di toko ini. Pilih barang baru.');
                }

                $qty = $material->packSize() ?? 1;
            }

            // Bahan berkelipatan (mis. botol 30 ml): dicek sejak pengajuan supaya salah hitung tidak baru ketahuan saat gudang menekan Serahkan.
            if (! $useOpened && $material instanceof RawMaterial && ($problem = $material->withdrawalMultipleProblem((float) $qty))) {
                throw new InvalidArgumentException($problem);
            }

            // Permintaan tidak boleh melebihi stok sekarang (baris barang yang sama dijumlahkan). Non Stok tidak punya stok untuk dibatasi.
            if (! $useOpened && ! ($material instanceof RawMaterial && $material->is_non_stock)) {
                $key = $type . ':' . $material->id;
                $asked[$key] = ($asked[$key] ?? 0) + (float) $qty;

                if ($asked[$key] > (float) $material->current_stock + 0.00001) {
                    throw new InvalidArgumentException('Jumlah ' . $material->name . ' melebihi stok sekarang (' . \App\Support\LineReplacementLog::number($material->current_stock) . ' ' . $material->unit . ').');
                }
            }

            $note = isset($line['note']) ? trim((string) $line['note']) : '';

            $prepared[] = [
                'round' => $round,
                'item_type' => $type,
                'item_id' => $material->id,
                'item_name' => $material->name,
                'unit' => $material->unit,
                'qty' => (float) $qty,
                'note' => $note !== '' ? $note : null,
                'use_opened' => $useOpened,
            ];
        }

        DB::transaction(function () use ($memo, $prepared, $round) {
            $memo->requestLines()->where('round', $round)->whereNull('handed_over_at')->delete();
            $memo->requestLines()->createMany($prepared);
        });
    }

    /** Pengajuan ulang setelah ditolak, atau minta tambahan setelah selesai diserahkan. Memo alur admin wajib menyertakan barangnya ($lines). */
    public function resubmit(MaterialMemo $memo, User $by, ?string $note = null, ?array $lines = null): MaterialMemo
    {
        $locked = DB::transaction(function () use ($memo, $by, $note, $lines) {
            $locked = MaterialMemo::withoutGlobalScopes()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isRequestFlow()) {
                throw new InvalidArgumentException('Memo ini memakai alur langsung, bukan pengajuan.');
            }

            if ((int) $locked->created_by !== (int) $by->id && ! $by->isFullAccess()) {
                throw new InvalidArgumentException('Hanya pengaju memo ini yang bisa mengajukan ulang.');
            }

            if (! in_array($locked->request_status, [MaterialMemo::REQ_REJECTED, MaterialMemo::REQ_FULFILLED], true)) {
                throw new InvalidArgumentException('Memo ini masih diproses, belum bisa diajukan ulang.');
            }

            if ($locked->request_status === MaterialMemo::REQ_FULFILLED && ($note === null || trim($note) === '')) {
                throw new InvalidArgumentException('Isi catatan: apa yang perlu ditambah.');
            }

            if ($locked->booking_id && $locked->isBookingLocked()) {
                throw new InvalidArgumentException('Booking-nya sudah selesai, jadi memo ini tidak bisa meminta tambahan.');
            }

            $round = $locked->request_status === MaterialMemo::REQ_FULFILLED ? (int) $locked->addition_round + 1 : (int) $locked->addition_round;

            // Memo alur admin: setiap putaran membawa barangnya sendiri (ajukan ulang mengganti rencana yang ditolak, tambahan membuat putaran baru).
            if ($locked->usesRequestLines()) {
                $this->replaceLines($locked, $lines ?? [], $round);
            }

            $locked->update([
                'request_status' => MaterialMemo::REQ_PENDING,
                // Minta tambahan setelah selesai diserahkan = putaran pengambilan tambahan baru (persetujuan dan pencatat berbeda).
                'addition_round' => $round,
                'request_note' => ($note !== null && trim($note) !== '') ? trim($note) : $locked->request_note,
                'submitted_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'reject_reason' => null,
            ]);

            return $locked;
        });

        $this->notifySubmitted($locked);

        return $locked;
    }

    public function approve(MaterialMemo $memo, User $by): MaterialMemo
    {
        $locked = DB::transaction(function () use ($memo, $by) {
            $locked = MaterialMemo::withoutGlobalScopes()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

            if ($locked->request_status !== MaterialMemo::REQ_PENDING) {
                throw new InvalidArgumentException('Memo ini tidak sedang menunggu persetujuan.');
            }

            if (! $this->canApprove($by, $locked)) {
                throw new InvalidArgumentException('Memo ini hanya bisa disetujui store manager tokonya atau akses penuh, dan bukan oleh pengajunya sendiri.');
            }

            $locked->update(['request_status' => MaterialMemo::REQ_APPROVED, 'approved_by' => $by->id, 'approved_at' => now()]);

            return $locked;
        });

        $this->notifyApproved($locked, $by);

        return $locked;
    }

    public function reject(MaterialMemo $memo, User $by, string $reason): MaterialMemo
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Isi alasan penolakan.');
        }

        $locked = DB::transaction(function () use ($memo, $by, $reason) {
            $locked = MaterialMemo::withoutGlobalScopes()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

            if ($locked->request_status !== MaterialMemo::REQ_PENDING) {
                throw new InvalidArgumentException('Memo ini tidak sedang menunggu persetujuan.');
            }

            if (! $this->canApprove($by, $locked)) {
                throw new InvalidArgumentException('Memo ini hanya bisa diputuskan store manager tokonya atau akses penuh, dan bukan oleh pengajunya sendiri.');
            }

            $locked->update(['request_status' => MaterialMemo::REQ_REJECTED, 'rejected_by' => $by->id, 'rejected_at' => now(), 'reject_reason' => trim($reason)]);

            return $locked;
        });

        $this->notifyRejected($locked, $by);

        return $locked;
    }

    // ------------------------------------------------------------- menutup memo buatan gudang sendiri

    /**
     * Memo langsung ditutup setelah pengambilan pertama, sama seperti memo pengajuan yang selesai diserahkan. Sejak 2026-11-27 tombol Tutup
     * Memo dipakai AKSES PENUH (pembuat memo langsung; boleh juga akses penuh lain). Staf gudang memakai alur pengajuan dan menutup lewat
     * Selesai Diserahkan; memo langsung lama buatan non-akses-penuh masih bisa ditutup pembuatnya supaya tidak terjebak terbuka.
     */
    public function canCloseDirect(User $user, MaterialMemo $memo): bool
    {
        if ($memo->isRequestFlow() || $memo->isBookingLocked() || ! $memo->items()->exists()) {
            return false;
        }

        return $user->isFullAccess() || (int) $memo->created_by === (int) $user->id;
    }

    /**
     * Tutup memo langsung: berpindah ke alur pengajuan dalam keadaan Sudah diserahkan dan terkunci, sehingga pengambilan berikutnya memakai
     * aturan tambahan yang sama (Minta Tambahan, disetujui store manager, dicatat staf gudang atau admin).
     *
     * @throws InvalidArgumentException
     */
    public function closeDirect(MaterialMemo $memo, User $by): MaterialMemo
    {
        $locked = DB::transaction(function () use ($memo, $by) {
            $locked = MaterialMemo::withoutGlobalScopes()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

            if ($locked->isRequestFlow()) {
                throw new InvalidArgumentException('Memo ini sudah ditutup.');
            }

            if (! $this->canCloseDirect($by, $locked)) {
                throw new InvalidArgumentException('Memo ini hanya bisa ditutup oleh akses penuh (atau pembuatnya, untuk memo langsung lama), dan sudah harus berisi minimal satu barang.');
            }

            $locked->update([
                'flow' => MaterialMemo::FLOW_REQUEST,
                'request_status' => MaterialMemo::REQ_FULFILLED,
                'submitted_at' => $locked->created_at,
                'approved_at' => $locked->created_at,
                'fulfilled_by' => $by->id,
                'fulfilled_at' => now(),
                'unlocked_at' => null,
                'unlocked_by' => null,
                'unlock_reason' => null,
            ]);

            return $locked;
        });

        $this->notifyFulfilled($locked, $by);

        return $locked;
    }

    // ------------------------------------------------------------- penyerahan oleh gudang

    /** Memo harus berstatus disetujui dan penyerahnya berhak; dikunci agar dua orang tidak mencatat bersamaan dengan status yang basi. */
    private function lockForHandover(MaterialMemo $memo, User $by, bool $forRequestLines = false): MaterialMemo
    {
        $locked = MaterialMemo::withoutGlobalScopes()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

        if ($locked->request_status !== MaterialMemo::REQ_APPROVED) {
            throw new InvalidArgumentException($locked->isHandoverLocked()
                ? 'Memo ini sudah selesai diserahkan dan terkunci.'
                : 'Barang hanya bisa dicatat setelah memo disetujui.');
        }

        if (! $this->canHandOver($by, $locked)) {
            throw new InvalidArgumentException('Hanya staff gudang (pemegang menu barangnya) atau admin, dan bukan pengaju memo, yang bisa mencatat penyerahan.');
        }

        // Memo alur admin: isinya sudah ditentukan admin dan disetujui store manager, jadi gudang tidak mencatat atau mengubah barang satu per satu.
        if (! $forRequestLines && $locked->usesRequestLines()) {
            throw new InvalidArgumentException('Memo ini memakai daftar barang dari admin. Gudang cukup menekan Serahkan; kalau tidak sesuai, kembalikan memo ke pengaju dengan alasan.');
        }

        return $locked;
    }

    /**
     * Catat barang yang diserahkan. Bahan: $qty wajib (> 0). Gulungan PPF/WF: $qty diabaikan, dicatat tanpa meter.
     *
     * @throws InvalidArgumentException
     */
    public function addItem(MaterialMemo $memo, User $by, string $type, int $itemId, ?float $qty, ?string $note, bool $useOpened = false): MaterialMemoItem
    {
        if (! in_array($type, \App\Support\HiddenInventoryTypes::allowed(self::ITEM_TYPES), true)) {
            throw new InvalidArgumentException('Jenis barang ini tidak bisa dicatat.');
        }

        if (! $this->isOfficeRecorder($by) && ! $this->hasStockAccess($by, $type)) {
            throw new InvalidArgumentException('Akun ini tidak punya izin Ubah pada menu barang tersebut.');
        }

        if ($type !== 'inventory_item' && ($qty === null || $qty <= 0)) {
            throw new InvalidArgumentException('Jumlah yang diambil harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($memo, $by, $type, $itemId, $qty, $note, $useOpened) {
            $locked = $this->lockForHandover($memo, $by);

            return match ($type) {
                'raw_material', 'consumable_item' => MaterialMemoStockService::addMaterial(
                    $this->material($type, $itemId), $type, $locked, (float) $qty, $by->id, $note, $useOpened
                ),
                'inventory_item' => MaterialMemoStockService::addInventory(
                    InventoryItem::find($itemId) ?? throw new InvalidArgumentException('Barang tidak ditemukan.'), $locked, null, $by->id, $note
                ),
            };
        });
    }

    private function material(string $type, int $id): RawMaterial|ConsumableItem
    {
        $item = $type === 'raw_material' ? RawMaterial::find($id) : ConsumableItem::find($id);

        return $item ?? throw new InvalidArgumentException('Barang tidak ditemukan.');
    }

    /** Ubah jumlah bahan yang sudah dicatat (selama belum Selesai diserahkan). */
    public function updateItemQty(MaterialMemo $memo, MaterialMemoItem $item, User $by, float $qty): void
    {
        DB::transaction(function () use ($memo, $item, $by, $qty) {
            $locked = $this->lockForHandover($memo, $by);

            if ((int) $item->material_memo_id !== (int) $locked->id || ! in_array($item->item_type, ['raw_material', 'consumable_item'], true)) {
                throw new InvalidArgumentException('Baris ini tidak bisa diubah jumlahnya.');
            }

            MaterialMemoStockService::updateMaterialQty($item->refresh(), $qty, $by->id, $locked);
        });
    }

    public function removeItem(MaterialMemo $memo, MaterialMemoItem $item, User $by): void
    {
        DB::transaction(function () use ($memo, $item, $by) {
            $locked = $this->lockForHandover($memo, $by);

            if ((int) $item->material_memo_id !== (int) $locked->id) {
                throw new InvalidArgumentException('Baris ini bukan milik memo ini.');
            }

            MaterialMemoStockService::reverseItem($item, $by->id, $locked);
            $item->delete();
        });
    }

    /**
     * Catat pengembalian bahan sisa oleh gudang. Boleh setelah memo disetujui, juga setelah terkunci penyerahan (mencatat fakta baru);
     * hanya kunci booking Selesai yang menahannya. Koreksi pengembalian tetap terkunci.
     *
     * @throws InvalidArgumentException
     */
    public function recordReturn(MaterialMemo $memo, MaterialMemoItem $item, User $by, float $qtyReturned, ?string $condition = null): void
    {
        // Pengembalian menyangkut barang yang sudah diambil, jadi tidak tergantung status maupun putaran: tetap bisa dicatat saat Minta
        // Tambahan sedang menunggu persetujuan (2026-11-24). Barangnya sendiri sudah ada di memo, hanya booking Selesai yang menahan.
        if ($memo->request_status === MaterialMemo::REQ_REJECTED && ! $memo->items()->exists()) {
            throw new InvalidArgumentException('Memo ini belum punya barang yang diambil.');
        }

        if ($memo->isBookingLocked()) {
            throw new InvalidArgumentException('Booking-nya sudah selesai, jadi memo ini terkunci.');
        }

        if (! $this->canRecordReturnFor($by, $item->item_type)) {
            throw new InvalidArgumentException('Pengembalian dicatat oleh gudang (pemegang menu barangnya), bukan pengaju memo.');
        }

        if ((int) $item->material_memo_id !== (int) $memo->id) {
            throw new InvalidArgumentException('Baris ini bukan milik memo ini.');
        }

        MaterialMemoStockService::returnMaterial($item, $qtyReturned, $by->id, $memo, condition: $condition);
    }

    /**
     * Gudang menekan "Serahkan" pada memo alur admin: semua baris rencana putaran ini diubah menjadi item memo dan stok berkurang SEKALIGUS,
     * dalam satu transaksi (satu barang kurang stok = tidak ada yang berubah). Setelah itu memo terkunci dan direksi diberi tahu.
     *
     * @throws InvalidArgumentException
     */
    public function handOverLines(MaterialMemo $memo, User $by): MaterialMemo
    {
        $locked = DB::transaction(function () use ($memo, $by) {
            $locked = $this->lockForHandover($memo, $by, true);

            $lines = $locked->requestLines()->whereNull('handed_over_at')->lockForUpdate()->get();

            if ($lines->isEmpty()) {
                throw new InvalidArgumentException('Memo ini tidak punya daftar barang dari admin. Catat barangnya satu per satu.');
            }

            foreach ($lines as $line) {
                try {
                    MaterialMemoStockService::addMaterial($this->material($line->item_type, (int) $line->item_id), $line->item_type, $locked, (float) $line->qty, $by->id, $line->note, (bool) $line->use_opened);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException("{$line->item_name}: {$e->getMessage()}", 0, $e);
                }

                $line->update(['handed_over_at' => now()]);
            }

            $locked->update(['request_status' => MaterialMemo::REQ_FULFILLED, 'fulfilled_by' => $by->id, 'fulfilled_at' => now(), 'unlocked_at' => null, 'unlocked_by' => null, 'unlock_reason' => null]);

            return $locked;
        });

        $this->notifyFulfilled($locked, $by);

        return $locked;
    }

    /**
     * Gudang tidak boleh mengubah isi memo alur admin. Kalau barang atau jumlahnya tidak sesuai kenyataan, gudang mengembalikan memo ke
     * pengaju dengan alasan (status ditolak); admin mengajukan ulang dengan isi yang benar dan store manager menyetujui lagi.
     *
     * @throws InvalidArgumentException
     */
    public function returnToRequester(MaterialMemo $memo, User $by, string $reason): MaterialMemo
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Isi alasan pengembalian.');
        }

        $locked = DB::transaction(function () use ($memo, $by, $reason) {
            $locked = $this->lockForHandover($memo, $by, true);

            if (! $locked->usesRequestLines()) {
                throw new InvalidArgumentException('Hanya memo dengan daftar barang dari admin yang bisa dikembalikan ke pengaju.');
            }

            $locked->update(['request_status' => MaterialMemo::REQ_REJECTED, 'rejected_by' => $by->id, 'rejected_at' => now(), 'reject_reason' => trim($reason)]);

            return $locked;
        });

        $this->notifyRejected($locked, $by);

        return $locked;
    }

    /**
     * Gudang menekan "Selesai diserahkan": minimal satu barang dicatat pada putaran ini; memo terkunci, direksi diberi tahu.
     */
    public function complete(MaterialMemo $memo, User $by): MaterialMemo
    {
        $locked = DB::transaction(function () use ($memo, $by) {
            $locked = $this->lockForHandover($memo, $by);

            $recorded = $locked->items()->where('created_at', '>=', $locked->approved_at)->exists();

            if (! $recorded) {
                throw new InvalidArgumentException('Catat minimal satu barang yang diserahkan sebelum menyelesaikan.');
            }

            // unlocked_at dikosongkan supaya kunci berlaku lagi (mis. memo yang pernah dibuka akses penuh lalu meminta tambahan).
            $locked->update(['request_status' => MaterialMemo::REQ_FULFILLED, 'fulfilled_by' => $by->id, 'fulfilled_at' => now(), 'unlocked_at' => null, 'unlocked_by' => null, 'unlock_reason' => null]);

            return $locked;
        });

        $this->notifyFulfilled($locked, $by);

        return $locked;
    }

    /**
     * Isi meter pemakaian gulungan yang diserahkan tanpa meter, setelah pekerjaan. HANYA staff gudang (akun berizin Ubah pada Produk PPF/WF,
     * bukan pengaju memo) atau akses penuh; installer tidak mengisinya. Tetap bisa saat memo terkunci (ini mencatat fakta baru, bukan
     * mengubah penyerahan).
     */
    public function setMeters(MaterialMemo $memo, MaterialMemoItem $item, User $by, float $meters): void
    {
        $allowed = $this->isOfficeRecorder($by) || $this->hasStockAccess($by, 'inventory_item');

        if (! $allowed) {
            throw new InvalidArgumentException('Meter gulungan diisi oleh staff gudang (pemegang menu Produk PPF/WF) atau admin, bukan pengaju memo.');
        }

        if (! in_array($memo->request_status, [MaterialMemo::REQ_APPROVED, MaterialMemo::REQ_FULFILLED], true) && $memo->isRequestFlow()) {
            throw new InvalidArgumentException('Meter bisa diisi setelah memo disetujui.');
        }

        if ((int) $item->material_memo_id !== (int) $memo->id) {
            throw new InvalidArgumentException('Baris ini bukan milik memo ini.');
        }

        MaterialMemoStockService::recordPendingMeters($item, $meters, $by->id, $memo);
    }

    // ------------------------------------------------------------- pemberitahuan

    private function summary(MaterialMemo $memo): string
    {
        return collect([$memo->memo_number, $memo->vehicle_info, $memo->spk_number ? "SPK {$memo->spk_number}" : null, $memo->request_note])
            ->filter()->implode(' · ');
    }

    /**
     * Memo yang dibuat staf gudang sendiri (alur langsung, tanpa pengajuan installer) berjalan tanpa persetujuan, jadi store manager toko itu
     * diberi tahu agar tetap ada pengawasan (2026-11-24). Satu pemberitahuan per memo (saat barang pertamanya dicatat), bukan per barang.
     * Tidak dikirim untuk memo alur pengajuan (store manager sudah jadi penyetuju), maupun memo buatan store manager atau akses penuh.
     */
    public function notifyDirectMemoItems(MaterialMemo $memo, ?MaterialMemoItem $firstItem = null): void
    {
        try {
            if ($memo->isRequestFlow()) {
                return;
            }

            $creator = $memo->created_by ? User::find($memo->created_by) : null;

            if (! $creator || $creator->isFullAccess() || $creator->isStoreManager()) {
                return;
            }

            if (! \Illuminate\Support\Facades\Cache::add("memo-direct-notified:{$memo->id}", 1, now()->addDays(30))) {
                return;
            }

            $ids = User::query()->where('is_active', true)->get()
                ->filter(fn (User $u) => $u->isStoreManager() && (int) $u->store_id === (int) $memo->store_id && (int) $u->id !== (int) $creator->id)
                ->pluck('id')->values();

            if ($ids->isEmpty()) {
                return;
            }

            $memo->loadMissing('store:id,name');
            $item = $firstItem?->item_name;

            app(StaffNotifier::class)->toUsers(
                $ids,
                'Memo Barang Dibuat Gudang',
                "{$creator->name} mencatat pengambilan barang" . ($item ? " ({$item})" : '') . ($memo->store ? " untuk {$memo->store->name}" : '') . '. ' . $this->summary($memo),
                $this->notifyData($memo),
                color: 'info',
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifySubmitted(MaterialMemo $memo): void
    {
        try {
            $memo->loadMissing(['creator:id,name', 'store:id,name']);
            $ids = User::query()->where('is_active', true)->get()
                ->filter(fn (User $u) => $this->canApprove($u, $memo))->pluck('id')->values();

            app(StaffNotifier::class)->toUsers($ids, 'Memo Barang Menunggu Persetujuan',
                ($memo->creator?->name ?? 'Staff') . ' mengajukan pengambilan barang' . ($memo->store ? " untuk {$memo->store->name}" : '') . '. ' . $this->summary($memo), $this->notifyData($memo), color: 'warning');

            app(ApprovalMailer::class)->requested('Memo Barang', $memo->creator?->name ?? 'Staff', $this->summary($memo), $memo->store?->name, $ids);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyApproved(MaterialMemo $memo, User $by): void
    {
        try {
            app(StaffNotifier::class)->toUsers([$memo->created_by], 'Memo Barang Disetujui', "{$by->name} menyetujui memo {$memo->memo_number}. Ambil barangnya di gudang.", $this->notifyData($memo), color: 'success');
            app(StaffNotifier::class)->toUsers($this->warehouseUsers($memo)->pluck('id'), 'Memo Barang Siap Diserahkan',
                ($memo->usesRequestLines() ? 'Memo disetujui, ambil barang sesuai daftar lalu tekan Serahkan. ' : 'Memo disetujui, catat barang yang diambil. ') . $this->summary($memo), $this->notifyData($memo), color: 'warning');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyRejected(MaterialMemo $memo, User $by): void
    {
        try {
            app(StaffNotifier::class)->toUsers([$memo->created_by], 'Memo Barang Ditolak', "{$by->name} menolak memo {$memo->memo_number}: {$memo->reject_reason}", $this->notifyData($memo), color: 'danger');
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Langkah terakhir: pengaju diberi tahu, direksi (akses penuh) diberi tahu saja. */
    private function notifyFulfilled(MaterialMemo $memo, User $by): void
    {
        try {
            $memo->loadMissing(['creator:id,name', 'store:id,name']);
            $count = $memo->items()->where('created_at', '>=', $memo->approved_at)->count();

            app(StaffNotifier::class)->toUsers([$memo->created_by], 'Barang Memo Sudah Diserahkan', "{$by->name} menyerahkan {$count} barang untuk memo {$memo->memo_number}.", $this->notifyData($memo), color: 'success');

            $directors = User::query()->where('is_active', true)->get()
                ->filter(fn (User $u) => $u->isFullAccess() && (int) $u->id !== (int) $by->id)->pluck('id');

            app(StaffNotifier::class)->toUsers($directors, 'Memo Barang Diserahkan',
                "{$memo->memo_number}" . ($memo->store ? " · {$memo->store->name}" : '') . " · diminta {$memo->creator?->name}, diserahkan {$by->name} ({$count} barang).", $this->notifyData($memo));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Tujuan ketuk notifikasi (kotak masuk dan push): layar detail memo di aplikasi staf. */
    private function notifyData(MaterialMemo $memo): array
    {
        return ['type' => 'material_memo', 'memo_id' => $memo->id, 'route' => "/staff/memos/{$memo->id}"];
    }
}
