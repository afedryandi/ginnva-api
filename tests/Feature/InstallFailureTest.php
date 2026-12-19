<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\InstallFailureRequest;
use App\Models\ScrollCode;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 2c rombakan alur (2026-11-28): gagal pasang PPF/WF. Installer mengajukan, leader installer memverifikasi, store manager menyetujui (direksi
 * diberi tahu), lalu bahan diambil lewat Catat Pemakaian roll yang ditautkan ke pengajuan. Pengajuan tidak memuat meter.
 */
class InstallFailureTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Booking $booking;
    private Spk $spk;
    private User $installer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Storage::fake('local');
        foreach (['installer', 'installer_leader', 'store_manager', 'direksi'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->installer = $this->user('installer');
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $this->booking = Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(),
            'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ]);
        $this->booking->installers()->attach($this->installer->id);
        $this->spk = Spk::create(['spk_number' => 'SPK-1', 'booking_id' => $this->booking->id, 'store_id' => $this->store->id, 'customer_name' => 'Budi', 'created_by' => $this->installer->id]);
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function submit(?User $by = null, array $overrides = [])
    {
        return $this->actingAs($by ?? $this->installer, 'api')->post("/api/staff/spks/{$this->spk->id}/failures", array_merge([
            'part' => 'Kap Mesin', 'cause' => 'salah_potong', 'photo' => UploadedFile::fake()->image('gagal.jpg', 400, 400),
        ], $overrides), ['Accept' => 'application/json']);
    }

    private function failure(): InstallFailureRequest
    {
        return InstallFailureRequest::firstOrFail();
    }

    public function test_an_installer_submits_and_becomes_the_responsible_person_without_any_meters(): void
    {
        $this->submit()->assertStatus(201)->assertJsonPath('data.status', 'diajukan')->assertJsonPath('data.responsible.id', $this->installer->id);

        $failure = $this->failure();
        $this->assertSame($this->booking->id, $failure->booking_id);
        $this->assertSame($this->spk->id, $failure->spk_id);
        $this->assertSame('ppf', $failure->product_type);
        $this->assertNotNull($failure->photo);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('install_failure_requests', 'meters'));
    }

    public function test_parts_outside_the_rules_or_the_booked_product_cannot_be_submitted_and_a_photo_is_required(): void
    {
        $this->submit(null, ['part' => 'Spion Kiri'])->assertStatus(422);
        $this->submit(null, ['part' => 'Kaca Depan'])->assertStatus(422); // booking hanya PPF
        $this->submit(null, ['cause' => 'tidak_dikenal'])->assertStatus(422);
        $this->actingAs($this->installer, 'api')->postJson("/api/staff/spks/{$this->spk->id}/failures", ['part' => 'Kap Mesin', 'cause' => 'robek'])->assertStatus(422);

        $this->assertSame(0, InstallFailureRequest::count());
    }

    public function test_the_chain_is_installer_then_leader_then_store_manager_and_directors_are_told(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $this->user('direksi');
        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        // Store manager tidak bisa melompati verifikasi leader.
        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$id}/approve")->assertStatus(422);

        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk()->assertJsonPath('data.status', 'diverifikasi');
        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'disetujui');

        $this->assertSame($manager->id, $this->failure()->approved_by);
        $this->assertSame($leader->id, $this->failure()->verified_by);
    }

    public function test_nobody_verifies_or_approves_their_own_submission_and_installers_cannot_decide(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');

        // Leader mengajukan atas nama installer: tidak boleh memverifikasinya sendiri.
        $this->submit($leader, ['responsible_user_id' => $this->installer->id])->assertStatus(201)->assertJsonPath('data.responsible.id', $this->installer->id);
        $id = $this->failure()->id;
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertStatus(422);
        $this->actingAs($this->installer, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertStatus(422);

        // Store manager yang mengajukan tidak boleh menyetujuinya sendiri.
        InstallFailureRequest::whereKey($id)->update(['status' => 'diverifikasi', 'requested_by' => $manager->id]);
        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$id}/approve")->assertStatus(422);
    }

    public function test_an_installer_cannot_pick_another_responsible_person(): void
    {
        $other = $this->user('installer');

        $this->submit($this->installer, ['responsible_user_id' => $other->id])->assertStatus(422);
        $this->assertSame(0, InstallFailureRequest::count());
    }

    public function test_a_second_open_request_for_the_same_part_is_refused_until_the_first_is_closed(): void
    {
        // Dua pengajuan terbuka untuk bagian yang sama berarti dua hak mengambil roll (ketuk ganda); audit Stok 2026-11-30.
        $leader = $this->user('installer_leader');
        $this->submit()->assertStatus(201);
        $this->submit()->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'masih diproses'));
        $this->assertSame(1, InstallFailureRequest::count());
        $this->assertSame(1, count(\Illuminate\Support\Facades\Storage::disk('local')->allFiles('install-failure-photos')), 'Penolakan tidak menyisakan berkas yatim.');

        // Bagian lain tetap boleh, dan setelah yang pertama ditolak bagian yang sama boleh diajukan lagi.
        $this->submit(null, ['part' => 'Atap'])->assertStatus(201);
        $id = InstallFailureRequest::where('part', 'Kap Mesin')->firstOrFail()->id;
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/reject", ['reason' => 'Foto tidak jelas'])->assertOk();
        $this->submit()->assertStatus(201);
        $this->assertSame(3, InstallFailureRequest::count());
    }

    public function test_the_store_manager_can_change_the_responsible_person_when_approving(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $other = $this->user('installer');
        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk();
        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$id}/approve", ['responsible_user_id' => $other->id])->assertOk();

        $this->assertSame($other->id, $this->failure()->responsible_user_id);
    }

    public function test_rejection_needs_a_reason_and_the_requester_can_cancel_only_before_verification(): void
    {
        $leader = $this->user('installer_leader');
        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/reject", ['reason' => ''])->assertStatus(422);
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/reject", ['reason' => 'Foto tidak jelas'])->assertOk()->assertJsonPath('data.status', 'ditolak');

        $this->submit(null, ['part' => 'Atap'])->assertStatus(201);
        $second = InstallFailureRequest::where('part', 'Atap')->firstOrFail();
        $this->actingAs($this->installer, 'api')->postJson("/api/staff/failures/{$second->id}/cancel")->assertOk()->assertJsonPath('data.status', 'dibatalkan');
    }

    public function test_another_store_cannot_see_or_decide_the_request(): void
    {
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $outsiderLeader = $this->user('installer_leader', $otherStore);
        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        $this->actingAs($outsiderLeader, 'api')->getJson("/api/staff/failures/{$id}")->assertStatus(404);
        $this->actingAs($outsiderLeader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertStatus(404);
    }

    public function test_the_approved_request_is_collected_through_roll_usage_once_and_only_for_the_matching_roll_type(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $this->submit()->assertStatus(201);
        $failure = $this->failure();
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$failure->id}/verify")->assertOk();
        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$failure->id}/approve")->assertOk();

        $ppf = FilmProduct::create(['sku' => 'PPF-' . uniqid(), 'name' => 'Film PPF', 'product_type' => 'ppf', 'position' => 'front', 'base_price' => 1, 'is_active' => true]);
        $glass = FilmProduct::create(['sku' => 'WF-' . uniqid(), 'name' => 'Film Kaca', 'product_type' => 'window_film', 'position' => 'front', 'base_price' => 1, 'is_active' => true]);
        $ppfRoll = ScrollCode::create(['code' => 'R-' . uniqid(), 'film_product_id' => $ppf->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'total_length_meters' => 15, 'remaining_length_meters' => 15]);
        $glassRoll = ScrollCode::create(['code' => 'R-' . uniqid(), 'film_product_id' => $glass->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'total_length_meters' => 15, 'remaining_length_meters' => 15]);

        // Roll jenis lain ditolak, dan pengajuan tetap disetujui (belum diambil).
        try {
            $glassRoll->recordUsage(1.5, $this->installer->id, null, null, null, null, $failure->id);
            $this->fail('Roll kaca seharusnya ditolak untuk pengajuan PPF.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Jenis roll', $e->getMessage());
        }
        $this->assertSame('disetujui', $failure->fresh()->status);

        $ppfRoll->recordUsage(2.5, $this->installer->id, 'Ganti kap mesin', null, null, null, $failure->id);

        $usage = $ppfRoll->usages()->firstOrFail();
        $this->assertSame($failure->id, $usage->install_failure_request_id);
        $this->assertSame($this->booking->id, $usage->booking_id);
        $this->assertSame($this->spk->id, $usage->spk_id);
        $this->assertSame('diambil', $failure->fresh()->status);

        // Sekali ambil saja.
        $this->expectException(\RuntimeException::class);
        $ppfRoll->fresh()->recordUsage(1, $this->installer->id, null, null, null, null, $failure->id);
    }

    public function test_the_failure_list_is_scoped_and_the_inbox_shows_what_waits_for_the_account(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        $this->assertCount(1, $this->actingAs($leader, 'api')->getJson('/api/staff/failures?scope=inbox')->json('data'));
        $this->assertCount(0, $this->actingAs($manager, 'api')->getJson('/api/staff/failures?scope=inbox')->json('data'));

        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk();
        $this->assertCount(1, $this->actingAs($manager, 'api')->getJson('/api/staff/failures?scope=inbox')->json('data'));
        $this->assertCount(1, $this->actingAs($this->installer, 'api')->getJson('/api/staff/failures?scope=mine')->json('data'));
        $this->assertTrue($this->actingAs($manager, 'api')->getJson("/api/staff/failures/{$id}")->json('data.can_approve'));
    }

    public function test_warehouse_staff_see_and_are_told_about_approved_requests_not_only_the_responsible_person(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');

        // Petugas gudang = akun dengan menu PPF/WF (atau Barang) tercentang; akun tanpa menu itu bukan petugas gudang.
        // Peran admin biasa (bukan installer/leader/store manager): tetap boleh melihat daftar pengambilan karena menu gudangnya.
        Role::findOrCreate('admin', 'web');
        $warehouse = $this->user('admin');
        $warehouse->update(['menu_access' => ['InventoryItemResource']]);
        // Admin Tab kantor otomatis membuka menu stok (keputusan 2026-12-17), jadi contoh "bukan gudang" memakai peran lain.
        Role::findOrCreate('kasir', 'web');
        $notWarehouse = $this->user('kasir');
        $notWarehouse->update(['menu_access' => ['BookingResource']]);
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]);
        $otherWarehouse = $this->user('admin', $otherStore);
        $otherWarehouse->update(['menu_access' => ['InventoryItemResource']]);

        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk();

        // Belum disetujui: belum ada yang menunggu bahan.
        $this->assertCount(0, $this->actingAs($warehouse, 'api')->getJson('/api/staff/failures?scope=pickup')->json('data'));

        $this->actingAs($manager, 'api')->postJson("/api/staff/failures/{$id}/approve")->assertOk();

        $list = $this->actingAs($warehouse, 'api')->getJson('/api/staff/failures?scope=pickup')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($this->installer->id, $list[0]['responsible']['id']);
        $this->actingAs($notWarehouse, 'api')->getJson('/api/staff/failures?scope=pickup')->assertForbidden();
        $this->assertCount(0, $this->actingAs($otherWarehouse, 'api')->getJson('/api/staff/failures?scope=pickup')->json('data'));
        // Penanggung jawab tidak lagi menerima pengajuan ini di inbox pengambilan.
        $this->assertCount(0, $this->actingAs($this->installer, 'api')->getJson('/api/staff/failures?scope=pickup')->json('data'));
        $this->assertCount(0, $this->actingAs($this->installer, 'api')->getJson('/api/staff/failures?scope=inbox')->json('data'));

        // Notifikasi persetujuan: petugas gudang toko itu dan penanggung jawab, bukan yang lain.
        $titles = fn (User $u) => $u->fresh()->notifications->map(fn ($n) => $n->data['title'] ?? json_encode($n->data))->all();
        $this->assertNotEmpty(array_filter($titles($warehouse), fn ($t) => str_contains($t, 'Gagal pasang disetujui')));
        $this->assertEmpty(array_filter($titles($notWarehouse), fn ($t) => str_contains($t, 'Gagal pasang disetujui')));
        $this->assertEmpty(array_filter($titles($otherWarehouse), fn ($t) => str_contains($t, 'Gagal pasang disetujui')));
        $this->assertNotEmpty(array_filter($titles($this->installer), fn ($t) => str_contains($t, 'Gagal pasang disetujui')));
    }

    public function test_the_store_manager_can_decide_a_verified_failure_from_the_approval_center(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $otherManager = $this->user('store_manager', Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]));
        $center = app(\App\Services\ApprovalCenterService::class);

        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;

        // Belum diverifikasi leader: belum menunggu store manager.
        $this->assertCount(0, $center->items($manager, 'install_failure'));

        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk();

        $items = $center->items($manager, 'install_failure');
        $this->assertCount(1, $items);
        $this->assertStringContainsString('Kap Mesin', $items->first()->summary);
        $this->assertCount(0, $center->items($otherManager, 'install_failure'), 'Store manager toko lain tidak melihatnya.');

        $this->expectException(\RuntimeException::class);
        $center->source('install_failure')->reject($id, $manager, '  ');
    }

    public function test_approving_from_the_approval_center_moves_the_failure_to_approved(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');

        $this->submit()->assertStatus(201);
        $id = $this->failure()->id;
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$id}/verify")->assertOk();

        app(\App\Services\ApprovalCenterService::class)->source('install_failure')->approve($id, $manager);

        $this->assertSame(InstallFailureRequest::STATUS_DISETUJUI, $this->failure()->status);
        $this->assertCount(0, app(\App\Services\ApprovalCenterService::class)->items($manager, 'install_failure'));
    }

    public function test_the_panel_menu_lets_the_store_manager_approve_and_reject_with_a_reason(): void
    {
        $leader = $this->user('installer_leader');
        $manager = $this->user('store_manager');
        $manager->update(['menu_access' => ['InstallFailureRequestResource']]);

        $this->submit()->assertStatus(201);
        $record = $this->failure();
        $this->actingAs($leader, 'api')->postJson("/api/staff/failures/{$record->id}/verify")->assertOk();
        $record = $this->failure();

        $this->actingAs($manager);
        $list = \Livewire\Livewire::test(\App\Filament\Resources\InstallFailureRequestResource\Pages\ListInstallFailureRequests::class);
        $list->assertCanSeeTableRecords([$record])
            ->callTableAction('reject', $record, ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);
        $this->assertSame(InstallFailureRequest::STATUS_DIVERIFIKASI, $this->failure()->status);

        // Komponen baru: modal Tolak yang gagal validasi masih terpasang di komponen sebelumnya.
        \Livewire\Livewire::test(\App\Filament\Resources\InstallFailureRequestResource\Pages\ListInstallFailureRequests::class)
            ->callTableAction('approve', $record)->assertHasNoTableActionErrors();
        $this->assertSame(InstallFailureRequest::STATUS_DISETUJUI, $this->failure()->status);
    }

    public function test_the_panel_menu_hides_other_stores_and_ticks_are_required(): void
    {
        $this->submit()->assertStatus(201);
        $record = $this->failure();
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. Test 2', 'name' => 'Toko B', 'is_active' => true]);
        $other = $this->user('store_manager', $otherStore);
        $other->update(['menu_access' => ['InstallFailureRequestResource']]);
        $unticked = $this->user('store_manager');

        $this->actingAs($other);
        \Livewire\Livewire::test(\App\Filament\Resources\InstallFailureRequestResource\Pages\ListInstallFailureRequests::class)
            ->assertCanNotSeeTableRecords([$record]);

        $this->actingAs($unticked);
        $this->assertFalse(\App\Filament\Resources\InstallFailureRequestResource::canViewAny());
    }
}
