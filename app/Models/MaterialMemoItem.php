<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class MaterialMemoItem extends Model
{
    use LogsActivity;

    /** Baris Non Stok hanya catatan jumlah: tidak ikut biaya pekerjaan. */
    public function countsForCost(): bool
    {
        return ! $this->is_non_stock;
    }

    protected $fillable = [
        'material_memo_id',
        'item_type',
        'item_id',
        'item_name',
        'unit',
        'is_non_stock',
        'qty_taken',
        'qty_returned',
        'qty_used',
        'meters_used',
        'scroll_code_usage_id',
        'condition_notes',
        'car_part',
        'use_opened',
        'return_condition',
        'shared_cycle_id',
    ];

    protected $casts = [
        'is_non_stock' => 'boolean',
        'use_opened'   => 'boolean',
        'qty_taken'    => 'decimal:2',
        'qty_returned' => 'decimal:2',
        'qty_used'     => 'decimal:2',
        'meters_used'  => 'decimal:2',
    ];

    protected $appends = ['mix_ratio', 'is_shared_pack', 'pack_count'];

    /** Jumlah kemasan pada baris bahan pakai bersama (0 untuk barang lain). */
    public function getPackCountAttribute(): int
    {
        if (! $this->is_shared_pack) {
            return 0;
        }

        return $this->use_opened ? 1 : (int) RawMaterial::find($this->item_id)?->packCount((float) $this->qty_taken);
    }

    /** Bahan pakai bersama: pengembaliannya perlu kondisi kemasan (lihat MaterialMemoStockService::returnMaterial). */
    public function getIsSharedPackAttribute(): bool
    {
        return $this->item_type === 'raw_material' && (bool) RawMaterial::find($this->item_id)?->is_shared_pack;
    }

    /**
     * Perbandingan campuran air terhadap bahan murni (1 botol 50 ml murni = 150 ml campuran berarti 3). 1 untuk barang yang tidak dicampur.
     * Stok dan memo tetap mencatat ml murni; hanya isian dan tampilan pengembalian yang memakai ml campuran.
     */
    public function getMixRatioAttribute(): float
    {
        if ($this->item_type !== 'raw_material') {
            return 1.0;
        }

        $material = RawMaterial::find($this->item_id);
        $pure = (float) $material?->withdrawal_multiple;
        $mixed = (float) $material?->diluted_volume;

        return $pure > 0 && $mixed > 0 ? $mixed / $pure : 1.0;
    }

    public function toMixed(float|string|null $pure): float
    {
        return round((float) $pure * $this->mix_ratio, 1);
    }

    /**
     * Mengubah jumlah sisa yang diketik menjadi ml murni untuk stok. Hanya isian bertanda 'mixed' (ml campur air) yang dikonversi: aplikasi
     * versi lama tidak mengirim tanda itu dan masih meminta ml murni.
     *
     * @throws \InvalidArgumentException
     */
    public function returnedFromInput(float $input, ?string $unit = null): float
    {
        $ratio = $unit === 'mixed' ? $this->mix_ratio : 1.0;

        if ($ratio === 1.0) {
            return $input;
        }

        $max = $this->toMixed($this->qty_taken);

        if ($input < 0 || $input > $max + 0.001) {
            throw new \InvalidArgumentException('Jumlah dikembalikan harus antara 0 dan ' . \App\Support\LineReplacementLog::number($max) . " {$this->unit} campur air.");
        }

        return min((float) $this->qty_taken, round($input / $ratio, 2));
    }

    protected static function booted(): void
    {
        // Memo buatan gudang sendiri: store manager diberi tahu saat barang pertamanya dicatat (lihat MaterialMemoRequestService).
        static::created(function (MaterialMemoItem $item) {
            $memo = $item->memo;

            if ($memo && ! $memo->isRequestFlow()) {
                app(\App\Services\MaterialMemoRequestService::class)->notifyDirectMemoItems($memo, $item);
            }
        });

        // Bahan pakai bersama (kemasan): pengambilan membuka siklus; perubahan jumlah memperbarui biaya siklus; hapus membuang siklusnya.
        static::created(fn (MaterialMemoItem $item) => app(\App\Services\SharedMaterialCycleService::class)->syncFromMemoItem($item));
        static::updated(function (MaterialMemoItem $item) {
            if ($item->wasChanged(['qty_taken', 'qty_returned'])) {
                app(\App\Services\SharedMaterialCycleService::class)->syncFromMemoItem($item);
            }
        });
        // Sebelum baris dihapus: kunci asing siklus menghapusnya lebih dulu (cascade), sehingga siklus sebelumnya tidak sempat dibuka lagi bila dicek sesudahnya.
        static::deleting(fn (MaterialMemoItem $item) => app(\App\Services\SharedMaterialCycleService::class)->forgetMemoItem($item));
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(MaterialMemo::class, 'material_memo_id');
    }

    public function scrollCodeUsage(): BelongsTo
    {
        return $this->belongsTo(ScrollCodeUsage::class);
    }

    /**
     * Resolve model asli di balik item_type/item_id — BUKAN relasi
     * Eloquent morphTo() beneran (codebase ini belum pernah pakai
     * morphMap), cukup lookup manual berdasarkan string jenisnya.
     */
    public function resolveItem(): RawMaterial|ConsumableItem|InventoryItem|null
    {
        return match ($this->item_type) {
            'raw_material' => RawMaterial::find($this->item_id),
            'consumable_item' => ConsumableItem::find($this->item_id),
            'inventory_item' => InventoryItem::find($this->item_id),
            default => null,
        };
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['qty_taken', 'qty_returned', 'qty_used', 'meters_used', 'condition_notes', 'car_part'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('material_memo_item')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Barang \"{$this->item_name}\" ditambahkan ke memo",
                'updated' => "Barang \"{$this->item_name}\" di memo diubah",
                'deleted' => "Barang \"{$this->item_name}\" di memo dihapus",
                default => "Barang \"{$this->item_name}\" — {$eventName}",
            });
    }
}
