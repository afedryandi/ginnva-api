<?php

namespace Tests\Feature;

use App\Filament\Pages\ExitPermitVerification;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleExitPermit;
use App\Services\VehicleExitPermitService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Menu panel untuk memverifikasi kode surat izin keluar (2026-12-29); aturannya sama dengan aplikasi karyawan. */
class ExitPermitVerificationPageTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    private function user(string $role, array $menu = ['BookingResource'], ?Store $store = null): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::create(['name' => ucfirst($role), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id, 'menu_access' => $menu, 'join_date' => '2025-01-01', 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array{permit: VehicleExitPermit, code: string} */
    private function permit(?Store $store = null): array
    {
        $store ??= $this->store;
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $booking = Booking::create(['booking_number' => 'BKG-IZ-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $store->id, 'service_type' => 'PPF', 'product_ppf' => true, 'preferred_date' => now()->toDateString(), 'status' => 'completed', 'vehicle_plate' => 'B ' . random_int(1000, 9999) . ' AZL']);

        return app(VehicleExitPermitService::class)->issue($booking, $this->user('admin', ['BookingResource'], $store), 'Budi', 'owner');
    }

    public function test_only_accounts_that_may_verify_can_open_it(): void
    {
        $this->actingAs($this->user('admin'), 'web');
        $this->assertFalse(ExitPermitVerification::canAccess());

        $this->actingAs($this->user('store_manager', ['BookingResource', 'VehicleExitPermitVerify']), 'web');
        $this->assertTrue(ExitPermitVerification::canAccess());
    }

    public function test_a_guard_sees_only_their_stores_permits_and_the_right_code_lets_the_car_out(): void
    {
        $mine = $this->permit();
        $other = $this->permit(Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]));
        $guard = $this->user('store_manager', ['VehicleExitPermitVerify']);
        $this->actingAs($guard, 'web');

        Livewire::test(ExitPermitVerification::class)
            ->assertCanSeeTableRecords([$mine['permit']])
            ->assertCanNotSeeTableRecords([$other['permit']])
            ->callTableAction('verify', $mine['permit'], ['code' => $mine['code']])
            ->assertNotified('Kode cocok. Mobil boleh keluar.');

        $this->assertNotNull($mine['permit']->fresh()->used_at);
        $this->assertSame($guard->id, $mine['permit']->fresh()->used_by_user_id);
    }

    public function test_a_wrong_code_is_refused_and_counted(): void
    {
        $issued = $this->permit();
        $this->actingAs($this->user('store_manager', ['VehicleExitPermitVerify']), 'web');

        Livewire::test(ExitPermitVerification::class)
            ->callTableAction('verify', $issued['permit'], ['code' => $issued['code'] === '000000' ? '111111' : '000000'])
            ->assertNotified('Verifikasi ditolak');

        $this->assertNull($issued['permit']->fresh()->used_at);
        $this->assertSame(1, $issued['permit']->fresh()->failed_attempts);
    }
}
