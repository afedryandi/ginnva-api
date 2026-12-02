<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Siklus kemasan bahan pakai bersama (permintaan pemilik 2026-11-30): bahan yang tidak bisa diambil sedikit-sedikit (tabung semprot 400 ml, clay 200 gram) dan
 * pemakaiannya per mobil tidak pasti. Stok tetap per kemasan; satu kemasan melayani beberapa booking sampai habis. Satu siklus = satu pengambilan di memo;
 * hanya satu siklus terbuka per bahan per toko, dan siklus lama ditutup saat kemasan baru diambil. Biaya per booking = biaya siklus dibagi jumlah booking yang
 * dilayani (dicentang installer di SPK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->boolean('is_shared_pack')->default(false)->after('withdrawal_multiple');
        });

        Schema::create('shared_material_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_memo_item_id')->unique()->constrained('material_memo_items')->cascadeOnDelete();
            $table->decimal('quantity', 15, 2); // jumlah (satuan dasar) yang diambil, dikurangi yang dikembalikan utuh
            $table->decimal('unit_cost', 15, 4)->nullable(); // harga satuan saat diambil
            $table->decimal('total_cost', 15, 2)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'raw_material_id', 'closed_at']);
        });

        Schema::create('shared_material_cycle_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shared_material_cycle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shared_material_cycle_id', 'booking_id'], 'smcb_cycle_booking_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_material_cycle_bookings');
        Schema::dropIfExists('shared_material_cycles');

        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropColumn('is_shared_pack');
        });
    }
};
