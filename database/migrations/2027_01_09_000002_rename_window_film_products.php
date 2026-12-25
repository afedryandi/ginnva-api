<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Nama produk kaca film mengikuti nama seri (keputusan pemilik 2026-12-23). Dicocokkan lewat SKU; SKU tidak berubah. */
return new class extends Migration
{
    private const NAMES = [
        'WF-H15' => 'H-Series H15',
        'WF-H30' => 'H-Series H30',
        'WF-H08' => 'H-Series H08',
        'WF-H70' => 'H-Series H70',
        'WF-A70' => 'Ailux A70',
    ];

    public function up(): void
    {
        foreach (self::NAMES as $sku => $name) {
            DB::table('film_products')->where('sku', $sku)->update(['name' => $name, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nama lama bisa diisi lagi lewat Master Data, Produk.
    }
};
