<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleExitPermit;
use App\Services\VehicleExitPermitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Surat izin keluar kendaraan (rancangan 2026-12-15), Task 1: tabel, service inti, hak terbit dan verifikasi.
 */
class VehicleExitPermitTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Store $otherStore;
    private VehicleExitPermitService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['admin', 'spv_finance', 'super_admin', 'installer', 'installer_leader', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]);
        $this->service = app(VehicleExitPermitService::class);
    }

    private function user(string $role, ?Store $store = null, ?array $menuAccess = null): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id, 'is_active' => true, 'menu_access' => $menuAccess]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(array $overrides = [], array $customer = []): Booking
    {
        $customer = Customer::create(array_merge(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'email' => 'budi' . uniqid() . '@test.local'], $customer));

        // ready_at diisi QC lewat forceFill (tidak fillable), jadi di tes juga begitu.
        $readyAt = $overrides['ready_at'] ?? null;
        unset($overrides['ready_at']);

        $booking = Booking::create(array_merge([
            'booking_number' => 'BKG-EXIT-' . uniqid(),
            'customer_id' => $customer->id,
            'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)',
            'product_ppf' => true,
            'preferred_date' => now()->toDateString(),
            'status' => 'completed',
            'vehicle_plate' => 'B1234XYZ',
        ], $overrides));

        if ($readyAt !== null) {
            $booking->forceFill(['ready_at' => $readyAt])->saveQuietly();
        }

        return $booking;
    }

    private function issue(?Booking $booking = null, ?User $issuer = null): array
    {
        return $this->service->issue($booking ?? $this->booking(), $issuer ?? $this->user('admin'), 'Pak Supir', 'representative');
    }

    private function assertRejected(callable $fn, string $contains): void
    {
        try {
            $fn();
            $this->fail('Seharusnya ditolak: ' . $contains);
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    public function test_issue_requires_qc_passed_or_completed_booking(): void
    {
        $this->assertRejected(fn () => $this->issue($this->booking(['status' => 'confirmed'])), 'Quality Check');
        $this->assertRejected(fn () => $this->issue($this->booking(['status' => 'pending'])), 'Quality Check');
        $this->assertRejected(fn () => $this->issue($this->booking(['status' => 'cancelled', 'ready_at' => now()])), 'Quality Check');
    }

    public function test_issue_is_allowed_when_qc_passed_before_the_booking_is_completed(): void
    {
        $booking = $this->booking(['status' => 'confirmed', 'ready_at' => now()]);

        $this->assertNotNull($this->issue($booking)['permit']);
    }

    public function test_issue_is_allowed_for_a_completed_booking_without_ready_at(): void
    {
        $this->assertNotNull($this->issue($this->booking(['status' => 'completed', 'ready_at' => null]))['permit']);
    }

    public function test_only_owner_and_representative_are_accepted_as_relation(): void
    {
        $this->assertSame(['owner', 'representative'], array_keys(VehicleExitPermit::RELATIONS));
        $this->assertRejected(fn () => $this->service->issue($this->booking(), $this->user('admin'), 'Pak Supir', 'driver'), 'Hubungan');
    }

    public function test_issue_requires_issuer_role(): void
    {
        $this->assertRejected(fn () => $this->issue(null, $this->user('store_manager')), 'tidak boleh menerbitkan');

        [$permit] = array_values($this->issue(null, $this->user('spv_finance')));
        $this->assertInstanceOf(VehicleExitPermit::class, $permit);
        $this->assertNotNull($this->issue(null, $this->user('super_admin'))['permit']);
    }

    public function test_issue_requires_customer_contact(): void
    {
        $booking = $this->booking([], ['email' => null, 'phone_number' => '']);

        $this->assertRejected(fn () => $this->issue($booking), 'email atau No. HP');
    }

    public function test_issue_returns_six_digit_code_and_stores_only_hash(): void
    {
        $result = $this->issue();

        $this->assertMatchesRegularExpression('/^\d{6}$/', $result['code']);
        $this->assertNotSame($result['code'], $result['permit']->code_hash);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($result['code'], $result['permit']->code_hash));
        $this->assertMatchesRegularExpression('/^SIK-\d{8}-\d{4}$/', $result['permit']->permit_number);
        $this->assertSame('active', $result['permit']->status());
        $this->assertTrue($result['permit']->expires_at->between(now()->addHours(47), now()->addHours(49)));
    }

    public function test_reissue_voids_previous_permit(): void
    {
        $booking = $this->booking();
        $first = $this->issue($booking);
        $second = $this->issue($booking);

        $this->assertSame('void', $first['permit']->fresh()->status());
        $this->assertSame('active', $second['permit']->fresh()->status());
        $this->assertNotSame($first['permit']->permit_number, $second['permit']->permit_number);

        $guard = $this->user('installer_leader', null, ['VehicleExitPermitVerify']);
        $this->assertRejected(fn () => $this->service->verify($booking, $guard, $first['code']), 'Kode salah');
        $this->assertSame('used', $this->service->verify($booking, $guard, $second['code'])->status());
    }

    public function test_verify_marks_permit_used_and_records_guard(): void
    {
        $booking = $this->booking();
        $result = $this->issue($booking);
        $guard = $this->user('installer_leader', null, ['VehicleExitPermitVerify']);

        $permit = $this->service->verify($booking, $guard, $result['code']);

        $this->assertSame('used', $permit->status());
        $this->assertSame($guard->id, $permit->used_by_user_id);
        $this->assertNotNull($permit->used_at);
        $this->assertRejected(fn () => $this->service->verify($booking, $guard, $result['code']), 'sudah dipakai');
    }

    public function test_wrong_code_counts_and_locks_after_five(): void
    {
        $booking = $this->booking();
        $result = $this->issue($booking);
        $guard = $this->user('installer_leader', null, ['VehicleExitPermitVerify']);

        for ($i = 1; $i <= 5; $i++) {
            $this->assertRejected(fn () => $this->service->verify($booking, $guard, '000000'), 'Kode salah');
            $this->assertSame($i, $result['permit']->fresh()->failed_attempts);
        }

        $this->assertSame('locked', $result['permit']->fresh()->status());
        $this->assertRejected(fn () => $this->service->verify($booking, $guard, $result['code']), 'terkunci');
    }

    public function test_expired_and_void_permits_are_rejected(): void
    {
        $booking = $this->booking();
        $result = $this->issue($booking);
        $guard = $this->user('installer_leader', null, ['VehicleExitPermitVerify']);

        $result['permit']->update(['expires_at' => now()->subMinute()]);
        $this->assertRejected(fn () => $this->service->verify($booking, $guard, $result['code']), 'kedaluwarsa');

        $booking2 = $this->booking();
        $r2 = $this->issue($booking2);
        $this->service->void($r2['permit'], $this->user('admin'));
        $this->assertRejected(fn () => $this->service->verify($booking2, $guard, $r2['code']), 'surat');
    }

    public function test_issuer_cannot_verify_own_permit(): void
    {
        $booking = $this->booking();
        $owner = $this->user('super_admin');
        $result = $this->issue($booking, $owner);

        $this->assertRejected(fn () => $this->service->verify($booking, $owner, $result['code']), 'diterbitkan');
        $this->assertSame(0, $result['permit']->fresh()->failed_attempts);
    }

    public function test_guard_of_other_store_is_rejected(): void
    {
        $booking = $this->booking();
        $result = $this->issue($booking);

        $this->assertRejected(fn () => $this->service->verify($booking, $this->user('installer_leader', $this->otherStore, ['VehicleExitPermitVerify']), $result['code']), 'tidak boleh memverifikasi');
        $this->assertTrue($this->user('super_admin', $this->otherStore)->canVerifyExitPermit($booking));
    }

    public function test_an_installer_leader_without_the_tick_cannot_verify(): void
    {
        $booking = $this->booking();

        $this->assertFalse($this->user('installer_leader')->canVerifyExitPermit($booking));
        $this->assertFalse($this->user('installer_leader')->canVerifyAnyExitPermit());
    }

    public function test_menu_ticked_installer_can_verify_unassigned_booking(): void
    {
        $booking = $this->booking();
        $result = $this->issue($booking);

        $plain = $this->user('installer', null, null);
        $ticked = $this->user('installer', null, ['VehicleExitPermitVerify']);
        $other = $this->user('installer', null, ['BookingResource']);

        $this->assertFalse($plain->canVerifyExitPermit($booking));
        $this->assertFalse($other->canVerifyExitPermit($booking));
        $this->assertTrue($ticked->canVerifyExitPermit($booking));
        $this->assertSame('used', $this->service->verify($booking, $ticked, $result['code'])->status());
    }
}
