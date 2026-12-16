<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kategori booking (rancangan 2026-12-14): penjualan | giveaway | tester. Booking lama otomatis penjualan.
 * Additif dan reversibel; tidak menyentuh data yang ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('booking_category', 20)->default('penjualan')->after('source');
            $table->index(['store_id', 'booking_category'], 'bookings_store_category_index');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex('bookings_store_category_index');
            $table->dropColumn('booking_category');
        });
    }
};
