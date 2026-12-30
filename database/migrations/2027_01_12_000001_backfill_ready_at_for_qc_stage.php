<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** QC jadi tahap biasa (2026-12-29): booking yang sudah di tahap itu dianggap Siap Diambil. Tanpa notifikasi susulan. */
    public function up(): void
    {
        DB::table('bookings')->where('status', 'confirmed')->where('current_stage', 'qc')->whereNull('ready_at')->update(['ready_at' => now()]);
    }

    public function down(): void
    {
        // Tidak dikembalikan: tanda yang diisi di sini tidak bisa dibedakan dari yang diisi sesudahnya.
    }
};
