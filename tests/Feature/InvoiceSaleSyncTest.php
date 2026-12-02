<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSaleLine;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\PartnerPointTransaction;
use App\Models\Store;
use App\Models\Voucher;
use App\Models\VoucherClaim;
use App\Services\InvoiceSaleSync;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Sinkronisasi invoice ke penjualan booking saat booking selesai (Fase 3, rancangan docs/superpowers/specs/2026-11-29-invoice-sale-sync-design.md):
 * nilai transaksi, uang diterima, rincian per layanan, voucher, dan poin referral berasal dari invoice. Booking belum selesai, booking lama, dan nilai
 * dari Catat Penjualan lama tidak berubah.
 */
class InvoiceSaleSyncTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        // Produksi memakai Accurate 5: modul Keuangan mati, jadi tidak ada jurnal yang dibuat di jalur ini.
        config(['features.finance' => false]);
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

    /** Invoice terbit berharga Rp5.000.000 untuk booking, dengan baris PPF. */
    private function issued(Booking $booking, array $data = [], float $price = 5000000): Invoice
    {
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, $data, [['name' => 'PPF Full Body', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => $price, 'discount_percent' => 10]]);

        return $service->issue($invoice->fresh());
    }

    private function claim(array $overrides = []): VoucherClaim
    {
        $voucher = Voucher::create(['name' => 'Diskon 100rb', 'discount_amount' => 100000, 'total_stock' => 10, 'claimed_count' => 1, 'is_active' => true]);

        return VoucherClaim::create(array_merge(['voucher_id' => $voucher->id, 'customer_id' => $this->customer->id, 'code' => strtoupper(uniqid()), 'status' => 'active'], $overrides));
    }

    private function complete(Booking $booking): Booking
    {
        $booking->update(['status' => 'completed']);

        return $booking->fresh();
    }

    public function test_completing_copies_the_invoice_value_payments_and_lines_to_the_booking(): void
    {
        $booking = $this->booking();
        $invoice = $this->issued($booking);
        app(InvoiceService::class)->addPayment($invoice, 'dp', 'transfer', 1000000);
        app(InvoiceService::class)->addPayment($invoice->fresh(), 'settlement', 'tunai', 500000);

        $done = $this->complete($booking);

        $this->assertEquals(4500000.0, (float) $done->transaction_amount, 'Total tagihan = Rp5.000.000 dikurangi diskon baris 10%.');
        $this->assertEquals(1500000.0, (float) $done->amount_received);
        $this->assertSame('transfer', $done->payment_method, 'Metode dengan nominal terbesar.');
        $this->assertSame($invoice->id, (int) $done->sale_invoice_id);
        $this->assertNotNull($done->sale_date);

        $line = BookingSaleLine::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('ppf', $line->service_type);
        $this->assertEquals(500000.0, (float) $line->discount_amount, 'Diskon 10% menjadi rupiah.');
        $this->assertEquals(4500000.0, (float) $line->line_total);
    }

    public function test_nothing_is_copied_before_the_booking_is_completed(): void
    {
        $booking = $this->booking();
        $this->issued($booking);

        $this->assertNull($booking->fresh()->transaction_amount);
        $this->assertNull($booking->fresh()->sale_date);
    }

    public function test_cancelling_the_booking_voids_its_invoice_and_marks_payments_as_returned(): void
    {
        $booking = $this->booking();
        $invoice = $this->issued($booking);
        app(InvoiceService::class)->addPayment($invoice, 'dp', 'transfer', 1000000, null, 'DP awal');

        $booking->cancelWith('staff', null, 'Pelanggan batal');

        $this->assertSame('void', $invoice->fresh()->status);
        $payment = $invoice->payments()->firstOrFail();
        $this->assertStringContainsString('DP awal', $payment->notes);
        $this->assertStringContainsString('Dikembalikan ke pelanggan karena booking dibatalkan', $payment->notes);
    }

    public function test_cancelling_a_booking_with_only_a_draft_invoice_voids_the_draft_and_is_safe_to_repeat(): void
    {
        $booking = $this->booking();
        $draft = app(InvoiceService::class)->createDraftForBooking($booking);

        $booking->cancelWith('staff', null, null);

        $this->assertSame('void', $draft->fresh()->status);
        $this->assertSame(0, app(InvoiceService::class)->voidForCancelledBooking($booking->id), 'Invoice yang sudah Void dilewati.');
    }

    public function test_cancelling_a_booking_without_an_invoice_does_nothing_and_still_cancels(): void
    {
        $booking = $this->booking();

        $booking->cancelWith('staff', null, null);

        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_a_booking_without_a_published_invoice_is_left_alone(): void
    {
        $booking = $this->booking();
        app(InvoiceService::class)->createDraftForBooking($booking);

        $this->assertNull($this->complete($booking)->transaction_amount, 'Draf belum menjadi penjualan.');
    }

    public function test_a_sale_entered_through_the_old_catat_penjualan_is_not_overwritten(): void
    {
        $booking = $this->booking();
        $booking->update(['transaction_amount' => 3000000]);
        $this->issued($booking);

        $done = $this->complete($booking);

        $this->assertEquals(3000000.0, (float) $done->transaction_amount);
        $this->assertNull($done->sale_invoice_id);
    }

    public function test_the_voucher_reduces_the_invoice_total_but_is_only_used_when_the_booking_completes_and_only_once(): void
    {
        $claim = $this->claim();
        $booking = $this->booking();
        $invoice = $this->issued($booking, ['voucher_claim_id' => $claim->id]);

        $this->assertEquals(4400000.0, (float) $invoice->fresh()->total, 'Rp4.500.000 dikurangi voucher Rp100.000.');
        $this->assertSame('active', $claim->fresh()->status, 'Voucher belum terpakai sebelum selesai.');

        $done = $this->complete($booking);

        $this->assertSame('used', $claim->fresh()->status);
        $this->assertSame($booking->id, (int) $claim->fresh()->booking_id);
        $this->assertEquals(100000.0, (float) $done->voucher_discount);

        // Salin ulang tidak memakainya lagi dan tidak gagal.
        app(InvoiceService::class)->addPayment($invoice->fresh(), 'settlement', 'tunai', 100000);
        $this->assertSame('used', $claim->fresh()->status);
        $this->assertEquals(100000.0, (float) $booking->fresh()->amount_received);
    }

    public function test_a_voucher_of_another_customer_or_already_used_cannot_be_picked_on_the_invoice(): void
    {
        $other = Customer::create(['name' => 'Lain', 'phone_number' => '0813' . random_int(1000000, 9999999)]);
        $foreign = $this->claim(['customer_id' => $other->id]);
        $used = $this->claim(['status' => 'used']);
        $booking = $this->booking();
        $invoice = app(InvoiceService::class)->createDraftForBooking($booking);
        $items = [['name' => 'PPF', 'quantity' => 1, 'unit' => 'Unit', 'price' => 1000000, 'discount_percent' => 0]];

        foreach ([$foreign, $used] as $claim) {
            try {
                app(InvoiceService::class)->update($invoice->fresh(), ['voucher_claim_id' => $claim->id], $items);
                $this->fail('Voucher tidak valid seharusnya ditolak.');
            } catch (RuntimeException) {
                $this->assertEquals(0.0, (float) $invoice->fresh()->voucher_discount);
            }
        }
    }

    public function test_a_voucher_taken_by_another_booking_meanwhile_becomes_a_message_and_never_blocks_completion(): void
    {
        $claim = $this->claim();
        $booking = $this->booking();
        $this->issued($booking, ['voucher_claim_id' => $claim->id]);
        $claim->update(['status' => 'used', 'booking_id' => $this->booking()->id]);

        $done = $this->complete($booking);

        $this->assertSame('completed', $done->status);
        $this->assertNull($done->voucher_claim_id);
        $this->assertGreaterThan(0, (float) $done->transaction_amount, 'Nilai penjualan tetap tersalin.');
    }

    public function test_the_partner_gets_points_once_when_the_booking_completes(): void
    {
        $partner = Partner::createAccount(['business_name' => 'Mitra Bengkel', 'email' => 'mitra@example.com', 'password' => 'rahasia123']);
        $partner->update(['status' => 'active']);
        $booking = $this->booking();
        $invoice = $this->issued($booking, ['referral_code' => $partner->referral_code]);

        $this->assertSame(0, PartnerPointTransaction::count(), 'Belum ada poin sebelum selesai.');

        $this->complete($booking);
        $this->assertSame(1, PartnerPointTransaction::where('reference_type', 'booking')->where('reference_id', $booking->id)->count());

        app(InvoiceSaleSync::class)->sync($booking->fresh());
        $this->assertSame(1, PartnerPointTransaction::where('reference_type', 'booking')->where('reference_id', $booking->id)->count(), 'Tidak dobel.');
    }

    public function test_changing_the_invoice_after_completion_copies_it_again(): void
    {
        $booking = $this->booking();
        $invoice = $this->issued($booking);
        $this->complete($booking);

        app(InvoiceService::class)->update($invoice->fresh(), [], [['name' => 'PPF Full Body', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => 6000000, 'discount_percent' => 0]]);

        $this->assertEquals(6000000.0, (float) $booking->fresh()->transaction_amount);
        $this->assertEquals(6000000.0, (float) BookingSaleLine::where('booking_id', $booking->id)->sum('line_total'));
    }

    public function test_an_invoice_issued_after_the_booking_was_completed_is_copied_at_issue(): void
    {
        $booking = $this->booking();
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], [['name' => 'PPF', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => 2000000, 'discount_percent' => 0]]);

        $this->assertNull($this->complete($booking)->transaction_amount);

        $service->issue($invoice->fresh());

        $this->assertEquals(2000000.0, (float) $booking->fresh()->transaction_amount);
    }

    public function test_voiding_the_source_invoice_clears_the_sale_and_frees_the_voucher_but_keeps_the_points(): void
    {
        $partner = Partner::createAccount(['business_name' => 'Mitra Bengkel', 'email' => 'mitra2@example.com', 'password' => 'rahasia123']);
        $partner->update(['status' => 'active']);
        $claim = $this->claim();
        $booking = $this->booking();
        $invoice = $this->issued($booking, ['voucher_claim_id' => $claim->id, 'referral_code' => $partner->referral_code]);
        $this->complete($booking);

        app(InvoiceService::class)->void($invoice->fresh());

        $done = $booking->fresh();
        $this->assertNull($done->transaction_amount);
        $this->assertNull($done->sale_invoice_id);
        $this->assertNull($done->sale_date);
        $this->assertSame('active', $claim->fresh()->status);
        $this->assertSame(0, BookingSaleLine::where('booking_id', $booking->id)->count());
        $this->assertSame(1, PartnerPointTransaction::where('reference_id', $booking->id)->count(), 'Poin tidak dicabut otomatis.');
    }

    public function test_a_booking_with_several_services_needs_a_service_type_on_every_line_to_issue(): void
    {
        $booking = $this->booking(['product_detailing' => true]);
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], [['name' => 'PPF', 'quantity' => 1, 'unit' => 'Unit', 'price' => 1000000, 'discount_percent' => 0]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('jenis layanan');
        $service->issue($invoice->fresh());
    }

    public function test_the_draft_prefill_carries_the_service_type_of_each_line(): void
    {
        $invoice = app(InvoiceService::class)->createDraftForBooking($this->booking(['product_detailing' => true]));

        $this->assertEqualsCanonicalizing(['ppf', 'detailing'], $invoice->items->pluck('service_type')->all());
    }
}
