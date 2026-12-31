<?php

namespace App\Console\Commands;

use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialPack;
use App\Models\SharedMaterialCycle;
use App\Services\RawMaterialPackService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Koreksi sekali jalan (2026-12-31): sebelum ada pilihan "Yang sudah dipakai", kemasan yang sama tercatat diambil sebagai kemasan baru berulang
 * kali. Pengambilan pertama tetap "baru"; berikutnya jadi "yang sudah dipakai" (stoknya dikembalikan, bookingnya ikut menanggung kemasan itu),
 * kecuali yang disebut di --baru. Tanpa --apply hanya pratinjau: semuanya dijalankan lalu dibatalkan.
 */
class FixSharedPackHistory extends Command
{
    protected $signature = 'stok:koreksi-kemasan
        {--bahan=* : Kode barang pakai bersama yang dikoreksi}
        {--baru=* : KODE:NOMOR_MEMO yang memang mengambil kemasan baru (kemasan sebelumnya dianggap habis)}
        {--dibuka=* : KODE:NOMOR_MEMO yang tercatat dikembalikan penuh padahal kemasannya sudah dibuka}
        {--apply : Simpan perubahan}';

    protected $description = 'Koreksi riwayat pengambilan bahan pakai bersama yang tercatat sebagai kemasan baru berulang kali';

    private const NOTE = 'Koreksi data: kemasan yang sama sebelumnya tercatat sebagai kemasan baru';

