<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jual roll utuh lewat invoice (keputusan pemilik 2026-12-29): status gulungan 'sold', asal statusnya (supaya Void mengembalikan persis), dan
 * kode gulungan pada baris invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scroll_codes', function (Blueprint $table) {
            $table->enum('status', ['unallocated', 'allocated', 'used', 'sold'])->default('unallocated')->change();
            $table->string('sold_from_status', 20)->nullable()->after('status');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->foreignId('scroll_code_id')->nullable()->after('film_product_id')->constrained('scroll_codes')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('scroll_code_id'));

        DB::table('scroll_codes')->where('status', 'sold')->update(['status' => DB::raw("COALESCE(sold_from_status, 'unallocated')")]);

        Schema::table('scroll_codes', function (Blueprint $table) {
            $table->dropColumn('sold_from_status');
            $table->enum('status', ['unallocated', 'allocated', 'used'])->default('unallocated')->change();
        });
    }
};
