<?php

namespace Tests\Feature;

use App\Filament\Pages\SalesDashboard;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Partner;
use App\Models\PartnerPointTransaction;
use App\Models\PointTransaction;
use App\Models\Store;
use App\Models\Technician;
use App\Models\User;
use App\Services\ReferralPointService;
use App\Services\SalesKpiService;
use App\Services\SalesSnapshotService;
use Illuminate\Support\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14), Task 6: Giveaway dan Maintenance yang sudah selesai (sale_date terisi, bahkan bila nominalnya ada) tidak
 * masuk laporan penjualan, KPI, komisi, atau poin; Penjualan tetap masuk.
 */
class BookingCategoryReportExclusionTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $customer;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false]);
        $this->day = now()->toDateString();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
    }

    /** Booking selesai dan sudah diproses penjualannya, berkategori sesuai pesanan, bernilai Rp 1.000.000. */
    private function sold(string $category, array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $this->customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => $this->day,
            'status' => 'completed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
            'booking_category' => $category, 'transaction_amount' => 1000000, 'sale_date' => $this->day,
        ], $overrides));
    }

    public function test_sold_scopes_exclude_non_penjualan(): void
    {
        $sale = $this->sold(Booking::CATEGORY_PENJUALAN);
        $giveaway = $this->sold(Booking::CATEGORY_GIVEAWAY);
        $maintenance = $this->sold(Booking::CATEGORY_MAINTENANCE);
        $tomorrow = now()->addDay()->toDateString();

        foreach ([
            'sold' => Booking::withoutGlobalScopes()->sold(),
            'soldBetween' => Booking::withoutGlobalScopes()->soldBetween($this->day, $this->day),
            'soldBefore' => Booking::withoutGlobalScopes()->soldBefore($tomorrow),
        ] as $name => $query) {
            $ids = $query->pluck('id')->all();
            $this->assertContains($sale->id, $ids, $name);
            $this->assertNotContains($giveaway->id, $ids, $name);
            $this->assertNotContains($maintenance->id, $ids, $name);
        }
    }

    public function test_sales_snapshot_and_kpi_ignore_non_penjualan(): void
    {
        $this->sold(Booking::CATEGORY_PENJUALAN);
        $this->sold(Booking::CATEGORY_GIVEAWAY);
        $this->sold(Booking::CATEGORY_MAINTENANCE);
        $start = Carbon::parse($this->day)->startOfDay();
        $end = Carbon::parse($this->day)->endOfDay();

        $snapshot = app(SalesSnapshotService::class)->summarize($start, $end, null);
        $kpi = app(SalesKpiService::class)->kpis($start, $end, null);

        $this->assertSame(1, $snapshot['count']);
        $this->assertEquals(1000000.0, (float) $snapshot['revenue']);
        $this->assertSame(1, $kpi['count']);
        $this->assertEquals(1000000.0, (float) $kpi['revenue']);
    }

    public function test_the_unprocessed_sales_backlog_ignores_non_penjualan(): void
    {
        $this->sold(Booking::CATEGORY_PENJUALAN, ['sale_date' => null]);
        $this->sold(Booking::CATEGORY_GIVEAWAY, ['sale_date' => null]);

        $this->assertSame(1, app(SalesSnapshotService::class)->pendingCount(null));
    }

    public function test_commission_for_a_non_penjualan_booking_is_null(): void
    {
        $technician = Technician::create(['store_id' => $this->store->id, 'name' => 'Andi', 'commission_amount' => 150000, 'status' => 'active']);

        $this->assertEquals(150000.0, $technician->commissionForBooking($this->sold(Booking::CATEGORY_PENJUALAN)));
        $this->assertNull($technician->commissionForBooking($this->sold(Booking::CATEGORY_GIVEAWAY)));
        $this->assertNull($technician->commissionForBooking($this->sold(Booking::CATEGORY_MAINTENANCE)));
    }

    public function test_no_referral_points_for_a_non_penjualan_booking(): void
    {
        $partner = Partner::createAccount(['business_name' => 'Mitra Bengkel', 'email' => 'mitra-ex@example.com', 'password' => 'rahasia123']);
        $partner->update(['status' => 'active']);
        $friend = Customer::create(['name' => 'Pengajak', 'phone_number' => '0813' . random_int(1000000, 9999999)]);
        $this->customer->update(['referred_by_customer_id' => $friend->id]);
        $booking = $this->sold(Booking::CATEGORY_MAINTENANCE, ['referral_code' => $partner->referral_code]);

        $this->assertNull(app(ReferralPointService::class)->awardForBooking($booking));
        $this->assertNull(app(ReferralPointService::class)->awardForCustomerReferral($booking));
        $this->assertSame(0, PartnerPointTransaction::count());
        $this->assertSame(0, PointTransaction::count());
    }

    public function test_the_technician_ranking_on_the_dashboard_ignores_non_penjualan(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::create(['name' => 'Admin', 'email' => 'admin-rank@test.local', 'password' => 'x', 'is_active' => true]);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');

        $installer = User::create(['name' => 'Andi', 'email' => 'andi-rank@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        Technician::create(['store_id' => $this->store->id, 'user_id' => $installer->id, 'name' => 'Andi', 'status' => 'active']);
        foreach ([Booking::CATEGORY_PENJUALAN, Booking::CATEGORY_GIVEAWAY, Booking::CATEGORY_MAINTENANCE] as $category) {
            $this->sold($category)->installers()->attach($installer->id);
        }

        $ranking = Livewire::test(SalesDashboard::class)->instance()->getTechnicianRanking();

        $this->assertCount(1, $ranking);
        $this->assertSame(1, $ranking[0]['jobCount']);
        $this->assertEquals(1000000.0, $ranking[0]['salesTotal']);
    }
}
