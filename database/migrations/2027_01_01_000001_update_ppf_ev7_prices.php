<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga PPF EV-7 mengikuti lembar PPF Price List terbaru (foto dari pemilik, 2026-12-02).
 * Harga H10, M10, dan M8-M di lembar itu sudah sama dengan data di sistem, jadi tidak disentuh.
 *
 * Migrasi import lama (2026_09_10_000006) hanya mengisi baris yang belum ada, jadi harga EV-7 lama
 * harus ditimpa di sini. base_price memakai harga ukuran M (acuan), sama seperti migrasi import itu.
 * Harga lama (untuk down): S 13.8jt, M 15jt, L 16jt, XL 20jt, XXL 22jt.
 */
return new class extends Migration
{
    private const SKU = 'PPF-GREEN-CRYSTAL-EV7';

    private const NEW = ['S' => 16500000, 'M' => 18000000, 'L' => 19200000, 'XL' => 24000000, 'XXL' => 26400000];

    private const OLD = ['S' => 13800000, 'M' => 15000000, 'L' => 16000000, 'XL' => 20000000, 'XXL' => 22000000];

    public function up(): void
    {
        $this->apply(self::NEW);
    }

    public function down(): void
    {
        $this->apply(self::OLD);
    }

    /** @param  array<string, int>  $prices */
    private function apply(array $prices): void
    {
        $id = DB::table('film_products')->where('sku', self::SKU)->value('id');

        if ($id === null) {
            return;
        }

        $now = now();

        DB::transaction(function () use ($id, $prices, $now) {
            DB::table('film_products')->where('id', $id)->update(['base_price' => $prices['M'], 'updated_at' => $now]);

            foreach ($prices as $size => $price) {
                $updated = DB::table('film_product_prices')
                    ->where('film_product_id', $id)
                    ->where('vehicle_size', $size)
                    ->update(['price' => $price, 'updated_at' => $now]);

                if ($updated === 0 && ! DB::table('film_product_prices')->where('film_product_id', $id)->where('vehicle_size', $size)->exists()) {
                    DB::table('film_product_prices')->insert([
                        'film_product_id' => $id,
                        'vehicle_size' => $size,
                        'price' => $price,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }
};
