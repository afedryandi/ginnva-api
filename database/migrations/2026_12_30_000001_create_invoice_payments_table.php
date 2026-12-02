<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembayaran invoice (Fase 3 rombakan alur, rancangan Booking+Invoice+DP 2026-12-16): Uang Muka (dp) dan Pelunasan (settlement) sebagai baris
 * pembayaran di invoice. `invoices.amount_paid` tetap ada sebagai cache jumlah barisnya; status Belum Lunas atau Lunas dihitung dari jumlah itu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // dp | settlement
            $table->string('method', 20); // tunai | transfer | qris | edc
            $table->decimal('amount', 15, 2);
            $table->date('paid_at');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['invoice_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');
    }
};
