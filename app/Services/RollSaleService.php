<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\ScrollCode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stok roll yang dijual lewat baris invoice (invoice_items.scroll_code_id). Draf tidak mengubah apa pun; begitu invoice terbit roll menjadi
 * Terjual, dan Void mengembalikannya ke keadaan sebelum dijual. Dipanggil dari InvoiceService::create() dan peristiwa perubahan status Invoice.
 */
class RollSaleService
{
    /** @throws RuntimeException pesan siap tampil. */
    public function sell(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            foreach ($invoice->items()->whereNotNull('scroll_code_id')->orderBy('scroll_code_id')->get() as $line) {
                $roll = ScrollCode::whereKey($line->scroll_code_id)->lockForUpdate()->firstOrFail();

                if ($problem = $roll->sellProblem()) {
                    throw new RuntimeException($problem);
                }

                $from = $roll->status;
                $item = $roll->inventoryItem()->first();

                if ($item && $item->status === 'in_stock') {
                    $item->recordMovement('out', auth()->id(), "Terjual: invoice {$invoice->invoice_number}", $invoice->store_id, auth()->user()?->store_id);
                }

                $roll->refresh()->update(['status' => 'sold', 'sold_from_status' => $from]);
            }
        });
    }

    public function release(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            foreach ($invoice->items()->whereNotNull('scroll_code_id')->orderBy('scroll_code_id')->get() as $line) {
                $roll = ScrollCode::whereKey($line->scroll_code_id)->lockForUpdate()->first();

                if (! $roll || $roll->status !== 'sold') {
                    continue;
                }

                $from = $roll->sold_from_status ?: 'unallocated';
                $roll->update(['status' => $from, 'sold_from_status' => null] + ($from === 'unallocated' ? ['store_id' => null, 'allocated_at' => null] : []));

                $item = $roll->inventoryItem()->first();

                if ($from === 'unallocated' && $item && $item->status === 'out') {
                    $item->recordMovement('in', auth()->id(), "Invoice {$invoice->invoice_number} di-Void", null, auth()->user()?->store_id);
                }
            }
        });
    }
}
