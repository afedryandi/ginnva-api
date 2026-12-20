<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RawMaterialPackEvent extends Model
{
    public const UPDATED_AT = null;

    public const EVENT_LABELS = [
        'dibuat' => 'Dibuat',
        'diambil' => 'Diambil',
        'dikembalikan' => 'Dikembalikan',
        'habis' => 'Ditandai habis',
    ];

    protected $fillable = ['raw_material_pack_id', 'event', 'user_id', 'note'];

    protected $casts = ['created_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
