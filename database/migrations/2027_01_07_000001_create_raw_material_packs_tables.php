<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kemasan bernomor untuk Bahan Pakai Bersama (tabung, clay): tiap kemasan punya label QR supaya yang sudah dibuka dan dikembalikan
        // bisa dikenali lagi di rak. Hanya lapisan pelacakan; jumlah stok tetap dikelola lewat stok bahan dan memo.
        Schema::create('raw_material_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raw_material_id')->constrained()->cascadeOnDelete();
            $table->foreignId('raw_material_batch_id')->nullable()->constrained('raw_material_batches')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 30)->unique();
            // baru (belum dibuka, di gudang), diambil (sedang dibawa keluar), dibuka (sudah pernah dibuka, kembali ke gudang), habis.
            $table->string('status', 20)->default('baru');
            $table->date('received_date')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->foreignId('taken_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['raw_material_id', 'status']);
        });

        Schema::create('raw_material_pack_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raw_material_pack_id')->constrained('raw_material_packs')->cascadeOnDelete();
            $table->string('event', 20); // dibuat, diambil, dikembalikan, habis
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('raw_material_pack_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raw_material_pack_events');
        Schema::dropIfExists('raw_material_packs');
    }
};
