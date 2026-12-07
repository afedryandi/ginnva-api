<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga kaca film ditentukan dari luas kaca tiap mobil lewat kalkulator Price List, bukan dari harga per ukuran kendaraan (keputusan pemilik
 * 2026-12-02). Harga per ukuran hasil impor Majoo di produk kaca film dihapus supaya tidak menyaingi hasil kalkulator saat produk dipilih di invoice.
 * Hanya tabel harga per ukuran (film_product_prices); harga dasar produk dibiarkan.
 *
 * down() mengembalikan harga impor Majoo untuk Signature dan Platinum saja (2026_09_10_000006). Edit manual admin sesudah impor tidak bisa dipulihkan.
 */
return new class extends Migration
{
    private const MAJOO = [
        'WF-A70' => ['S' => 6110000, 'M' => 7020000, 'L' => 7930000, 'XL' => 10660000],
        'WF-H70' => ['S' => 3510000, 'M' => 4160000, 'L' => 5200000, 'XL' => 6500000],
    ];

    public function up(): void
    {
        $ids = DB::table('film_products')->where('product_type', 'window_film')->pluck('id');

        DB::table('film_product_prices')->whereIn('film_product_id', $ids)->delete();
    }

    public function down(): void
    {
        $now = now();

        foreach (self::MAJOO as $sku => $sizes) {
            $id = DB::table('film_products')->where('sku', $sku)->value('id');

            if ($id === null) {
                continue;
            }

            foreach ($sizes as $size => $price) {
                if (! DB::table('film_product_prices')->where('film_product_id', $id)->where('vehicle_size', $size)->exists()) {
                    DB::table('film_product_prices')->insert(['film_product_id' => $id, 'vehicle_size' => $size, 'price' => $price, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }
};
