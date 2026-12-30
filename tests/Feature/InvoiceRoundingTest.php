<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Store;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Total invoice selalu rupiah penuh, dan sisa pecahan tidak boleh menahan status Belum Lunas (temuan INV/2/261229/0001, 2026-12-29). */
class InvoiceRoundingTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    private function items(): array
    {
        return [
            ['name' => 'Kaca Film Depan', 'quantity' => 1, 'price' => 4919850],
            ['name' => 'Kaca Film Sun Roof', 'quantity' => 1, 'price' => 1940625],
        ];
    }

    private function invoice(array $data = []): Invoice
    {
        return app(InvoiceService::class)->create(
            array_merge(['store_id' => $this->store->id, 'customer_name' => 'Roy', 'issue_date' => now()->toDateString()], $data),
            $this->items(),
            null,
        );
    }

    public function test_a_percentage_discount_gives_a_whole_rupiah_total_that_can_be_paid_off(): void
    {
        $invoice = $this->invoice(['transaction_discount_type' => 'percent', 'transaction_discount_value' => 25]);

        $this->assertSame(5145356.0, (float) $invoice->total);

        app(InvoiceService::class)->addPayment($invoice, 'settlement', 'edc', 5145356, null, null, null);

        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_editing_the_total_down_to_what_was_paid_marks_it_paid(): void
    {
        $service = app(InvoiceService::class);
        $invoice = $this->invoice();
        $service->addPayment($invoice, 'settlement', 'edc', 5145356, null, null, null);
        $this->assertSame('unpaid', $invoice->fresh()->status);

        $service->update($invoice->fresh(), ['transaction_discount_type' => 'percent', 'transaction_discount_value' => 25], $this->items());

        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_the_migration_settles_invoices_already_stuck_on_a_fraction_of_a_rupiah(): void
    {
        $stuck = $this->invoice();
        $stuck->forceFill(['total' => 5145356.25, 'amount_paid' => 5145356])->saveQuietly();
        $short = $this->invoice();
        $short->forceFill(['total' => 5145356.25, 'amount_paid' => 5000000])->saveQuietly();

        (require database_path('migrations/2027_01_14_000001_round_open_invoice_totals.php'))->up();

        $this->assertSame(['paid', 5145356.0], [$stuck->fresh()->status, (float) $stuck->fresh()->total]);
        $this->assertSame(['unpaid', 5145356.0], [$short->fresh()->status, (float) $short->fresh()->total]);
    }
}
