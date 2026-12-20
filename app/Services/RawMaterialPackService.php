<?php

namespace App\Services;

use App\Models\MaterialMemo;
use App\Models\RawMaterial;
use App\Models\RawMaterialPack;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Kemasan bernomor untuk Bahan Pakai Bersama (keputusan pemilik 2026-12-19): nomor dibuat otomatis saat penerimaan stok, label QR ditempel
 * di tiap kemasan, dan status kemasan (baru, diambil, dibuka, habis) dicatat saat diambil, dikembalikan, atau habis. Ini hanya lapisan
 * pelacakan fisik: stok dan HPP tetap lewat stok bahan dan memo. Tanpa angka sisa (hanya status).
 *
 * Terhubung dengan memo (ambil/kembali/batal), dengan Siklus Kemasan (kemasan habis menutup siklus biayanya dan sebaliknya), dan dengan stok
 * (opname/barang terbuang menyesuaikan jumlah kemasan di gudang lewat reconcile()).
 */
class RawMaterialPackService
{
    /** Kemasan baru dari penerimaan stok bahan pakai bersama (satu kemasan per satuan penuh). */
    public function createForReceipt(RawMaterial $material, float $quantity, ?int $batchId, ?int $storeId, ?int $userId, ?string $receivedDate = null): int
    {
        if (! $material->is_shared_pack) {
            return 0;
        }

        return $this->create($material, (int) floor($quantity), $batchId, $storeId, $userId, $receivedDate);
    }

    /**
     * Menyamakan jumlah kemasan di gudang (baru + dibuka) dengan stok: yang kurang dibuatkan, yang berlebih (stok berkurang lewat opname atau
     * barang terbuang) ditandai habis, kemasan baru dan terbaru lebih dulu. Kemasan yang sedang dibawa memo tidak dihitung (stoknya sudah keluar).
     *
     * @return array{created: int, ended: int}
     */
    public function reconcile(RawMaterial $material, ?int $userId): array
    {
        if (! $material->is_shared_pack) {
            return ['created' => 0, 'ended' => 0];
        }

        return DB::transaction(function () use ($material, $userId) {
            $target = (int) floor((float) RawMaterial::whereKey($material->id)->value('current_stock'));
            $inWarehouse = RawMaterialPack::where('raw_material_id', $material->id)->whereIn('status', [RawMaterialPack::STATUS_BARU, RawMaterialPack::STATUS_DIBUKA])->lockForUpdate()->get();
            $diff = $target - $inWarehouse->count();

            if ($diff > 0) {
                return ['created' => $this->create($material, $diff, null, null, $userId, null), 'ended' => 0];
            }

            $ended = 0;

            if ($diff < 0) {
                $surplus = $inWarehouse->sortBy([fn ($a, $b) => ($a->status === RawMaterialPack::STATUS_BARU ? 0 : 1) <=> ($b->status === RawMaterialPack::STATUS_BARU ? 0 : 1), fn ($a, $b) => $b->id <=> $a->id])->take(-$diff);

                foreach ($surplus as $pack) {
                    $pack->update(['status' => RawMaterialPack::STATUS_HABIS, 'finished_at' => now()]);
                    $pack->events()->create(['event' => 'habis', 'user_id' => $userId, 'note' => 'Disesuaikan dengan stok']);
                    $ended++;
                }
            }

            return ['created' => 0, 'ended' => $ended];
        });
    }

    /** Alias untuk tombol "Sinkronkan dengan Stok" di panel. */
    public function createFromStock(RawMaterial $material, ?int $userId): array
    {
        if (! $material->is_shared_pack) {
            throw new RuntimeException('Kemasan bernomor hanya untuk Bahan Pakai Bersama.');
        }

        return $this->reconcile($material, $userId);
    }

    private function create(RawMaterial $material, int $count, ?int $batchId, ?int $storeId, ?int $userId, ?string $receivedDate): int
    {
        if ($count < 1) {
            return 0;
        }

        return DB::transaction(function () use ($material, $count, $batchId, $storeId, $userId, $receivedDate) {
            for ($i = 0; $i < $count; $i++) {
                $pack = RawMaterialPack::create([
                    'raw_material_id' => $material->id,
                    'raw_material_batch_id' => $batchId,
                    'store_id' => $storeId,
                    'code' => 'T' . bin2hex(random_bytes(8)),
                    'status' => RawMaterialPack::STATUS_BARU,
                    'received_date' => $receivedDate ?? now()->toDateString(),
                ]);
                $pack->update(['code' => 'PK-' . str_pad((string) $pack->id, 6, '0', STR_PAD_LEFT)]);
                $pack->events()->create(['event' => 'dibuat', 'user_id' => $userId]);
            }

            return $count;
        });
    }

