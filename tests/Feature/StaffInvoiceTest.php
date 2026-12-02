<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Filament\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Store;
use App\Models\User;
use App\Services\InvoiceService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 3 rombakan alur (2026-11-28): invoice dikelola di PANEL ADMIN oleh spv finance dan akses penuh (keputusan pemilik; harga dihitung di Accurate 5
 * dan diisi manual). Draf otomatis saat booking dikonfirmasi, pembayaran sebagai baris (Uang Muka dan Pelunasan), terbitkan, dan piutang. Aplikasi staf
 * hanya membaca status invoice sebuah booking.
 */
class StaffInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['spv_finance', 'store_manager', 'direksi', 'super_admin', 'installer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(string $status = 'pending'): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => $status, 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ]);
    }

    /** Draf dengan satu baris berharga, siap diterbitkan. */
    private function pricedDraft(float $price = 5000000): Invoice
    {
        $invoice = app(InvoiceService::class)->createDraftForBooking($this->booking('confirmed'));
        $this->assertNotNull($invoice);
        app(InvoiceService::class)->update($invoice, [], [['name' => 'PPF Full Body', 'quantity' => 1, 'unit' => 'Unit', 'price' => $price, 'discount_percent' => 0]]);

        return $invoice->fresh();
    }

    public function test_confirming_a_booking_creates_one_draft_invoice_only_when_the_switch_is_on(): void
    {
        config(['features.invoice_auto_draft' => false]);
        $off = $this->booking();
        $off->update(['status' => 'confirmed']);
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('booking_id', $off->id)->count());

        config(['features.invoice_auto_draft' => true]);
        $on = $this->booking();
        $on->update(['status' => 'confirmed']);
        $invoices = Invoice::withoutGlobalScopes()->where('booking_id', $on->id)->get();

        $this->assertCount(1, $invoices);
        $this->assertSame('draft', $invoices->first()->status);
        $this->assertSame('Budi Santoso', $invoices->first()->customer_name);
        $this->assertNull(app(InvoiceService::class)->createDraftForBooking($on->fresh()), 'Sudah ada invoice aktif: tidak dibuat lagi.');
    }

    public function test_an_invoice_cannot_be_issued_with_zero_total_then_issues_once_priced(): void
    {
        $service = app(InvoiceService::class);
        $empty = $service->createDraftForBooking($this->booking('confirmed'));

        try {
            $service->issue($empty);
            $this->fail('Invoice tanpa harga seharusnya tidak bisa diterbitkan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rp 0', $e->getMessage());
        }

        $priced = $this->pricedDraft();
        $this->assertSame('unpaid', $service->issue($priced)->status);

        $this->expectException(RuntimeException::class);
        $service->issue($priced->fresh());
    }

    public function test_down_payment_and_settlement_are_payment_rows_and_the_invoice_becomes_paid_at_zero_remaining(): void
    {
        $service = app(InvoiceService::class);
        $invoice = $service->issue($this->pricedDraft());

        $service->addPayment($invoice, 'dp', 'transfer', 1000000, null, 'Uang muka', $this->user('spv_finance')->id);
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertEquals(4000000.0, $invoice->fresh()->remainingAmount());

        try {
            $service->addPayment($invoice->fresh(), 'settlement', 'tunai', 4000001);
            $this->fail('Melebihi sisa tagihan seharusnya ditolak.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('melebihi sisa', $e->getMessage());
        }

        $service->addPayment($invoice->fresh(), 'settlement', 'tunai', 4000000);
        $fresh = Invoice::withoutGlobalScopes()->find($invoice->id);

        $this->assertSame('paid', $fresh->status);
        $this->assertSame(2, $fresh->payments()->count());
        $this->assertEquals(5000000.0, (float) $fresh->amount_paid);

        $this->expectException(RuntimeException::class);
        $service->addPayment($fresh, 'settlement', 'tunai', 1);
    }

    public function test_payment_type_method_and_amount_are_validated(): void
    {
        $service = app(InvoiceService::class);
        $invoice = $service->issue($this->pricedDraft());

        foreach ([['lainnya', 'tunai', 1000], ['dp', 'bitcoin', 1000], ['dp', 'tunai', 0]] as [$type, $method, $amount]) {
            try {
                $service->addPayment($invoice->fresh(), $type, $method, $amount);
                $this->fail("Seharusnya ditolak: {$type} {$method} {$amount}");
            } catch (RuntimeException) {
                $this->assertSame(0, $invoice->fresh()->payments()->count());
            }
        }
    }

    public function test_the_panel_issues_a_draft_records_payments_and_lists_the_receivable_tab(): void
    {
        $admin = $this->user('super_admin');
        $this->actingAs($admin, 'web');
        $invoice = $this->pricedDraft();

        Livewire::test(ListInvoices::class)->callTableAction('issue', $invoice);
        $this->assertSame('unpaid', $invoice->fresh()->status);

        Livewire::test(ListInvoices::class)->callTableAction('record_payment', $invoice, data: ['type' => 'dp', 'method' => 'qris', 'amount' => 1500000, 'paid_at' => now()->toDateString()]);
        $this->assertEquals(1500000.0, (float) $invoice->fresh()->amount_paid);
        $this->assertSame('qris', $invoice->fresh()->payments()->first()->method);

        Livewire::test(ListInvoices::class)->set('activeTab', 'piutang')->assertCanSeeTableRecords([$invoice]);
        Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])->assertSuccessful()->assertSee('Uang Muka');
    }

    public function test_the_invoice_pdf_lists_the_payments(): void
    {
        $service = app(InvoiceService::class);
        $invoice = $service->issue($this->pricedDraft());
        $service->addPayment($invoice, 'dp', 'transfer', 1000000);

        $html = view('pdf.invoice', ['invoice' => $invoice->fresh(['items', 'store', 'payments'])])->render();

        $this->assertStringContainsString('Uang Muka (Transfer Bank', $html);
    }

    public function test_the_app_only_reads_the_invoice_status_of_a_booking_and_amounts_stay_with_those_who_manage_invoices(): void
    {
        $booking = $this->booking('confirmed');
        $service = app(InvoiceService::class);

        $this->actingAs($this->user('store_manager'), 'api')->getJson("/api/staff/bookings/{$booking->id}/invoice")
            ->assertOk()->assertJsonPath('data.exists', false)->assertJsonPath('data.status_label', 'Belum ada');

        $invoice = $service->createDraftForBooking($booking);
        $store = $this->actingAs($this->user('store_manager'), 'api')->getJson("/api/staff/bookings/{$booking->id}/invoice")->assertOk();
        $store->assertJsonPath('data.status', 'draft');
        $this->assertArrayNotHasKey('total', $store->json('data'), 'Store manager tidak melihat nominal.');

        $finance = $this->actingAs($this->user('spv_finance'), 'api')->getJson("/api/staff/bookings/{$booking->id}/invoice")->assertOk();
        $this->assertSame($invoice->invoice_number, $finance->json('data.invoice_number'));
        $this->assertArrayHasKey('remaining', $finance->json('data'));

        // Tidak ada endpoint ubah, terbit, atau bayar di aplikasi: invoice dikelola di panel.
        $this->actingAs($this->user('spv_finance'), 'api')->postJson("/api/staff/invoices/{$invoice->id}/payments", [])->assertStatus(404);
    }
}
