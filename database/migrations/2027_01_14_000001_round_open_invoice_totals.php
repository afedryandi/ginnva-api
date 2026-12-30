<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Total invoice jadi rupiah penuh (2026-12-29). Hanya invoice yang masih terbuka (Draf dan Belum Lunas); yang sudah Lunas atau Void
     * tidak disentuh. Belum Lunas yang pembayarannya sudah menutup total bulat ditandai Lunas, tanpa notifikasi susulan.
     */
    public function up(): void
    {
        DB::table('invoices')->whereIn('status', ['draft', 'unpaid'])->orderBy('id')->each(function ($invoice) {
            $total = round((float) $invoice->total);
            $changes = [];

            if (abs($total - (float) $invoice->total) > 0.001) {
                $changes['total'] = $total;
            }

            if ($invoice->status === 'unpaid' && (float) $invoice->amount_paid > 0 && (float) $invoice->amount_paid >= $total - 0.01) {
                $changes['status'] = 'paid';
            }

            if ($changes !== []) {
                DB::table('invoices')->where('id', $invoice->id)->update($changes);
            }
        });
    }

    public function down(): void
    {
        // Tidak dikembalikan: pecahan sen yang dibuang tidak bermakna.
    }
};
