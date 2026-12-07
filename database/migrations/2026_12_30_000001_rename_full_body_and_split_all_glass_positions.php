<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pilihan bagian di "Produk per Bagian" (keputusan pemilik 2026-12-05):
 *  - "Seluruh Bagian PPF" menjadi "Full Body" (booking_film_products.position dan booking_sale_lines.position).
 *  - "Seluruh Kaca" dihapus; kaca dipilih satu per satu. Baris booking lama berposisi "Seluruh Kaca" dipecah menjadi empat baris dengan
 *    produk yang sama: Kaca Depan, Kaca Samping, Kaca Belakang, Sun Roof. Rincian penjualan (booking_sale_lines) tidak diubah untuk kaca,
 *    karena itu catatan penjualan yang sudah terjadi.
 *
 * down() hanya mengembalikan nama "Full Body" ke "Seluruh Bagian PPF"; baris kaca yang sudah dipecah TIDAK digabung kembali
 * (tidak reversibel). Backup database sebelum rilis.
 */
return new class extends Migration
{
    private const WF_AREAS = ['Kaca Depan', 'Kaca Samping', 'Kaca Belakang', 'Sun Roof'];

    public function up(): void
    {
        $this->renameFullBody('Seluruh Bagian PPF', 'Full Body');

        if (! Schema::hasTable('booking_film_products')) {
            return;
        }

        DB::transaction(function () {
            $rows = DB::table('booking_film_products')->where('position', 'Seluruh Kaca')->get();

            foreach ($rows as $row) {
                foreach (array_slice(self::WF_AREAS, 1) as $area) {
                    DB::table('booking_film_products')->insert([
                        'booking_id' => $row->booking_id,
                        'film_product_id' => $row->film_product_id,
                        'position' => $area,
                        'created_at' => $row->created_at,
                        'updated_at' => now(),
                    ]);
                }

                DB::table('booking_film_products')->where('id', $row->id)->update(['position' => self::WF_AREAS[0], 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        $this->renameFullBody('Full Body', 'Seluruh Bagian PPF');
    }

    private function renameFullBody(string $from, string $to): void
    {
        foreach (['booking_film_products', 'booking_sale_lines'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'position')) {
                DB::table($table)->where('position', $from)->update(['position' => $to]);
            }
        }
    }
};
