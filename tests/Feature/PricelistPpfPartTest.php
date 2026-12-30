<?php

namespace Tests\Feature;

use App\Models\FilmProduct;
use App\Models\Invoice;
use App\Models\Store;
use App\Services\PricelistTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** PPF per part di tab PPF halaman /price (keputusan pemilik 2026-12-30): harga = Full Body x 1,3 x persentase, tanpa batas atas. */
class PricelistPpfPartTest extends TestCase
{
    use RefreshDatabase;

    private FilmProduct $film;

    protected function setUp(): void
    {
        parent::setUp();

        config(['quotation.store_name' => 'Ginnva House']);
        Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
        $this->film = FilmProduct::create(['sku' => 'PPF-H10', 'name' => 'H10', 'product_type' => 'ppf', 'base_price' => 30_000_000, 'is_active' => true]);
    }

    private function authHeaders(): array
    {
        return ['Authorization' => 'Bearer ' . app(PricelistTokenService::class)->issue()];
    }

    private function send(array $overrides = [])
    {
        return $this->postJson('/api/pricelist/invoice-ppf', array_merge(['film_product_id' => $this->film->id, 'vehicle_size' => 'L'], $overrides), $this->authHeaders());
    }

    private function invoiceOf($response): Invoice
    {
        return Invoice::withoutGlobalScopes()->where('invoice_number', $response->json('data.invoice_number'))->firstOrFail();
    }

    public function test_the_list_gives_the_parts_and_their_shares_add_up_to_the_whole_car(): void
    {
        $data = $this->getJson('/api/pricelist/ppf', $this->authHeaders())->assertOk()->json('data');

        $this->assertCount(17, $data['parts']);
        $this->assertSame(['key' => 'hood', 'name' => 'Kap Mesin', 'percent' => 12], $data['parts'][0]);
        $this->assertEquals(100, round(array_sum(array_column($data['parts'], 'percent')), 3));
        $this->assertEquals(1.3, $data['part_multiplier']);
    }

    public function test_each_chosen_part_becomes_a_line_priced_by_the_server(): void
    {
        // Urutan kiriman tidak dipakai: baris mengikuti urutan daftar part.
        $response = $this->send(['parts' => ['mirror_left', 'hood'], 'diskon' => 10, 'price' => 1])->assertCreated();
        $lines = $this->invoiceOf($response)->items()->orderBy('id')->get();

        $this->assertSame(['PPF — H10 — Kap Mesin', 'PPF — H10 — Spion Kiri'], $lines->pluck('name')->all());
        // 30.000.000 x 1,3 x 12% dan x 0,3%.
        $this->assertEquals([4_680_000, 117_000], $lines->pluck('price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame(['ppf', 'ppf'], $lines->pluck('service_type')->all());
        $this->assertEquals(4_317_300, $response->json('data.total'));
    }

    public function test_the_parts_may_add_up_to_more_than_full_body(): void
    {
        $response = $this->send(['parts' => array_column(config('ppf.parts'), 'key')])->assertCreated();

        $this->assertEquals(39_000_000, $response->json('data.total'));
    }

    public function test_no_parts_still_means_full_body(): void
    {
        $invoice = $this->invoiceOf($this->send(['parts' => []])->assertCreated());

        $this->assertSame(['PPF — H10'], $invoice->items()->pluck('name')->all());
        $this->assertEquals(30_000_000, (float) $invoice->total);
    }

    public function test_unknown_or_repeated_parts_are_rejected(): void
    {
        $this->send(['parts' => ['knalpot']])->assertStatus(422);
        $this->send(['parts' => ['hood', 'hood']])->assertStatus(422);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }
}
