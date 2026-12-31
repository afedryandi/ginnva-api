<?php

namespace App\Services;

use App\Models\ConsumableItem;
use App\Models\InventoryItem;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\ScrollCode;
use App\Models\ScrollCodeOffcut;
use App\Models\ScrollCodeUsage;
use Illuminate\Support\Facades\DB;

/**
 * Semua logika "efek stok" dari fitur Memo Pengambilan/Pengembalian —
 * DISATUKAN di sini supaya API (MaterialMemoController) dan Filament
 * (ItemsRelationManager, EditMaterialMemo) selalu pakai jalur yang SAMA
 * PERSIS. Sebelum refactor ini, dua tempat itu masing-masing punya
 * salinan logika sendiri yang lama-lama nyimpang (Filament tidak ikut
 * dapat fitur koreksi/hapus baris waktu itu ditambahkan cuma di API).
 */
class MaterialMemoStockService
{
    public static function buildNote(MaterialMemo $memo, string $suffix, ?string $conditionNotes = null): string
    {
        $note = "Memo {$memo->memo_number} — {$suffix}";

        return $conditionNotes ? "{$note}: {$conditionNotes}" : $note;
    }

    /**
     * @param  RawMaterial|ConsumableItem  $material
     */
    public static function addMaterial($material, string $itemType, MaterialMemo $memo, float $qtyTaken, int $userId, ?string $conditionNotes, bool $useOpened = false): MaterialMemoItem
    {
        // Barang yang sudah dinonaktifkan tidak diambil lagi (pemilih di app/panel sudah menyaringnya; ini penjaga di server).
        if ($material->getAttribute('is_active') === false) {
            throw new \InvalidArgumentException("{$material->name} sudah dinonaktifkan dan tidak bisa ditambahkan ke memo.");
        }

        // Kemasan yang sudah dipakai: tercatat di memo, tanpa mengurangi stok.
        if ($useOpened) {
            return self::addOpened($material, $memo, $userId, $conditionNotes);
        }

        // Pengambilan bahan baku harus kelipatan yang ditetapkan di Daftar Bahan Baku (akses penuh boleh dengan catatan alasan).
        if ($material instanceof \App\Models\RawMaterial) {
            $material->assertWithdrawalMultiple($qtyTaken, $userId, $conditionNotes);
        }

        // Bahan Non Stok: cukup dicatat di memo, tanpa pergerakan stok dan tanpa kemasan.
        if ($material->getAttribute('is_non_stock')) {
            return MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => $itemType,
                'item_id' => $material->id,
                'item_name' => $material->name,
                'unit' => $material->unit,
                'is_non_stock' => true,
                'qty_taken' => $qtyTaken,
                'condition_notes' => $conditionNotes,
            ]);
        }

        return DB::transaction(function () use ($material, $itemType, $memo, $qtyTaken, $userId, $conditionNotes) {
            // Penanda cabang (Topik 4, Fase 1, 2026-09-19) -- ini SATU-
            // SATUNYA event yang benar-benar "pemakaian bahan" per
            // keputusan atasan (staff mengambil bahan dari toko $memo->
            // store_id untuk dipasang ke booking). Sejak audit Daftar Bahan
            // Baku (2026-11-02) koreksi jumlah, pengembalian, dan pembatalan
            // baris memo juga memakai penanda cabang memo yang sama, supaya
            // pemakaian bersih per cabang (ambil dikurangi kembali) tetap benar.
            $material->recordMovement('out', $qtyTaken, $userId, self::buildNote($memo, 'pengambilan', $conditionNotes), storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);

            // Bahan pakai bersama: kemasan bernomor yang dibawa ikut ditandai (pelacakan fisik, tidak memengaruhi stok di atas).
            if ($material instanceof \App\Models\RawMaterial) {
                app(\App\Services\RawMaterialPackService::class)->takeForMemo($material, $qtyTaken, $memo, $userId);
            }

            return MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => $itemType,
                'item_id' => $material->id,
                'item_name' => $material->name,
                'unit' => $material->unit,
                'qty_taken' => $qtyTaken,
                'condition_notes' => $conditionNotes,
            ]);
        });
    }

    private static function addOpened($material, MaterialMemo $memo, int $userId, ?string $conditionNotes): MaterialMemoItem
    {
        return DB::transaction(function () use ($material, $memo, $userId, $conditionNotes) {
            $cycle = $material instanceof RawMaterial && $material->is_shared_pack && $memo->store_id
                ? app(\App\Services\SharedMaterialCycleService::class)->openCycle((int) $material->id, (int) $memo->store_id)
                : null;

            if (! $cycle) {
                throw new \InvalidArgumentException("Tidak ada {$material->name} yang sudah dipakai di toko ini. Pilih barang baru.");
            }

            app(\App\Services\RawMaterialPackService::class)->takeOpenedForMemo($material, $memo, $userId);

            return MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => 'raw_material',
                'item_id' => $material->id,
                'item_name' => $material->name,
                'unit' => $material->unit,
                'qty_taken' => $material->packSize() ?? 1,
                'condition_notes' => $conditionNotes,
                'use_opened' => true,
                'shared_cycle_id' => $cycle->id,
            ]);
        });
    }

    /**
     * @throws \InvalidArgumentException  barang tidak punya kode gulungan
     */
    public static function addInventory(InventoryItem $item, MaterialMemo $memo, ?float $meters, int $userId, ?string $conditionNotes): MaterialMemoItem
    {
        if (! $item->scroll_code_id) {
            throw new \InvalidArgumentException('Barang ini tidak punya kode gulungan terkait.');
        }

        $scrollCode = ScrollCode::findOrFail($item->scroll_code_id);

        // Meter belum diketahui (memo pengajuan: gulungan diserahkan dulu, pemakaian diisi setelah pekerjaan lewat recordPendingMeters()).
        // Sisa gulungan belum berkurang sampai meternya diisi.
        if ($meters === null) {
            return MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => 'inventory_item',
                'item_id' => $item->id,
                'item_name' => $item->name . ' (' . $scrollCode->code . ')',
                'unit' => 'meter',
                'meters_used' => null,
                'scroll_code_usage_id' => null,
                'condition_notes' => $conditionNotes,
            ]);
        }

        return DB::transaction(function () use ($scrollCode, $item, $memo, $meters, $userId, $conditionNotes) {
            $scrollCode->recordUsage($meters, $userId, self::buildNote($memo, 'pemakaian gulungan', $conditionNotes));
            // recordUsage() tidak return baris riwayatnya — ambil yang baru
            // saja (masih di transaction yang sama) supaya bisa dikoreksi/
            // dihapus lagi belakangan kalau ternyata salah input.
            $usage = $scrollCode->usages()->latest('id')->first();

            return MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => 'inventory_item',
                'item_id' => $item->id,
                'item_name' => $item->name . ' (' . $scrollCode->code . ')',
                'unit' => 'meter',
                'meters_used' => $meters,
                'scroll_code_usage_id' => $usage?->id,
                'condition_notes' => $conditionNotes,
            ]);
        });
    }

    /**
     * Isi meter pemakaian gulungan yang diserahkan tanpa meter (sekali saja; koreksi sesudahnya lewat updateInventoryQty()). Baru di sini
     * sisa gulungan berkurang dan riwayat pemakaiannya tercatat.
     *
     * @throws \InvalidArgumentException
     */
    public static function recordPendingMeters(MaterialMemoItem $memoItem, float $meters, int $userId, MaterialMemo $memo): void
    {
        if ($memoItem->item_type !== 'inventory_item') {
            throw new \InvalidArgumentException('Hanya gulungan PPF/WF yang punya meter pemakaian.');
        }

        if ($meters <= 0) {
            throw new \InvalidArgumentException('Meter harus lebih besar dari 0.');
        }

        $scrollCodeId = InventoryItem::find($memoItem->item_id)?->scroll_code_id;
        $scrollCode = $scrollCodeId ? ScrollCode::find($scrollCodeId) : null;

        if (! $scrollCode) {
            throw new \InvalidArgumentException('Kode gulungan aslinya sudah tidak ada di sistem.');
        }

        DB::transaction(function () use ($memoItem, $meters, $userId, $memo, $scrollCode) {
            $locked = MaterialMemoItem::whereKey($memoItem->id)->lockForUpdate()->firstOrFail();

            if ($locked->meters_used !== null) {
                throw new \InvalidArgumentException('Meter untuk gulungan ini sudah diisi. Koreksi lewat Ubah jumlah.');
            }

            $scrollCode->recordUsage($meters, $userId, self::buildNote($memo, 'pemakaian gulungan', $locked->condition_notes));
            $usage = $scrollCode->usages()->latest('id')->first();

            $locked->update(['meters_used' => $meters, 'scroll_code_usage_id' => $usage?->id]);
        });
    }

    /**
     * @param  float|null  $unitCost  Opsional — harga per satuan yang
     *         BENAR untuk barang yang dikembalikan ini. Kalau tidak
     *         diisi, RawMaterial::recordMovement()/ConsumableItem::recordMovement()
     *         otomatis pakai "harga terakhir tersimpan" sebagai perkiraan
     *         (lihat catatan di kedua method itu) — TIDAK ada cara sistem
     *         tahu harga batch asli yang dulu dikonsumsi saat pengambilan
     *         (movement 'out' tidak pernah menyimpan unit_cost), jadi
     *         parameter ini murni supaya admin yang KEBETULAN tahu harga
     *         sebenarnya bisa isi manual, bukan solusi otomatis.
     *
     * @param  string|null  $expiryDate  Tidak dipakai lagi (dipertahankan agar pemanggil lama tidak rusak): bahan baku yang kembali masuk ke
     *         batch asalnya (kedaluwarsanya ikut batch itu), tidak lagi membuka batch baru.
     *
     * @throws \InvalidArgumentException
     */
    public static function returnMaterial(MaterialMemoItem $memoItem, float $qtyReturned, int $userId, MaterialMemo $memo, ?float $unitCost = null, ?string $expiryDate = null, ?string $condition = null): void
    {
        if (! in_array($memoItem->item_type, ['raw_material', 'consumable_item'], true)) {
            throw new \InvalidArgumentException('Jenis barang ini tidak punya alur pengembalian.');
        }

        if ($memoItem->is_non_stock) {
            throw new \InvalidArgumentException('Barang Non Stok tidak perlu dikembalikan.');
        }

        if ($memoItem->qty_returned !== null) {
            throw new \InvalidArgumentException('Pengembalian untuk baris ini sudah pernah dicatat.');
        }

        if ($qtyReturned < 0 || $qtyReturned > (float) $memoItem->qty_taken) {
            throw new \InvalidArgumentException("Jumlah dikembalikan harus antara 0 dan {$memoItem->qty_taken} {$memoItem->unit}.");
        }

        $material = $memoItem->resolveItem();

        if (! $material) {
            throw new \InvalidArgumentException('Barang aslinya sudah tidak ada di sistem.');
        }

        if ($material instanceof RawMaterial && $material->is_shared_pack) {
            // Kemasan yang sudah diambil tidak kembali ke stok (salah ambil: barisnya dihapus). Aplikasi lama tidak mengirim kondisi: ada yang
            // kembali berarti masih ada isinya, tidak ada berarti habis.
            self::returnOpened($material, $memoItem, $condition ?? ($qtyReturned > 0 ? 'used' : 'spent'), $qtyReturned, $userId, $memo);

            return;
        }

        DB::transaction(function () use ($material, $memoItem, $qtyReturned, $userId, $memo, $unitCost, $expiryDate) {
            // Lock baris memo item supaya 2 aksi "kembalikan" yang nyaris
            // bersamaan pada baris yang sama tidak bisa dobel-dobel lolos
            // dari pengecekan qty_returned !== null di atas.
            $locked = MaterialMemoItem::where('id', $memoItem->id)->lockForUpdate()->firstOrFail();

            if ($locked->qty_returned !== null) {
                throw new \InvalidArgumentException('Pengembalian untuk baris ini sudah pernah dicatat.');
            }

            if ($qtyReturned > 0) {
                // Named argument SENGAJA dipakai — RawMaterial::recordMovement()
                // dan ConsumableItem::recordMovement() punya $unitCost di
                // POSISI BERBEDA (ke-7 vs ke-5), lewat posisi biasa bisa
                // salah masuk ke parameter lain (mis. jadi $receivedDate
                // di RawMaterial) karena $material union type keduanya.
                // expiryDate hanya dikenal RawMaterial::recordMovement(); barang habis pakai tidak punya batch.
                if ($material instanceof RawMaterial) {
                    // Bahan baku kembali ke batch asalnya, tidak membuka Batch Penerimaan baru.
                    $material->returnToOriginalBatches($qtyReturned, $userId, self::buildNote($memo, 'pengembalian'), $memo->store_id, $memo->id);
                } else {
                    $material->recordMovement('in', $qtyReturned, $userId, self::buildNote($memo, 'pengembalian'), unitCost: $unitCost, storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
                }
            }

            $locked->update([
                'qty_returned' => $qtyReturned,
                'qty_used' => $locked->qty_taken - $qtyReturned,
            ]);
        });
    }

    /** Kemasan sudah dipakai atau sudah habis: stok tidak bertambah. */
    private static function returnOpened(RawMaterial $material, MaterialMemoItem $memoItem, string $condition, float $qtyReturned, int $userId, MaterialMemo $memo): void
    {
        DB::transaction(function () use ($material, $memoItem, $condition, $qtyReturned, $userId, $memo) {
            $locked = MaterialMemoItem::where('id', $memoItem->id)->lockForUpdate()->firstOrFail();

            if ($locked->qty_returned !== null) {
                throw new \InvalidArgumentException('Pengembalian untuk baris ini sudah pernah dicatat.');
            }

            $count = $locked->use_opened ? 1 : $material->packCount((float) $locked->qty_taken);
            // Jumlah yang diketik (bila ada) = kemasan yang kembali; sisanya habis. Tanpa jumlah, semuanya kembali.
            $returned = $qtyReturned > 0 ? max(1, $material->packCount($qtyReturned)) : $count;
            app(\App\Services\RawMaterialPackService::class)->returnForMemo($material, $returned, max(1, $count), $condition, $memo, $userId);

            $locked->update(['qty_returned' => 0, 'qty_used' => $locked->qty_taken, 'return_condition' => $condition]);

            if ($condition === 'spent') {
                app(\App\Services\SharedMaterialCycleService::class)->closeForItem($locked);
            }
        });
    }

    /**
     * Koreksi pengembalian yang sudah tercatat (audit Memo, 2026-11-02): jumlah dikembalikan diganti dengan yang benar, stok disesuaikan
     * sebesar selisihnya (bertambah bila lebih banyak kembali, berkurang bila lebih sedikit), dan alasannya wajib. Catatan lamanya tidak
     * dihapus: pergerakan stok yang baru bertanda cabang memo dan kejadiannya masuk riwayat baris memo beserta alasan dan pelakunya.
     *
     * @param  string|null  $expiryDate  Hanya untuk bahan baku dan hanya bila jumlah kembali bertambah: kedaluwarsa batch barunya.
     *
     * @throws \InvalidArgumentException
     */
    public static function correctReturn(MaterialMemoItem $memoItem, float $newReturned, int $userId, MaterialMemo $memo, string $note, ?string $expiryDate = null): void
    {
        if (! in_array($memoItem->item_type, ['raw_material', 'consumable_item'], true)) {
            throw new \InvalidArgumentException('Jenis barang ini tidak punya alur pengembalian.');
        }

        if ($memoItem->qty_returned === null) {
            throw new \InvalidArgumentException('Belum ada pengembalian yang tercatat untuk baris ini. Pakai Catat Pengembalian.');
        }

        if (trim($note) === '') {
            throw new \InvalidArgumentException('Alasan koreksi wajib diisi.');
        }

        if (in_array($memoItem->return_condition, ['used', 'spent'], true)) {
            throw new \InvalidArgumentException('Kemasan yang sudah dipakai tidak menambah stok, jadi jumlahnya tidak bisa dikoreksi.');
        }

        if ($newReturned < 0 || $newReturned > (float) $memoItem->qty_taken) {
            throw new \InvalidArgumentException("Jumlah dikembalikan harus antara 0 dan {$memoItem->qty_taken} {$memoItem->unit}.");
        }

        $material = $memoItem->resolveItem();

        if (! $material) {
            throw new \InvalidArgumentException('Barang aslinya sudah tidak ada di sistem.');
        }

        DB::transaction(function () use ($material, $memoItem, $newReturned, $userId, $memo, $note, $expiryDate) {
            $locked = MaterialMemoItem::where('id', $memoItem->id)->lockForUpdate()->firstOrFail();

            if ($locked->qty_returned === null) {
                throw new \InvalidArgumentException('Belum ada pengembalian yang tercatat untuk baris ini. Pakai Catat Pengembalian.');
            }

            $old = (float) $locked->qty_returned;
            $delta = round($newReturned - $old, 2);

            if ($delta === 0.0) {
                throw new \InvalidArgumentException('Jumlah pengembalian sama dengan yang sudah tercatat.');
            }

            $movementNote = self::buildNote($memo, 'koreksi pengembalian', $note);

            if ($delta > 0) {
                if ($material instanceof RawMaterial) {
                    $material->returnToOriginalBatches($delta, $userId, $movementNote, $memo->store_id, $memo->id);
                } else {
                    $material->recordMovement('in', $delta, $userId, $movementNote, storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
                }
            } else {
                $material->recordMovement('out', abs($delta), $userId, $movementNote, storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
            }

            $locked->update([
                'qty_returned' => $newReturned,
                'qty_used' => (float) $locked->qty_taken - $newReturned,
            ]);

            activity('material_memo_item')
                ->performedOn($locked)
                ->causedBy(\App\Models\User::find($userId))
                ->event('return_corrected')
                ->log("Pengembalian \"{$locked->item_name}\" dikoreksi dari {$old} menjadi {$newReturned} {$locked->unit} — {$note}");
        });
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function updateMaterialQty(MaterialMemoItem $memoItem, float $newQty, int $userId, MaterialMemo $memo, ?float $unitCost = null): void
    {
        if ($newQty <= 0) {
            throw new \InvalidArgumentException('Jumlah harus lebih besar dari 0.');
        }

        $material = $memoItem->resolveItem();

        if (! $material) {
            throw new \InvalidArgumentException('Barang aslinya sudah tidak ada di sistem.');
        }

        // Koreksi jumlah hanya oleh akses penuh; boleh di luar kelipatan (tercatat di riwayat aktivitas).
        if ($material instanceof \App\Models\RawMaterial) {
            $material->assertWithdrawalMultiple($newQty, $userId, null, allowFullAccessWithoutNote: true);
        }

        if ($memoItem->use_opened) {
            throw new \InvalidArgumentException('Barang yang sudah dipakai tidak punya jumlah untuk diubah.');
        }

        DB::transaction(function () use ($material, $memoItem, $newQty, $userId, $memo, $unitCost) {
            $locked = MaterialMemoItem::where('id', $memoItem->id)->lockForUpdate()->firstOrFail();

            if ($locked->qty_returned !== null) {
                throw new \InvalidArgumentException('Baris ini sudah ada pengembaliannya — tidak bisa diedit lagi. Kalau memang salah, hubungi admin.');
            }

            $delta = round($newQty - (float) $locked->qty_taken, 2);

            if ($delta === 0.0) {
                return;
            }

            if ($locked->is_non_stock) {
                $locked->update(['qty_taken' => $newQty]);

                return;
            }

            $note = self::buildNote($memo, 'koreksi jumlah');

            if ($delta > 0) {
                $material->recordMovement('out', $delta, $userId, $note, storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
            } else {
                // Named argument — lihat catatan di returnMaterial().
                $material->recordMovement('in', abs($delta), $userId, $note, unitCost: $unitCost, storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
            }

            $locked->update(['qty_taken' => $newQty]);
        });
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function updateInventoryQty(MaterialMemoItem $memoItem, float $newMeters, MaterialMemo $memo): void
    {
        if ($newMeters <= 0) {
            throw new \InvalidArgumentException('Jumlah harus lebih besar dari 0.');
        }

        if ($memoItem->meters_used === null) {
            throw new \InvalidArgumentException('Meter gulungan ini belum diisi. Isi meter pemakaiannya dulu.');
        }

        $scrollCodeId = InventoryItem::find($memoItem->item_id)?->scroll_code_id;
        $scrollCode = $scrollCodeId ? ScrollCode::find($scrollCodeId) : null;

        if (! $scrollCode) {
            throw new \InvalidArgumentException('Kode gulungan aslinya sudah tidak ada di sistem.');
        }

        $oldMeters = (float) $memoItem->meters_used;
        $delta = round($newMeters - $oldMeters, 2);

        if ($delta === 0.0) {
            return;
        }

        DB::transaction(function () use ($scrollCode, $memoItem, $newMeters, $delta, $memo) {
            $locked = ScrollCode::where('id', $scrollCode->id)->lockForUpdate()->firstOrFail();

            if ($delta > (float) $locked->remaining_length_meters) {
                throw new \InvalidArgumentException("Meter tidak cukup — sisa panjang gulungan cuma {$locked->remaining_length_meters} meter.");
            }

            $remaining = round((float) $locked->remaining_length_meters - $delta, 2);

            if ($remaining > (float) $locked->total_length_meters + 0.01) {
                // Selisih koreksi lebih besar dari total panjang gulungan
                // itu sendiri — tanda data sudah tidak konsisten, tolak
                // daripada diam-diam dipotong (silent clamp).
                throw new \InvalidArgumentException('Koreksi ini membuat sisa panjang melebihi total panjang gulungan — periksa lagi data gulungannya.');
            }

            $remaining = min($remaining, (float) $locked->total_length_meters);
            $wasUsedByThis = $locked->status === 'used' && self::isLatestUsage($locked->id, $memoItem->scroll_code_usage_id);

            $locked->update([
                'remaining_length_meters' => $remaining,
                // Status 'used' cuma dibuka lagi kalau baris YANG SEDANG
                // DIKOREKSI ini adalah pemakaian PALING TERAKHIR di
                // gulungan itu — kalau ada pemakaian lain yang lebih baru
                // (mis. staff lain sudah pakai sisa gulungan ini juga),
                // status 'used' dibiarkan apa adanya supaya tidak salah
                // "membuka" gulungan yang sebenarnya sudah benar-benar habis.
                'status' => $remaining <= 0 ? 'used' : ($wasUsedByThis ? 'allocated' : $locked->status),
                'used_at' => $remaining <= 0 ? ($locked->used_at ?? now()) : ($wasUsedByThis ? null : $locked->used_at),
            ]);

            if ($memoItem->scroll_code_usage_id) {
                ScrollCodeUsage::where('id', $memoItem->scroll_code_usage_id)
                    ->update(['meters' => $newMeters, 'note' => self::buildNote($memo, 'koreksi jumlah')]);
            }

            $memoItem->update(['meters_used' => $newMeters]);
        });
    }

    /**
     * Ambil potongan sisa (wasted) PPF untuk booking di memo ini. Potongan tidak mengubah stok maupun nilai uang; yang dicatat adalah
     * potongan mana (tertaut ke kode roll asalnya, jadi garansi tetap bisa dilacak) dan bagian mobil yang dikerjakan.
     *
     * @throws \InvalidArgumentException
     */
    public static function addOffcut(ScrollCodeOffcut $offcut, MaterialMemo $memo, string $carPart, int $userId, ?string $conditionNotes): MaterialMemoItem
    {
        $carPart = trim($carPart);

        if ($carPart === '') {
            throw new \InvalidArgumentException('Bagian mobil yang dikerjakan wajib diisi.');
        }

        return DB::transaction(function () use ($offcut, $memo, $carPart, $userId, $conditionNotes) {
            $locked = ScrollCodeOffcut::where('id', $offcut->id)->lockForUpdate()->with('scrollCode:id,code')->firstOrFail();

            if ($locked->status !== ScrollCodeOffcut::STORED) {
                throw new \InvalidArgumentException('Potongan ini sudah tidak tersimpan (terpakai atau dibuang).');
            }

            if ($memo->store_id && $locked->store_id && (int) $memo->store_id !== (int) $locked->store_id) {
                throw new \InvalidArgumentException('Potongan ini disimpan di toko lain.');
            }

            if ($locked->hasSize()) {
                throw new \InvalidArgumentException('Sisa ini berukuran: catat lewat barang rollnya dengan ukuran potongan, bukan lewat memo.');
            }

            $item = MaterialMemoItem::create([
                'material_memo_id' => $memo->id,
                'item_type' => 'offcut',
                'item_id' => $locked->id,
                'item_name' => $locked->label(),
                'unit' => 'potong',
                'qty_taken' => 1,
                'condition_notes' => $conditionNotes,
                'car_part' => $carPart,
            ]);

            $locked->update([
                'status' => ScrollCodeOffcut::USED,
                'used_in_memo_item_id' => $item->id,
                'car_part' => $carPart,
                'used_at' => now(),
                'used_by' => $userId,
            ]);

            return $item;
        });
    }

    private static function reverseOffcutItem(MaterialMemoItem $memoItem): void
    {
        DB::transaction(function () use ($memoItem) {
            $offcut = ScrollCodeOffcut::where('id', $memoItem->item_id)->lockForUpdate()->first();

            // Hanya dikembalikan bila potongan itu memang sedang dipakai oleh baris ini (bukan dibuang atau dipakai baris lain).
            if ($offcut && $offcut->status === ScrollCodeOffcut::USED && (int) $offcut->used_in_memo_item_id === (int) $memoItem->id) {
                $offcut->update([
                    'status' => ScrollCodeOffcut::STORED,
                    'used_in_memo_item_id' => null,
                    'car_part' => null,
                    'used_at' => null,
                    'used_by' => null,
                ]);
            }
        });
    }

    public static function reverseItem(MaterialMemoItem $memoItem, ?int $userId, MaterialMemo $memo): void
    {
        if ($memoItem->item_type === 'offcut') {
            self::reverseOffcutItem($memoItem);
        } elseif ($memoItem->item_type === 'inventory_item') {
            self::reverseInventoryItem($memoItem);
        } else {
            self::reverseMaterialItem($memoItem, $userId, $memo);
        }
    }

    private static function reverseMaterialItem(MaterialMemoItem $memoItem, ?int $userId, MaterialMemo $memo): void
    {
        $material = $memoItem->resolveItem();

        // Non Stok tidak pernah memotong stok, jadi tidak ada yang dikembalikan.
        if (! $material || $memoItem->is_non_stock) {
            return;
        }

        // Baris "yang sudah dipakai" juga tidak memotong stok: hanya kemasannya yang kembali ke gudang.
        if ($memoItem->use_opened) {
            app(\App\Services\RawMaterialPackService::class)->releaseForMemo($material, $memo, $userId, true);

            return;
        }

        // Kalau sudah ada pengembalian, yang masih "keluar" dari stok cuma
        // qty_used (qty_taken - qty_returned) — qty_returned-nya sendiri
        // sudah balik ke stok lewat returnMaterial(), jangan dikembalikan dobel.
        $stillOut = $memoItem->qty_returned !== null
            ? (float) $memoItem->qty_used
            : (float) $memoItem->qty_taken;

        if ($material instanceof \App\Models\RawMaterial) {
            app(\App\Services\RawMaterialPackService::class)->releaseForMemo($material, $memo, $userId);
        }

        if ($stillOut > 0) {
            $material->recordMovement('in', $stillOut, $userId, self::buildNote($memo, 'baris dihapus'), storeId: $memo->store_id, sourceType: 'memo', sourceId: $memo->id);
        }
    }

    private static function reverseInventoryItem(MaterialMemoItem $memoItem): void
    {
        $scrollCodeId = InventoryItem::find($memoItem->item_id)?->scroll_code_id;
        $scrollCode = $scrollCodeId ? ScrollCode::find($scrollCodeId) : null;

        if (! $scrollCode) {
            return;
        }

        // Lewat ScrollCode::reverseUsage() — method KANONIK yang juga
        // mengurangi usage_count (SEBELUMNYA method ini duplikat logika
        // manual dari sebelum reverseUsage() ada, dan TIDAK PERNAH
        // menyentuh usage_count sama sekali, jadi tiap baris memo PPF/WF
        // yang dihapus bikin usage_count ScrollCode makin menyimpang dari
        // jumlah riwayat pemakaian yang sebenarnya masih ada).
        if ($memoItem->scroll_code_usage_id) {
            $usage = ScrollCodeUsage::find($memoItem->scroll_code_usage_id);

            if ($usage) {
                $scrollCode->reverseUsage($usage);

                return;
            }
        }

        // Fallback untuk baris memo LAMA yang dibuat sebelum kolom
        // scroll_code_usage_id ada (tidak ada baris usage utuh untuk
        // dikaitkan) — usage_count TIDAK bisa dikoreksi di jalur ini
        // karena tidak ada baris usage yang menunjukkan kontribusinya.
        DB::transaction(function () use ($scrollCode, $memoItem) {
            $locked = ScrollCode::where('id', $scrollCode->id)->lockForUpdate()->firstOrFail();
            $meters = (float) $memoItem->meters_used;
            $remaining = min(
                round((float) $locked->remaining_length_meters + $meters, 2),
                (float) $locked->total_length_meters
            );
            $wasUsedByThis = $locked->status === 'used' && self::isLatestUsage($locked->id, $memoItem->scroll_code_usage_id);

            $locked->update([
                'remaining_length_meters' => $remaining,
                'status' => $remaining > 0 && $wasUsedByThis ? 'allocated' : $locked->status,
                'used_at' => $remaining > 0 && $wasUsedByThis ? null : $locked->used_at,
            ]);
        });
    }

    /**
     * Cek apakah $usageId adalah baris riwayat PALING BARU untuk gulungan
     * ini (dibandingkan dari id, karena auto-increment = urutan waktu).
     * Kalau ada baris riwayat lain yang lebih baru (id lebih besar), berarti
     * ada pemakaian lain setelah baris ini — jangan diam-diam buka lagi
     * status 'used' gulungannya.
     */
    private static function isLatestUsage(int $scrollCodeId, ?int $usageId): bool
    {
        if (! $usageId) {
            return false;
        }

        $latestId = ScrollCodeUsage::where('scroll_code_id', $scrollCodeId)->max('id');

        return $latestId !== null && (int) $latestId === $usageId;
    }

    /**
     * Membalik SEMUA baris di 1 memo — dipakai saat memo utuh dihapus,
     * supaya stok/sisa meter yang sudah terpakai tetap dikembalikan
     * (bukan cuma cascade-delete baris DB tanpa efek balik stok).
     */
    public static function reverseAllItems(MaterialMemo $memo, ?int $userId): void
    {
        foreach ($memo->items as $item) {
            self::reverseItem($item, $userId, $memo);
        }
    }
}
