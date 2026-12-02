<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\SharedMaterialCycle;
use App\Models\Store;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Data dummy untuk menu Siklus Kemasan (bahan pakai bersama: tabung semprot, clay). Dibuat lewat alur asli (memo, lalu siklus otomatis oleh
 * SharedMaterialCycleService), jadi angka biaya per booking dan status siklus sama seperti data sungguhan. Semua data diberi tanda "(Demo)" dan
 * bisa dihapus lagi dengan --bersihkan. Menolak jalan di production.
 */
class DemoSiklusKemasan extends Command
{
    protected $signature = 'demo:siklus-kemasan {--bersihkan : Hapus data dummy siklus kemasan saja} {--toko= : ID toko (bawaan: toko pertama yang punya booking)}';

    protected $description = 'Membuat data dummy Siklus Kemasan (3 bahan, masing-masing 3 siklus: 2 selesai, 1 berjalan).';

    private const TAG = '(Demo)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Perintah ini hanya untuk lingkungan lokal/pengembangan, bukan production.');

            return self::FAILURE;
        }

        if ($this->option('bersihkan')) {
            return $this->clean();
        }

        if (RawMaterial::where('name', 'like', '%' . self::TAG)->where('is_shared_pack', true)->exists()) {
            $this->warn('Data dummy sudah ada. Jalankan dengan --bersihkan dulu kalau mau membuat ulang.');

            return self::SUCCESS;
        }

        $storeId = $this->option('toko')
            ? (int) $this->option('toko')
            : (int) Booking::withoutGlobalScopes()->whereNotNull('store_id')->orderBy('store_id')->value('store_id');
        $store = Store::find($storeId);

        if (! $store) {
            $this->error('Toko tidak ditemukan.');

            return self::FAILURE;
        }

        $userId = User::role('super_admin')->value('id') ?? User::value('id');
        $bookings = Booking::withoutGlobalScopes()->where('store_id', $store->id)->whereIn('status', ['confirmed', 'in_progress', 'completed'])->orderBy('id')->pluck('id')->all();

        if (count($bookings) < 2) {
            $this->warn('Toko ini punya kurang dari 2 booking aktif/selesai: siklus dibuat tetapi tidak semuanya punya booking terlayani.');
        }

        // nama, satuan, isi kemasan, harga per satuan, kelipatan pengambilan
        $materials = [
            ['Tabung Semprot Interior Cleaner 400 ml ' . self::TAG, 'ml', 400, 150, 400],
            ['Tabung Semprot Glass Cleaner 500 ml ' . self::TAG, 'ml', 500, 110, 500],
            ['Clay Bar 200 gram ' . self::TAG, 'gram', 200, 400, 200],
        ];
        // Siklus per bahan: berapa hari lalu dibuka, dan indeks booking yang dilayani. Yang terakhir (berjalan) melayani lebih sedikit.
        $cycles = [
            ['days' => 42, 'serves' => [0, 1, 2]],
            ['days' => 24, 'serves' => [0, 1]],
            ['days' => 9, 'serves' => [0]],
        ];

        DB::transaction(function () use ($materials, $cycles, $store, $userId, $bookings) {
            foreach ($materials as $index => [$name, $unit, $pack, $unitCost, $multiple]) {
                $material = RawMaterial::create([
                    'name' => $name,
                    'unit' => $unit,
                    'category' => 'Poles dan Perawatan',
                    'current_stock' => $pack * 6,
                    'withdrawal_multiple' => $multiple,
                    'is_shared_pack' => true,
                    'unit_cost' => $unitCost,
                    'received_date' => now()->subDays(60)->toDateString(),
                    'is_active' => true,
                    'created_by' => $userId,
                ]);

                foreach ($cycles as $position => $spec) {
                    $opened = now()->subDays($spec['days'] + $index);

                    $memo = MaterialMemo::create([
                        'memo_number' => MaterialMemo::generateMemoNumber(),
                        'store_id' => $store->id,
                        'flow' => 'direct',
                        'notes' => 'Data dummy siklus kemasan ' . self::TAG,
                        'created_by' => $userId,
                    ]);

                    $item = MaterialMemoItem::create([
                        'material_memo_id' => $memo->id,
                        'item_type' => 'raw_material',
                        'item_id' => $material->id,
                        'item_name' => $material->name,
                        'unit' => $unit,
                        'qty_taken' => $pack,
                        'qty_returned' => 0,
                        'qty_used' => $pack,
                    ]);

                    $cycle = SharedMaterialCycle::where('material_memo_item_id', $item->id)->firstOrFail();
                    $cycle->update(['opened_at' => $opened]);

                    foreach ($spec['serves'] as $i) {
                        if (isset($bookings[$i % max(1, count($bookings))])) {
                            DB::table('shared_material_cycle_bookings')->updateOrInsert(
                                ['shared_material_cycle_id' => $cycle->id, 'booking_id' => $bookings[$i % count($bookings)]],
                                ['marked_by' => $userId, 'created_at' => $opened->copy()->addDays(2), 'updated_at' => $opened->copy()->addDays(2)]
                            );
                        }
                    }
                }

                // Layanan membuat tiap siklus lama ditutup saat kemasan berikutnya diambil (waktunya sekarang); sesuaikan ke tanggal dummy.
                $rows = SharedMaterialCycle::where('raw_material_id', $material->id)->orderBy('opened_at')->get();
                foreach ($rows as $k => $row) {
                    $next = $rows[$k + 1] ?? null;
                    $row->update(['closed_at' => $next?->opened_at]);
                }
            }
        });

        $this->info('Selesai: 3 bahan, 9 siklus (6 selesai, 3 berjalan) di toko "' . $store->name . '". Buka menu Inventaris > Siklus Kemasan.');

        return self::SUCCESS;
    }

    private function clean(): int
    {
        DB::transaction(function () {
            $materialIds = RawMaterial::where('name', 'like', '%' . self::TAG)->where('is_shared_pack', true)->pluck('id');
            $memoIds = MaterialMemo::where('notes', 'like', '%' . self::TAG . '%')->pluck('id');

            // Siklus ikut terhapus bersama barang memo (cascade); hapus memo lebih dulu supaya urutan relasi aman.
            SharedMaterialCycle::whereIn('raw_material_id', $materialIds)->get()->each(fn ($c) => $c->delete());
            MaterialMemoItem::whereIn('material_memo_id', $memoIds)->delete();
            MaterialMemo::whereIn('id', $memoIds)->delete();
            RawMaterial::whereIn('id', $materialIds)->delete();
        });

        $this->info('Data dummy siklus kemasan dihapus.');

        return self::SUCCESS;
    }
}
