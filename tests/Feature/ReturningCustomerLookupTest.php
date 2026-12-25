<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\CustomerResource\RelationManagers\VehiclesRelationManager;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Support\ReturningCustomerLookup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Pelanggan lama dicari dari riwayat booking, SPK, dan Kendaraan Saya; satu baris per mobil. */
class ReturningCustomerLookupTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Store $other;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.booking_required_for_spk_memo' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->other = Store::create(['city' => 'Bogor', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
    }

    private function booking(array $data): Booking
    {
        return Booking::withoutGlobalScopes()->forceCreate(array_merge([
            'booking_number' => 'BK-' . uniqid(), 'store_id' => $this->store->id, 'source' => 'walk_in', 'status' => 'completed',
            'customer_name' => 'Budi', 'phone_number' => '081234567890', 'preferred_date' => now()->toDateString(), 'service_type' => 'ppf',
        ], $data));
    }

    public function test_one_row_per_car_with_the_latest_details_and_gaps_filled_from_older_ones(): void
    {
        $this->booking(['vehicle_plate' => 'B 1234 ABC', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_color' => 'Hitam', 'created_at' => now()->subYear()]);
        $this->booking(['phone_number' => '+62 812-3456-7890', 'vehicle_plate' => 'B1234ABC', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_size' => 'L']);
        Spk::withoutGlobalScopes()->forceCreate(['spk_number' => 'SPK-1', 'store_id' => $this->store->id, 'customer_name' => 'Budi', 'phone_number' => '081234567890', 'vehicle_plate' => 'B 5678 DE', 'vehicle_brand' => 'BYD', 'vehicle_model' => 'Seal', 'vehicle_type' => 'sedan', 'vehicle_year' => '2025']);

        $rows = collect(ReturningCustomerLookup::search('0812 3456', null))->keyBy('vehicle_plate');

        $this->assertCount(2, $rows);
        $fortuner = $rows->first(fn ($r) => $r['vehicle_model'] === 'Fortuner');
        $this->assertSame(['Budi', 'L', 'Hitam'], [$fortuner['customer_name'], $fortuner['vehicle_size'], $fortuner['vehicle_color']]);
        $this->assertEquals(2025, $rows->first(fn ($r) => $r['vehicle_model'] === 'Seal')['vehicle_year']);
        $this->assertCount(1, ReturningCustomerLookup::search('b1234abc', null), 'Cari plat tanpa spasi.');
        $this->assertSame([], ReturningCustomerLookup::search('b', null), 'Kata terlalu pendek.');
    }

    public function test_app_vehicles_are_included_deleted_accounts_and_other_stores_are_not(): void
    {
        $customer = Customer::create(['name' => 'Sari', 'email' => 'sari@test.local', 'password' => 'x', 'phone_number' => '081300000001']);
        $customer->vehicles()->create(['brand' => 'Honda', 'model' => 'HRV', 'plate' => 'D 1 AA', 'plate_normalized' => 'D1AA']);
        $gone = Customer::create(['name' => 'Sari Lama', 'email' => 'lama@test.local', 'password' => 'x']);
        $this->booking(['customer_id' => $gone->id, 'customer_name' => 'Sari Lama', 'vehicle_plate' => 'D 2 BB']);
        $gone->delete();
        $this->booking(['store_id' => $this->other->id, 'customer_name' => 'Sari Bogor', 'vehicle_plate' => 'F 3 CC']);

        $this->assertSame(['D 1 AA'], array_column(ReturningCustomerLookup::search('sari', $this->store->id), 'vehicle_plate'));
        $this->assertCount(2, ReturningCustomerLookup::search('sari', null));
    }

    public function test_choosing_a_result_fills_the_booking_form(): void
    {
        $this->booking(['vehicle_plate' => 'B 1234 ABC', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_size' => 'L']);
        $key = ReturningCustomerLookup::search('budi', null)[0]['key'];

        Livewire::test(CreateBooking::class)
            ->fillForm(['source' => 'walk_in'])
            ->set('data.returning_customer', $key)
            ->assertFormSet(['customer_name' => 'Budi', 'phone_number' => '081234567890', 'vehicle_plate' => 'B 1234 ABC', 'vehicle_brand' => 'Toyota', 'vehicle_size' => 'L']);
    }

    public function test_the_customer_page_lists_saved_vehicles(): void
    {
        $customer = Customer::create(['name' => 'Sari', 'email' => 'sari@test.local', 'password' => 'x']);
        $vehicle = $customer->vehicles()->create(['brand' => 'Honda', 'model' => 'HRV', 'plate' => 'D 1 AA', 'plate_normalized' => 'D1AA']);

        Livewire::test(VehiclesRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => \App\Filament\Resources\CustomerResource\Pages\ViewCustomer::class])
            ->assertCanSeeTableRecords([$vehicle]);
    }
}
