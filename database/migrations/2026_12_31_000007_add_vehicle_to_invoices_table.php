<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plat nomor dan nama kendaraan di invoice (keputusan pemilik 2026-12-01): tadinya invoice tidak punya tempat untuk kendaraan, padahal booking dan
 * Price List Kaca Film sudah mengetahuinya. Terisi dari booking atau dari kalkulator, dan tetap bisa diubah staf. Invoice lama dibiarkan kosong.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('vehicle_plate', 20)->nullable()->after('customer_email');
            $table->string('vehicle_name', 160)->nullable()->after('vehicle_plate');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['vehicle_plate', 'vehicle_name']);
        });
    }
};
