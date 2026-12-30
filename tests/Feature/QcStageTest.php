<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Quality Check sebagai tahap biasa, tanpa checklist, bisa ditandai role admin juga (keputusan pemilik 2026-12-29). */
class QcStageTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::create(['name' => ucfirst($role), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => ['BookingResource'], 'join_date' => '2025-01-01', 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(['booking_number' => 'BKG-QS-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id, 'service_type' => 'PPF', 'product_ppf' => true, 'preferred_date' => now()->toDateString(), 'status' => 'confirmed', 'current_stage' => 'ppf_installation']);
    }

    private function readyNotices(): int
    {
        return CustomerNotification::where('title', 'Kendaraan Siap Diambil')->count();
    }

    public function test_an_admin_marks_qc_like_any_stage_and_the_unit_becomes_ready(): void
    {
        $booking = $this->booking();

        $this->actingAs($this->user('admin'), 'api')->postJson("/api/staff/bookings/{$booking->id}/messages", ['type' => 'stage', 'stage' => 'qc'])->assertCreated();

        $this->assertSame('qc', $booking->fresh()->current_stage);
        $this->assertNotNull($booking->fresh()->ready_at);
        $this->assertSame(1, $this->readyNotices());
    }

    public function test_completion_needs_the_stage_only_and_completing_keeps_the_ready_time(): void
    {
        config(['booking.qc_required' => true]); // sisa .env lama tidak boleh memblokir lagi
        $booking = $this->booking();
        $booking->update(['current_stage' => 'qc']);

        $this->assertStringNotContainsString('checklist', (string) $booking->completionBlocker());

        $booking->update(['status' => 'completed']);
        $this->assertNotNull($booking->fresh()->ready_at);
        $this->assertSame(1, $this->readyNotices());
    }

    public function test_correcting_the_stage_back_withdraws_the_ready_time(): void
    {
        $booking = $this->booking();
        $booking->update(['current_stage' => 'qc']);

        $booking->update(['current_stage' => 'ppf_installation']);

        $this->assertNull($booking->fresh()->ready_at);
    }

    public function test_the_old_app_checklist_also_accepts_an_admin(): void
    {
        $booking = $this->booking();

        $this->actingAs($this->user('admin'), 'api')->getJson("/api/staff/bookings/{$booking->id}/qc")->assertOk()->assertJsonPath('data.can_inspect', true);
    }
}
