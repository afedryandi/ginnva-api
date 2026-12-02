<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bagian kendaraan yang boleh diajukan gagal pasang dan penanda perlu persetujuan (master data, Fase 2c). */
class FailurePartRule extends Model
{
    protected $fillable = ['part', 'product_type', 'requires_approval', 'is_active', 'sort_order'];

    protected $casts = ['requires_approval' => 'boolean', 'is_active' => 'boolean'];
}