    public function handle(): int
    {
        $codes = (array) $this->option('bahan');

        if ($codes === []) {
            $this->error('Sebutkan barangnya dengan --bahan=KODE.');

            return self::FAILURE;
        }

        DB::beginTransaction();

        try {
            foreach ($codes as $code) {
                $this->fix($code);
            }
        } catch (RuntimeException $e) {
            DB::rollBack();
            $this->error($e->getMessage() . ' Tidak ada yang diubah.');

            return self::FAILURE;
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if (! $this->option('apply')) {
            DB::rollBack();
            $this->warn('PRATINJAU: tidak ada yang disimpan. Tambahkan --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        DB::commit();
        $this->info('Disimpan.');

        return self::SUCCESS;
    }

    private function fix(string $code): void
    {
        $material = RawMaterial::where('code', $code)->lockForUpdate()->first();
        $size = $material?->is_shared_pack ? $material->packSize() : null;

        if (! $material || $size === null) {
            throw new RuntimeException("{$code}: bukan barang pakai bersama dengan Kelipatan Pengambilan.");
        }

        $items = MaterialMemoItem::with('memo')->where('item_type', 'raw_material')->where('item_id', $material->id)->where('is_non_stock', false)
            ->orderBy('created_at')->orderBy('id')->get()->filter(fn ($i) => $i->memo !== null);
        $numbers = $items->map(fn ($i) => $i->memo->memo_number)->all();

        foreach ([...$this->marked('baru', $code), ...$this->marked('dibuka', $code)] as $number) {
            if (! in_array($number, $numbers, true)) {
                throw new RuntimeException("{$code}: memo {$number} tidak punya barang ini.");
            }
        }

        $before = (float) $material->current_stock;
        $this->newLine();
        $this->line("<options=bold>{$material->name}</> ({$code}), isi {$size} {$material->unit}");
        $rows = [];

        foreach ($items->groupBy(fn ($i) => $i->memo->store_id) as $storeItems) {
            $root = null;

            foreach ($storeItems as $item) {
                $number = $item->memo->memo_number;

                if ($item->use_opened) {
                    $rows[] = [$number, 'sudah dipakai (tidak diubah)'];

                    continue;
                }

                if ($root === null || in_array($number, $this->marked('baru', $code), true)) {
                    // Kemasan sebelumnya habis saat kemasan baru ini diambil.
                    if ($root && $root['cycle']) {
                        $root['cycle']->update(['closed_at' => $item->created_at]);
                    }

                    $rows[] = [$number, $this->keepAsNew($material, $item, $code)];
                    $root = ['item' => $item, 'cycle' => SharedMaterialCycle::where('material_memo_item_id', $item->id)->first()];
                    $root['cycle']?->update(['closed_at' => null]);

                    continue;
                }

                if (! $root['cycle']) {
                    throw new RuntimeException("{$code}: {$root['item']->memo->memo_number} dikembalikan penuh. Kalau kemasannya sudah dibuka, tambahkan --dibuka={$code}:{$root['item']->memo->memo_number}.");
                }

                $rows[] = [$number, $this->turnIntoUsed($material, $item, $root['cycle'], $size)];
            }
        }

        $this->table(['Memo', 'Hasil'], $rows);
        $this->rebuildPacks($material->fresh());

        $after = (float) $material->fresh()->current_stock;
        $this->line('Stok segel: ' . $before . ' -> ' . $after . " {$material->unit} (" . $material->packCount($after) . ' kemasan)');
        $this->table(['Kemasan', 'Status', 'Booking', 'Biaya per booking'], SharedMaterialCycle::where('raw_material_id', $material->id)->orderBy('opened_at')->get()->values()->map(fn ($c, $i) => [
            'ke-' . ($i + 1), $c->isOpen() ? 'masih dipakai' : 'habis', $c->bookings()->pluck('booking_number')->implode(', ') ?: '-', $c->costPerBooking() ?? 'dihitung saat habis',
        ])->all());
    }

    /** @return list<string> nomor memo yang disebut untuk barang ini */
    private function marked(string $option, string $code): array
    {
        return collect((array) $this->option($option))->map(fn ($v) => explode(':', $v, 2))
            ->filter(fn ($v) => count($v) === 2 && $v[0] === $code)->pluck(1)->values()->all();
    }

    private function keepAsNew(RawMaterial $material, MaterialMemoItem $item, string $code): string
    {
        $opened = in_array($item->memo->memo_number, $this->marked('dibuka', $code), true) && (float) $item->qty_returned > 0;

        if (! $opened) {
            // Diambil sebelum barang ini ditandai pakai bersama: kemasannya belum tercatat.
            if ((float) $item->qty_taken - (float) $item->qty_returned > 0 && ! SharedMaterialCycle::where('material_memo_item_id', $item->id)->exists()) {
                $this->openCycleFor($material, $item);

                return 'barang baru (catatan kemasannya dibuat)';
            }

            return 'barang baru (tidak diubah)';
        }

        // Dikembalikan dalam keadaan sudah dibuka: stoknya keluar lagi dan siklusnya dibuat ulang.
        $material->fresh()->recordMovement('out', (float) $item->qty_returned, $item->memo->created_by, self::NOTE, storeId: $item->memo->store_id, sourceType: 'memo', sourceId: $item->material_memo_id);
        $item->forceFill(['qty_returned' => 0, 'qty_used' => $item->qty_taken, 'return_condition' => 'used'])->saveQuietly();
        $this->openCycleFor($material, $item);

        return 'barang baru, sudah dibuka (stok dikurangi)';
    }

    private function openCycleFor(RawMaterial $material, MaterialMemoItem $item): void
    {
        $quantity = (float) $item->qty_taken - (float) $item->qty_returned;
        $unitCost = $material->unit_cost === null ? null : (float) $material->unit_cost;
        $cycle = SharedMaterialCycle::updateOrCreate(['material_memo_item_id' => $item->id], [
            'store_id' => $item->memo->store_id, 'raw_material_id' => $material->id, 'quantity' => $quantity, 'unit_cost' => $unitCost,
            'total_cost' => $unitCost === null ? null : round($quantity * $unitCost, 2), 'opened_at' => $item->created_at, 'closed_at' => null,
        ]);
        $this->link($cycle, $item->memo->booking_id, $item->memo->created_by);
    }

    private function turnIntoUsed(RawMaterial $material, MaterialMemoItem $item, SharedMaterialCycle $root, float $size): string
    {
        $restore = (float) $item->qty_taken - (float) $item->qty_returned;

        if ($restore > 0) {
            $material->fresh()->returnToOriginalBatches($restore, $item->memo->created_by, self::NOTE, $item->memo->store_id, $item->material_memo_id);
        }

        // Booking yang menempel di kemasan "palsu" pindah ke kemasan aslinya.
        $own = SharedMaterialCycle::where('material_memo_item_id', $item->id)->first();

        if ($own) {
            DB::table('shared_material_cycle_bookings')->where('shared_material_cycle_id', $own->id)->get()->each(fn ($row) => $this->link($root, $row->booking_id, $row->marked_by));
            $own->delete();
        }

        $this->link($root, $item->memo->booking_id, $item->memo->created_by);

        $returned = $item->qty_returned !== null;
        $item->forceFill([
            'use_opened' => true, 'shared_cycle_id' => $root->id, 'qty_taken' => $size,
            'qty_returned' => $returned ? 0 : null, 'qty_used' => $returned ? $size : null, 'return_condition' => $returned ? 'used' : null,
        ])->saveQuietly();
        activity('material_memo_item')->performedOn($item)->log(self::NOTE);

        return "jadi sudah dipakai (stok +{$restore})";
    }

    private function link(SharedMaterialCycle $cycle, ?int $bookingId, ?int $userId): void
    {
        if ($bookingId) {
            DB::table('shared_material_cycle_bookings')->insertOrIgnore(['shared_material_cycle_id' => $cycle->id, 'booking_id' => $bookingId, 'marked_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Label disamakan: satu kemasan bekas per siklus yang masih terbuka, sisanya sebanyak stok segel. */
    private function rebuildPacks(RawMaterial $material): void
    {
        $open = SharedMaterialCycle::where('raw_material_id', $material->id)->whereNull('closed_at')->get();
        $carried = RawMaterialPack::where('raw_material_id', $material->id)->where('status', '!=', RawMaterialPack::STATUS_HABIS)
            ->where(fn ($q) => $q->where('outside_stock', true)->orWhere('status', RawMaterialPack::STATUS_DIAMBIL))->orderByDesc('id')->get();

        foreach ($carried->slice($open->count()) as $pack) {
            $pack->update(['status' => RawMaterialPack::STATUS_HABIS, 'finished_at' => now()]);
        }

        $keep = $carried->take($open->count())->values();

        foreach ($open->values() as $i => $cycle) {
            $pack = $keep[$i] ?? RawMaterialPack::create(['raw_material_id' => $material->id, 'store_id' => $cycle->store_id, 'code' => 'T' . bin2hex(random_bytes(8)), 'status' => RawMaterialPack::STATUS_BARU, 'received_date' => now()->toDateString()]);

            if (! isset($keep[$i])) {
                $pack->update(['code' => 'PK-' . str_pad((string) $pack->id, 6, '0', STR_PAD_LEFT)]);
            }

            $pack->update(['status' => RawMaterialPack::STATUS_DIBUKA, 'outside_stock' => true, 'opened_at' => $cycle->opened_at, 'taken_at' => null, 'taken_by_user_id' => null, 'material_memo_id' => null]);
            $pack->events()->create(['event' => 'dikembalikan', 'note' => self::NOTE]);
        }

        app(RawMaterialPackService::class)->reconcile($material, null);
    }
}
