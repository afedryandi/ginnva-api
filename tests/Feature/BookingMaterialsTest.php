<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\MaterialMemo;
use App\Models\ScrollCode;
use App\Models\ScrollCodeUsage;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 2 rombakan alur (2026-11-28): "Bahan terpakai" di detail booking menampilkan memo barang dan pemakaian roll dalam satu tempat.
 * Kedua jalur tetap terpisah; endpoint ini hanya menggabungkan tampilannya per booking.
 */
class BookingMaterialsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['store_manager', 'installer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function creator(): User
    {
        return $this->creatorUser ??= $this->user('store_manager');
    }

    private ?User $creatorUser = null;

    private function booking(): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ]);
    }

    private function memoFor(Booking $booking, array $overrides = []): MaterialMemo
    {
        return MaterialMemo::create(array_merge([
            'memo_number' => 'MEMO-' . uniqid(), 'store_id' => $this->store->id, 'booking_id' => $booking->id, 'flow' => MaterialMemo::FLOW_DIRECT, 'created_by' => $this->creator()->id,
        ], $overrides));
    }

    private function rollUsage(array $overrides = []): ScrollCodeUsage
    {
        $product = FilmProduct::create(['sku' => 'PPF-' . uniqid(), 'name' => 'Film Uji', 'product_type' => 'ppf', 'position' => 'front', 'base_price' => 100000, 'is_active' => true]);
        $roll = ScrollCode::create(['code' => 'ROLL-' . uniqid(), 'film_product_id' => $product->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'total_length_meters' => 15, 'remaining_length_meters' => 15]);

        return ScrollCodeUsage::create(array_merge(['scroll_code_id' => $roll->id, 'meters' => 2.5], $overrides));
    }

    public function test_the_booking_shows_its_memos_and_roll_usages_together(): void
    {
        $booking = $this->booking();
        $spk = Spk::create(['spk_number' => 'SPK-1', 'booking_id' => $booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi']);
        $this->memoFor($booking, ['memo_number' => 'MEMO-A']);
        $this->rollUsage(['booking_id' => $booking->id, 'spk_id' => $spk->id, 'meters' => 3.25]);
        $this->rollUsage(['spk_id' => $spk->id, 'meters' => 1.75]);

        $response = $this->actingAs($this->user('store_manager'), 'api')->getJson("/api/staff/bookings/{$booking->id}/materials")->assertOk();

        $this->assertSame(['MEMO-A'], collect($response->json('data.memos'))->pluck('memo_number')->all());
        $this->assertCount(2, $response->json('data.roll_usages'));
        $this->assertEquals(5.0, $response->json('data.roll_meters_total'));
    }

    public function test_a_memo_linked_only_through_the_spk_is_included_and_other_bookings_are_not(): void
    {
        $booking = $this->booking();
        $other = $this->booking();
        $spk = Spk::create(['spk_number' => 'SPK-2', 'booking_id' => $booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi']);
        $this->memoFor($other, ['memo_number' => 'MEMO-LAIN']);
        MaterialMemo::create(['memo_number' => 'MEMO-SPK', 'store_id' => $this->store->id, 'spk_id' => $spk->id, 'flow' => MaterialMemo::FLOW_DIRECT, 'created_by' => $this->creator()->id]);

        $numbers = collect($this->actingAs($this->user('store_manager'), 'api')->getJson("/api/staff/bookings/{$booking->id}/materials")->json('data.memos'))->pluck('memo_number')->all();

        $this->assertSame(['MEMO-SPK'], $numbers);
    }

    public function test_another_store_and_an_unassigned_installer_cannot_see_the_materials(): void
    {
        $booking = $this->booking();
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);

        // Booking toko lain tidak terlihat sama sekali (cakupan toko), jadi 404; installer yang tidak ditugaskan ditolak 403.
        $this->actingAs($this->user('store_manager', $otherStore), 'api')->getJson("/api/staff/bookings/{$booking->id}/materials")->assertStatus(404);
        $this->actingAs($this->user('installer'), 'api')->getJson("/api/staff/bookings/{$booking->id}/materials")->assertStatus(403);
    }
}
