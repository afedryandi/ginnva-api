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
}
