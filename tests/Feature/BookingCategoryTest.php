<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingCategoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14): Penjualan, Giveaway, Maintenance. Task 1: kolom, konstanta, izin peran.
 */
class BookingCategoryTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false]);
        foreach (['store_manager', 'spv_finance', 'admin', 'super_admin', 'direksi', 'sales', 'installer', 'installer_leader', 'staff', 'partner'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(array $extra = []): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed', 'current_stage' => 'qc', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ], $extra));
    }

    public function test_new_booking_defaults_to_penjualan(): void
    {
        $booking = $this->booking()->fresh();

        $this->assertSame('penjualan', $booking->booking_category);
        $this->assertTrue($booking->isPenjualan());
        $this->assertSame('Penjualan', $booking->categoryLabel());
    }

    public function test_scope_penjualan_excludes_other_categories(): void
    {
        $sale = $this->booking();
        $giveaway = $this->booking(['booking_category' => Booking::CATEGORY_GIVEAWAY]);
        $maintenance = $this->booking(['booking_category' => Booking::CATEGORY_MAINTENANCE]);

        $ids = Booking::withoutGlobalScopes()->penjualan()->pluck('id')->all();

        $this->assertContains($sale->id, $ids);
        $this->assertNotContains($giveaway->id, $ids);
        $this->assertNotContains($maintenance->id, $ids);
        $this->assertSame('Giveaway', $giveaway->categoryLabel());
        $this->assertSame('Maintenance', $maintenance->categoryLabel());
        $this->assertFalse($giveaway->isPenjualan());
    }

    public function test_can_set_booking_category_per_role(): void
    {
        foreach (['store_manager', 'spv_finance', 'admin', 'super_admin', 'direksi'] as $role) {
            $this->assertTrue($this->user($role)->canSetBookingCategory(), $role);
        }
        foreach (['sales', 'installer', 'installer_leader', 'staff', 'partner'] as $role) {
            $this->assertFalse($this->user($role)->canSetBookingCategory(), $role);
        }
    }

    private function change(Booking $booking, string $category, User $actor): Booking
    {
        return app(BookingCategoryService::class)->change($booking, $category, $actor);
    }

    public function test_unauthorized_role_cannot_change(): void
    {
        $booking = $this->booking();

        try {
            $this->change($booking, Booking::CATEGORY_GIVEAWAY, $this->user('sales'));
            $this->fail('Peran tanpa izin seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak bisa mengubah kategori', $e->getMessage());
        }

        $this->assertSame('penjualan', $booking->fresh()->booking_category);
    }

    public function test_invalid_category_rejected(): void
    {
        $booking = $this->booking();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Kategori booking tidak dikenal');
        $this->change($booking, 'gratis', $this->user('store_manager'));
    }

    public function test_allowed_role_can_change_and_change_is_logged(): void
    {
        $manager = $this->user('store_manager');
        $booking = $this->booking();

        $this->change($booking, Booking::CATEGORY_MAINTENANCE, $manager);

        $this->assertSame('maintenance', $booking->fresh()->booking_category);
        $log = Activity::query()->where('subject_type', Booking::class)->where('subject_id', $booking->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('maintenance', $log->properties['attributes']['booking_category'] ?? null);
    }

    public function test_change_blocked_when_invoice_has_payments(): void
    {
        $booking = $this->booking();
        $invoice = Invoice::create([
            'invoice_number' => 'INV-T-' . uniqid(), 'store_id' => $this->store->id, 'booking_id' => $booking->id,
            'customer_name' => 'Budi', 'issue_date' => now()->toDateString(), 'status' => 'unpaid', 'subtotal' => 1000000, 'total' => 1000000,
        ]);
        InvoicePayment::create(['invoice_id' => $invoice->id, 'type' => 'dp', 'method' => 'tunai', 'amount' => 500000, 'paid_at' => now()->toDateString()]);

        try {
            $this->change($booking, Booking::CATEGORY_GIVEAWAY, $this->user('store_manager'));
            $this->fail('Booking dengan pembayaran seharusnya tidak bisa diubah.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah punya pembayaran', $e->getMessage());
        }

        $this->assertSame('penjualan', $booking->fresh()->booking_category);
    }

    public function test_non_full_access_cannot_change_after_completed(): void
    {
        $booking = $this->booking(['status' => 'completed']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('hanya bisa diubah akses penuh');
        $this->change($booking, Booking::CATEGORY_GIVEAWAY, $this->user('store_manager'));
    }

    public function test_full_access_can_change_after_completed(): void
    {
        $booking = $this->booking(['status' => 'completed']);

        $this->change($booking, Booking::CATEGORY_GIVEAWAY, $this->user('direksi'));

        $this->assertSame('giveaway', $booking->fresh()->booking_category);
    }
}
