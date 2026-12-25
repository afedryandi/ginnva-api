<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\EditInvoice;
use App\Models\Invoice;
use App\Models\Store;
use App\Models\User;
use App\Services\InvoiceService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Diskon per baris invoice bisa persen atau rupiah; rupiah memotong total baris (harga × jumlah). */
class InvoiceLineDiscountTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko Test', 'is_active' => true]);
    }

    private function invoice(array $lines): Invoice
    {
        return app(InvoiceService::class)->create([
            'store_id' => $this->store->id, 'customer_name' => 'Budi', 'issue_date' => now()->toDateString(),
        ], array_map(fn (array $line) => array_merge(['film_product_id' => null, 'name' => 'Jasa', 'quantity' => 2, 'unit' => 'Unit', 'price' => 500_000, 'note' => null], $line), $lines), auth()->id(), 'draft');
    }

    public function test_a_rupiah_discount_is_taken_off_the_line_total(): void
    {
        $invoice = $this->invoice([
            ['discount_type' => 'rp', 'discount_amount' => 150_000, 'discount_percent' => 25],
            ['discount_type' => 'percent', 'discount_percent' => 10],
        ]);
        [$rp, $percent] = $invoice->items()->orderBy('id')->get()->all();

        $this->assertEquals(850_000, (float) $rp->total);
        $this->assertEquals(0, (float) $rp->discount_percent, 'Persen diabaikan saat diskon rupiah.');
        $this->assertEquals(150_000, $rp->discountRupiahValue());
        $this->assertEquals(900_000, (float) $percent->total);
        $this->assertEquals(100_000, $percent->discountRupiahValue());
        $this->assertEquals(1_750_000, (float) $invoice->fresh()->total);
    }

    public function test_the_edit_form_keeps_the_rupiah_discount_and_refuses_more_than_the_line(): void
    {
        $invoice = $this->invoice([['discount_type' => 'rp', 'discount_amount' => 150_000]]);
        $page = Livewire::test(EditInvoice::class, ['record' => $invoice->getKey()]);
        $key = array_key_first($page->get('data.items'));

        $this->assertSame('rp', $page->get("data.items.{$key}.discount_type"));
        $this->assertEquals(150_000, (float) $page->get("data.items.{$key}.discount_amount"));

        $page->set("data.items.{$key}.discount_amount", 1_000_001)->call('save')->assertHasFormErrors(["items.{$key}.discount_amount"]);
        $page->set("data.items.{$key}.discount_amount", 200_000)->call('save')->assertHasNoFormErrors();
        $this->assertEquals(800_000, (float) $invoice->fresh()->total);
    }
}
