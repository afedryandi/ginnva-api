<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Serah terima dulu, bayar menyusul" (Fase 4 rombakan alur, keputusan pemilik 2026-11-27 dan 29): bila invoice belum terbit saat pelanggan harus
 * pulang, store manager mencatat serah terima dengan alasan wajib. Booking berstatus Menunggu invoice: Selesai tertahan sampai invoice terbit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('awaiting_invoice_at')->nullable()->after('sale_invoice_id');
            $table->string('awaiting_invoice_reason', 500)->nullable()->after('awaiting_invoice_at');
            $table->foreignId('awaiting_invoice_by')->nullable()->after('awaiting_invoice_reason')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('awaiting_invoice_by');
            $table->dropColumn(['awaiting_invoice_at', 'awaiting_invoice_reason']);
        });
    }
};
