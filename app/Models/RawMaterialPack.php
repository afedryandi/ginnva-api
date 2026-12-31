<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu kemasan bernomor Bahan Pakai Bersama (lihat RawMaterialPackService). QR pada label memuat kode kemasan (PK-000123).
 */
class RawMaterialPack extends Model
{
    public const STATUS_BARU = 'baru';
    public const STATUS_DIAMBIL = 'diambil';
    public const STATUS_DIBUKA = 'dibuka';
    public const STATUS_HABIS = 'habis';

    public const STATUS_LABELS = [
        self::STATUS_BARU => 'Baru (Segel)',
        self::STATUS_DIAMBIL => 'Sedang Dibawa',
        self::STATUS_DIBUKA => 'Dibuka (Pakai Dulu)',
        self::STATUS_HABIS => 'Habis',
    ];

    protected $fillable = [
        'raw_material_id', 'raw_material_batch_id', 'store_id', 'code', 'status', 'received_date', 'opened_at', 'taken_at',
        'taken_by_user_id', 'material_memo_id', 'finished_at', 'outside_stock',
    ];

    protected $casts = ['received_date' => 'date', 'opened_at' => 'datetime', 'taken_at' => 'datetime', 'finished_at' => 'datetime', 'outside_stock' => 'boolean'];

    public function material(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'raw_material_id');
    }

    public function takenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'taken_by_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RawMaterialPackEvent::class)->orderByDesc('id');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** Kemasan masih ada (belum habis). */
    public function isActive(): bool
    {
        return $this->status !== self::STATUS_HABIS;
    }
}
