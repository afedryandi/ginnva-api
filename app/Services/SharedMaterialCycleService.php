<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\SharedMaterialCycle;
use App\Models\Spk;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Siklus kemasan bahan pakai bersama (permintaan pemilik 2026-11-30): tabung semprot dan clay tidak bisa diambil sedikit-sedikit dan pemakaiannya per mobil
 * tidak pasti, jadi yang dicatat adalah berapa booking yang dilayani satu kemasan sampai habis.
 *
 * - Tiap pengambilan kemasan baru di memo membuka satu siklus. Bisa lebih dari satu yang terbuka (tiap installer membawa kemasannya).
 * - Baris memo "yang sudah dipakai" menautkan booking memo itu ke siklus yang terbuka, tanpa membuka siklus baru.
 * - Siklus ditutup kalau kemasannya ditandai habis, atau dikembalikan dengan kondisi "sudah habis".
 * - Biaya per booking = biaya siklus dibagi jumlah booking yang dilayani, baru setelah siklus ditutup. Barang memo bahan ini tidak dinilai per booking.
 */
class SharedMaterialCycleService
{
    /** Dipanggil saat barang memo dibuat atau berubah: membuka siklus baru, atau memperbarui jumlah dan biaya siklus barang itu. */
    public function syncFromMemoItem(MaterialMemoItem $item): void
    {
        if ($item->item_type !== 'raw_material') {
            return;
        }

        $material = RawMaterial::find($item->item_id);

        if (! $material || ! $material->is_shared_pack) {
            return;
        }

        $storeId = $item->memo?->store_id;

        if (! $storeId) {
            return;
        }

        if ($item->use_opened) {
            $this->linkBooking($item);

            return;
        }

        $net = max(0.0, (float) $item->qty_taken - (float) $item->qty_returned);

        DB::transaction(function () use ($item, $material, $storeId, $net) {
            $existing = SharedMaterialCycle::where('material_memo_item_id', $item->id)->lockForUpdate()->first();

            if ($net <= 0) {
                if ($existing) {
                    $this->remove($existing);
                }

                return;
            }

            $unitCost = $material->unit_cost === null ? null : (float) $material->unit_cost;
            $payload = ['quantity' => $net, 'unit_cost' => $unitCost, 'total_cost' => $unitCost === null ? null : round($net * $unitCost, 2)];

            if ($existing) {
                $existing->update($existing->unit_cost !== null ? ['quantity' => $net, 'total_cost' => round($net * (float) $existing->unit_cost, 2)] : $payload);

                return;
            }

            $cycle = SharedMaterialCycle::create($payload + [
                'store_id' => $storeId,
                'raw_material_id' => $material->id,
                'material_memo_item_id' => $item->id,
                'opened_at' => now(),
            ]);

            // Booking pada memo ini otomatis ikut dilayani; booking lain ditambahkan admin di memo (Atur Booking).
            if ($item->memo?->booking_id) {
                DB::table('shared_material_cycle_bookings')->insertOrIgnore(['shared_material_cycle_id' => $cycle->id, 'booking_id' => $item->memo->booking_id, 'marked_by' => $item->memo->created_by, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    /**
     * Kemasan habis sebelum kemasan berikutnya diambil: siklus ditutup manual (jalur kedua selain pengambilan kemasan baru lewat memo).
     * Hanya siklus yang masih terbuka; siklus yang sudah ditutup tidak bisa dibuka lagi (angka biaya per booking tidak boleh berubah-ubah),
     * salah tandai dikoreksi lewat memonya. Dikunci di dalam transaksi supaya dua klik bersamaan tidak menutup dua kali.
     *
     * @throws \RuntimeException bila siklus sudah ditutup
     */
    public function closeManually(SharedMaterialCycle $cycle, ?User $by = null): SharedMaterialCycle
    {
        return DB::transaction(function () use ($cycle, $by) {
            $locked = SharedMaterialCycle::whereKey($cycle->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new \RuntimeException('Siklus ini sudah ditandai habis.');
            }

            $locked->update(['closed_at' => now()]);

            // Kemasan fisik yang masih dibawa memo siklus ini ikut ditandai habis (status fisik dan biaya selaras).
            $memoId = MaterialMemoItem::where('id', $locked->material_memo_item_id)->value('material_memo_id');

            if ($memoId) {
                app(RawMaterialPackService::class)->finishCarriedForMemo((int) $locked->raw_material_id, (int) $memoId, $by?->id);
            }

            activity()
                ->performedOn($locked)
                ->causedBy($by)
                ->withProperties(['bahan' => $locked->material?->name, 'booking' => $locked->bookingCount()])
                ->log('Siklus kemasan ditandai habis secara manual');

            return $locked->refresh();
        });
    }

    /**
     * Kemasan bernomor milik memo ini sudah habis semua (tidak ada yang masih dibawa): siklus terbuka bahan itu dari memo tersebut ditutup,
     * sama seperti ditandai habis manual. Tidak melakukan apa-apa bila siklusnya sudah tertutup atau milik memo lain.
     */
    public function closeIfCarriedPacksSpent(int $materialId, int $memoId, ?int $userId = null): bool
    {
        if (\App\Models\RawMaterialPack::where('raw_material_id', $materialId)->where('material_memo_id', $memoId)->where('status', \App\Models\RawMaterialPack::STATUS_DIAMBIL)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($materialId, $memoId, $userId) {
            $cycle = SharedMaterialCycle::where('raw_material_id', $materialId)->whereNull('closed_at')
                ->where(fn ($q) => $q->whereIn('material_memo_item_id', MaterialMemoItem::where('material_memo_id', $memoId)->select('id'))
                    ->orWhereIn('id', MaterialMemoItem::where('material_memo_id', $memoId)->whereNotNull('shared_cycle_id')->select('shared_cycle_id')))
                ->lockForUpdate()->first();

            if (! $cycle) {
                return false;
            }

            $cycle->update(['closed_at' => now()]);

            activity()->performedOn($cycle)->causedBy($userId ? User::find($userId) : null)
                ->withProperties(['bahan' => $cycle->material?->name, 'booking' => $cycle->bookingCount()])
                ->log('Siklus kemasan ditutup karena kemasannya habis');

            return true;
        });
    }

    /** Kemasan terbuka yang ditawarkan lebih dulu: yang sudah kembali ke gudang, lalu yang paling lama dibuka. */
    public function openCycle(int $materialId, int $storeId): ?SharedMaterialCycle
    {
        return SharedMaterialCycle::where('raw_material_id', $materialId)->where('store_id', $storeId)->whereNull('closed_at')
            ->orderByRaw('EXISTS (SELECT 1 FROM material_memo_items i WHERE i.id = shared_material_cycles.material_memo_item_id AND i.return_condition = ?) DESC', ['used'])
            ->orderBy('opened_at')->orderBy('id')->first();
    }

    /** Baris "yang sudah dipakai": booking memonya ikut menanggung biaya kemasan itu. */
    private function linkBooking(MaterialMemoItem $item): void
    {
        $bookingId = $item->memo?->booking_id;

        if ($bookingId && $item->shared_cycle_id) {
            DB::table('shared_material_cycle_bookings')->insertOrIgnore(['shared_material_cycle_id' => $item->shared_cycle_id, 'booking_id' => $bookingId, 'marked_by' => $item->memo->created_by, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Kemasan baris ini dinyatakan habis: siklusnya ditutup. */
    public function closeForItem(MaterialMemoItem $item): void
    {
        SharedMaterialCycle::whereNull('closed_at')
            ->where(fn ($q) => $item->shared_cycle_id ? $q->whereKey($item->shared_cycle_id) : $q->where('material_memo_item_id', $item->id))
            ->update(['closed_at' => now()]);
    }

    /**
     * Admin mengatur booking yang dilayani satu kemasan langsung dari memo (menggantikan centang di SPK, keputusan pemilik 2026-12-19).
     * Hanya siklus yang masih terbuka (angka biaya per booking tidak berubah setelah kemasan habis) dan hanya booking di toko siklus itu.
     *
     * @param  list<int>  $bookingIds
     *
     * @throws \RuntimeException
     */
    public function syncBookings(SharedMaterialCycle $cycle, array $bookingIds, ?User $by = null): SharedMaterialCycle
    {
        return DB::transaction(function () use ($cycle, $bookingIds, $by) {
            $locked = SharedMaterialCycle::whereKey($cycle->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new \RuntimeException('Kemasan ini sudah habis, daftar bookingnya tidak bisa diubah lagi.');
            }

            $valid = Booking::withoutGlobalScopes()->where('store_id', $locked->store_id)->whereIn('id', $bookingIds)->where('status', '!=', 'cancelled')->pluck('id')->all();

            if (count($valid) !== count(array_unique($bookingIds))) {
                throw new \RuntimeException('Ada booking yang bukan dari toko ini atau sudah dibatalkan.');
            }

            $existing = DB::table('shared_material_cycle_bookings')->where('shared_material_cycle_id', $locked->id)->pluck('booking_id')->all();

            DB::table('shared_material_cycle_bookings')->where('shared_material_cycle_id', $locked->id)->whereNotIn('booking_id', $valid)->delete();

            foreach (array_diff($valid, $existing) as $bookingId) {
                DB::table('shared_material_cycle_bookings')->insert(['shared_material_cycle_id' => $locked->id, 'booking_id' => $bookingId, 'marked_by' => $by?->id, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $locked;
        });
    }

    /** Barang memo dihapus: siklusnya ikut hilang, dan siklus sebelumnya dibuka lagi bila yang dihapus sedang terbuka. */
    public function forgetMemoItem(MaterialMemoItem $item): void
    {
        // Baris "yang sudah dipakai" dihapus: tautan bookingnya dilepas kalau tidak ada baris atau memo asal lain yang memakainya.
        $bookingId = $item->use_opened ? $item->memo?->booking_id : null;

        if ($bookingId && $item->shared_cycle_id) {
            $stillUsed = MaterialMemoItem::whereKeyNot($item->id)
                ->where(fn ($q) => $q->where('shared_cycle_id', $item->shared_cycle_id)->orWhereIn('id', SharedMaterialCycle::whereKey($item->shared_cycle_id)->select('material_memo_item_id')))
                ->whereHas('memo', fn ($q) => $q->where('booking_id', $bookingId))->exists();

            if (! $stillUsed) {
                DB::table('shared_material_cycle_bookings')->where('shared_material_cycle_id', $item->shared_cycle_id)->where('booking_id', $bookingId)->delete();
            }
        }

        $cycle = SharedMaterialCycle::where('material_memo_item_id', $item->id)->first();

        if ($cycle) {
            DB::transaction(fn () => $this->remove($cycle));
        }
    }

    private function remove(SharedMaterialCycle $cycle): void
    {
        $cycle->delete();
    }

    /**
     * Bagian biaya bahan bersama tiap booking dari siklus yang sudah ditutup, dan penanda siklus yang masih terbuka atau tanpa harga.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, array{share: float, open: bool, missing_cost: bool}>
     */
    public function sharesForBookings(array $bookingIds): array
    {
        $result = [];

        foreach ($bookingIds as $id) {
            $result[$id] = ['share' => 0.0, 'open' => false, 'missing_cost' => false];
        }

        if ($bookingIds === []) {
            return $result;
        }

        $links = DB::table('shared_material_cycle_bookings')->whereIn('booking_id', $bookingIds)->get(['shared_material_cycle_id', 'booking_id']);

        if ($links->isEmpty()) {
            return $result;
        }

        $cycles = SharedMaterialCycle::whereIn('id', $links->pluck('shared_material_cycle_id')->unique())->get()->keyBy('id');
        $counts = DB::table('shared_material_cycle_bookings')->whereIn('shared_material_cycle_id', $cycles->keys())->selectRaw('shared_material_cycle_id, COUNT(*) as n')->groupBy('shared_material_cycle_id')->pluck('n', 'shared_material_cycle_id');

        foreach ($links as $link) {
            $cycle = $cycles->get($link->shared_material_cycle_id);

            if (! $cycle) {
                continue;
            }

            if ($cycle->isOpen()) {
                $result[$link->booking_id]['open'] = true;
            } elseif ($cycle->total_cost === null) {
                $result[$link->booking_id]['missing_cost'] = true;
            } else {
                $result[$link->booking_id]['share'] += (float) $cycle->total_cost / max(1, (int) $counts[$cycle->id]);
            }
        }

        foreach ($result as $id => $row) {
            $result[$id]['share'] = round($row['share'], 2);
        }

        return $result;
    }
}
