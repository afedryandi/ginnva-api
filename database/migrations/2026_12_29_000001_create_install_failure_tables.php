<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gagal pasang PPF/WF (Fase 2c rombakan alur, keputusan pemilik 2026-11-27 dan 28): installer mengajukan bahan tambahan lewat aplikasi. Rantai:
 * installer mengajukan, leader installer memverifikasi, store manager menyetujui, direksi diberi tahu. Pengajuan tidak memuat meter; meter dicatat
 * saat pengambilan lewat Catat Pemakaian roll yang ditautkan ke pengajuan (migrasi berikutnya).
 *
 * `failure_part_rules` menyimpan bagian kendaraan yang boleh diajukan dan penanda perlu persetujuan, supaya bisa diubah tanpa mengubah kode.
 * Awalnya: 15 bagian PPF dan semua bagian kaca (semuanya perlu persetujuan); Spion Kiri dan Kanan sengaja tidak ada (bagian kecil).
 */
return new class extends Migration
{
    private const PPF_PARTS = [
        'Kap Mesin', 'Bumper Depan', 'Bumper Belakang', 'Fender Depan Kiri', 'Fender Depan Kanan', 'Fender Belakang Kiri', 'Fender Belakang Kanan',
        'Side Skirt Kiri', 'Side Skirt Kanan', 'Atap', 'Pintu Bagasi', 'Pintu Depan Kiri', 'Pintu Depan Kanan', 'Pintu Belakang Kiri', 'Pintu Belakang Kanan',
    ];

    private const WF_PARTS = ['Kaca Depan', 'Kaca Samping', 'Kaca Belakang', 'Sun Roof', 'Seluruh Kaca'];

    public function up(): void
    {
        Schema::create('failure_part_rules', function (Blueprint $table) {
            $table->id();
            $table->string('part', 120)->unique();
            $table->string('product_type', 20); // ppf | window_film
            $table->boolean('requires_approval')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('install_failure_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('spk_id')->nullable()->constrained('spks')->nullOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('part', 120);
            $table->string('product_type', 20);
            $table->string('cause', 30); // salah_potong | gelembung_debu | robek | cacat_bahan | lainnya
            $table->text('cause_note')->nullable();
            $table->string('photo', 255)->nullable();
            // Penanggung jawab: otomatis pengaju; leader/admin boleh mengajukan atas nama installer, dan store manager boleh menggantinya sebelum menyetujui.
            $table->foreignId('responsible_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            // diajukan -> diverifikasi -> disetujui -> diambil; ditolak atau dibatalkan di tengah jalan
            $table->string('status', 20)->default('diajukan')->index();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });

        $now = now();
        $rows = [];
        foreach (self::PPF_PARTS as $i => $part) {
            $rows[] = ['part' => $part, 'product_type' => 'ppf', 'requires_approval' => true, 'is_active' => true, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (self::WF_PARTS as $i => $part) {
            $rows[] = ['part' => $part, 'product_type' => 'window_film', 'requires_approval' => true, 'is_active' => true, 'sort_order' => 100 + $i, 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('failure_part_rules')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('install_failure_requests');
        Schema::dropIfExists('failure_part_rules');
    }
};
