<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Store;
use App\Models\User;
use App\Models\Warranty;
use App\Models\WarrantyMaintenanceSchedule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Booking Maintenance PPF (2026-12-18): kategori otomatis Maintenance (bukan penjualan, yang berbayar diubah ke Penjualan oleh yang berwenang),
 * dan staf bisa membuatkan booking-nya dari aplikasi (daftar jadwal tokonya + Buatkan Booking), dengan aturan yang sama dengan jalur pelanggan.
 */
class MaintenanceStaffBookingTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('admin', 'web');
        Carbon::setTestNow('2026-10-08 10:00:00');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $role, ?Store $store = null, ?array $menus = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id, 'menu_access' => $menus, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function schedule(?Store $store = null, string $date = '2026-10-20', string $status = 'pending'): WarrantyMaintenanceSchedule
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'email' => uniqid() . '@mail.test']);
        $warranty = Warranty::create([
            'warranty_code' => 'GNV-PPF-T' . strtoupper(substr(uniqid(), -6)), 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890', 'car_plate' => 'B 1234 XYZ', 'car_type' => 'Toyota Raize',
            'product_series' => 'Ginnva PPF Pro', 'product_category' => 'ppf', 'installation_date' => '2026-04-20', 'expiry_date' => '2031-04-20',
            'dealer_name' => 'Toko A', 'store_id' => ($store ?? $this->store)->id, 'customer_id' => $customer->id, 'status' => 'active', 'review_status' => 'approved',
            'maintenance_quota' => 3, 'maintenance_interval_months' => null,
        ]);

        return WarrantyMaintenanceSchedule::create(['warranty_id' => $warranty->id, 'sequence' => 1, 'scheduled_date' => $date, 'status' => $status]);
    }

    public function test_maintenance_bookings_get_the_maintenance_category_from_both_paths(): void
    {
        $viaCustomer = $this->schedule();
        $customerId = $viaCustomer->warranty->customer_id;
        $this->actingAs($viaCustomer->warranty->customer, 'customer')->postJson("/api/customer/maintenance-schedules/{$viaCustomer->id}/confirm")->assertCreated();

        $viaStaff = $this->schedule();
        $this->actingAs($this->staff('admin', null, ['BookingResource']), 'api')->postJson("/api/staff/maintenance-schedules/{$viaStaff->id}/book", ['preferred_date' => '2026-10-22'])->assertCreated();

        $this->assertSame(['maintenance', 'maintenance'], Booking::query()->orderBy('id')->pluck('booking_category')->all());
        $this->assertNotNull($customerId);
    }

    public function test_the_staff_lists_pending_schedules_of_their_own_store_only(): void
    {
        $other = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $mine = $this->schedule();
        $this->schedule($other);
        $this->schedule(null, '2026-10-21', 'confirmed');
        $manager = $this->staff('store_manager');

        $rows = $this->actingAs($manager, 'api')->getJson('/api/staff/maintenance-schedules')->assertOk()->json('data');

        $this->assertSame([$mine->id], collect($rows)->pluck('id')->all());
        $this->assertSame('Budi Santoso', $rows[0]['customer_name']);
        $this->assertSame('B 1234 XYZ', $rows[0]['car_plate']);
        $this->assertSame(1, $rows[0]['sequence']);
    }

    public function test_the_staff_books_for_the_customer_and_the_customer_is_notified(): void
    {
        $schedule = $this->schedule();
        $manager = $this->staff('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/maintenance-schedules/{$schedule->id}/book", ['preferred_date' => '2026-10-22'])
            ->assertCreated()->assertJsonPath('data.booking.booking_category', 'maintenance');

        $booking = Booking::firstOrFail();
        $this->assertSame(['Maintenance PPF', 'pending', 'whatsapp', $schedule->warranty_id, '2026-10-22'], [$booking->service_type, $booking->status, $booking->source, $booking->warranty_id, $booking->preferred_date->toDateString()]);
        $this->assertSame('confirmed', $schedule->fresh()->status);
        $this->assertSame('Booking Maintenance PPF Dibuat', CustomerNotification::where('customer_id', $booking->customer_id)->firstOrFail()->title);
    }

    public function test_the_same_rules_apply_and_other_stores_and_other_roles_are_refused(): void
    {
        $schedule = $this->schedule();
        $manager = $this->staff('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/maintenance-schedules/{$schedule->id}/book", ['preferred_date' => '2026-12-31'])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->actingAs($manager, 'api')->postJson("/api/staff/maintenance-schedules/{$schedule->id}/book", [])->assertStatus(422);
        $this->assertSame(0, Booking::count());

        $other = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->actingAs($this->staff('store_manager', $other), 'api')->postJson("/api/staff/maintenance-schedules/{$schedule->id}/book", ['preferred_date' => '2026-10-22'])->assertNotFound();

        $this->actingAs($this->staff('partner'), 'api')->postJson("/api/staff/maintenance-schedules/{$schedule->id}/book", ['preferred_date' => '2026-10-22'])->assertForbidden();
    }
}
