<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Surat izin keluar kendaraan (rancangan 2026-12-15). Kode 6 digit hanya ada sebagai hash; kolom itu tidak pernah masuk riwayat aktivitas.
 */
class VehicleExitPermit extends Model
{
    use LogsActivity;

    public const MAX_ATTEMPTS = 5;

    public const RELATIONS = ['owner' => 'Pemilik', 'representative' => 'Perwakilan'];

    protected $fillable = [
        'booking_id', 'permit_number', 'pickup_name', 'pickup_relation', 'code_hash', 'expires_at', 'failed_attempts',
        'issued_by_user_id', 'used_at', 'used_by_user_id', 'voided_at', 'voided_by_user_id',
    ];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'voided_at' => 'datetime',
        'failed_attempts' => 'integer',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['permit_number', 'pickup_name', 'pickup_relation', 'expires_at', 'used_at', 'voided_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function usedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by_user_id');
    }

    /** active | used | void | locked | expired */
    public function status(): string
    {
        return match (true) {
            $this->voided_at !== null => 'void',
            $this->used_at !== null => 'used',
            $this->failed_attempts >= self::MAX_ATTEMPTS => 'locked',
            $this->expires_at->isPast() => 'expired',
            default => 'active',
        };
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at')->whereNull('used_at')->where('failed_attempts', '<', self::MAX_ATTEMPTS)->where('expires_at', '>', now());
    }

    public function pdfUrl(): string
    {
        return URL::temporarySignedRoute('exit-permits.pdf', $this->expires_at->isFuture() ? $this->expires_at : now()->addDay(), ['permit' => $this->permit_number]);
    }

    public function relationLabel(): string
    {
        return self::RELATIONS[$this->pickup_relation] ?? $this->pickup_relation;
    }
}
