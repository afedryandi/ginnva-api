<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinkronisasi invoice ke penjualan booking (Fase 3, rancangan docs/superpowers/specs/2026-11-29-invoice-sale-sync-design.md): voucher, kode referral, dan
 * ukuran kendaraan diisi di invoice; jenis layanan per baris dasar pembagian pendapatan; `bookings.sale_invoice_id` menandai invoice yang menjadi sumber
 * nilai penjualan booking (membedakannya dari nilai yang diisi lewat Catat Penjualan lama). Semua kolom nullable atau berbawaan, aman untuk data lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('voucher_claim_id')->nullable()->after('other_cost')->constrained('voucher_claims')->nullOnDelete();
            $table->decimal('voucher_discount', 15, 2)->default(0)->after('voucher_claim_id');
            $table->string('referral_code', 50)->nullable()->after('voucher_discount');
            $table->string('vehicle_size', 10)->nullable()->after('referral_code');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->string('service_type', 20)->nullable()->after('film_product_id');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('sale_invoice_id')->nullable()->after('voucher_discount')->constrained('invoices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_invoice_id');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropColumn('service_type');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voucher_claim_id');
            $table->dropColumn(['voucher_discount', 'referral_code', 'vehicle_size']);
        });
    }
};
