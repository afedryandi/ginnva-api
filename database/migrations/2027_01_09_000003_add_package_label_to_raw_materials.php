<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nama kemasan bahan berkelipatan (botol, pcs, kaleng). Sebelumnya layar memo selalu menulis "botol", padahal clay diambil per buah
 * (permintaan pemilik 2026-12-24). Kosong berarti "botol".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->string('package_label', 20)->nullable()->after('diluted_volume');
        });

        DB::table('raw_materials')->where('code', 'CMSX01045020')->update(['package_label' => 'pcs']);
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropColumn('package_label');
        });
    }
};
