<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bahan Non Stok (permintaan 2026-12-22): jumlah pengambilan dicatat lewat memo, stoknya tidak dipantau.
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->boolean('is_non_stock')->default(false)->after('is_shared_pack');
        });

        // Disalin ke baris memo saat diambil: baris lama tetap benar kalau saklar bahannya diubah.
        Schema::table('material_memo_items', function (Blueprint $table) {
            $table->boolean('is_non_stock')->default(false)->after('unit');
        });
    }

    public function down(): void
    {
        Schema::table('raw_materials', fn (Blueprint $table) => $table->dropColumn('is_non_stock'));
        Schema::table('material_memo_items', fn (Blueprint $table) => $table->dropColumn('is_non_stock'));
    }
};
