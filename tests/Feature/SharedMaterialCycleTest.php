<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\SharedMaterialCycle;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingCogsService;
use App\Services\MonthlyJobReportService;
use App\Services\SharedMaterialCycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Siklus kemasan bahan pakai bersama (permintaan pemilik 2026-11-30): tabung semprot 400 ml dan clay tidak bisa diambil sedikit-sedikit dan pemakaiannya per mobil
 * tidak pasti. Yang dicatat adalah berapa booking yang dilayani satu kemasan sampai habis; biayanya dibagi ke booking itu. Satu kemasan terbuka per bahan per toko.
 */
class SharedMaterialCycleTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $creator;
    private RawMaterial $spray;
    private SharedMaterialCycleService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dikunci: tanggal booking dan laporan bulanan di tes ini tetap (November 2026), jadi siklus yang dibuka "sekarang" harus ikut November.
        Carbon::setTestNow('2026-11-25 10:00:00');
        Http::fake();
        config(['features.finance' => false]);
        foreach (['installer', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->creator = $this->user('store_manager');
        // Tabung 400 ml seharga Rp50.000 = Rp125 per ml.
        $this->spray = RawMaterial::create(['name' => 'Semprotan Tabung', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 4000, 'unit_cost' => 125, 'withdrawal_multiple' => 400, 'is_shared_pack' => true]);
        $this->service = app(SharedMaterialCycleService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function booking(string $status = 'confirmed', ?string $completedAt = null): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $booking = Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id, 'service_type' => 'Detailing', 'product_detailing' => true,
            'preferred_date' => '2026-11-10', 'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812',
        ]);

        if ($status === 'completed') {
            $booking->forceFill(['status' => 'completed', 'completed_at' => $completedAt ?? '2026-11-20 15:00:00'])->saveQuietly();
        }

        return $booking->fresh();
    }

    /** Memo yang mengambil satu tabung (400 ml); mengembalikan barang memonya. */
    private function takeTube(float $ml = 400, ?RawMaterial $material = null): MaterialMemoItem
    {
        $material ??= $this->spray;
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-' . uniqid(), 'created_by' => $this->creator->id, 'store_id' => $this->store->id]);

        return $memo->items()->create(['item_type' => 'raw_material', 'item_id' => $material->id, 'item_name' => $material->name, 'unit' => 'ml', 'qty_taken' => $ml]);
    }

    private function mark(Booking $booking, array $materialIds): array
    {
        // Membuat/melepas booking dari siklus terbuka tiap bahan bersama lewat jalur sungguhan (Atur Booking di memo).
        $problems = [];

        foreach (RawMaterial::where('is_shared_pack', true)->get() as $material) {
            $cycle = \App\Models\SharedMaterialCycle::where('store_id', $booking->store_id)->where('raw_material_id', $material->id)->whereNull('closed_at')->first();
            $wanted = in_array($material->id, $materialIds, true);

            if (! $cycle) {
                if ($wanted) {
                    $problems[] = "{$material->name}: belum ada kemasan yang diambil di toko ini.";
                }

                continue;
            }

            $ids = $cycle->bookings()->pluck('bookings.id')->all();
            $ids = $wanted ? array_values(array_unique(array_merge($ids, [$booking->id]))) : array_values(array_diff($ids, [$booking->id]));
            $this->service->syncBookings($cycle, $ids, $this->creator);
        }

        return $problems;
    }

    public function test_taking_a_tube_opens_a_cycle_and_taking_the_next_one_leaves_the_previous_open(): void
    {
        $first = $this->takeTube();
        $cycle = SharedMaterialCycle::firstOrFail();

        $this->assertTrue($cycle->isOpen());
        $this->assertEquals(400, (float) $cycle->quantity);
        $this->assertEquals(50000.0, (float) $cycle->total_cost);
        $this->assertSame($first->id, $cycle->material_memo_item_id);

        $this->takeTube();

        $this->assertSame(2, SharedMaterialCycle::count());
        $this->assertSame(2, SharedMaterialCycle::whereNull('closed_at')->count(), 'Tabung lama baru ditutup saat ditandai habis.');
    }

    public function test_a_material_that_is_not_shared_never_opens_a_cycle(): void
    {
        $plain = RawMaterial::create(['name' => 'Lem', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 1000, 'unit_cost' => 10]);

        $this->takeTube(100, $plain);

        $this->assertSame(0, SharedMaterialCycle::count());
    }

    public function test_the_installer_ticks_the_material_per_job_and_the_booking_links_to_the_open_tube_only(): void
    {
        $booking = $this->booking();

        $problems = $this->mark($booking, [$this->spray->id]);
        $this->assertSame(['Semprotan Tabung: belum ada kemasan yang diambil di toko ini.'], $problems, 'Belum pernah diambil, tidak bisa dicentang.');

        $this->takeTube();
        $this->assertSame([], $this->mark($booking, [$this->spray->id]));
        $this->assertSame(1, SharedMaterialCycle::firstOrFail()->bookingCount());

        $this->mark($booking, []);
        $this->assertSame(0, SharedMaterialCycle::firstOrFail()->bookingCount(), 'Centang dilepas.');
    }

    public function test_the_cost_of_a_finished_tube_is_split_across_the_bookings_it_served_and_an_open_tube_is_not_split_yet(): void
    {
        $this->takeTube();
        $bookings = collect(range(1, 4))->map(fn () => $this->booking('completed'));
        foreach ($bookings as $booking) {
            $this->mark($booking, [$this->spray->id]);
        }

        $open = SharedMaterialCycle::firstOrFail();
        $this->assertNull($open->costPerBooking(), 'Tabung masih dipakai: biaya per booking belum dibagi.');
        $this->assertEquals(0.0, $this->service->sharesForBookings([$bookings[0]->id])[$bookings[0]->id]['share']);
        $this->assertTrue($this->service->sharesForBookings([$bookings[0]->id])[$bookings[0]->id]['open']);

        $this->service->closeManually(SharedMaterialCycle::firstOrFail()); // tabung pertama habis

        $this->assertEquals(12500.0, $open->fresh()->costPerBooking(), 'Rp50.000 dibagi 4 booking.');
        $this->assertEquals(12500.0, $this->service->sharesForBookings([$bookings[0]->id])[$bookings[0]->id]['share']);
    }

    public function test_the_booking_cost_has_the_share_but_not_the_whole_tube_charged_through_its_memo(): void
    {
        $memoItem = $this->takeTube();
        $booking = $this->booking('completed');
        $memoItem->memo->update(['booking_id' => $booking->id]);
        $this->mark($booking, [$this->spray->id]);
        $this->mark($this->booking('completed'), [$this->spray->id]);
        $this->service->closeManually(SharedMaterialCycle::firstOrFail());

        $cost = app(BookingCogsService::class)->forBookings([$booking->id])[$booking->id];

        $this->assertEquals(25000.0, $cost['cost'], 'Rp50.000 dibagi 2 booking, bukan Rp50.000 penuh dari memo.');
        $this->assertEquals(25000.0, $cost['parts']['raw']);
    }

    public function test_a_returned_part_lowers_the_cycle_cost_and_deleting_the_item_reopens_the_previous_tube(): void
    {
        $first = $this->takeTube();
        $second = $this->takeTube();

        $second->update(['qty_returned' => 100]);
        $this->assertEquals(300.0, (float) SharedMaterialCycle::where('material_memo_item_id', $second->id)->firstOrFail()->quantity);
        $this->assertEquals(37500.0, (float) SharedMaterialCycle::where('material_memo_item_id', $second->id)->firstOrFail()->total_cost);

        $second->delete();
        $this->assertSame(1, SharedMaterialCycle::count());
        $this->assertTrue(SharedMaterialCycle::where('material_memo_item_id', $first->id)->firstOrFail()->isOpen(), 'Tabung sebelumnya dibuka lagi.');
    }

    public function test_the_admin_sets_the_bookings_a_tube_served_from_the_memo_and_the_memo_booking_joins_automatically(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $admin = $this->user('admin');
        $admin->update(['menu_access' => ['MaterialMemoResource', 'RawMaterialResource']]);
        $own = $this->booking();
        $other = $this->booking();
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-' . uniqid(), 'created_by' => $admin->id, 'store_id' => $this->store->id, 'booking_id' => $own->id]);
        $memo->items()->create(['item_type' => 'raw_material', 'item_id' => $this->spray->id, 'item_name' => 'Spray', 'unit' => 'ml', 'qty_taken' => 400]);

        $cycles = $this->actingAs($admin, 'api')->getJson("/api/staff/memos/{$memo->id}/shared-cycles")->assertOk()->json('data');
        $this->assertCount(1, $cycles);
        $this->assertSame([$own->id], array_column($cycles[0]['bookings'], 'id'), 'Booking pada memo otomatis ikut.');

        $this->actingAs($admin, 'api')->getJson("/api/staff/memos/{$memo->id}/shared-cycles/booking-options?search=" . $other->booking_number)->assertOk()->assertJsonPath('data.0.id', $other->id);

        $this->actingAs($admin, 'api')->putJson("/api/staff/memos/{$memo->id}/shared-cycles/{$cycles[0]['id']}/bookings", ['booking_ids' => [$own->id, $other->id]])->assertOk();
        $this->assertSame(2, \App\Models\SharedMaterialCycle::findOrFail($cycles[0]['id'])->bookingCount());

        $this->actingAs($admin, 'api')->putJson("/api/staff/memos/{$memo->id}/shared-cycles/{$cycles[0]['id']}/bookings", ['booking_ids' => [999999]])->assertStatus(422);

        // Setelah kemasan habis (siklus ditutup), daftar booking terkunci supaya biaya per booking tidak berubah.
        $this->service->closeManually(\App\Models\SharedMaterialCycle::findOrFail($cycles[0]['id']), $admin);
        $this->actingAs($admin, 'api')->putJson("/api/staff/memos/{$memo->id}/shared-cycles/{$cycles[0]['id']}/bookings", ['booking_ids' => [$own->id]])->assertStatus(422);
    }

    public function test_the_memo_cycles_are_hidden_from_staff_without_access_to_the_memo(): void
    {
        $item = $this->takeTube();
        $outsider = $this->user('installer', Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]));

        $this->actingAs($outsider, 'api')->getJson("/api/staff/memos/{$item->material_memo_id}/shared-cycles")->assertStatus(404);
    }


    public function test_the_monthly_report_shows_the_allocation_the_cycle_sheet_and_an_open_tube_note(): void
    {
        $this->takeTube();
        $done = $this->booking('completed');
        $this->mark($done, [$this->spray->id]);

        $report = app(MonthlyJobReportService::class)->build(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $row = $report['pekerjaan'][0];
        $this->assertSame(0.0, $row['Alokasi Bahan Bersama']);
        $this->assertStringContainsString('belum habis', (string) $row['Keterangan']);
        $this->assertSame('Masih dipakai', $report['bahan_bersama'][0]['Status']);

        $this->service->closeManually(SharedMaterialCycle::firstOrFail());
        $report = app(MonthlyJobReportService::class)->build(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $row = $report['pekerjaan'][0];
        $this->assertEquals(50000.0, $row['Alokasi Bahan Bersama']);
        $this->assertEquals(50000.0, $row['Nilai Bahan']);

        $finished = collect($report['bahan_bersama'])->firstWhere('Status', 'Habis');
        $this->assertSame(1, $finished['Jumlah Booking Dilayani']);
        $this->assertEquals(50000.0, $finished['Biaya per Booking']);
    }

    public function test_the_panel_lists_cycles_with_the_number_of_bookings_served_and_blocks_edits(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $admin = $this->user('super_admin');
        $this->actingAs($admin, 'web');
        $this->takeTube();
        $this->mark($this->booking('completed'), [$this->spray->id]);

        \Livewire\Livewire::test(\App\Filament\Resources\SharedMaterialCycleResource\Pages\ListSharedMaterialCycles::class)
            ->assertSuccessful()
            ->assertSee('Semprotan Tabung')
            ->assertSee('Masih dipakai');

        $this->assertFalse(\App\Filament\Resources\SharedMaterialCycleResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\SharedMaterialCycleResource::canEdit(SharedMaterialCycle::first()));
    }

    public function test_the_panel_shows_which_bookings_a_cycle_served(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $this->actingAs($this->user('super_admin'), 'web');
        $this->takeTube();
        $served = $this->booking('completed');
        $notServed = $this->booking('completed');
        $this->mark($served, [$this->spray->id]);
        $cycle = SharedMaterialCycle::firstOrFail();

        \Livewire\Livewire::test(\App\Filament\Resources\SharedMaterialCycleResource\Pages\ListSharedMaterialCycles::class)
            ->mountTableAction('bookings', $cycle)
            ->assertSee($served->booking_number)
            ->assertDontSee($notServed->booking_number);
    }

    public function test_marking_a_tube_finished_closes_the_open_cycle_splits_its_cost_and_cannot_be_repeated(): void
    {
        $this->takeTube();
        $a = $this->booking('completed');
        $b = $this->booking('completed');
        $this->mark($a, [$this->spray->id]);
        $this->mark($b, [$this->spray->id]);
        $cycle = SharedMaterialCycle::firstOrFail();
        $this->assertNull($cycle->costPerBooking());

        $closed = $this->service->closeManually($cycle, $this->creator);

        $this->assertNotNull($closed->closed_at);
        $this->assertEquals(25000.0, $closed->costPerBooking(), 'Rp50.000 dibagi 2 booking.');

        try {
            $this->service->closeManually($cycle->fresh(), $this->creator);
            $this->fail('Siklus yang sudah habis tidak boleh ditutup lagi.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sudah ditandai habis', $e->getMessage());
        }

        // Tabung berikutnya membuka siklus baru; siklus lama tidak berubah.
        $this->takeTube();
        $this->assertSame(2, SharedMaterialCycle::count());
        $this->assertEquals($closed->closed_at->toDateTimeString(), $cycle->fresh()->closed_at->toDateTimeString());
        $this->assertSame(1, SharedMaterialCycle::whereNull('closed_at')->count());
    }

    public function test_a_user_with_menu_access_can_mark_a_tube_finished_from_the_panel_but_only_while_it_is_open(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $staff = $this->user('store_manager');
        $staff->update(['menu_access' => [\App\Filament\Resources\SharedMaterialCycleResource::class]]);
        $this->actingAs($staff->fresh(), 'web');
        $this->takeTube();
        $this->mark($this->booking('completed'), [$this->spray->id]);
        $cycle = SharedMaterialCycle::firstOrFail();

        \Livewire\Livewire::test(\App\Filament\Resources\SharedMaterialCycleResource\Pages\ListSharedMaterialCycles::class)
            ->assertTableActionVisible('mark_finished', $cycle)
            ->callTableAction('mark_finished', $cycle)
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($cycle->fresh()->closed_at);

        \Livewire\Livewire::test(\App\Filament\Resources\SharedMaterialCycleResource\Pages\ListSharedMaterialCycles::class)->assertTableActionHidden('mark_finished', $cycle->fresh());
    }
}
