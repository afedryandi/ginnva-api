<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda "Perlu Dicek" pada absen (audit Absensi 2026-11-30): absen yang tidak diblokir tetapi patut dilihat admin.
 * client_platform = platform aplikasi saat absen (android/ios); check_flags = daftar kode penanda (lihat Attendance::FLAG_LABELS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->string('client_platform', 10)->nullable()->after('clock_out_is_mocked');
            $table->json('check_flags')->nullable()->after('client_platform');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn(['client_platform', 'check_flags']);
        });
    }
};
