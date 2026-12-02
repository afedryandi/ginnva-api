<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingDurationExtension;
use App\Models\Customer;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingDurationExtensionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Perpanjangan pengerjaan yang melewati hari penuh (keputusan pemilik 2026-11-28): installer mengusulkan, store manager menyetujui, hari penuh dilewati
 * (pekerjaan menunggu, hari itu tidak memakai kapasitas booking ini), tanpa batas hari. Store manager dan akses penuh yang memperpanjang langsung berlaku.
 *
 * Toko uji berkapasitas 1 dan buka setiap hari. Booking B mulai Senin 4 Jan 2027 selama 2 hari (Senin dan Selasa); booking A mengisi Rabu 6 Jan.
 */
class BookingDurationExtensionTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2027-01-04';

    private Store $store;
    private Booking $target;
    private Spk $spk;
    private User $installer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['installer', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true, 'install_capacity_per_day' => 1]);
        $this->installer = $this->user('installer');
        $this->target = $this->booking(self::MONDAY, 2);
        $this->target->installers()->attach($this->installer->id);
        $this->spk = Spk::create(['spk_number' => 'SPK-1', 'booking_id' => $this->target->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi', 'created_by' => $this->installer->id]);
        $this->booking(Carbon::parse(self::MONDAY)->addDays(2)->toDateString(), 1); // booking A mengisi Rabu
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(string $date, int $days, ?Store $store = null): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => ($store ?? $this->store)->id, 'service_type' => 'Pelindung Cat (PPF)',
            'product_ppf' => true, 'preferred_date' => $date, 'duration_days' => $days, 'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812',
        ]);
    }

    private function day(int $offset): Carbon
    {
        return Carbon::parse(self::MONDAY)->addDays($offset);
    }

    private function used(int $offset): int
    {
        return Booking::confirmedOverlapCount($this->store->id, $this->day($offset));
    }

    private function propose(int $days, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->installer, 'api')->putJson("/api/staff/spks/{$this->spk->id}/duration", ['duration_days' => $days, 'reason' => 'Kondisi cat butuh perbaikan dulu']);
    }

    public function test_an_extension_over_a_full_day_becomes_a_proposal_that_changes_nothing_until_approved(): void
    {
        $response = $this->propose(4)->assertStatus(202)->assertJsonPath('status', 'proposed');

        $this->assertSame([$this->day(2)->toDateString()], $response->json('proposal.paused_dates'), 'Rabu penuh, dilewati.');
        $this->assertSame($this->day(4)->toDateString(), $response->json('proposal.proposed_end_date'), 'Selasa, lalu Kamis dan Jumat.');
        $this->assertSame(2, $this->target->fresh()->duration_days, 'Belum berubah.');
        $this->assertNull($this->target->fresh()->paused_dates);
    }

    public function test_the_store_manager_approves_and_the_paused_day_stops_counting_for_the_booking(): void
    {
        $this->assertSame(1, $this->used(2), 'Rabu: hanya booking A.');
        $this->propose(4)->assertStatus(202);
        $extension = BookingDurationExtension::firstOrFail();
        $manager = $this->user('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/approve")->assertOk();

        $booking = $this->target->fresh();
        $this->assertSame(4, $booking->duration_days);
        $this->assertSame([$this->day(2)->toDateString()], $booking->paused_dates);
        $this->assertSame($this->day(4)->toDateString(), $booking->end_date->toDateString());
        $this->assertSame('disetujui', $extension->fresh()->status);

        $this->assertSame(1, $this->used(2), 'Rabu tetap hanya booking A (dilewati, tidak melebihi kapasitas).');
        $this->assertSame(1, $this->used(1), 'Selasa: booking ini.');
        $this->assertSame(1, $this->used(3), 'Kamis: booking ini.');
        $this->assertSame(1, $this->used(4), 'Jumat: booking ini.');
        $this->assertSame(0, $this->used(5), 'Sabtu bebas lagi.');

        $counts = Booking::confirmedOverlapCountsForRange($this->store->id, $this->day(0), $this->day(5));
        $this->assertSame([1, 1, 1, 1, 1, 0], array_values($counts), 'Versi kalender (rentang) sama dengan hitungan satu tanggal.');
    }

    public function test_nobody_decides_their_own_proposal_and_only_the_store_manager_of_the_store_can_approve(): void
    {
        $this->propose(4)->assertStatus(202);
        $extension = BookingDurationExtension::firstOrFail();
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $leaderOwn = $this->user('store_manager');
        BookingDurationExtension::whereKey($extension->id)->update(['requested_by' => $leaderOwn->id]);

        $this->actingAs($leaderOwn, 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/approve")->assertStatus(422);
        $this->actingAs($this->installer, 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/approve")->assertStatus(404);
        $this->actingAs($this->user('store_manager', $otherStore), 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/approve")->assertStatus(404);
        $this->assertSame('menunggu', $extension->fresh()->status);
    }

    public function test_the_manager_can_reject_with_a_reason_and_the_installer_can_cancel_a_waiting_proposal(): void
    {
        $this->propose(4)->assertStatus(202);
        $extension = BookingDurationExtension::firstOrFail();
        $manager = $this->user('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/reject", ['reason' => ''])->assertStatus(422);
        $this->actingAs($manager, 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/reject", ['reason' => 'Jadwal toko padat'])->assertOk();
        $this->assertSame('ditolak', $extension->fresh()->status);

        $this->propose(5)->assertStatus(202);
        $second = BookingDurationExtension::where('status', 'menunggu')->firstOrFail();
        $this->actingAs($this->installer, 'api')->postJson("/api/staff/duration-extensions/{$second->id}/cancel")->assertOk();
        $this->assertSame('dibatalkan', $second->fresh()->status);
    }

    public function test_only_one_proposal_can_wait_per_booking(): void
    {
        $this->propose(4)->assertStatus(202);

        $this->propose(5)->assertStatus(422);
        $this->assertSame(1, BookingDurationExtension::count());
    }

    public function test_a_store_manager_extending_over_a_full_day_applies_directly(): void
    {
        $manager = $this->user('store_manager');

        $this->propose(4, $manager)->assertOk()->assertJsonPath('proposal.paused_dates.0', $this->day(2)->toDateString());

        $this->assertSame(4, $this->target->fresh()->duration_days);
        $this->assertSame('disetujui', BookingDurationExtension::firstOrFail()->status);
    }

    public function test_an_approval_after_the_capacity_changed_expires_and_asks_for_a_new_proposal(): void
    {
        $this->propose(4)->assertStatus(202);
        $extension = BookingDurationExtension::firstOrFail();
        $this->booking($this->day(3)->toDateString(), 1); // Kamis kini penuh juga: rencana usulan sudah tidak sama

        $response = $this->actingAs($this->user('store_manager'), 'api')->postJson("/api/staff/duration-extensions/{$extension->id}/approve")->assertStatus(422);

        $this->assertStringContainsString('Kapasitas toko berubah', $response->json('message'));
        $this->assertSame('kedaluwarsa', $extension->fresh()->status);
        $this->assertSame(2, $this->target->fresh()->duration_days);
    }

    public function test_shortening_trims_the_paused_days_and_moving_the_start_clears_them(): void
    {
        $this->propose(4, $this->user('store_manager'))->assertOk();
        $this->assertNotEmpty($this->target->fresh()->paused_dates);

        $this->propose(2, $this->user('store_manager'))->assertOk();
        $this->assertNull($this->target->fresh()->paused_dates, 'Lama 2 hari berakhir sebelum Rabu: hari yang dilewati tidak berlaku lagi.');

        $this->propose(4, $this->user('store_manager'));
        $this->assertNotEmpty($this->target->fresh()->paused_dates);
        $this->target->fresh()->update(['preferred_date' => $this->day(10)->toDateString()]);
        $this->assertNull($this->target->fresh()->paused_dates, 'Jadwal mulai diganti: hari yang dilewati milik jadwal lama dibuang.');
    }

    public function test_the_plan_skips_closed_days_and_there_is_no_limit_on_paused_days(): void
    {
        foreach ([3, 4, 5] as $offset) {
            $this->booking($this->day($offset)->toDateString(), 1); // Kamis, Jumat, Sabtu penuh
        }

        $plan = app(BookingDurationExtensionService::class)->plan($this->target->fresh(), 3);

        $this->assertSame([$this->day(2)->toDateString(), $this->day(3)->toDateString(), $this->day(4)->toDateString(), $this->day(5)->toDateString()], $plan['paused']);
        $this->assertSame($this->day(6)->toDateString(), $plan['end']->toDateString(), 'Pekerjaan lanjut di hari pertama yang bebas.');
    }

    public function test_a_light_only_booking_cannot_be_extended_this_way(): void
    {
        $this->target->forceFill(['product_ppf' => false, 'product_detailing' => true])->saveQuietly();

        $this->expectException(RuntimeException::class);
        app(BookingDurationExtensionService::class)->extend($this->target->fresh(), 4, $this->installer);
    }
}
