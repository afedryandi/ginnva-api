<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\ScrollCode;
use App\Models\ScrollCodeUsage;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * SPK (Surat Perintah Kerja) lewat endpoint mobile staff: pembuatan dari
 * booking confirmed, 1 booking = 1 SPK, scoping toko/installer, update
 * (checklist & titik kerusakan), dan gate lacak roll saat SPK ditandai selesai.
 */
class SpkApiFlowTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Store $otherStore;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['store_manager', 'installer', 'partner'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]);
    }

    private function staff(string $role, ?Store $store = null): User
    {
        $user = User::create([
            'name' => ucfirst($role) . ' ' . uniqid(),
            'email' => uniqid() . '@test.local',
            'password' => 'x',
            'store_id' => ($store ?? $this->store)->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(array $overrides = [], ?Store $store = null): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(),
            'customer_id'    => $customer->id,
            'store_id'       => ($store ?? $this->store)->id,
            'service_type'   => 'Pelindung Cat (PPF)',
            'product_ppf'    => true,
            'preferred_date' => now()->addDays(3)->toDateString(),
            'status'         => 'confirmed',
        ], $overrides));
    }

    private function payload(Booking $booking, array $overrides = []): array
    {
        return array_merge([
            'booking_id'      => $booking->id,
            'customer_name'   => 'Budi',
            'vehicle_plate'   => 'B 1234 XYZ',
            'vehicle_type'    => 'suv',
            'checklist_items' => [
                ['category' => 'pekerjaan', 'label' => 'PPF', 'is_checked' => true],
                ['category' => 'perlengkapan', 'label' => 'STNK', 'is_checked' => true],
            ],
            'damage_marks'    => [
                ['x_percent' => 20.5, 'y_percent' => 40, 'code' => 'B', 'note' => 'Baret pintu kiri'],
            ],
        ], $overrides);
    }

    private function createSpk(Booking $booking, ?User $by = null): Spk
    {
        $this->actingAs($by ?? $this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->payload($booking))
            ->assertStatus(201);

        return Spk::where('booking_id', $booking->id)->firstOrFail();
    }

    public function test_checklist_template_is_available(): void
    {
        $this->actingAs($this->staff('store_manager'), 'api')
            ->getJson('/api/staff/spks/checklist-template')
            ->assertSuccessful()
            ->assertJsonStructure(['data' => ['pekerjaan', 'extra_service', 'perlengkapan']]);
    }

    public function test_staff_creates_spk_for_confirmed_booking_with_checklist_and_damage_marks(): void
    {
        $booking = $this->booking();

        $response = $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->payload($booking))
            ->assertStatus(201);

        $spk = Spk::findOrFail($response->json('data.id'));
        $this->assertStringStartsWith("SPK/{$this->store->id}/", $spk->spk_number);
        $this->assertSame($this->store->id, $spk->store_id);
        $this->assertSame('B 1234 XYZ', $spk->vehicle_plate);
        // Uraian Pekerjaan: 4 butir bawaan (dari booking), ditambah perlengkapan yang dikirim.
        $this->assertCount(5, $spk->checklistItems);
        $this->assertCount(1, $spk->damageMarks);
        $this->assertSame('B', $spk->damageMarks->first()->code);
    }

    public function test_the_spk_form_pulls_customer_vehicle_and_notes_from_the_booking(): void
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'address' => 'Jl. Mawar 5']);
        $booking = $this->booking([
            'customer_id' => $customer->id, 'customer_name' => 'Budi Santoso', 'phone_number' => '0812999',
            'vehicle_plate' => 'B 1234 XYZ', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_variant' => 'VRZ',
            'vehicle_year' => 2022, 'notes' => 'Minta cepat selesai',
        ]);

        $data = \App\Services\SpkService::prefillFromBooking($booking);

        $this->assertSame('Budi Santoso', $data['customer_name']);
        $this->assertSame('0812999', $data['phone_number']);
        $this->assertSame('Jl. Mawar 5', $data['address']);
        $this->assertSame('B 1234 XYZ', $data['vehicle_plate']);
        $this->assertSame('Toyota', $data['vehicle_brand'], 'Merek hanya merek.');
        $this->assertSame('Fortuner', $data['vehicle_model']);
        $this->assertSame('VRZ', $data['vehicle_variant']);
        $this->assertEquals(2022, $data['vehicle_year']);
        $this->assertSame('Minta cepat selesai', $data['notes']);
    }

    public function test_the_mobile_form_gets_the_same_prefill_as_the_panel_with_the_ordered_work_items(): void
    {
        $booking = $this->booking([
            'vehicle_plate' => 'B 1234 XYZ', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner', 'vehicle_year' => 2022,
            'notes' => 'Minta cepat selesai', 'product_kaca_film' => true,
        ]);

        $this->actingAs($this->staff('store_manager'), 'api')->getJson("/api/staff/spks/prefill-from-booking?booking_id={$booking->id}")
            ->assertOk()
            ->assertJsonPath('data.fields.vehicle_plate', 'B 1234 XYZ')
            ->assertJsonPath('data.fields.vehicle_brand', 'Toyota')
            ->assertJsonPath('data.fields.vehicle_model', 'Fortuner')
            ->assertJsonPath('data.fields.notes', 'Minta cepat selesai')
            ->assertJsonPath('data.work_items', ['PPF', 'Kaca Film']);
    }

    public function test_the_prefill_follows_the_same_access_rules_as_creating_the_spk(): void
    {
        $booking = $this->booking();
        $installer = $this->staff('installer');

        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/prefill-from-booking?booking_id={$booking->id}")->assertForbidden();

        $booking->installers()->attach($installer->id);
        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/prefill-from-booking?booking_id={$booking->id}")->assertOk();

        $otherStoreManager = $this->staff('store_manager', $this->otherStore);
        // Booking toko lain bahkan tidak ditemukan (cakupan toko pada model), jadi 404, bukan 403.
        $this->actingAs($otherStoreManager, 'api')->getJson("/api/staff/spks/prefill-from-booking?booking_id={$booking->id}")->assertNotFound();
        $this->actingAs($this->staff('store_manager'), 'api')->getJson('/api/staff/spks/prefill-from-booking?booking_id=999999')->assertNotFound();
    }

    public function test_a_booking_spk_without_a_sent_customer_name_takes_it_from_the_booking(): void
    {
        $booking = $this->booking(['customer_name' => 'Budi Santoso']);

        $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->payload($booking, ['customer_name' => '']))
            ->assertStatus(201);

        $this->assertSame('Budi Santoso', Spk::where('booking_id', $booking->id)->value('customer_name'));
    }

    public function test_pulling_from_a_sparse_booking_returns_only_what_exists(): void
    {
        $booking = $this->booking();

        $data = \App\Services\SpkService::prefillFromBooking($booking);

        $this->assertArrayHasKey('customer_name', $data);
        $this->assertArrayNotHasKey('vehicle_plate', $data);
        $this->assertArrayNotHasKey('notes', $data);
    }

    public function test_a_typed_spk_number_is_ignored_because_numbers_are_always_automatic(): void
    {
        $booking = $this->booking();

        $response = $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->payload($booking, ['spk_number' => 'SPK-MANUAL-001']))
            ->assertStatus(201);

        $number = Spk::findOrFail($response->json('data.id'))->spk_number;
        $this->assertNotSame('SPK-MANUAL-001', $number);
        $this->assertStringStartsWith("SPK/{$this->store->id}/", $number);
    }

    public function test_a_blank_spk_number_still_gets_an_automatic_one(): void
    {
        $booking = $this->booking();

        $response = $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->payload($booking, ['spk_number' => '']))
            ->assertStatus(201);

        $this->assertStringStartsWith("SPK/{$this->store->id}/", Spk::findOrFail($response->json('data.id'))->spk_number);
    }

    public function test_spk_cannot_be_created_for_pending_booking_or_twice(): void
    {
        $kasir = $this->staff('store_manager');
        $pending = $this->booking(['status' => 'pending']);

        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($pending))->assertStatus(422);

        $booking = $this->booking();
        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($booking))->assertStatus(201);
        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($booking))->assertStatus(422);

        $this->assertSame(1, Spk::where('booking_id', $booking->id)->count());
    }

    public function test_spk_validation_and_partner_access(): void
    {
        $booking = $this->booking();
        $kasir = $this->staff('store_manager');

        // Nama pelanggan tetap wajib untuk SPK manual; SPK dari booking melengkapinya sendiri dari booking (tes terpisah).
        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($booking, ['booking_id' => null, 'customer_name' => '']))->assertStatus(422);
        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($booking, ['vehicle_type' => 'truk']))->assertStatus(422);
        $this->actingAs($kasir, 'api')->postJson('/api/staff/spks', $this->payload($booking, [
            'damage_marks' => [['x_percent' => 120, 'y_percent' => 10, 'code' => 'B']],
        ]))->assertStatus(422);

        $this->actingAs($this->staff('partner'), 'api')->getJson('/api/staff/spks')->assertStatus(403);
        $this->actingAs($this->staff('partner'), 'api')->postJson('/api/staff/spks', $this->payload($booking))->assertStatus(403);
    }

    public function test_store_staff_cannot_create_or_open_spk_of_another_store(): void
    {
        $otherBooking = $this->booking([], $this->otherStore);
        $kasirA = $this->staff('store_manager');

        // Booking toko lain tidak terlihat sama sekali oleh staf toko ini (scope toko),
        // jadi ditolak sebagai "tidak valid" tanpa membocorkan keberadaannya.
        $this->actingAs($kasirA, 'api')->postJson('/api/staff/spks', $this->payload($otherBooking))->assertStatus(422);
        $this->assertSame(0, Spk::where('booking_id', $otherBooking->id)->count());

        $otherSpk = $this->createSpk($otherBooking, $this->staff('store_manager', $this->otherStore));
        $this->actingAs($kasirA, 'api')->getJson("/api/staff/spks/{$otherSpk->id}")->assertStatus(404);
        $this->actingAs($kasirA, 'api')->putJson("/api/staff/spks/{$otherSpk->id}", ['customer_name' => 'X'])->assertStatus(404);

        $ids = collect($this->actingAs($kasirA, 'api')->getJson('/api/staff/spks')->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($otherSpk->id));
    }

    public function test_installer_only_sees_spk_of_assigned_booking_and_cannot_edit(): void
    {
        $installer = $this->staff('installer');
        $mine = $this->booking();
        $mine->installers()->attach($installer->id);
        $notMine = $this->booking();

        $kasir = $this->staff('store_manager');
        $mineSpk = $this->createSpk($mine, $kasir);
        $notMineSpk = $this->createSpk($notMine, $kasir);

        $ids = collect($this->actingAs($installer, 'api')->getJson('/api/staff/spks')->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($mineSpk->id));
        $this->assertFalse($ids->contains($notMineSpk->id));

        // Detail SPK memuat installer penugasan booking (ditampilkan di aplikasi).
        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$mineSpk->id}")
            ->assertOk()
            ->assertJsonPath('data.booking.installers.0.id', $installer->id);

        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$notMineSpk->id}")->assertStatus(404);
        $this->actingAs($installer, 'api')->putJson("/api/staff/spks/{$notMineSpk->id}/damage-marks", ['damage_marks' => []])->assertStatus(403);
        $this->actingAs($installer, 'api')->putJson("/api/staff/spks/{$mineSpk->id}", ['customer_name' => 'Budi Baru'])->assertStatus(403)->assertJsonPath('code', 'read_only_role');

        // Installer hanya melihat SPK (2026-12-21); membuat SPK baru juga ditolak.
        $another = $this->booking();
        $this->actingAs($installer, 'api')->postJson('/api/staff/spks', $this->payload($another))->assertStatus(403);
    }

    public function test_an_installer_cannot_create_an_spk_even_for_an_assigned_booking(): void
    {
        $installer = $this->staff('installer');
        $booking = $this->booking();
        $booking->installers()->attach($installer->id);

        $this->actingAs($installer, 'api')->postJson('/api/staff/spks', $this->payload($booking))->assertStatus(403)->assertJsonPath('code', 'read_only_role');

        $this->assertSame(0, \App\Models\Spk::where('booking_id', $booking->id)->count());
    }

    public function test_only_the_store_manager_and_full_access_can_create_an_spk(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('kasir', 'web');
        \Spatie\Permission\Models\Role::findOrCreate('installer_leader', 'web');

        // Staf biasa (kasir) ditolak.
        $booking = $this->booking();
        $this->actingAs($this->staff('kasir'), 'api')->postJson('/api/staff/spks', $this->payload($booking))->assertStatus(403);
        $this->assertSame(0, \App\Models\Spk::where('booking_id', $booking->id)->count());

        // Leader installer hanya melihat (2026-12-21); store manager dan direksi/super admin boleh (satu SPK per booking).
        $leaderBooking = $this->booking();
        $this->actingAs($this->staff('installer_leader'), 'api')->postJson('/api/staff/spks', $this->payload($leaderBooking))->assertStatus(403);
        $this->assertSame(0, \App\Models\Spk::where('booking_id', $leaderBooking->id)->count());

        foreach (['store_manager', 'super_admin'] as $role) {
            $b = $this->booking();
            $this->actingAs($this->staff($role), 'api')->postJson('/api/staff/spks', $this->payload($b))->assertStatus(201);
        }
    }

    private function manualPayload(array $overrides = []): array
    {
        $payload = $this->payload($this->booking(), $overrides);
        unset($payload['booking_id']);

        return $payload;
    }

    public function test_an_spk_can_be_created_manually_without_a_booking(): void
    {
        $installer = $this->staff('store_manager');

        $id = $this->actingAs($installer, 'api')
            ->postJson('/api/staff/spks', $this->manualPayload(['customer_name' => 'Pelanggan Walk-in']))
            ->assertStatus(201)
            ->json('data.id');

        $spk = Spk::findOrFail($id);
        $this->assertNull($spk->booking_id);
        $this->assertSame($this->store->id, $spk->store_id);
        $this->assertSame($installer->id, $spk->created_by);
    }

    public function test_a_manual_spk_is_visible_to_its_creator_and_to_the_assigned_installers_only(): void
    {
        $creator = $this->staff('store_manager');
        $assigned = $this->staff('installer');
        $outsider = $this->staff('installer');

        $id = $this->actingAs($creator, 'api')
            ->postJson('/api/staff/spks', $this->manualPayload(['installer_ids' => [$assigned->id]]))
            ->assertStatus(201)
            ->json('data.id');

        foreach ([$creator, $assigned] as $allowed) {
            $ids = collect($this->actingAs($allowed, 'api')->getJson('/api/staff/spks')->json('data'))->pluck('id');
            $this->assertTrue($ids->contains($id));
            $this->actingAs($allowed, 'api')->getJson("/api/staff/spks/{$id}")->assertSuccessful();
        }

        $this->assertFalse(collect($this->actingAs($outsider, 'api')->getJson('/api/staff/spks')->json('data'))->pluck('id')->contains($id));
        $this->actingAs($outsider, 'api')->getJson("/api/staff/spks/{$id}")->assertStatus(404);
    }

    public function test_manual_spk_installers_must_be_from_the_same_store(): void
    {
        $foreign = $this->staff('installer', $this->otherStore);

        $this->actingAs($this->staff('store_manager'), 'api')
            ->postJson('/api/staff/spks', $this->manualPayload(['installer_ids' => [$foreign->id]]))
            ->assertStatus(422);
    }

    public function test_the_assignable_installers_list_covers_the_own_store_only(): void
    {
        $mine = $this->staff('installer');
        $this->staff('installer', $this->otherStore);

        $names = collect($this->actingAs($this->staff('store_manager'), 'api')->getJson('/api/staff/spks/assignable-installers')->assertSuccessful()->json('data'))->pluck('id');

        $this->assertSame([$mine->id], $names->all());
    }

    public function test_a_manual_spk_can_be_linked_to_a_booking_once(): void
    {
        $manager = $this->staff('store_manager');
        $id = $this->actingAs($manager, 'api')->postJson('/api/staff/spks', $this->manualPayload())->assertStatus(201)->json('data.id');

        $booking = $this->booking();
        $this->actingAs($manager, 'api')
            ->putJson("/api/staff/spks/{$id}", ['customer_name' => 'Budi', 'booking_id' => $booking->id])
            ->assertSuccessful();

        $this->assertSame($booking->id, Spk::findOrFail($id)->booking_id);

        // Sudah terikat: tidak bisa dipindah ke booking lain.
        $other = $this->booking();
        $this->actingAs($manager, 'api')
            ->putJson("/api/staff/spks/{$id}", ['customer_name' => 'Budi', 'booking_id' => $other->id])
            ->assertStatus(422);

        // Booking yang sudah punya SPK tidak bisa ditautkan lagi.
        $second = $this->actingAs($manager, 'api')->postJson('/api/staff/spks', $this->manualPayload())->assertStatus(201)->json('data.id');
        $this->actingAs($manager, 'api')
            ->putJson("/api/staff/spks/{$second}", ['customer_name' => 'Budi', 'booking_id' => $booking->id])
            ->assertStatus(422);
    }

    public function test_update_replaces_checklist_and_only_touches_damage_marks_when_sent(): void
    {
        $spk = $this->createSpk($this->booking());
        $kasir = $this->staff('store_manager');

        // Tanpa kunci damage_marks: titik kerusakan lama tetap ada.
        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}", [
            'customer_name'   => 'Budi Revisi',
            'address'         => 'Jl. Revisi 9',
            'checklist_items' => [
                ['category' => 'pekerjaan', 'label' => 'Kaca Film', 'is_checked' => true], // diabaikan: mengikuti booking
                ['category' => 'extra_service', 'label' => 'Glass Cleaning', 'is_checked' => true],
            ],
        ])->assertSuccessful();

        $fresh = $spk->fresh(['checklistItems', 'damageMarks']);
        $this->assertSame('Jl. Revisi 9', $fresh->address, 'Alamat milik SPK, bisa diubah.');
        $this->assertSame('Budi', $fresh->customer_name, 'Nama pelanggan dibaca dari booking, bukan dari isian SPK.');
        $this->assertSame(['Glass Cleaning'], $fresh->checklistItems->where('category', 'extra_service')->pluck('label')->all(), 'Extra Service diganti penuh.');
        $this->assertSame([], $fresh->checklistItems->where('category', 'perlengkapan')->pluck('label')->all(), 'Perlengkapan yang tidak dikirim terhapus.');
        $this->assertSame(['PPF'], $fresh->checklistItems->where('category', 'pekerjaan')->where('is_checked', true)->pluck('label')->all(), 'Uraian Pekerjaan tetap mengikuti booking.');
        $this->assertCount(1, $fresh->damageMarks);

        // Dengan damage_marks kosong: titik dihapus.
        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}", [
            'customer_name' => 'Budi Revisi',
            'damage_marks'  => [],
        ])->assertSuccessful();
        $this->assertCount(0, $spk->fresh('damageMarks')->damageMarks);
    }

    public function test_damage_marks_endpoint_validates_and_saves(): void
    {
        $spk = $this->createSpk($this->booking());
        $kasir = $this->staff('store_manager');

        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}/damage-marks", [
            'damage_marks' => [['x_percent' => 10, 'y_percent' => 10, 'code' => 'ZZ']],
        ])->assertStatus(422);

        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}/damage-marks", [
            'damage_marks' => [
                ['x_percent' => 10, 'y_percent' => 20, 'code' => 'P'],
                ['x_percent' => 60, 'y_percent' => 70, 'code' => 'OS', 'note' => 'Over spray bumper'],
            ],
        ])->assertSuccessful();

        $this->assertCount(2, $spk->fresh('damageMarks')->damageMarks);
    }

    public function test_spk_with_batch_tracked_product_cannot_be_completed_without_roll_usage(): void
    {
        $product = FilmProduct::create([
            'sku' => 'PPF-TRACK', 'name' => 'PPF Lacak Roll', 'product_type' => 'ppf',
            'position' => 'all', 'base_price' => 1_000_000, 'is_active' => true, 'tracks_batch' => true,
        ]);
        $booking = $this->booking(['film_product_id' => $product->id]);
        $spk = $this->createSpk($booking);
        $kasir = $this->staff('store_manager');

        $complete = ['customer_name' => 'Budi', 'checked_out_at' => now()->toDateTimeString()];

        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}", $complete)->assertStatus(422);
        $this->assertNull($spk->fresh()->checked_out_at);

        $scrollCode = ScrollCode::create([
            'code' => 'SC-TEST-' . uniqid(), 'status' => 'allocated', 'total_length_meters' => 15, 'purchase_cost' => 1_500_000,
        ]);
        ScrollCodeUsage::create(['scroll_code_id' => $scrollCode->id, 'booking_id' => $booking->id, 'meters' => 3]);

        $this->actingAs($kasir, 'api')->putJson("/api/staff/spks/{$spk->id}", $complete)->assertSuccessful();
        $this->assertNotNull($spk->fresh()->checked_out_at);
    }

    public function test_spk_without_batch_tracked_product_can_be_completed(): void
    {
        $spk = $this->createSpk($this->booking());

        $this->actingAs($this->staff('store_manager'), 'api')
            ->putJson("/api/staff/spks/{$spk->id}", ['customer_name' => 'Budi', 'checked_out_at' => now()->toDateTimeString()])
            ->assertSuccessful();

        $this->assertNotNull($spk->fresh()->checked_out_at);
    }

    public function test_spk_numbers_are_unique_and_sequential_per_store_per_day(): void
    {
        $kasir = $this->staff('store_manager');
        $numbers = [];
        foreach (range(1, 3) as $i) {
            $numbers[] = $this->createSpk($this->booking(), $kasir)->spk_number;
        }

        $this->assertCount(3, array_unique($numbers));
        $this->assertStringEndsWith('0001', $numbers[0]);
        $this->assertStringEndsWith('0003', $numbers[2]);
    }

    public function test_staff_without_spk_menu_access_is_forbidden_but_installer_is_not(): void
    {
        $booking = $this->booking();
        $spk = $this->createSpk($booking);

        $noSpkMenu = User::create([
            'name' => 'Tanpa Menu SPK', 'email' => uniqid() . '@test.local', 'password' => 'x',
            'store_id' => $this->store->id, 'menu_access' => ['SomeOtherResource'],
        ]);
        $noSpkMenu->assignRole('store_manager');

        $this->actingAs($noSpkMenu, 'api')->getJson('/api/staff/spks')->assertStatus(403);
        $this->actingAs($noSpkMenu, 'api')->getJson("/api/staff/spks/{$spk->id}")->assertStatus(403);
        $this->actingAs($noSpkMenu, 'api')->postJson('/api/staff/spks', $this->payload($this->booking()))->assertStatus(403);

        // Installer yang ditugaskan tetap bisa, walau menu_access dibatasi.
        $installer = User::create([
            'name' => 'Installer', 'email' => uniqid() . '@test.local', 'password' => 'x',
            'store_id' => $this->store->id, 'menu_access' => ['SomeOtherResource'],
        ]);
        $installer->assignRole('installer');
        $booking->installers()->attach($installer->id);

        $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$spk->id}")->assertSuccessful();
    }

    public function test_installer_leader_has_every_installer_access_without_menu_ticks(): void
    {
        Role::findOrCreate('installer_leader', 'web');

        $booking = $this->booking();
        $spk = $this->createSpk($booking);
        $otherStoreSpk = $this->createSpk($this->booking([], $this->otherStore), $this->staff('store_manager', $this->otherStore));

        // Menu dibatasi ke hal lain: tetap boleh SPK dan Booking karena perannya (keputusan pemilik 2026-12-07).
        $leader = User::create([
            'name' => 'Leader', 'email' => uniqid() . '@test.local', 'password' => 'x',
            'store_id' => $this->store->id, 'menu_access' => ['SomeOtherResource'],
        ]);
        $leader->assignRole('installer_leader');

        $this->assertTrue($leader->hasSpkAccess());
        $this->assertTrue($leader->hasBookingAccess());
        // ...tetapi membuat booking tetap butuh menu Booking.
        $this->assertFalse($leader->hasBookingMenu());

        $ids = collect($this->actingAs($leader, 'api')->getJson('/api/staff/spks')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($spk->id));
        $this->assertFalse($ids->contains($otherStoreSpk->id));

        $this->actingAs($leader, 'api')->getJson("/api/staff/spks/{$spk->id}")->assertSuccessful();
        $this->actingAs($leader, 'api')->getJson("/api/staff/spks/{$otherStoreSpk->id}")->assertNotFound();
    }
}
