<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Draf hitung stok milik satu akun (lihat migrasi create_stock_count_drafts_table). */
class StockCountDraft extends Model
{
    public const KINDS = ['materials', 'consumables', 'rolls'];

    protected $fillable = ['user_id', 'kind', 'store_id', 'rows'];

    protected $casts = ['rows' => 'array'];
}
