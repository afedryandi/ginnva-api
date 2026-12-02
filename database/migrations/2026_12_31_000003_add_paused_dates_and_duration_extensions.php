<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perpanjangan pengerjaan yang melewati hari penuh (rancangan docs/RANCANGAN_ULANG_ALUR_BOOKING_SPK_MEMO.md bagian 3c, keputusan pemilik 2026-11-28):
 * installer mengusulkan lama baru, sistem melewati hari yang kapasitasnya penuh, store manager menyetujui. `bookings.paused_dates` menyimpan hari yang
 * dilewati (pekerjaan menunggu, mobil tetap di toko, hari itu tidak memakai kapasitas pengerjaan booking ini). `booking_duration_extensions` menyimpan usulannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->json('paused_dates')->nullable()->after('duration_days');
        });

        Schema::create('booking_duration_extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('from_days');
            $table->unsignedSmallInteger('to_days');
            $table->json('paused_dates'); // hari penuh yang dilewati oleh usulan ini (tambahan)
            $table->date('proposed_end_date');
            $table->string('reason', 500)->nullable();
            // menunggu -> disetujui | ditolak | dibatalkan | kedaluwarsa (kapasitas berubah sebelum diputuskan)
            $table->string('status', 20)->default('menunggu')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_duration_extensions');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('paused_dates');
        });
    }
};
