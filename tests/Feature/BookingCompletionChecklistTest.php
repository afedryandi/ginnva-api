<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 4 rombakan alur (2026-11-29): Checklist Selesai untuk booking baru (SPK keluar, memo ditutup, invoice terbit) dan pengecualian "serah terima dulu,
 * bayar menyusul": store manager mencatat serah terima dengan alasan, booking menunggu invoice, Selesai terbuka setelah invoice terbit.
 */
class BookingCompletionChecklistTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false, 'booking.qc_required' => false, 'booking.handover_required' => false, 'features.completion_checklist_from' => now()->subDay()->toDateString()]);
        foreach (['store_manager', 'spv_finance', 'installer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed', 'current_stage' => 'qc', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ]);
    }

    private function spk(Booking $booking, bool $out = true): Spk
    {
        return Spk::create(['spk_number' => 'SPK-' . uniqid(), 'booking_id' => $booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi', 'checked_out_at' => $out ? now() : null]);
    }

    private function issuedInvoice(Booking $booking): void
    {
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], [['name' => 'PPF', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => 1000000, 'discount_percent' => 0]]);
        $service->issue($invoice->fresh());
    }

    private function memo(Booking $booking, bool $closed): MaterialMemo
    {
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-' . uniqid(), 'store_id' => $this->store->id, 'booking_id' => $booking->id, 'created_by' => $this->user('store_manager')->id,
            'flow' => $closed ? MaterialMemo::FLOW_REQUEST : MaterialMemo::FLOW_DIRECT, 'request_status' => $closed ? MaterialMemo::REQ_FULFILLED : null]);
        MaterialMemoItem::create(['material_memo_id' => $memo->id, 'item_type' => 'consumable', 'item_id' => 1, 'item_name' => 'Cairan', 'unit' => 'ml', 'qty_taken' => 10]);

        return $memo;
    }

    public function test_a_new_booking_needs_spk_out_closed_memos_and_an_invoice_before_it_can_complete(): void
    {
        $booking = $this->booking();
        $this->assertStringContainsString('SPK', (string) $booking->completionBlocker());

        $this->spk($booking, false);
        $this->assertStringContainsString('SPK belum ditandai keluar', (string) $booking->fresh()->completionBlocker());

        Spk::where('booking_id', $booking->id)->update(['checked_out_at' => now()]);
        $this->memo($booking, false);
        $this->assertStringContainsString('belum ditutup', (string) $booking->fresh()->completionBlocker());

        MaterialMemo::where('booking_id', $booking->id)->update(['flow' => MaterialMemo::FLOW_REQUEST, 'request_status' => MaterialMemo::REQ_FULFILLED]);
        $this->assertStringContainsString('invoice belum terbit', (string) $booking->fresh()->completionBlocker());

        $this->issuedInvoice($booking);
        $this->assertNull($booking->fresh()->completionBlocker());
    }

    public function test_a_booking_without_materials_does_not_need_a_memo(): void
    {
        $booking = $this->booking();
        $this->spk($booking);
        $this->issuedInvoice($booking);

        $this->assertNull($booking->fresh()->completionBlocker());
    }

    public function test_old_bookings_and_a_switched_off_checklist_are_left_alone(): void
    {
        $booking = $this->booking();

        config(['features.completion_checklist_from' => null]);
        $this->assertNull($booking->completionBlocker(), 'Saklar mati: aturan lama.');

        config(['features.completion_checklist_from' => now()->addDay()->toDateString()]);
        $this->assertNull($booking->fresh()->completionBlocker(), 'Booking dibuat sebelum tanggal berlaku: dibiarkan.');
    }

    public function test_the_api_refuses_to_complete_until_the_checklist_is_done(): void
    {
        $booking = $this->booking();
        $manager = $this->user('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/complete")->assertStatus(422);

        $this->spk($booking);
        $this->issuedInvoice($booking);
        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/complete")->assertOk();
        $this->assertSame('completed', $booking->fresh()->status);
    }

    public function test_the_checklist_endpoint_lists_each_item_and_when_the_exception_is_allowed(): void
    {
        $booking = $this->booking();
        $this->spk($booking);
        $manager = $this->user('store_manager');

        $data = $this->actingAs($manager, 'api')->getJson("/api/staff/bookings/{$booking->id}/completion-checklist")->assertOk()->json('data');

        $this->assertTrue($data['applies']);
        $this->assertSame(['spk' => true, 'memo' => true, 'invoice' => false], collect($data['items'])->pluck('done', 'key')->all());
        $this->assertTrue($data['can_record_handover_without_invoice'], 'Hanya invoice yang menahan.');

        $other = $this->booking();
        $this->assertFalse($this->actingAs($manager, 'api')->getJson("/api/staff/bookings/{$other->id}/completion-checklist")->json('data.can_record_handover_without_invoice'), 'SPK belum keluar juga menahan.');
    }

    public function test_the_store_manager_records_the_handover_with_a_reason_and_the_booking_waits_for_the_invoice(): void
    {
        $booking = $this->booking();
        $this->spk($booking);
        $manager = $this->user('store_manager');
        $url = "/api/staff/bookings/{$booking->id}/handover-without-invoice";

        $this->actingAs($manager, 'api')->postJson($url, ['reason' => ''])->assertStatus(422);
        $this->actingAs($manager, 'api')->postJson($url, ['reason' => 'Pelanggan harus segera pergi, spv finance belum ada'])->assertOk()->assertJsonPath('data.awaiting_invoice', true);

        $fresh = $booking->fresh();
        $this->assertNotNull($fresh->awaiting_invoice_at);
        $this->assertSame($manager->id, (int) $fresh->awaiting_invoice_by);
        $this->assertStringContainsString('Menunggu invoice', (string) $fresh->completionBlocker(), 'Selesai tetap tertahan.');

        $this->actingAs($manager, 'api')->postJson($url, ['reason' => 'Dicatat dua kali'])->assertStatus(422);

        $this->issuedInvoice($fresh);
        $this->assertNull($fresh->fresh()->completionBlocker(), 'Selesai terbuka setelah invoice terbit.');
    }

    public function test_only_the_store_manager_of_the_store_can_record_it_and_not_when_other_items_still_block(): void
    {
        $booking = $this->booking();
        $this->spk($booking);
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $url = "/api/staff/bookings/{$booking->id}/handover-without-invoice";

        $this->actingAs($this->user('installer'), 'api')->postJson($url, ['reason' => 'Boleh saja kan?'])->assertStatus(403);
        $this->actingAs($this->user('store_manager', $otherStore), 'api')->postJson($url, ['reason' => 'Toko lain'])->assertStatus(404);

        // Sudah ada invoice: tidak perlu pengecualian.
        $this->issuedInvoice($booking);
        $this->actingAs($this->user('store_manager'), 'api')->postJson($url, ['reason' => 'Invoice sudah ada'])->assertStatus(422);
        $this->assertNull($booking->fresh()->awaiting_invoice_at);
    }
}
