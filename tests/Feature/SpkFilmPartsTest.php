<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 1 rombakan alur (2026-11-28): daftar panel PPF Part (Produk per Bagian) diisi dari SPK (Lembar Penerimaan), karena panelnya baru jelas
 * setelah mobil diperiksa. Datanya tetap di booking_film_products supaya roll, invoice, dan laporan tidak berubah.
 */
class SpkFilmPartsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate('store_manager', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function manager(?Store $store = null): User
    {
        $user = User::create(['name' => 'Manager ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole('store_manager');

        return $user;
    }

    private function partialPpfBooking(array $overrides = []): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'ppf_exterior' => true, 'ppf_scope' => Booking::PPF_SCOPE_PARTIAL,
            'preferred_date' => now()->addDays(3)->toDateString(), 'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ], $overrides));
    }

    private function spkFor(Booking $booking): Spk
    {
        $this->actingAs($this->manager(), 'api')->postJson('/api/staff/spks', [
            'booking_id' => $booking->id, 'customer_name' => 'Budi',
            'checklist_items' => [['category' => 'perlengkapan', 'label' => 'STNK', 'is_checked' => true]],
        ])->assertStatus(201);

        return Spk::where('booking_id', $booking->id)->firstOrFail();
    }

    private function ppfProduct(string $sku = 'PPF-1'): FilmProduct
    {
        return FilmProduct::create(['sku' => $sku, 'name' => "Produk {$sku}", 'product_type' => BookingResource::productTypeForPart('Kap Mesin'), 'position' => 'front', 'base_price' => 100000, 'is_active' => true]);
    }

    public function test_a_part_booking_offers_its_panels_and_the_active_products(): void
    {
        $spk = $this->spkFor($this->partialPpfBooking());
        $this->ppfProduct();

        $response = $this->actingAs($this->manager(), 'api')->getJson("/api/staff/spks/{$spk->id}/film-parts")->assertOk();

        $response->assertJsonPath('data.applicable', true)->assertJsonPath('data.editable', true)->assertJsonPath('data.scope', Booking::PPF_SCOPE_PARTIAL);
        $this->assertContains('Kap Mesin', collect($response->json('data.parts'))->pluck('position')->all());
        $this->assertSame([], $response->json('data.rows'));
    }

    public function test_panels_are_saved_to_the_booking_and_replace_the_earlier_list(): void
    {
        $booking = $this->partialPpfBooking();
        $spk = $this->spkFor($booking);
        $product = $this->ppfProduct();
        $staff = $this->manager();

        $this->actingAs($staff, 'api')->putJson("/api/staff/spks/{$spk->id}/film-products", [
            'film_products' => [
                ['position' => 'Kap Mesin', 'film_product_id' => $product->id],
                ['position' => 'Bumper Depan', 'film_product_id' => $product->id],
            ],
        ])->assertOk();

        $this->assertSame(['Bumper Depan', 'Kap Mesin'], $booking->fresh('filmProducts')->filmProducts->pluck('position')->sort()->values()->all());
        $this->assertSame($product->id, (int) $booking->fresh()->film_product_id, 'Produk utama booking mengikuti produk pertama.');

        $this->actingAs($staff, 'api')->putJson("/api/staff/spks/{$spk->id}/film-products", [
            'film_products' => [['position' => 'Atap', 'film_product_id' => $product->id]],
        ])->assertOk();

        $this->assertSame(['Atap'], $booking->fresh('filmProducts')->filmProducts->pluck('position')->all());
    }

    public function test_full_body_takes_a_second_product_on_named_panels(): void
    {
        $booking = $this->partialPpfBooking(['ppf_scope' => Booking::PPF_SCOPE_FULL_BODY]);
        $spk = $this->spkFor($booking);
        $main = $this->ppfProduct('M8M');
        $second = $this->ppfProduct('H10');
        $url = "/api/staff/spks/{$spk->id}/film-products";

        // Panel saja tanpa baris Full Body ditolak.
        $this->actingAs($this->manager(), 'api')->putJson($url, ['film_products' => [
            ['position' => 'Kap Mesin', 'film_product_id' => $second->id],
        ]])->assertStatus(422)->assertJsonPath('message', BookingResource::FULL_BODY_ROW_REQUIRED);

        // Urutan isi tidak penting: produk utama tetap dari baris Full Body.
        $this->actingAs($this->manager(), 'api')->putJson($url, ['film_products' => [
            ['position' => 'Kap Mesin', 'film_product_id' => $second->id],
            ['position' => Booking::PPF_ALL, 'film_product_id' => $main->id],
            ['position' => 'Bumper Depan', 'film_product_id' => $second->id],
        ]])->assertOk();

        $booking = $booking->fresh();
        $this->assertSame($main->id, (int) $booking->film_product_id);

        $ppf = array_values(array_filter(\App\Services\InvoiceBookingPrefill::items($booking), fn ($i) => $i['service_type'] === 'ppf'));
        $this->assertCount(1, $ppf, 'Full Body tetap satu baris invoice.');
        $this->assertSame($main->id, $ppf[0]['film_product_id']);
        $this->assertSame('Produk M8M; Kap Mesin, Bumper Depan: Produk H10', $ppf[0]['note']);
    }

    public function test_duplicate_panels_unknown_panels_and_wrong_products_are_rejected(): void
    {
        $booking = $this->partialPpfBooking();
        $spk = $this->spkFor($booking);
        $product = $this->ppfProduct();
        $staff = $this->manager();
        $put = fn (array $rows) => $this->actingAs($staff, 'api')->putJson("/api/staff/spks/{$spk->id}/film-products", ['film_products' => $rows]);

        $put([['position' => 'Atap', 'film_product_id' => $product->id], ['position' => 'Atap', 'film_product_id' => $product->id]])->assertStatus(422);
        $put([['position' => 'Panel Tidak Ada', 'film_product_id' => $product->id]])->assertStatus(422);

        $inactive = $this->ppfProduct('PPF-OFF');
        $inactive->update(['is_active' => false]);
        $put([['position' => 'Atap', 'film_product_id' => $inactive->id]])->assertStatus(422);

        $this->assertSame(0, $booking->fresh('filmProducts')->filmProducts->count());
    }

    public function test_a_full_body_booking_also_offers_single_panels(): void
    {
        $spk = $this->spkFor($this->partialPpfBooking(['ppf_scope' => Booking::PPF_SCOPE_FULL_BODY]));

        $positions = collect($this->actingAs($this->manager(), 'api')->getJson("/api/staff/spks/{$spk->id}/film-parts")->json('data.parts'))->pluck('position')->all();

        $this->assertContains('Full Body', $positions);
        $this->assertContains('Kap Mesin', $positions);
    }

    public function test_a_customer_booking_without_scope_lets_staff_pick_part_from_the_spk_and_then_lists_the_panels(): void
    {
        $spk = $this->spkFor($this->partialPpfBooking(['ppf_scope' => null]));
        $manager = $this->manager();

        $before = $this->actingAs($manager, 'api')->getJson("/api/staff/spks/{$spk->id}/film-parts")->assertOk();
        $before->assertJsonPath('data.can_set_scope', true);
        $this->assertNotContains('Kap Mesin', collect($before->json('data.parts'))->pluck('position')->all());

        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'partial'])->assertOk();

        $after = $this->actingAs($manager, 'api')->getJson("/api/staff/spks/{$spk->id}/film-parts")->assertOk();
        $after->assertJsonPath('data.can_set_scope', false)->assertJsonPath('data.scope', Booking::PPF_SCOPE_PARTIAL);
        $this->assertContains('Kap Mesin', collect($after->json('data.parts'))->pluck('position')->all());
    }

    public function test_picking_full_body_from_the_spk_adds_detailing_and_premium_wash_and_cannot_be_changed_again(): void
    {
        $booking = $this->partialPpfBooking(['ppf_scope' => null]);
        $spk = $this->spkFor($booking);
        $manager = $this->manager();

        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'full_body'])->assertOk();

        $booking->refresh();
        $this->assertSame(Booking::PPF_SCOPE_FULL_BODY, $booking->ppf_scope);
        $this->assertTrue((bool) $booking->product_detailing);
        $this->assertTrue((bool) $booking->product_premium_wash);

        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'partial'])->assertStatus(422);
        $this->assertSame(Booking::PPF_SCOPE_FULL_BODY, $booking->fresh()->ppf_scope);
    }

    public function test_the_scope_cannot_be_set_for_an_invalid_value_a_finished_booking_or_another_store(): void
    {
        $booking = $this->partialPpfBooking(['ppf_scope' => null]);
        $spk = $this->spkFor($booking);

        $this->actingAs($this->manager(), 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'semua'])->assertStatus(422);

        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->actingAs($this->manager($otherStore), 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'partial'])->assertStatus(404);

        $booking->update(['status' => 'completed']);
        $this->actingAs($this->manager(), 'api')->putJson("/api/staff/spks/{$spk->id}/ppf-scope", ['ppf_scope' => 'partial'])->assertStatus(422);
        $this->assertNull($booking->fresh()->ppf_scope);
    }

    public function test_panels_cannot_be_changed_after_the_booking_is_completed_or_by_another_store(): void
    {
        $booking = $this->partialPpfBooking();
        $spk = $this->spkFor($booking);
        $product = $this->ppfProduct();
        $rows = ['film_products' => [['position' => 'Atap', 'film_product_id' => $product->id]]];

        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->actingAs($this->manager($otherStore), 'api')->putJson("/api/staff/spks/{$spk->id}/film-products", $rows)->assertStatus(404);

        $booking->update(['status' => 'completed']);
        $this->actingAs($this->manager(), 'api')->putJson("/api/staff/spks/{$spk->id}/film-products", $rows)->assertStatus(422);
        $this->actingAs($this->manager(), 'api')->getJson("/api/staff/spks/{$spk->id}/film-parts")->assertJsonPath('data.editable', false);
    }
}
