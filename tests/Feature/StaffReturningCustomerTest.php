<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Form Buat Booking di aplikasi karyawan bisa mencari pelanggan lama, sama dengan panel (2026-12-29). */
class StaffReturningCustomerTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Store $other;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('admin', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->other = Store::create(['city' => 'Bogor', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);

        foreach ([[$this->store, 'B 1234 ABC', 'Budi'], [$this->other, 'F 9 ZZ', 'Budi Bogor']] as [$store, $plate, $name]) {
            Booking::withoutGlobalScopes()->forceCreate([
                'booking_number' => 'BK-' . uniqid(), 'store_id' => $store->id, 'source' => 'walk_in', 'status' => 'completed', 'service_type' => 'ppf',
                'customer_name' => $name, 'phone_number' => '081234567890', 'preferred_date' => now()->toDateString(),
                'vehicle_plate' => $plate, 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_size' => 'L',
            ]);
        }
    }

    private function staff(string $role, ?array $menus): User
    {
        $user = User::create(['name' => $role, 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => $menus, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_staff_who_can_create_bookings_find_previous_customers_of_their_own_store(): void
    {
        $response = $this->actingAs($this->staff('admin', ['BookingResource']), 'api')->getJson('/api/staff/bookings/returning-customers?q=budi')->assertOk();

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.vehicle_plate', 'B 1234 ABC');
        $response->assertJsonPath('data.0.customer_name', 'Budi');
        $response->assertJsonPath('data.0.vehicle_size', 'L');
        $this->assertStringContainsString('Toyota Fortuner', $response->json('data.0.label'));
    }

    public function test_installers_cannot_search_customers(): void
    {
        $this->actingAs($this->staff('installer', ['BookingResource']), 'api')->getJson('/api/staff/bookings/returning-customers?q=budi')->assertForbidden();
    }

    public function test_a_short_term_returns_nothing(): void
    {
        $this->actingAs($this->staff('admin', ['BookingResource']), 'api')->getJson('/api/staff/bookings/returning-customers?q=bu')->assertOk()->assertJsonCount(0, 'data');
    }
}
