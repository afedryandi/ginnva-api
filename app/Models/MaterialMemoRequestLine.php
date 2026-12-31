<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris rencana pengambilan pada memo alur admin (rancangan 2026-12-17). Belum menyentuh stok: stok baru berkurang saat gudang
 * menekan Serahkan dan baris ini diubah menjadi MaterialMemoItem (handed_over_at terisi).
 */
class MaterialMemoRequestLine extends Model
{
    protected $fillable = ['material_memo_id', 'round', 'item_type', 'item_id', 'item_name', 'unit', 'qty', 'note', 'handed_over_at', 'use_opened'];

    protected $casts = [
        'round' => 'integer',
        'use_opened' => 'boolean',
        'qty' => 'decimal:3',
        'handed_over_at' => 'datetime',
    ];

    public function memo(): BelongsTo
    {
        return $this->belongsTo(MaterialMemo::class, 'material_memo_id');
    }
}
