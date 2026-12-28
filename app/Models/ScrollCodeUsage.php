<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScrollCodeUsage extends Model
{
    protected $fillable = [
        'scroll_code_id',
        'booking_id',
        'spk_id',
        'spk_number',
        'install_failure_request_id',
        'meters',
        'cut_layout',
        'note',
        'user_id',
    ];

    protected $casts = [
        'meters' => 'decimal:2',
        'cut_layout' => 'array',
    ];

    public function scrollCode(): BelongsTo
    {
        return $this->belongsTo(ScrollCode::class);
    }

    /** Pengajuan gagal pasang yang menjadi dasar pengambilan bahan ini (Fase 2c); kosong untuk pemakaian roll biasa. */
    public function installFailure(): BelongsTo
    {
        return $this->belongsTo(InstallFailureRequest::class, 'install_failure_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function spk(): BelongsTo
    {
        return $this->belongsTo(Spk::class);
    }
}
