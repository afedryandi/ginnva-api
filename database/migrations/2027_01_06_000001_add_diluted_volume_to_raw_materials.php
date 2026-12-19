<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            // Isi satu botol setelah dicampur air (mis. 150 ml). Hanya label di layar memo; stok tetap bahan murni.
            $table->decimal('diluted_volume', 12, 2)->nullable()->after('withdrawal_multiple');
        });
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropColumn('diluted_volume');
        });
    }
};
