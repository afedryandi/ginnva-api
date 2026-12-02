<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pengajuan bahan tambahan karena gagal pasang PPF/WF (Fase 2c). Alur: diajukan (installer) -> diverifikasi (leader installer) -> disetujui (store
 * manager, direksi diberi tahu) -> diambil (meter dicatat lewat Catat Pemakaian roll yang ditautkan ke pengajuan). Bisa ditolak atau dibatalkan.
 */
class InstallFailureRequest extends Model
{
    public const STATUS_DIAJUKAN = 'diajukan';
    public const STATUS_DIVERIFIKASI = 'diverifikasi';
    public const STATUS_DISETUJUI = 'disetujui';
    public const STATUS_DIAMBIL = 'diambil';
    public const STATUS_DITOLAK = 'ditolak';
    public const STATUS_DIBATALKAN = 'dibatalkan';

    public const CAUSES = [
        'salah_potong' => 'Salah potong',
        'gelembung_debu' => 'Gelembung atau debu',
        'robek' => 'Robek',
        'cacat_bahan' => 'Cacat bahan',
        'lainnya' => 'Lainnya',
    ];

    protected $fillable = [
        'booking_id', 'spk_id', 'store_id', 'part', 'product_type', 'cause', 'cause_note', 'photo', 'responsible_user_id', 'requested_by', 'status',
        'verified_by', 'verified_at', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'reject_reason', 'fulfilled_at',
    ];

    protected $casts = ['verified_at' => 'datetime', 'approved_at' => 'datetime', 'rejected_at' => 'datetime', 'fulfilled_at' => 'datetime'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withoutGlobalScopes();
    }

    public function spk(): BelongsTo
    {
        return $this->belongsTo(Spk::class)->withoutGlobalScopes();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(ScrollCodeUsage::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_DIAJUKAN, self::STATUS_DIVERIFIKASI, self::STATUS_DISETUJUI], true);
    }
}
