<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Store;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cetakan yang belum lunas berjudul "Tagihan"; baru disebut "Invoice" setelah lunas (keputusan pemilik 2026-12-28). */
class InvoicePdfTitleTest extends TestCase
{
    use RefreshDatabase;

    private function html(float $paid): string
    {
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
        $invoice = app(InvoiceService::class)->create(
            ['store_id' => $store->id, 'customer_name' => 'Budi', 'issue_date' => now()->toDateString()],
            [['film_product_id' => null, 'service_type' => 'ppf', 'name' => 'PPF', 'quantity' => 1, 'unit' => 'Unit', 'price' => 1_000_000, 'discount_percent' => 0, 'note' => null]],
            null,
            'unpaid',
        );
        $invoice->forceFill(['amount_paid' => $paid, 'status' => $paid >= 1_000_000 ? 'paid' : 'unpaid'])->save();

        return view('pdf.invoice', ['invoice' => Invoice::withoutGlobalScopes()->findOrFail($invoice->id)])->render();
    }

    public function test_an_unpaid_document_is_called_tagihan(): void
    {
        $html = $this->html(0);

        $this->assertStringContainsString('<td class="doc-title">Tagihan</td>', $html);
        $this->assertStringContainsString('No. Tagihan', $html);
        $this->assertStringNotContainsString('No. Invoice', $html);
        $this->assertStringContainsString('<title>Tagihan INV', $html);
    }

    public function test_a_down_payment_is_still_tagihan(): void
    {
        $this->assertStringContainsString('<td class="doc-title">Tagihan</td>', $this->html(400_000));
    }

    public function test_a_paid_document_is_called_invoice(): void
    {
        $html = $this->html(1_000_000);

        $this->assertStringContainsString('<td class="doc-title">Invoice</td>', $html);
        $this->assertStringContainsString('No. Invoice', $html);
        $this->assertStringNotContainsString('No. Tagihan', $html);
    }
}
