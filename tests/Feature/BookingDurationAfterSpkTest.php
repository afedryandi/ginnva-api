<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Lama pengerjaan PPF/Kaca Film baru diketahui setelah SPK (kondisi kendaraan diperiksa), jadi angka saat booking hanya perkiraan awal
 * (PPF 4 hari). Hanya store manager dan akses penuh yang boleh mengubahnya dari SPK (installer hanya melihat, 2026-12-21); pelanggan diberi tahu.
 */
class BookingDurationAfterSpkTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['store_manager', 'installer'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
    }

    private function staff(string $role): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(array $overrides = []): Booking
    {
        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(),
            'customer_id' => $this->customer->id,
            'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)',
            'product_ppf' => true,
            'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed',
        ], $overrides));
    }

    private function spkFor(Booking $booking): Spk
    {
        $this->actingAs($this->staff('store_manager'), 'api')->postJson('/api/staff/spks', [
            'booking_id' => $booking->id,
            'customer_name' => 'Budi',
            'vehicle_plate' => 'B 1234 XYZ',
            'vehicle_type' => 'suv',
            'checklist_items' => [['category' => 'pekerjaan', 'label' => 'PPF', 'is_checked' => true]],
        ])->assertStatus(201);

        return Spk::where('booking_id', $booking->id)->firstOrFail();
    }

    public function test_ppf_starts_with_a_four_day_estimate(): void
    {
        $this->assertSame(4, (int) $this->booking()->duration_days);
    }

    public function test_the_store_manager_sets_the_duration_from_the_spk_and_the_customer_is_told(): void
    {
        $booking = $this->booking();
        $installer = $this->staff('installer');
        $booking->installers()->attach($installer->id);
        $spk = $this->spkFor($booking);

        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$spk->id}")
            ->assertOk()
            ->assertJsonPath('duration.days', 4)
            ->assertJsonPath('duration.can_change', false);

        $this->actingAs($this->staff('store_manager'), 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 6, 'reason' => 'Cat kusam, perlu perbaikan dulu'])
            ->assertOk()
            ->assertJsonPath('duration.days', 6);

        $this->assertSame(6, (int) $booking->fresh()->duration_days);

        $note = CustomerNotification::where('customer_id', $this->customer->id)->where('title', 'Lama Pengerjaan Ditetapkan')->first();
        $this->assertNotNull($note, 'Pelanggan diberi tahu lama pengerjaan saat pertama ditetapkan dari SPK.');
        $this->assertStringContainsString('6 hari kerja', $note->body);
        $this->assertStringContainsString('Cat kusam', $note->body);
    }

    public function test_an_installer_cannot_change_the_duration(): void
    {
        $booking = $this->booking();
        $spk = $this->spkFor($booking);

        $this->actingAs($this->staff('installer'), 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 6])->assertStatus(403);
        $this->assertSame(4, (int) $booking->fresh()->duration_days);
    }

    public function test_shortening_always_works_and_extending_into_a_full_day_skips_that_day_instead_of_refusing(): void
    {
        $this->store->update(['install_capacity_per_day' => 1]);
        $mine = $this->booking(['duration_days' => 2, 'preferred_date' => now()->addDays(3)->toDateString()]);
        // Booking lain menempati hari ke-3 dari booking ini; kapasitas 1.
        $this->booking(['duration_days' => 1, 'preferred_date' => now()->addDays(5)->toDateString(), 'customer_id' => Customer::create(['name' => 'Siti', 'phone_number' => '0813' . random_int(1000000, 9999999)])->id]);
        $spk = $this->spkFor($mine);
        $manager = $this->staff('store_manager');

        // Hari ke-3 penuh: sejak 2026-11-28 hari itu dilewati (bukan ditolak). Store manager memperpanjang langsung; installer mengusulkan (lihat
        // BookingDurationExtensionTest).
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 3])->assertOk();
        $this->assertSame(3, (int) $mine->fresh()->duration_days);
        $this->assertNotEmpty($mine->fresh()->paused_dates, 'Hari penuh tercatat sebagai dilewati.');

        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 2])->assertOk();
        $this->assertSame(2, (int) $mine->fresh()->duration_days);

        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 1])->assertOk();
        $this->assertSame(1, (int) $mine->fresh()->duration_days);
    }

    public function test_light_services_and_manual_spks_have_no_adjustable_duration(): void
    {
        $light = $this->booking(['service_type' => 'Detailing', 'product_ppf' => false, 'product_detailing' => true]);
        $manager = $this->staff('store_manager');

        $spkLight = $this->spkFor($light);
        $this->actingAs($manager, 'api')->getJson("/api/staff/spks/{$spkLight->id}")->assertJsonPath('duration.can_change', false);
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spkLight->id}/duration", ['duration_days' => 2])->assertStatus(422);

        $manual = $this->actingAs($manager, 'api')->postJson('/api/staff/spks', [
            'customer_name' => 'Walk in', 'vehicle_plate' => 'B 9 ZZ', 'vehicle_type' => 'sedan',
            'checklist_items' => [['category' => 'pekerjaan', 'label' => 'PPF', 'is_checked' => true]],
        ]);

        if ($manual->status() === 201) {
            $this->actingAs($manager, 'api')->putJson('/api/staff/spks/' . $manual->json('data.id') . '/duration', ['duration_days' => 2])->assertStatus(422);
        }
    }

    public function test_the_same_duration_is_rejected_once_it_has_been_set_and_out_of_range_always(): void
    {
        $booking = $this->booking();
        $spk = $this->spkFor($booking);
        $manager = $this->staff('store_manager');

        // Penetapan pertama dengan angka yang sama diterima; mengulang angka yang sama sesudahnya ditolak.
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 4])->assertOk();
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 4])->assertStatus(422);
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 0])->assertStatus(422);
        $this->actingAs($manager, 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 15])->assertStatus(422);
    }

    public function test_setting_the_same_number_from_the_spk_tells_the_customer_and_reveals_the_duration(): void
    {
        $booking = $this->booking();
        $installer = $this->staff('installer');
        $booking->installers()->attach($installer->id);
        $spk = $this->spkFor($booking);

        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$spk->id}")->assertJsonPath('duration.confirmed', false);
        $this->assertNull($booking->fresh()->duration_set_at);
        $this->assertSame(0, CustomerNotification::where('customer_id', $this->customer->id)->where('title', 'Lama Pengerjaan Ditetapkan')->count());

        $this->actingAs($this->staff('store_manager'), 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 4])
            ->assertOk()
            ->assertJsonPath('duration.confirmed', true)
            ->assertJsonPath('message', 'Lama pengerjaan ditetapkan. Pelanggan diberi tahu.');

        $this->assertNotNull($booking->fresh()->duration_set_at);
        $note = CustomerNotification::where('customer_id', $this->customer->id)->where('title', 'Lama Pengerjaan Ditetapkan')->firstOrFail();
        $this->assertStringContainsString('4 hari kerja', $note->body);

        // Perubahan sesudahnya memakai judul "Berubah".
        $this->actingAs($this->staff('store_manager'), 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 5])->assertOk();
        $this->assertSame(1, CustomerNotification::where('customer_id', $this->customer->id)->where('title', 'Lama Pengerjaan Berubah')->count());
    }

    public function test_the_customer_does_not_see_the_duration_or_end_date_until_the_spk_sets_it(): void
    {
        $booking = $this->booking();
        $spk = $this->spkFor($booking);
        $installer = $this->staff('installer');
        $booking->installers()->attach($installer->id);

        $hidden = $this->actingAs($this->customer, 'customer')->getJson('/api/customer/bookings')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('duration_days', $hidden);
        $this->assertArrayNotHasKey('end_date', $hidden);
        $this->assertArrayNotHasKey('paused_dates', $hidden);

        $this->actingAs($this->staff('store_manager'), 'api')->putJson("/api/staff/spks/{$spk->id}/duration", ['duration_days' => 4])->assertOk();

        $shown = $this->actingAs($this->customer, 'customer')->getJson('/api/customer/bookings')->assertOk()->json('data.0');
        $this->assertSame(4, $shown['duration_days']);
        $this->assertNotNull($shown['end_date']);
    }

    public function test_confirming_the_booking_still_blocks_the_calendar_without_telling_the_customer(): void
    {
        $this->store->update(['install_capacity_per_day' => 1]);
        $booking = $this->booking(['status' => 'pending', 'duration_days' => 4]);
        $manager = $this->staff('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/confirm", ['duration_days' => 3])->assertOk();

        $this->assertSame(3, (int) $booking->fresh()->duration_days);
        $this->assertNull($booking->fresh()->duration_set_at, 'Konfirmasi belum menetapkan lama pengerjaan untuk pelanggan.');
        $this->assertSame(0, CustomerNotification::where('customer_id', $this->customer->id)->where('title', 'like', 'Lama Pengerjaan%')->count());
    }

    public function test_a_pending_booking_with_an_open_reschedule_request_cannot_be_confirmed_until_it_is_decided(): void
    {
        $booking = $this->booking(['status' => 'pending', 'duration_days' => 3, 'preferred_date' => now()->addDays(5)->toDateString()]);
        $manager = $this->staff('store_manager');
        $request = \App\Models\BookingRescheduleRequest::create([
            'booking_id' => $booking->id, 'customer_id' => $this->customer->id, 'requested_date' => now()->addDays(9)->toDateString(), 'reason' => 'Ada keperluan', 'status' => 'pending',
        ]);

        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/confirm", ['duration_days' => 3])
            ->assertStatus(422)
            ->assertSee('jadwal ulang');
        $this->assertSame('pending', $booking->fresh()->status);

        // Setelah pengajuan ditolak, konfirmasi berjalan seperti biasa.
        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/reschedule-request/{$request->id}/reject", ['note' => 'Tanggal itu penuh'])->assertOk();
        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/confirm", ['duration_days' => 3])->assertOk();
        $this->assertSame('confirmed', $booking->fresh()->status);
    }
}
