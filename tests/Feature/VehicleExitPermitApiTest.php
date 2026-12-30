<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Services\VehicleExitPermitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Surat izin keluar kendaraan, Task 4: API staf (terbit, lihat, batalkan, verifikasi) dan menu penjaga.
 */
class VehicleExitPermitApiTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Store $otherStore;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        foreach (['admin', 'spv_finance', 'store_manager', 'installer_leader', 'installer', 'sales', 'super_admin'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]);
    }

    private function staff(string $role, ?Store $store = null, ?array $menuAccess = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id, 'is_active' => true, 'menu_access' => $menuAccess]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(array $overrides = [], array $customer = []): Booking
    {
        $customer = Customer::create(array_merge(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'email' => 'budi' . uniqid() . '@test.local'], $customer));

        return Booking::create(array_merge([
            'booking_number' => 'BKG-API-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->toDateString(),
            'status' => 'completed', 'vehicle_plate' => 'B1234XYZ',
        ], $overrides));
    }

    private function body(): array
    {
        return ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative'];
    }

    public function test_admin_issues_permit_and_response_does_not_leak_code_when_sent_to_owner(): void
    {
        $booking = $this->booking();

        $response = $this->actingAs($this->staff('admin'), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", $this->body())
            ->assertStatus(201)
            ->assertJsonPath('data.channels', ['email'])
            ->assertJsonPath('data.permit.status', 'active');

        $this->assertStringStartsWith('https://wa.me/62', $response->json('data.whatsapp_url'), 'Tautan WhatsApp ikut disiapkan walau email terkirim.');

        $this->assertDoesNotMatchRegularExpression('/"code"|code_hash/', $response->getContent());
        $this->assertSame(1, $booking->exitPermits()->count());
    }

    public function test_whatsapp_url_is_returned_when_owner_has_no_email_or_app(): void
    {
        $booking = $this->booking([], ['email' => null]);

        $response = $this->actingAs($this->staff('spv_finance'), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", $this->body())
            ->assertStatus(201)
            ->assertJsonPath('data.channels', []);

        $this->assertStringStartsWith('https://wa.me/62', $response->json('data.whatsapp_url'));
    }

    public function test_other_roles_and_other_store_cannot_issue(): void
    {
        $booking = $this->booking();

        $this->actingAs($this->staff('store_manager'), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", $this->body())->assertStatus(403);
        $this->actingAs($this->staff('admin', $this->otherStore), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", $this->body())->assertStatus(404); // booking toko lain tersembunyi oleh scope toko
        $this->assertSame(0, $booking->exitPermits()->count());
    }

    public function test_issue_validates_input_and_booking_state(): void
    {
        $admin = $this->staff('admin');
        $booking = $this->booking();

        $this->actingAs($admin, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", ['pickup_name' => '', 'pickup_relation' => 'teman'])->assertStatus(422);
        $this->actingAs($admin, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'driver'])->assertStatus(422);

        $pending = $this->booking(['status' => 'confirmed']);
        $this->actingAs($admin, 'api')->postJson("/api/staff/bookings/{$pending->id}/exit-permit", $this->body())
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_show_returns_state_without_code_for_guard(): void
    {
        $booking = $this->booking();
        $this->actingAs($this->staff('admin'), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit", $this->body())->assertStatus(201);

        $response = $this->actingAs($this->staff('installer_leader', null, ['VehicleExitPermitVerify']), 'api')->getJson("/api/staff/bookings/{$booking->id}/exit-permit")
            ->assertOk()
            ->assertJsonPath('data.permit.pickup_name', 'Pak Supir')
            ->assertJsonPath('data.permit.status', 'active')
            ->assertJsonPath('data.can_verify', true)
            ->assertJsonPath('data.can_issue', false);

        $this->assertDoesNotMatchRegularExpression('/code_hash|"code"/', $response->getContent());
        $this->actingAs($this->staff('sales'), 'api')->getJson("/api/staff/bookings/{$booking->id}/exit-permit")->assertStatus(403);
    }

    public function test_guard_verifies_code_and_wrong_code_returns_422(): void
    {
        $booking = $this->booking();
        $issued = app(VehicleExitPermitService::class)->issue($booking, $this->staff('admin'), 'Pak Supir', 'representative');
        $leader = $this->staff('installer_leader', null, ['VehicleExitPermitVerify']);

        $this->actingAs($leader, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => '000000'])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->actingAs($leader, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])
            ->assertOk()->assertJsonPath('data.permit.status', 'used');
    }

    public function test_verifying_the_permit_also_marks_the_spk_as_checked_out(): void
    {
        $booking = $this->booking();
        $spk = \App\Models\Spk::create(['spk_number' => 'SPK-' . uniqid(), 'booking_id' => $booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi']);
        $issued = app(VehicleExitPermitService::class)->issue($booking, $this->staff('admin'), 'Pak Supir', 'representative');

        $this->actingAs($this->staff('installer_leader', null, ['VehicleExitPermitVerify']), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])->assertOk();

        $this->assertNotNull($spk->fresh()->checked_out_at, 'Kendaraan keluar = SPK ikut ditandai keluar.');
    }

    public function test_verify_is_refused_while_a_roll_tracked_spk_has_no_roll_usage_and_the_permit_stays_valid(): void
    {
        $product = \App\Models\FilmProduct::create(['sku' => 'PPF-TRACK', 'name' => 'PPF Lacak Roll', 'product_type' => 'ppf', 'position' => 'all', 'base_price' => 1_000_000, 'is_active' => true, 'tracks_batch' => true]);
        $booking = $this->booking(['film_product_id' => $product->id]);
        $spk = \App\Models\Spk::create(['spk_number' => 'SPK-' . uniqid(), 'booking_id' => $booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi']);
        $issued = app(VehicleExitPermitService::class)->issue($booking, $this->staff('admin'), 'Pak Supir', 'representative');
        $leader = $this->staff('installer_leader', null, ['VehicleExitPermitVerify']);

        $this->actingAs($leader, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])
            ->assertStatus(422);

        $this->assertNull($spk->fresh()->checked_out_at);
        $this->assertNull($issued['permit']->fresh()->used_at, 'Surat belum terpakai, bisa diperiksa lagi setelah roll dicatat.');
    }

    public function test_verify_forbidden_for_staff_without_guard_rights(): void
    {
        $booking = $this->booking();
        $issued = app(VehicleExitPermitService::class)->issue($booking, $this->staff('admin'), 'Pak Supir', 'representative');

        $this->actingAs($this->staff('installer'), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])->assertStatus(403);
        $this->actingAs($this->staff('installer', null, ['VehicleExitPermitVerify']), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])->assertOk();
    }

    public function test_issuer_can_void_and_voided_code_no_longer_works(): void
    {
        $booking = $this->booking();
        $admin = $this->staff('admin');
        $issued = app(VehicleExitPermitService::class)->issue($booking, $admin, 'Pak Supir', 'representative');

        $this->actingAs($admin, 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/void")->assertOk()->assertJsonPath('data.permit.status', 'void');
        $this->actingAs($this->staff('installer_leader', null, ['VehicleExitPermitVerify']), 'api')->postJson("/api/staff/bookings/{$booking->id}/exit-permit/verify", ['code' => $issued['code']])->assertStatus(422);
    }

    public function test_auth_me_exposes_exit_permit_flags(): void
    {
        $this->actingAs($this->staff('admin'), 'api')->getJson('/api/staff/auth/me')
            ->assertOk()->assertJsonPath('user.can_issue_exit_permit', true)->assertJsonPath('user.can_verify_exit_permit', false);

        $this->actingAs($this->staff('installer_leader', null, ['VehicleExitPermitVerify']), 'api')->getJson('/api/staff/auth/me')
            ->assertOk()->assertJsonPath('user.can_issue_exit_permit', false)->assertJsonPath('user.can_verify_exit_permit', true);
    }

    private function issuedFor(Store $store, string $plate): array
    {
        $booking = $this->booking(['store_id' => $store->id, 'vehicle_plate' => $plate]);

        return [$booking, app(VehicleExitPermitService::class)->issue($booking, $this->staff('admin', $store), 'Pak Budi', 'representative')];
    }

    public function test_guard_list_shows_only_active_permits_of_own_store(): void
    {
        [, $mine] = $this->issuedFor($this->store, 'B1111AA');
        $this->issuedFor($this->otherStore, 'D2222BB');
        [$usedBooking, $used] = $this->issuedFor($this->store, 'B3333CC');
        [, $voided] = $this->issuedFor($this->store, 'B4444DD');
        [, $expired] = $this->issuedFor($this->store, 'B5555EE');

        $leader = $this->staff('installer_leader', null, ['VehicleExitPermitVerify']);
        app(VehicleExitPermitService::class)->verify($usedBooking, $leader, $used['code']);
        app(VehicleExitPermitService::class)->void($voided['permit'], $this->staff('admin'));
        $expired['permit']->update(['expires_at' => now()->subMinute()]);

        $response = $this->actingAs($leader, 'api')->getJson('/api/staff/exit-permits')->assertOk();

        $this->assertSame(['B1111AA'], collect($response->json('data'))->pluck('vehicle_plate')->all());
        $this->assertSame($mine['permit']->permit_number, $response->json('data.0.permit_number'));
        $this->assertSame('Pak Budi', $response->json('data.0.pickup_name'));
        $this->assertDoesNotMatchRegularExpression('/code_hash|"code"/', $response->getContent());
    }

    public function test_guard_with_ticked_menu_and_no_booking_menu_can_open_the_list(): void
    {
        $this->issuedFor($this->store, 'B1111AA');

        $this->actingAs($this->staff('sales', null, ['VehicleExitPermitVerify']), 'api')->getJson('/api/staff/exit-permits')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_full_access_sees_permits_of_every_store(): void
    {
        $this->issuedFor($this->store, 'B1111AA');
        $this->issuedFor($this->otherStore, 'D2222BB');

        $this->actingAs($this->staff('super_admin'), 'api')->getJson('/api/staff/exit-permits')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_list_is_forbidden_without_guard_rights(): void
    {
        $this->issuedFor($this->store, 'B1111AA');

        $this->actingAs($this->staff('sales'), 'api')->getJson('/api/staff/exit-permits')->assertStatus(403);
        $this->actingAs($this->staff('admin'), 'api')->getJson('/api/staff/exit-permits')->assertStatus(403);
        $this->actingAs($this->staff('installer'), 'api')->getJson('/api/staff/exit-permits')->assertStatus(403);
    }

    public function test_show_includes_vehicle_plate_for_the_verify_screen(): void
    {
        $booking = $this->booking(['vehicle_plate' => 'B9999ZZ']);

        $this->actingAs($this->staff('installer_leader', null, ['VehicleExitPermitVerify']), 'api')->getJson("/api/staff/bookings/{$booking->id}/exit-permit")
            ->assertOk()->assertJsonPath('data.vehicle_plate', 'B9999ZZ');
    }

    public function test_menu_key_exists_in_user_menu_options(): void
    {
        $method = new ReflectionMethod(\App\Filament\Resources\UserResource::class, 'menuAccessOptions');
        $method->setAccessible(true);
        $booking = $method->invoke(null)['Booking'];

        $this->assertSame('Verifikasi Surat Izin Keluar', $booking['VehicleExitPermitVerify'] ?? null);
    }
}
