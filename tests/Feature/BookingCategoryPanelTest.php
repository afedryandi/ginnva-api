<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14), Task 4: pilihan, kolom, dan filter di panel; aturan perubahan lewat BookingCategoryService.
 */
class BookingCategoryPanelTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChartOfAccountSeeder::class);
        Http::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach (['store_manager', 'sales'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko Test', 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        $user->assignRole($role);
        $this->actingAs($user, 'web');

        return $user;
    }

    private function booking(array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'booking_number' => 'BKG-CAT-' . uniqid(),
            'customer_id' => $this->customer->id,
            'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)',
            'product_ppf' => true,
            'preferred_date' => now()->addDays(4)->toDateString(),
            'status' => 'pending',
        ], $overrides));
    }

    public function test_super_admin_changes_the_category_in_the_edit_form(): void
    {
        $this->actingAsRole('super_admin');
        $booking = $this->booking();

        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->fillForm(['booking_category' => 'giveaway'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('giveaway', $booking->fresh()->booking_category);
    }

    public function test_store_manager_can_change_the_category_after_the_booking_is_confirmed(): void
    {
        $this->actingAsRole('store_manager');
        $booking = $this->booking(['status' => 'confirmed']);

        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->assertFormFieldIsEnabled('booking_category')
            ->fillForm(['booking_category' => 'maintenance'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('maintenance', $booking->fresh()->booking_category);
    }

    public function test_category_select_is_hidden_for_roles_without_permission(): void
    {
        $this->actingAsRole('sales');
        $booking = $this->booking();

        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->assertFormFieldIsHidden('booking_category');
    }

    public function test_a_forged_category_from_an_unauthorized_role_is_not_saved(): void
    {
        $this->actingAsRole('sales');
        $booking = $this->booking();

        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->set('data.booking_category', 'giveaway')
            ->call('save');

        $this->assertSame('penjualan', $booking->fresh()->booking_category);
    }

    public function test_the_category_filter_lists_only_the_selected_category(): void
    {
        $this->actingAsRole('super_admin');
        $sale = $this->booking();
        $giveaway = $this->booking(['booking_category' => Booking::CATEGORY_GIVEAWAY]);

        Livewire::test(ListBookings::class)
            ->filterTable('booking_category', 'giveaway')
            ->assertCanSeeTableRecords([$giveaway])
            ->assertCanNotSeeTableRecords([$sale]);
    }

    public function test_the_category_column_shows_the_label(): void
    {
        $this->actingAsRole('super_admin');
        $maintenance = $this->booking(['booking_category' => Booking::CATEGORY_MAINTENANCE]);

        Livewire::test(ListBookings::class)
            ->assertTableColumnFormattedStateSet('booking_category', 'Maintenance', record: $maintenance);
    }
}
