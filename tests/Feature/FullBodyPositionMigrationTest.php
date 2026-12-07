<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FullBodyPositionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_ppf_becomes_full_body_and_all_glass_is_split_into_the_four_areas(): void
    {
        $storeId = \App\Models\Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko Uji', 'is_active' => true])->id;
        $filmId = DB::table('film_products')->value('id');
        $this->assertNotNull($filmId, 'Katalog bawaan migrasi memuat produk film.');
        $bookingId = DB::table('bookings')->insertGetId([
            'booking_number' => 'BKG-MIG-1', 'store_id' => $storeId, 'service_type' => 'Kaca Film', 'preferred_date' => now()->toDateString(),
            'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = fn (string $position) => ['booking_id' => $bookingId, 'film_product_id' => $filmId, 'position' => $position, 'created_at' => now(), 'updated_at' => now()];
        DB::table('booking_film_products')->insert([$row('Seluruh Bagian PPF'), $row('Seluruh Kaca'), $row('Atap')]);

        (require base_path('database/migrations/2026_12_30_000001_rename_full_body_and_split_all_glass_positions.php'))->up();

        $positions = DB::table('booking_film_products')->where('booking_id', $bookingId)->orderBy('id')->pluck('position')->all();
        sort($positions);
        $expected = ['Atap', 'Full Body', 'Kaca Belakang', 'Kaca Depan', 'Kaca Samping', 'Sun Roof'];
        sort($expected);
        $this->assertSame($expected, $positions);
    }
}