    /** Kemasan yang akan diserahkan memo: yang sudah dibuka lebih dulu, lalu yang paling lama diterima (toko memo atau tanpa toko). */
    private function pick(RawMaterial $material, int $count, ?int $storeId, bool $lock)
    {
        $query = RawMaterialPack::where('raw_material_id', $material->id)
            ->whereIn('status', [RawMaterialPack::STATUS_DIBUKA, RawMaterialPack::STATUS_BARU])
            ->where(fn ($q) => $q->whereNull('store_id')->orWhere('store_id', $storeId))
            ->orderByRaw("FIELD(status, 'dibuka', 'baru')")->orderBy('received_date')->orderBy('id')
            ->limit($count);

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    /**
     * Kode kemasan yang akan ditunjuk saat memo diserahkan (tanpa mengubah apa pun), supaya gudang menyerahkan kemasan fisik yang sama.
     *
     * @return list<string>
     */
    public function suggestForMemo(RawMaterial $material, float $qty, ?int $storeId): array
    {
        $count = (int) floor($qty);

        return $material->is_shared_pack && $count > 0 ? $this->pick($material, $count, $storeId, false)->pluck('code')->all() : [];
    }

    /**
     * Memo menyerahkan bahan pakai bersama: kemasan ditandai diambil (yang sudah dibuka lebih dulu). Kemasan yang belum bernomor atau kurang
     * dari jumlahnya dilewati tanpa galat: pencatatan stok tidak boleh terhambat pelacakan fisik.
     *
     * @return list<string> kode kemasan yang ditandai diambil
     */
    public function takeForMemo(RawMaterial $material, float $qty, MaterialMemo $memo, ?int $userId): array
    {
        $count = (int) floor($qty);

        if (! $material->is_shared_pack || $count < 1) {
            return [];
        }

        return DB::transaction(function () use ($material, $count, $memo, $userId) {
            $packs = $this->pick($material, $count, $memo->store_id, true);

            foreach ($packs as $pack) {
                $pack->update([
                    'status' => RawMaterialPack::STATUS_DIAMBIL,
                    'opened_at' => $pack->opened_at ?? now(),
                    'taken_at' => now(),
                    'taken_by_user_id' => $memo->taken_by_user_id ?? $userId,
                    'material_memo_id' => $memo->id,
                ]);
                $pack->events()->create(['event' => 'diambil', 'user_id' => $userId, 'note' => 'Memo #' . $memo->id]);
            }

            return $packs->pluck('code')->all();
        });
    }

    /**
     * Pengembalian sisa lewat memo: sebanyak jumlah yang kembali dari kemasan yang dibawa memo itu menjadi "dibuka" di gudang; sisanya
     * (diambil dikurangi dikembalikan) pasti habis terpakai, jadi ditandai habis. Siklus biayanya TIDAK ditutup di sini: tetap terbuka sampai
     * kemasan berikutnya diambil atau ditandai habis, supaya admin masih bisa mencentang booking yang memakainya.
     */
    public function returnForMemo(RawMaterial $material, float $returned, MaterialMemo $memo, ?int $userId, float $taken = 0): int
    {
        if (! $material->is_shared_pack) {
            return 0;
        }

        $returnCount = (int) floor($returned);
        $usedCount = max(0, (int) floor($taken) - $returnCount);

        return DB::transaction(function () use ($material, $returnCount, $usedCount, $memo, $userId) {
            $carried = RawMaterialPack::where('raw_material_id', $material->id)->where('material_memo_id', $memo->id)
                ->where('status', RawMaterialPack::STATUS_DIAMBIL)->orderBy('taken_at')->orderBy('id')->lockForUpdate()->get();

            foreach ($carried->take($returnCount) as $pack) {
                $pack->update(['status' => RawMaterialPack::STATUS_DIBUKA, 'taken_at' => null, 'taken_by_user_id' => null, 'material_memo_id' => null]);
                $pack->events()->create(['event' => 'dikembalikan', 'user_id' => $userId, 'note' => 'Memo #' . $memo->id]);
            }

            foreach ($carried->slice($returnCount)->take($usedCount) as $pack) {
                $this->markSpent($pack, $userId, 'Memo #' . $memo->id . ': tidak dikembalikan, habis terpakai');
            }

            return min($returnCount, $carried->count());
        });
    }

    /** Siklus ditandai habis manual: kemasan yang masih dibawa memo siklus itu ikut habis. */
    public function finishCarriedForMemo(int $materialId, int $memoId, ?int $userId): int
    {
        return DB::transaction(function () use ($materialId, $memoId, $userId) {
            $packs = RawMaterialPack::where('raw_material_id', $materialId)->where('material_memo_id', $memoId)
                ->where('status', RawMaterialPack::STATUS_DIAMBIL)->lockForUpdate()->get();

            foreach ($packs as $pack) {
                $this->markSpent($pack, $userId, 'Siklus kemasan ditandai habis');
            }

            return $packs->count();
        });
    }

    private function markSpent(RawMaterialPack $pack, ?int $userId, string $note): void
    {
        // material_memo_id dipertahankan supaya kemasan habis tetap tertaut ke memo (dan siklus) asalnya.
        $pack->update(['status' => RawMaterialPack::STATUS_HABIS, 'finished_at' => now(), 'taken_at' => null, 'taken_by_user_id' => null]);
        $pack->events()->create(['event' => 'habis', 'user_id' => $userId, 'note' => $note]);
    }

    /** Baris memo dibatalkan: kemasan yang masih dibawa memo itu kembali ke gudang sebagaimana sebelum diambil (belum pernah dibuka = baru). */
    public function releaseForMemo(RawMaterial $material, MaterialMemo $memo, ?int $userId): int
    {
        if (! $material->is_shared_pack) {
            return 0;
        }

        return DB::transaction(function () use ($material, $memo, $userId) {
            $packs = RawMaterialPack::where('raw_material_id', $material->id)->where('material_memo_id', $memo->id)
                ->where('status', RawMaterialPack::STATUS_DIAMBIL)->lockForUpdate()->get();

            foreach ($packs as $pack) {
                $wasOpened = $pack->events()->where('event', 'dikembalikan')->exists();
                $pack->update(['status' => $wasOpened ? RawMaterialPack::STATUS_DIBUKA : RawMaterialPack::STATUS_BARU, 'opened_at' => $wasOpened ? $pack->opened_at : null, 'taken_at' => null, 'taken_by_user_id' => null, 'material_memo_id' => null]);
                $pack->events()->create(['event' => 'dikembalikan', 'user_id' => $userId, 'note' => 'Memo #' . $memo->id . ' dibatalkan']);
            }

            return $packs->count();
        });
    }

    public function find(string $code): ?RawMaterialPack
    {
        $code = strtoupper(trim($code));

        return $code === '' ? null : RawMaterialPack::with('material:id,name,unit')->where('code', $code)->first();
    }

    /** Kemasan diambil dari gudang (baru atau yang sudah dibuka). */
    public function take(RawMaterialPack $pack, ?int $userId, ?string $note = null): RawMaterialPack
    {
        return $this->transition($pack, [RawMaterialPack::STATUS_BARU, RawMaterialPack::STATUS_DIBUKA], 'Hanya kemasan yang ada di gudang yang bisa diambil.', function (RawMaterialPack $pack) use ($userId) {
            $pack->update([
                'status' => RawMaterialPack::STATUS_DIAMBIL,
                'opened_at' => $pack->opened_at ?? now(),
                'taken_at' => now(),
                'taken_by_user_id' => $userId,
            ]);
        }, 'diambil', $userId, $note);
    }

    /** Kemasan dikembalikan ke gudang dan menjadi kemasan "dibuka" yang dipakai dulu. */
    public function returnToWarehouse(RawMaterialPack $pack, ?int $userId, ?string $note = null): RawMaterialPack
    {
        return $this->transition($pack, [RawMaterialPack::STATUS_DIAMBIL], 'Hanya kemasan yang sedang dibawa yang bisa dikembalikan.', function (RawMaterialPack $pack) {
            $pack->update(['status' => RawMaterialPack::STATUS_DIBUKA, 'taken_at' => null, 'taken_by_user_id' => null, 'material_memo_id' => null]);
        }, 'dikembalikan', $userId, $note);
    }

    /**
     * Kemasan habis dipakai (dari yang dibawa atau yang sudah dibuka di gudang). Kalau kemasan ini dibawa sebuah memo dan semua kemasan memo
     * itu sudah habis, siklus biayanya ikut ditutup (keputusan pemilik 2026-12-19: status fisik dan perhitungan biaya selaras).
     */
    public function finish(RawMaterialPack $pack, ?int $userId, ?string $note = null): RawMaterialPack
    {
        $result = $this->transition($pack, [RawMaterialPack::STATUS_DIAMBIL, RawMaterialPack::STATUS_DIBUKA], 'Kemasan harus dibuka atau sedang dibawa untuk ditandai habis.', function (RawMaterialPack $pack) {
            $pack->update(['status' => RawMaterialPack::STATUS_HABIS, 'finished_at' => now(), 'taken_at' => null, 'taken_by_user_id' => null]);
        }, 'habis', $userId, $note);

        if ($result->material_memo_id) {
            app(SharedMaterialCycleService::class)->closeIfCarriedPacksSpent((int) $result->raw_material_id, (int) $result->material_memo_id, $userId);
        }

        return $result;
    }

    /** @param  list<string>  $from */
    private function transition(RawMaterialPack $pack, array $from, string $error, callable $apply, string $event, ?int $userId, ?string $note): RawMaterialPack
    {
        return DB::transaction(function () use ($pack, $from, $error, $apply, $event, $userId, $note) {
            $locked = RawMaterialPack::whereKey($pack->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $from, true)) {
                throw new RuntimeException($error . ' Status sekarang: ' . $locked->statusLabel() . '.');
            }

            $apply($locked);
            $locked->events()->create(['event' => $event, 'user_id' => $userId, 'note' => $note !== null && trim($note) !== '' ? trim($note) : null]);

            return $locked->fresh(['material:id,name,unit']);
        });
    }
}
