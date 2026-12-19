<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alur memo admin (rancangan 2026-12-17): admin mengajukan memo LENGKAP dengan barang dan jumlah, teknisi pengambil dipilih dari karyawan.
 * Baris di sini hanya RENCANA (belum menyentuh stok, laporan, atau pengembalian); saat staf gudang menekan Serahkan, tiap baris diubah menjadi
 * material_memo_items lewat MaterialMemoStockService dan stok berkurang. Memo lama tanpa baris tetap memakai pencatatan oleh gudang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_memo_request_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_memo_id')->constrained('material_memos')->cascadeOnDelete();
            // Putaran pengambilan: 0 = pengajuan pertama, 1 dst = minta tambahan (sama dengan material_memos.addition_round).
            $table->unsignedSmallInteger('round')->default(0);
            $table->string('item_type', 30);
            $table->unsignedBigInteger('item_id');
            $table->string('item_name');
            $table->string('unit', 30)->nullable();
            $table->decimal('qty', 12, 3);
            $table->string('note', 255)->nullable();
            // Kosong sampai gudang menekan Serahkan.
            $table->timestamp('handed_over_at')->nullable();
            $table->timestamps();

            $table->index(['material_memo_id', 'round']);
        });

        Schema::table('material_memos', function (Blueprint $table) {
            // Teknisi yang mengambil barang (karyawan), diisi admin saat mengajukan.
            $table->foreignId('taken_by_user_id')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('material_memos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('taken_by_user_id');
        });

        Schema::dropIfExists('material_memo_request_lines');
    }
};
