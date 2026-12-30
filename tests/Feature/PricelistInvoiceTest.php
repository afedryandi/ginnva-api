<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Store;
use App\Services\PricelistDataService;
use App\Services\PricelistTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kalkulator Price List Kaca Film membuat invoice DRAF di panel (2026-12-01): server menghitung ulang luas dan harga, toko quotation,
 * nama pelanggan sementara, tanpa isian Keterangan otomatis.
 */
class PricelistInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . app(PricelistTokenService::class)->issue()];
    }

    private function fakeSheet(?array $sqm = ['sqmDepan' => 1.5, 'sqmSamping' => 2.0, 'sqmBelakang' => 0.75, 'sqmSunroof' => 0.0]): void
    {
        $this->mock(PricelistDataService::class, function ($mock) use ($sqm) {
            $mock->shouldReceive('getCarSqm')->andReturn($sqm);
            $mock->shouldReceive('getHargaMap')->andReturn(['A70' => 1_000_000, 'H15' => 500_000, 'H30' => 800_000]);
        });
    }

    private function houseStore(): Store
    {
        config(['quotation.store_name' => 'Ginnva House']);

        return Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    public function test_it_creates_a_draft_invoice_with_prices_recomputed_by_the_server(): void
    {
        $store = $this->houseStore();
        $this->fakeSheet();

        $response = $this->postJson('/api/pricelist/invoice', [
            'brand' => 'LEPAS', 'tipe' => 'E4', 'diskon' => 10,
            'produk' => ['depan' => 'A70', 'samping' => 'H15', 'belakang' => 'H30', 'sunroof' => ''],
            // Harga yang dikirim klien diabaikan.
            'harga' => 1,
        ], $this->authHeaders())->assertCreated();

        $invoice = Invoice::withoutGlobalScopes()->where('invoice_number', $response->json('data.invoice_number'))->firstOrFail();

        $this->assertSame('draft', $invoice->status);
        $this->assertSame($store->id, (int) $invoice->store_id);
        $this->assertSame('Pelanggan Price List', $invoice->customer_name);
        $this->assertNull($invoice->notes, 'Keterangan tidak diisi otomatis.');
        $this->assertSame(3, $invoice->items()->count());

        // 1,5 x 1.000.000 + 2 x 500.000 + 0,75 x 800.000 = 3.100.000; diskon 10% = 310.000.
        $this->assertEquals(3_100_000, (float) $invoice->subtotal);
        $this->assertEquals(2_790_000, (float) $invoice->total);
        $this->assertEquals(2_790_000, $response->json('data.total'));
        $this->assertSame('kaca_film', $invoice->items()->first()->service_type);
        $this->assertSame('LEPAS E4', $invoice->vehicle_name, 'Mobil dari kalkulator masuk ke kolom Kendaraan.');
        $this->assertNull($invoice->vehicle_plate, 'Plat nomor diisi staf di panel.');
        $this->assertNull($invoice->customer_id, 'Tidak ditautkan ke akun pelanggan.');
        $this->assertStringContainsString('m²', (string) $invoice->items()->first()->note);
    }

    public function test_the_front_glass_uses_the_size_of_the_chosen_product(): void
    {
        $this->houseStore();
        $this->fakeSheet(['sqmDepan' => 1.5, 'sqmSamping' => 0.0, 'sqmBelakang' => 0.0, 'sqmSunroof' => 0.0, 'depanVarian' => ['A70' => ['sqmDepan' => 1.0, 'ukuranDepan' => '']]]);

        $a70 = $this->postJson('/api/pricelist/invoice', ['brand' => 'JAECOO', 'tipe' => 'J5', 'produk' => ['depan' => 'A70']], $this->authHeaders())->assertCreated();
        $h30 = $this->postJson('/api/pricelist/invoice', ['brand' => 'JAECOO', 'tipe' => 'J5', 'produk' => ['depan' => 'H30']], $this->authHeaders())->assertCreated();

        $this->assertEquals([1_000_000, 1_200_000], [$a70->json('data.total'), $h30->json('data.total')]);
    }

    public function test_it_requires_the_pricelist_login(): void
    {
        $this->houseStore();
        $this->fakeSheet();

        $this->postJson('/api/pricelist/invoice', ['brand' => 'LEPAS', 'tipe' => 'E4', 'produk' => ['depan' => 'A70']])->assertStatus(401);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_it_rejects_an_unknown_car(): void
    {
        $this->houseStore();
        $this->fakeSheet(null);

        $this->postJson('/api/pricelist/invoice', ['brand' => 'X', 'tipe' => 'Y', 'produk' => ['depan' => 'A70']], $this->authHeaders())->assertStatus(404);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_it_rejects_an_unknown_product_an_empty_choice_and_a_wrong_discount(): void
    {
        $this->houseStore();
        $this->fakeSheet();
        $this->postJson('/api/pricelist/invoice', ['brand' => 'LEPAS', 'tipe' => 'E4', 'produk' => ['depan' => 'ZZZ']], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/pricelist/invoice', ['brand' => 'LEPAS', 'tipe' => 'E4', 'produk' => ['sunroof' => 'A70']], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/pricelist/invoice', ['brand' => 'LEPAS', 'tipe' => 'E4', 'produk' => ['depan' => 'A70'], 'diskon' => 150], $this->authHeaders())->assertStatus(422);

        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_without_a_discount_the_invoice_total_equals_the_subtotal(): void
    {
        $this->houseStore();
        $this->fakeSheet();

        $response = $this->postJson('/api/pricelist/invoice', ['brand' => 'LEPAS', 'tipe' => 'E4', 'produk' => ['depan' => 'A70']], $this->authHeaders())->assertCreated();

        $this->assertEquals(1_500_000, $response->json('data.total'));
    }

    private function booking(Store $store, array $overrides = []): \App\Models\Booking
    {
        $customer = \App\Models\Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(10000000, 99999999), 'email' => 'budi' . uniqid() . '@test.local']);

        return \App\Models\Booking::create(array_merge([
            'booking_number' => 'BKG-PL-' . uniqid(),
            'customer_id' => $customer->id,
            'customer_name' => 'Budi',
            'phone_number' => $customer->phone_number,
            'store_id' => $store->id,
            'service_type' => 'Kaca Film',
            'product_kaca_film' => true,
            'preferred_date' => now()->toDateString(),
            'status' => 'confirmed',
        ], $overrides));
    }

    private function send(string $bookingNumber, array $extra = [])
    {
        return $this->postJson('/api/pricelist/invoice', array_merge([
            'brand' => 'LEPAS', 'tipe' => 'E4', 'booking_number' => $bookingNumber,
            'produk' => ['depan' => 'A70', 'samping' => 'H15'],
        ], $extra), $this->authHeaders());
    }

    public function test_with_a_booking_number_it_creates_the_booking_invoice_when_none_exists(): void
    {
        $store = $this->houseStore();
        $this->fakeSheet();
        $booking = $this->booking($store);

        $response = $this->send($booking->booking_number)->assertCreated();

        $invoice = Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame($invoice->invoice_number, $response->json('data.invoice_number'));
        $this->assertSame('draft', $invoice->status);
        $this->assertSame('Budi', $invoice->customer_name, 'Pelanggan ikut dari booking, bukan "Pelanggan Price List".');
        $this->assertSame($booking->customer_id, $invoice->customer_id);
        $this->assertSame('Budi', $response->json('data.customer_name'));
        // 1,5 x 1.000.000 + 2 x 500.000 = 2.500.000
        $this->assertEquals(2_500_000, (float) $invoice->total);
        $this->assertSame(2, $invoice->items()->where('service_type', 'kaca_film')->where('price', '>', 0)->count());
    }

    public function test_it_replaces_only_the_window_film_lines_of_the_existing_draft_and_keeps_others(): void
    {
        $store = $this->houseStore();
        $this->fakeSheet();
        $booking = $this->booking($store, ['product_detailing' => true]);

        $draft = app(\App\Services\InvoiceService::class)->create([
            'store_id' => $store->id, 'booking_id' => $booking->id, 'customer_id' => $booking->customer_id,
            'customer_name' => 'Budi', 'issue_date' => now()->toDateString(),
        ], [
            ['film_product_id' => null, 'service_type' => 'kaca_film', 'name' => 'Kaca Film — Depan', 'quantity' => 1, 'unit' => 'Unit', 'price' => 0, 'discount_percent' => 0, 'note' => null],
            ['film_product_id' => null, 'service_type' => 'detailing', 'name' => 'Detailing', 'quantity' => 1, 'unit' => 'Unit', 'price' => 1_500_000, 'discount_percent' => 0, 'note' => null],
        ], null, 'draft');

        $this->send($booking->booking_number, ['diskon' => 10])->assertCreated();

        $draft = $draft->fresh('items');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->count(), 'Tetap satu invoice.');
        $this->assertSame(1, $draft->items->where('service_type', 'detailing')->count());
        $this->assertSame(2, $draft->items->where('service_type', 'kaca_film')->count());
        // (2.500.000 + 1.500.000) - 10%
        $this->assertEquals(4_000_000, (float) $draft->subtotal);
        $this->assertEquals(3_600_000, (float) $draft->total);
    }

    public function test_sending_twice_does_not_duplicate_the_window_film_lines(): void
    {
        $store = $this->houseStore();
        $this->fakeSheet();
        $booking = $this->booking($store);

        $this->send($booking->booking_number)->assertCreated();
        $this->send($booking->booking_number)->assertCreated();

        $invoice = Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->count());
        $this->assertSame(2, $invoice->items()->count());
        $this->assertEquals(2_500_000, (float) $invoice->total);
    }

    public function test_it_refuses_an_issued_invoice_an_unknown_booking_and_a_cancelled_booking(): void
    {
        $store = $this->houseStore();
        $this->fakeSheet();
        $booking = $this->booking($store);

        $this->send('TIDAK-ADA')->assertStatus(404);

        $issued = app(\App\Services\InvoiceService::class)->create([
            'store_id' => $store->id, 'booking_id' => $booking->id, 'customer_name' => 'Budi', 'issue_date' => now()->toDateString(),
        ], [['film_product_id' => null, 'service_type' => 'kaca_film', 'name' => 'Kaca Film', 'quantity' => 1, 'unit' => 'Unit', 'price' => 900_000, 'discount_percent' => 0, 'note' => null]], null, 'unpaid');

        $this->send($booking->booking_number)->assertStatus(422);
        $this->assertEquals(900_000, (float) $issued->fresh()->total, 'Invoice terbit tidak berubah.');

        $cancelled = $this->booking($store, ['status' => 'cancelled']);
        $this->send($cancelled->booking_number)->assertStatus(422);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('booking_id', $cancelled->id)->count());
    }

    public function test_window_film_products_have_no_price_in_the_product_list(): void
    {
        $wf = \App\Models\FilmProduct::create(['sku' => 'WF-T', 'name' => 'Kaca Test', 'product_type' => 'window_film', 'position' => 'front', 'base_price' => 500_000, 'is_active' => true]);
        \App\Models\FilmProductPrice::create(['film_product_id' => $wf->id, 'vehicle_size' => 'M', 'price' => 7_000_000]);

        $this->assertNull(\App\Services\PriceCalculator::priceFor($wf->fresh(['prices', 'groupPrices']), 'M'), 'Harga kaca film datang dari kalkulator, bukan dari produk.');
        $this->assertTrue(\App\Services\PriceCalculator::isPriced($wf->fresh('prices')));
    }
}
