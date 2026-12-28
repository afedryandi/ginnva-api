<?php

namespace Tests\Feature;

use App\Models\FilmProduct;
use App\Models\FilmProductPrice;
use App\Models\Invoice;
use App\Models\Store;
use App\Services\PricelistTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tab PPF di halaman /price: daftar harga dari Produk PPF di panel, dan invoice draf yang harganya dihitung ulang di server. */
class PricelistPpfTest extends TestCase
{
    use RefreshDatabase;

    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . app(PricelistTokenService::class)->issue()];
    }

    private function product(string $name, array $prices, array $extra = []): FilmProduct
    {
        $product = FilmProduct::create(array_merge(['sku' => 'T-' . uniqid(), 'name' => $name, 'product_type' => 'ppf', 'position' => 'front', 'base_price' => 0, 'is_active' => true], $extra));

        foreach ($prices as $size => $price) {
            FilmProductPrice::create(['film_product_id' => $product->id, 'vehicle_size' => $size, 'price' => $price]);
        }

        return $product;
    }

    private function houseStore(): Store
    {
        config(['quotation.store_name' => 'Ginnva House']);

        return Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    public function test_it_lists_active_ppf_products_with_a_price_per_size(): void
    {
        $this->product('PPF A', ['S' => 10_000_000, 'L' => 14_000_000]);
        $this->product('PPF Nonaktif', ['S' => 1_000_000], ['is_active' => false]);
        $this->product('Kaca Film', ['S' => 1_000_000], ['product_type' => 'window_film']);
        $this->product('PPF Tanpa Harga', []);

        $response = $this->getJson('/api/pricelist/ppf', $this->authHeaders())->assertOk();

        $this->assertSame(['PPF A'], array_column($response->json('data.products'), 'name'));
        $this->assertEquals(14_000_000, $response->json('data.products.0.prices.L'));
        $this->assertNull($response->json('data.products.0.prices.M'), 'Ukuran tanpa harga tidak diisi Rp0.');
        $this->assertSame(['S', 'M', 'L', 'XL', 'XXL'], array_column($response->json('data.sizes'), 'key'));
    }

    public function test_it_requires_the_pricelist_login(): void
    {
        $this->getJson('/api/pricelist/ppf')->assertStatus(401);
        $this->postJson('/api/pricelist/invoice-ppf', [])->assertStatus(401);
    }

    public function test_it_creates_a_draft_invoice_with_the_server_price(): void
    {
        $this->houseStore();
        $product = $this->product('PPF A', ['L' => 20_000_000]);

        $response = $this->postJson('/api/pricelist/invoice-ppf', [
            'film_product_id' => $product->id, 'vehicle_size' => 'L', 'diskon' => 5, 'brand' => 'Toyota', 'tipe' => 'Fortuner', 'harga' => 1,
        ], $this->authHeaders())->assertCreated();

        $invoice = Invoice::withoutGlobalScopes()->where('invoice_number', $response->json('data.invoice_number'))->firstOrFail();
        $item = $invoice->items()->sole();

        $this->assertSame('draft', $invoice->status);
        $this->assertSame('ppf', $item->service_type);
        $this->assertSame($product->id, (int) $item->film_product_id);
        $this->assertEquals(19_000_000, (float) $invoice->total);
        $this->assertSame('L', $invoice->vehicle_size);
        $this->assertSame('Toyota Fortuner', $invoice->vehicle_name);
    }

    public function test_it_rejects_a_size_without_a_price_and_a_non_ppf_product(): void
    {
        $this->houseStore();
        $ppf = $this->product('PPF A', ['L' => 20_000_000]);
        $wf = $this->product('Kaca Film', ['L' => 1_000_000], ['product_type' => 'window_film']);

        $this->postJson('/api/pricelist/invoice-ppf', ['film_product_id' => $ppf->id, 'vehicle_size' => 'S'], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/pricelist/invoice-ppf', ['film_product_id' => $wf->id, 'vehicle_size' => 'L'], $this->authHeaders())->assertStatus(422);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_on_a_booking_it_replaces_only_the_ppf_line(): void
    {
        $store = $this->houseStore();
        $product = $this->product('PPF A', ['L' => 20_000_000]);
        $booking = \App\Models\Booking::create([
            'booking_number' => 'BKG-PPF-1', 'customer_name' => 'Budi', 'phone_number' => '081234567890', 'store_id' => $store->id,
            'service_type' => 'PPF', 'product_ppf' => true, 'preferred_date' => now()->toDateString(), 'status' => 'confirmed',
        ]);
        $draft = app(\App\Services\InvoiceService::class)->create(
            ['store_id' => $store->id, 'booking_id' => $booking->id, 'customer_name' => 'Budi', 'issue_date' => now()->toDateString()],
            [
                ['film_product_id' => null, 'service_type' => 'ppf', 'name' => 'PPF', 'quantity' => 1, 'unit' => 'Unit', 'price' => 0, 'discount_percent' => 0, 'note' => null],
                ['film_product_id' => null, 'service_type' => 'kaca_film', 'name' => 'Kaca Film', 'quantity' => 1, 'unit' => 'Unit', 'price' => 3_000_000, 'discount_percent' => 0, 'note' => null],
            ],
            null,
            'draft',
        );

        $this->postJson('/api/pricelist/invoice-ppf', ['film_product_id' => $product->id, 'vehicle_size' => 'L', 'booking_number' => 'BKG-PPF-1'], $this->authHeaders())->assertCreated();

        $draft = $draft->fresh('items');
        $this->assertSame(2, $draft->items->count());
        $this->assertEquals(3_000_000, (float) $draft->items->firstWhere('service_type', 'kaca_film')->price);
        $this->assertEquals(20_000_000, (float) $draft->items->firstWhere('service_type', 'ppf')->price);
        $this->assertEquals(23_000_000, (float) $draft->total);
    }
}
