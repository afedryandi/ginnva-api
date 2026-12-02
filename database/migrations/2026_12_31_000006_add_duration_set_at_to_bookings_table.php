<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lama pengerjaan baru dikabarkan ke pelanggan setelah ditetapkan dari SPK (keputusan pemilik 2026-12-01): angka saat buat booking dan saat
 * konfirmasi hanyalah perkiraan internal untuk memblokir kalender toko, jadi tidak ditampilkan ke pelanggan. Kolom ini menandai kapan SPK menetapkannya.
 * Booking lama dibiarkan kosong; belum ada booking terkonfirmasi di server mana pun saat ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('duration_set_at')->nullable()->after('paused_dates');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('duration_set_at');
        });
    }
};
