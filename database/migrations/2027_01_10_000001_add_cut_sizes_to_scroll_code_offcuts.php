<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sisa potongan roll kaca film berukuran (keputusan pemilik 2026-12-24): ukuran dan nomor per roll, asal (pemakaian atau sisa induk), dan susunan potongan
 * untuk gambarnya. Semua boleh kosong: sisa lama dan sisa PPF tetap tanpa ukuran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scroll_code_offcuts', function (Blueprint $table) {
            $table->unsignedSmallInteger('length_cm')->nullable()->after('store_id');
            $table->unsignedSmallInteger('width_cm')->nullable()->after('length_cm');
            $table->unsignedInteger('piece_no')->nullable()->after('width_cm');
            $table->foreignId('scroll_code_usage_id')->nullable()->after('piece_no')->constrained('scroll_code_usages')->nullOnDelete();
            $table->foreignId('parent_offcut_id')->nullable()->after('scroll_code_usage_id')->constrained('scroll_code_offcuts')->nullOnDelete();
            $table->json('cut_layout')->nullable()->after('parent_offcut_id');
        });

        Schema::table('scroll_code_usages', function (Blueprint $table) {
            $table->json('cut_layout')->nullable()->after('meters');
        });
    }

    public function down(): void
    {
        Schema::table('scroll_code_usages', fn (Blueprint $table) => $table->dropColumn('cut_layout'));

        Schema::table('scroll_code_offcuts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_offcut_id');
            $table->dropConstrainedForeignId('scroll_code_usage_id');
            $table->dropColumn(['length_cm', 'width_cm', 'piece_no', 'cut_layout']);
        });
    }
};
