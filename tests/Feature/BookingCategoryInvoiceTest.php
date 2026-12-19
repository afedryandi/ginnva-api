<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSaleLine;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\PartnerPointTransaction;
use App\Models\Store;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherClaim;
use App\Services\BookingCategoryService;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kategori booking (rancangan 2026-12-14), Task 5: invoice tetap terbit untuk Giveaway dan Maintenance, berharga Rp 0 dan berlabel FREE;
 * voucher dan poin referral tidak berlaku; invoice Penjualan Rp 0 tetap ditolak.
 */
class BookingCategoryInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false]);
        Role::findOrCreate('direksi', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
    }

    private function booking(array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $this->customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ], $overrides));
    }

    private function giveaway(array $overrides = []): Booking
    {
        return $this->booking(array_merge(['booking_category' => Booking::CATEGORY_GIVEAWAY], $overrides));
    }

    private function items(float $price = 0): array
    {
        return [['name' => 'PPF Full Body', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => $price, 'discount_percent' => 0]];
    }

    public function test_a_free_invoice_issues_with_a_zero_total(): void
    {
        $booking = $this->giveaway();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], $this->items(0));

        $issued = $service->issue($invoice->fresh());

        $this->assertEquals(0.0, (float) $issued->total);
        $this->assertSame('paid', $issued->status, 'Tidak ada tagihan: langsung lunas.');
        $this->assertNotNull($issued->issue_date);
    }

    public function test_a_penjualan_invoice_with_a_zero_total_is_still_rejected(): void
    {
        $booking = $this->booking();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Isi harga dulu: total invoice masih Rp 0.');
        $service->issue($invoice->fresh());
    }

    public function test_a_priced_invoice_cannot_be_issued_for_a_giveaway_booking(): void
    {
        $booking = $this->giveaway();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], $this->items(5000000));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('harus berharga Rp 0');
        $service->issue($invoice->fresh());
    }

    public function test_the_invoice_pdf_shows_the_free_label_only_for_non_penjualan(): void
    {
        $service = app(InvoiceService::class);

        $freeInvoice = $service->createDraftForBooking($this->giveaway());
        $saleInvoice = $service->createDraftForBooking($this->booking());

        $this->assertStringContainsString('FREE', view('pdf.invoice', ['invoice' => $freeInvoice->fresh()])->render());
        $this->assertStringNotContainsString('FREE', view('pdf.invoice', ['invoice' => $saleInvoice->fresh()])->render());
    }

    public function test_sale_sync_skips_voucher_referral_points_and_sale_lines_for_a_giveaway(): void
    {
        $partner = Partner::createAccount(['business_name' => 'Mitra Bengkel', 'email' => 'mitra-cat@example.com', 'password' => 'rahasia123']);
        $partner->update(['status' => 'active']);
        $voucher = Voucher::create(['name' => 'Diskon 100rb', 'discount_amount' => 100000, 'total_stock' => 10, 'claimed_count' => 1, 'is_active' => true]);
        $claim = VoucherClaim::create(['voucher_id' => $voucher->id, 'customer_id' => $this->customer->id, 'code' => strtoupper(uniqid()), 'status' => 'active']);

        $booking = $this->giveaway();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, ['referral_code' => $partner->referral_code, 'voucher_claim_id' => $claim->id], $this->items(0));
        $service->issue($invoice->fresh());

        $booking->update(['status' => 'completed']);
        $done = $booking->fresh();

        $this->assertSame(0, PartnerPointTransaction::count(), 'Tidak ada poin partner.');
        $this->assertSame('active', $claim->fresh()->status, 'Voucher tidak terpakai.');
        $this->assertNull($done->voucher_claim_id);
        $this->assertSame(0, BookingSaleLine::where('booking_id', $booking->id)->count(), 'Tidak ada baris penjualan.');
        $this->assertEquals(0.0, (float) $done->transaction_amount);
    }

    public function test_changing_to_giveaway_is_blocked_when_an_issued_invoice_carries_a_price(): void
    {
        $direksi = User::create(['name' => 'Direksi', 'email' => 'direksi-cat@test.local', 'password' => 'x', 'is_active' => true]);
        $direksi->assignRole('direksi');
        $booking = $this->booking();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], $this->items(5000000));
        $service->issue($invoice->fresh());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sudah terbit dengan harga');
        app(BookingCategoryService::class)->change($booking, Booking::CATEGORY_GIVEAWAY, $direksi);
    }
}
