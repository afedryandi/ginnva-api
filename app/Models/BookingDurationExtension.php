<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Usulan perpanjangan pengerjaan yang melewati hari penuh: installer mengusulkan, store manager menyetujui. Lihat BookingDurationExtensionService.
 */
class BookingDurationExtension extends Model
{
    public const STATUS_PENDING = 'menunggu';
    public const STATUS_APPROVED = 'disetujui';
    public const STATUS_REJECTED = 'ditolak';
    public const STATUS_CANCELLED = 'dibatalkan';
    public const STATUS_STALE = 'kedaluwarsa';

    protected $fillable = [
        'booking_id', 'store_id', 'requested_by', 'from_days', 'to_days', 'paused_dates', 'proposed_end_date', 'reason', 'status', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected $casts = ['paused_dates' => 'array', 'proposed_end_date' => 'date', 'decided_at' => 'datetime'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withoutGlobalScopes();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
