<?php

namespace Tests\Feature;

use App\Filament\Pages\NonSalesMaterialUsageReport;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\ScrollCode;
use App\Models\ScrollCodeUsage;
use App\Models\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14), Task 7: laporan "Bahan Non-Penjualan" menjumlahkan nilai bahan Giveaway dan Maintenance per kategori dan toko
 * (nilai film dari BookingCogsService), mengabaikan Penjualan, menandai harga beli yang belum lengkap, dan mengikuti filter bulan.
 */
class NonSalesMaterialUsageReportTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;
    private Store $storeB;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false]);
        Role::findOrCreate('kasir', 'web');
        Role::findOrCreate('super_admin', 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->storeA = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->storeB = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
    }

    private function admin(): User
    {
        $user = User::create(['name' => 'Admin', 'email' => 'admin' . uniqid() . '@test.local', 'password' => 'x', 'is_active' => true]);
        $user->assignRole('super_admin');
        $this->actingAs($user, 'web');

        return $user;
    }

    /** Booking dengan pemakaian film $meters meter dari gulungan berbiaya Rp100.000 per meter (kecuali $cost null). */
    private function booking(string $category, Store $store, float $meters, ?float $cost = 1500000, ?string $date = null, string $status = 'completed'): Booking
    {
        $booking = Booking::create([
            'booking_number' => 'BKG-NS-' . uniqid(), 'customer_id' => $this->customer->id, 'store_id' => $store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => $date ?? now()->toDateString(),
            'status' => $status, 'booking_category' => $category,
        ]);
        $roll = ScrollCode::create(['code' => 'SC-NS-' . uniqid(), 'status' => 'allocated', 'total_length_meters' => 15, 'purchase_cost' => $cost]);
        ScrollCodeUsage::create(['scroll_code_id' => $roll->id, 'booking_id' => $booking->id, 'meters' => $meters]);

        return $booking;
    }

    /** @return array<string, array<string, mixed>> baris laporan dikunci "kategori|nama toko" */
    private function rows(array $state = []): array
    {
        $component = Livewire::test(NonSalesMaterialUsageReport::class);
        foreach ($state as $key => $value) {
            $component->set('data.' . $key, $value);
        }
        $page = $component->instance();

        return collect($page->getResult()['rows'])->keyBy(fn (array $r) => $r['category'] . '|' . $r['store_name'])->all();
    }

    public function test_the_report_sums_material_cost_per_category_and_store(): void
    {
        $this->admin();
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 2);
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 1);
        $this->booking(Booking::CATEGORY_MAINTENANCE, $this->storeB, 3);

        $rows = $this->rows();

        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows['giveaway|Toko A']['count']);
        $this->assertEquals(300000.0, $rows['giveaway|Toko A']['cost']);
        $this->assertSame(1, $rows['maintenance|Toko B']['count']);
        $this->assertEquals(300000.0, $rows['maintenance|Toko B']['cost']);
    }

    public function test_the_report_ignores_penjualan_and_cancelled_bookings(): void
    {
        $this->admin();
        $this->booking(Booking::CATEGORY_PENJUALAN, $this->storeA, 2);
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 5, 1500000, null, 'cancelled');
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 1);

        $rows = $this->rows();

        $this->assertCount(1, $rows);
        $this->assertEquals(100000.0, $rows['giveaway|Toko A']['cost']);
    }

    public function test_the_report_flags_missing_purchase_cost(): void
    {
        $this->admin();
        $this->booking(Booking::CATEGORY_MAINTENANCE, $this->storeA, 2, null);

        $rows = $this->rows();

        $this->assertTrue($rows['maintenance|Toko A']['has_missing_cost']);
        $this->assertEquals(0.0, $rows['maintenance|Toko A']['cost']);
    }

    public function test_the_report_respects_the_month_filter(): void
    {
        $this->admin();
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 1, 1500000, now()->toDateString());
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 4, 1500000, now()->subMonthsNoOverflow(2)->toDateString());

        $thisMonth = $this->rows();
        $this->assertEquals(100000.0, $thisMonth['giveaway|Toko A']['cost']);

        $twoMonthsAgo = $this->rows(['from' => now()->subMonthsNoOverflow(2)->startOfMonth()->toDateString(), 'to' => now()->subMonthsNoOverflow(2)->endOfMonth()->toDateString()]);
        $this->assertEquals(400000.0, $twoMonthsAgo['giveaway|Toko A']['cost']);
    }

    public function test_the_category_filter_narrows_the_rows(): void
    {
        $this->admin();
        $this->booking(Booking::CATEGORY_GIVEAWAY, $this->storeA, 1);
        $this->booking(Booking::CATEGORY_MAINTENANCE, $this->storeA, 1);

        $rows = $this->rows(['category' => 'maintenance']);

        $this->assertSame(['maintenance|Toko A'], array_keys($rows));
    }

    public function test_access_follows_the_explicit_menu_permission(): void
    {
        $with = User::create(['name' => 'A', 'email' => 'a' . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->storeA->id, 'menu_access' => ['NonSalesMaterialUsageReport'], 'is_active' => true]);
        $with->assignRole('kasir');
        $without = User::create(['name' => 'B', 'email' => 'b' . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->storeA->id, 'menu_access' => null, 'is_active' => true]);
        $without->assignRole('kasir');
        $full = $this->admin();

        $this->actingAs($with, 'web');
        $this->assertTrue(NonSalesMaterialUsageReport::canAccess());
        $this->actingAs($without, 'web');
        $this->assertFalse(NonSalesMaterialUsageReport::canAccess());
        $this->actingAs($full, 'web');
        $this->assertTrue(NonSalesMaterialUsageReport::canAccess());
    }
}
