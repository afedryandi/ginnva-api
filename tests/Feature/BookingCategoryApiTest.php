<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14), Task 3: aplikasi staf memilih kategori saat membuat booking; server menegakkan izin peran.
 */
class BookingCategoryApiTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['store_manager', 'spv_finance', 'sales', 'installer'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function staff(string $role): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'source' => 'walk_in',
            'customer_name' => 'Budi Santoso',
            'phone_number' => '081234567890',
            'services' => ['kaca_film'],
            'preferred_date' => now()->addDays(3)->toDateString(),
        ], $overrides);
    }

    public function test_store_manager_can_create_giveaway_booking(): void
    {
        $id = $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/bookings', $this->payload(['booking_category' => 'giveaway']))
            ->assertStatus(201)->json('data.id');

        $this->assertSame('giveaway', Booking::findOrFail($id)->booking_category);
    }

    public function test_sales_cannot_create_giveaway_booking(): void
    {
        $this->actingAs($this->staff('sales'), 'api')
            ->postJson('/api/staff/bookings', $this->payload(['booking_category' => 'giveaway']))
            ->assertStatus(403);

        $this->assertSame(0, Booking::count(), 'Tidak ada booking yang tersimpan.');
    }

    public function test_unknown_category_is_rejected_with_422(): void
    {
        $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/bookings', $this->payload(['booking_category' => 'gratis']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_category');

        $this->assertSame(0, Booking::count());
    }

    public function test_omitted_category_defaults_to_penjualan_for_any_role(): void
    {
        $id = $this->actingAs($this->staff('sales'), 'api')
            ->postJson('/api/staff/bookings', $this->payload())
            ->assertStatus(201)->json('data.id');

        $this->assertSame('penjualan', Booking::findOrFail($id)->booking_category);
    }

    public function test_explicit_penjualan_is_allowed_for_any_role(): void
    {
        $this->actingAs($this->staff('sales'), 'api')
            ->postJson('/api/staff/bookings', $this->payload(['booking_category' => 'penjualan']))
            ->assertStatus(201);
    }

    public function test_profile_exposes_can_set_booking_category(): void
    {
        $this->actingAs($this->staff('spv_finance'), 'api')->getJson('/api/staff/auth/me')
            ->assertOk()->assertJsonPath('user.can_set_booking_category', true);

        $this->actingAs($this->staff('sales'), 'api')->getJson('/api/staff/auth/me')
            ->assertOk()->assertJsonPath('user.can_set_booking_category', false);
    }

    public function test_booking_json_carries_category_and_label(): void
    {
        $manager = $this->staff('store_manager');
        $id = $this->actingAs($manager, 'api')
            ->postJson('/api/staff/bookings', $this->payload(['booking_category' => 'maintenance']))
            ->assertStatus(201)->json('data.id');

        $this->actingAs($manager, 'api')->getJson("/api/staff/bookings/{$id}")
            ->assertOk()
            ->assertJsonPath('data.booking_category', 'maintenance')
            ->assertJsonPath('data.booking_category_label', 'Maintenance');

        $this->actingAs($manager, 'api')->getJson('/api/staff/bookings')
            ->assertOk()
            ->assertJsonPath('data.0.booking_category_label', 'Maintenance');
    }
}
