<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Draf hitung stok (layar Hitung di mobile) yang disimpan di server supaya bisa dilanjutkan dari HP lain. Satu draf per akun dan jenis
 * (bahan baku, barang habis pakai, atau gulungan); hanya pemiliknya yang bisa melihat. Dihapus saat hasil hitung terkirim sebagai sesi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_count_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('store_id')->nullable();
            $table->json('rows');
            $table->timestamps();

            $table->unique(['user_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_drafts');
    }
};
