<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Detail booking di aplikasi karyawan menampilkan pelanggan yang diisi manual, tanpa harus punya akun (2026-12-29). */
class StaffBookingManualCustomerTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('admin', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function booking(array $data = []): Booking
    {
        return Booking::withoutGlobalScopes()->forceCreate(array_merge([
            'booking_number' => 'BK-' . uniqid(), 'store_id' => $this->store->id, 'source' => 'walk_in', 'status' => 'confirmed', 'service_type' => 'ppf',
            'customer_name' => 'Roy', 'phone_number' => '0811997296', 'preferred_date' => now()->toDateString(),
        ], $data));
    }

    private function staff(string $role): User
    {
        $user = User::create(['name' => $role, 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => ['BookingResource'], 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    public function test_a_booking_without_an_account_shows_the_manually_entered_customer(): void
    {
        $booking = $this->booking();

        $this->actingAs($this->staff('admin'), 'api')->getJson("/api/staff/bookings/{$booking->id}")->assertOk()
            ->assertJsonPath('data.customer.name', 'Roy')
            ->assertJsonPath('data.customer.phone_number', '0811997296');
    }

    public function test_installers_see_the_name_but_not_the_phone_number(): void
    {
        $installer = $this->staff('installer');
        $booking = $this->booking();
        $booking->installers()->attach($installer->id);

        $response = $this->actingAs($installer, 'api')->getJson("/api/staff/bookings/{$booking->id}")->assertOk()->assertJsonPath('data.customer.name', 'Roy');

        $this->assertArrayNotHasKey('phone_number', $response->json('data.customer'));
    }

    public function test_a_deleted_account_is_not_replaced_by_the_stored_name(): void
    {
        $customer = Customer::create(['name' => 'Roy', 'email' => 'roy@test.local', 'password' => 'x']);
        $booking = $this->booking(['customer_id' => $customer->id]);
        $customer->delete();

        $this->actingAs($this->staff('admin'), 'api')->getJson("/api/staff/bookings/{$booking->id}")->assertOk()->assertJsonPath('data.customer', null);
    }
}
