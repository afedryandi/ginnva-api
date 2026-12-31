<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bahan pakai bersama (2026-12-31): baris memo bisa memakai kemasan yang sudah dibuka, dan pengembalian menyimpan kondisi kemasannya. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_memo_items', function (Blueprint $table) {
            $table->boolean('use_opened')->default(false);
            $table->string('return_condition', 10)->nullable();
            $table->foreignId('shared_cycle_id')->nullable()->constrained('shared_material_cycles')->nullOnDelete();
        });
        Schema::table('material_memo_request_lines', function (Blueprint $table) {
            $table->boolean('use_opened')->default(false);
        });
        Schema::table('raw_material_packs', function (Blueprint $table) {
            // Stoknya sudah keluar lewat memo: kemasan bekas di gudang tidak dihitung sebagai stok.
            $table->boolean('outside_stock')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('material_memo_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shared_cycle_id');
            $table->dropColumn(['use_opened', 'return_condition']);
        });
        Schema::table('material_memo_request_lines', fn (Blueprint $table) => $table->dropColumn('use_opened'));
        Schema::table('raw_material_packs', fn (Blueprint $table) => $table->dropColumn('outside_stock'));
    }
};
