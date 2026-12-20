<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Memo yang sedang membawa kemasan ini (terisi saat memo menyerahkan, kosong lagi saat kembali atau habis).
        Schema::table('raw_material_packs', function (Blueprint $table) {
            $table->foreignId('material_memo_id')->nullable()->after('taken_by_user_id')->constrained('material_memos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('raw_material_packs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('material_memo_id');
        });
    }
};
