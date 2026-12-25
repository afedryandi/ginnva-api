<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\MaterialMemo;
use App\Models\RawMaterial;
use App\Models\Store;
use App\Models\User;
use App\Services\MaterialMemoRequestService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Alur memo admin (rancangan 2026-12-17): admin mengajukan memo LENGKAP (barang, jumlah, teknisi pengambil), store manager menyetujui,
 * gudang menekan Serahkan. Stok berkurang HANYA saat Serahkan, gudang tidak boleh mengubah isi (menolak, admin mengajukan ulang).
 */
class MaterialMemoAdminFlowTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $manager;

    private User $warehouse;

    private User $technician;

    private RawMaterial $slip;

    private RawMaterial $tape;

    private MaterialMemoRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('kasir', 'web');
        Role::findOrCreate('admin', 'web');
        RawMaterial::query()->delete();
        InventoryItem::query()->delete();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->admin = $this->user('admin');
        $this->manager = $this->user('store_manager');
        $this->technician = $this->user('installer');
        $this->warehouse = $this->user('kasir', ['RawMaterialResource'], ['RawMaterialResource' => ['update', 'view']]);
        $this->slip = RawMaterial::create(['name' => 'Cairan Slip', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'liter', 'current_stock' => 10]);
        $this->tape = RawMaterial::create(['name' => 'Lakban', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'pcs', 'current_stock' => 4]);
        $this->service = app(MaterialMemoRequestService::class);
    }

    private function user(string $role, ?array $menus = null, ?array $permissions = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => $menus, 'menu_permissions' => $permissions, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function lines(float $slip = 2, float $tape = 1): array
    {
        return [
            ['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => $slip, 'note' => 'untuk PPF'],
            ['item_type' => 'raw_material', 'item_id' => $this->tape->id, 'qty' => $tape],
        ];
    }

    private function submitted(?array $lines = null): MaterialMemo
    {
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->admin->id, 'taken_by_user_id' => $this->technician->id, 'vehicle_info' => 'Avanza']);

        return $this->service->submitWithLines($memo, $lines ?? $this->lines(), 'PPF full body');
    }

    private function approved(?array $lines = null): MaterialMemo
    {
        $memo = $this->submitted($lines);
        $this->service->approve($memo, $this->manager);

        return $memo->fresh();
    }

    public function test_only_admin_can_request_a_memo_and_installers_no_longer_can(): void
    {
        $this->assertTrue($this->admin->canRequestMemo());
        $this->assertFalse($this->technician->canRequestMemo(), 'Teknisi tidak lagi mengajukan sendiri (keputusan pemilik 2026-12-17).');
        $this->assertFalse($this->manager->canRequestMemo());
    }

    public function test_submitting_stores_the_planned_lines_without_touching_stock(): void
    {
        $memo = $this->submitted();

        $this->assertSame('pending', $memo->request_status);
        $this->assertSame(2, $memo->requestLines()->count());
        $this->assertSame(0, $memo->items()->count(), 'Rencana belum menjadi item memo.');
        $this->assertEquals([10, 4], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock]);
        $this->assertSame('Cairan Slip', $memo->requestLines->first()->item_name);
        $this->assertSame('liter', $memo->requestLines->first()->unit);

        $this->service->approve($memo, $this->manager);
        $this->assertEquals(10, (float) $this->slip->fresh()->current_stock, 'Disetujui pun belum mengubah stok.');
    }

    public function test_a_bottle_multiple_is_checked_when_submitting_not_only_at_serahkan(): void
    {
        // Bahan yang dipecah ke botol 30 ml: hanya kelipatan 30 yang boleh diminta (jumlah botol x isi botol).
        $this->slip->update(['unit' => 'ml', 'withdrawal_multiple' => 30, 'current_stock' => 5000]);
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->admin->id, 'taken_by_user_id' => $this->technician->id]);

        try {
            $this->service->submitWithLines($memo, [['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => 45]], null);
            $this->fail('45 ml bukan kelipatan 30.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('kelipatan 30', $e->getMessage());
        }
        $this->assertSame(0, $memo->requestLines()->count());

        $this->service->submitWithLines($memo, [['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => 90]], null);
        $this->assertSame(1, $memo->requestLines()->count());
    }

    public function test_only_warehouse_staff_of_the_memo_store_get_the_ready_notification(): void
    {
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $otherWarehouse = $this->user('kasir', ['RawMaterialResource'], ['RawMaterialResource' => ['update', 'view']]);
        $otherWarehouse->update(['store_id' => $otherStore->id]);

        $sent = [];
        $notifier = \Mockery::mock(\App\Services\StaffNotifier::class);
        $notifier->shouldReceive('toUsers')->andReturnUsing(function ($ids, $title) use (&$sent) {
            $sent[$title] = collect($ids)->map(fn ($id) => (int) $id)->all();
        });
        $this->app->instance(\App\Services\StaffNotifier::class, $notifier);

        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->admin->id, 'taken_by_user_id' => $this->technician->id]);
        $this->service->submitWithLines($memo, $this->lines(), null);
        $this->service->approve($memo, $this->manager);

        $ready = $sent['Memo Barang Siap Diserahkan'] ?? [];
        $this->assertContains($this->warehouse->id, $ready);
        $this->assertNotContains($otherWarehouse->id, $ready, 'Gudang toko lain tidak ikut dikabari.');
        $this->assertNotContains($this->admin->id, $ready, 'Pengaju memo tidak ikut.');
    }

    public function test_submitting_needs_valid_lines(): void
    {
        $cases = [
            'kosong' => [],
            'jumlah nol' => [['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => 0]],
            'barang tidak ada' => [['item_type' => 'raw_material', 'item_id' => 999999, 'qty' => 1]],
            'gulungan PPF/WF tidak ikut memo' => [['item_type' => 'inventory_item', 'item_id' => 1, 'qty' => 1]],
        ];

        foreach ($cases as $name => $lines) {
            try {
                $this->submitted($lines);
                $this->fail("Baris {$name} seharusnya ditolak.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage(), $name);
            }
        }

        $this->assertSame(0, \App\Models\MaterialMemoRequestLine::count(), 'Tidak ada baris tersisa dari pengajuan yang ditolak.');
    }

    public function test_handing_over_converts_the_lines_to_items_and_reduces_stock_once(): void
    {
        $memo = $this->approved();

        $this->service->handOverLines($memo, $this->warehouse);
        $memo->refresh();

        $this->assertSame('fulfilled', $memo->request_status);
        $this->assertTrue($memo->isHandoverLocked());
        $this->assertSame($this->warehouse->id, (int) $memo->fulfilled_by);
        $this->assertSame(2, $memo->items()->count());
        $this->assertEquals([8, 3], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock]);
        $this->assertSame(0, $memo->requestLines()->whereNull('handed_over_at')->count());

        $this->expectException(InvalidArgumentException::class);
        $this->service->handOverLines($memo, $this->warehouse);
    }

    public function test_handing_over_is_all_or_nothing_when_one_item_is_short(): void
    {
        $memo = $this->approved($this->lines(2, 4));
        \App\Models\RawMaterial::whereKey($this->tape->id)->update(['current_stock' => 3]); // terpakai setelah diajukan

        try {
            $this->service->handOverLines($memo, $this->warehouse);
            $this->fail('Stok lakban kurang, Serahkan seharusnya ditolak.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Lakban', $e->getMessage());
        }

        $memo->refresh();
        $this->assertSame('approved', $memo->request_status);
        $this->assertSame(0, $memo->items()->count());
        $this->assertEquals([10, 3], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock], 'Cairan slip tidak boleh ikut berkurang.');
        $this->assertSame(2, $memo->requestLines()->whereNull('handed_over_at')->count());
    }

    public function test_only_the_warehouse_can_hand_over_and_only_after_approval(): void
    {
        $pending = $this->submitted();
        $approved = $this->approved();

        foreach ([[$pending, $this->warehouse, 'disetujui'], [$approved, $this->admin, 'pengaju'], [$approved, $this->manager, 'gudang'], [$approved, $this->technician, 'gudang']] as [$memo, $by, $why]) {
            try {
                $this->service->handOverLines($memo, $by);
                $this->fail("Serahkan oleh/terhadap {$why} seharusnya ditolak.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertEquals(10, (float) $this->slip->fresh()->current_stock);
    }

    public function test_the_warehouse_cannot_change_the_contents_so_it_sends_the_memo_back_with_a_reason(): void
    {
        $memo = $this->approved();

        foreach ([
            fn () => $this->service->addItem($memo, $this->warehouse, 'raw_material', $this->slip->id, 1, null),
        ] as $edit) {
            try {
                $edit();
                $this->fail('Gudang tidak boleh menambah barang di memo alur admin.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Serahkan', $e->getMessage());
            }
        }

        try {
            $this->service->returnToRequester($memo, $this->warehouse, '  ');
            $this->fail('Alasan wajib.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('alasan', strtolower($e->getMessage()));
        }

        $this->service->returnToRequester($memo, $this->warehouse, 'Lakban habis, cuma sisa 4');
        $memo->refresh();
        $this->assertSame('rejected', $memo->request_status);
        $this->assertSame('Lakban habis, cuma sisa 4', $memo->reject_reason);
        $this->assertEquals(10, (float) $this->slip->fresh()->current_stock);

        // Admin mengajukan ulang dengan isi baru: baris lama diganti, bukan ditumpuk.
        $this->service->resubmit($memo, $this->admin, null, $this->lines(1, 2));
        $memo->refresh();
        $this->assertSame('pending', $memo->request_status);
        $this->assertSame([1.0, 2.0], $memo->requestLines()->pluck('qty')->map(fn ($q) => (float) $q)->all());

        $this->service->approve($memo, $this->manager);
        $this->service->handOverLines($memo->fresh(), $this->warehouse);
        $this->assertEquals([9, 2], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock]);
    }

    public function test_only_the_warehouse_can_send_it_back_and_only_while_approved(): void
    {
        $approved = $this->approved();
        $pending = $this->submitted();

        foreach ([[$approved, $this->admin], [$approved, $this->technician], [$pending, $this->warehouse]] as [$memo, $by]) {
            try {
                $this->service->returnToRequester($memo, $by, 'alasan');
                $this->fail('Seharusnya ditolak.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_an_additional_round_needs_new_lines_and_hands_over_only_those(): void
    {
        $memo = $this->approved();
        $this->service->handOverLines($memo, $this->warehouse);

        try {
            $this->service->resubmit($memo->fresh(), $this->admin, 'tambah lagi', null);
            $this->fail('Tambahan di alur admin harus menyertakan barangnya.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->service->resubmit($memo->fresh(), $this->admin, 'kurang lakban', [['item_type' => 'raw_material', 'item_id' => $this->tape->id, 'qty' => 2]]);
        $memo->refresh();
        $this->assertSame(1, (int) $memo->addition_round);
        $this->assertSame(3, $memo->requestLines()->count());
        $this->assertSame([1], $memo->requestLines()->whereNull('handed_over_at')->pluck('round')->unique()->values()->all());

        $this->service->approve($memo, $this->manager);
        $this->service->handOverLines($memo->fresh(), $this->warehouse);
        $this->assertEquals([8, 1], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock], 'Hanya baris tambahan yang dipotong lagi (lakban 3 - 2).');
    }

    public function test_a_legacy_memo_without_lines_cannot_use_serahkan(): void
    {
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->technician->id, 'vehicle_info' => 'Avanza']);
        $this->service->submitNew($memo, 'lama');
        $this->service->approve($memo, $this->manager);

        $this->expectException(InvalidArgumentException::class);
        $this->service->handOverLines($memo->fresh(), $this->warehouse);
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Avanza', 'vehicle_plate' => 'B 1 AB',
            'taken_by_user_id' => $this->technician->id,
            'lines' => $this->lines(),
        ];
    }

    public function test_api_admin_submits_with_lines_and_technician_and_stock_stays_untouched(): void
    {
        $id = $this->actingAs($this->admin, 'api')->postJson('/api/staff/memos', $this->payload())->assertCreated()->json('data.id');

        $memo = MaterialMemo::withoutGlobalScopes()->find($id);
        $this->assertSame('pending', $memo->request_status);
        $this->assertSame($this->technician->id, (int) $memo->taken_by_user_id);
        $this->assertSame(2, $memo->requestLines()->count());
        $this->assertEquals(10, (float) $this->slip->fresh()->current_stock);

        $shape = $this->actingAs($this->admin, 'api')->getJson("/api/staff/memos/{$id}/request")->assertOk()->json('data');
        $this->assertTrue($shape['uses_request_lines']);
        $this->assertCount(2, $shape['request_lines']);
        $this->assertSame($this->technician->name, $shape['taken_by']['name']);
    }

    public function test_api_pickup_staff_lists_the_store_staff_for_admin_only(): void
    {
        $names = collect($this->actingAs($this->admin, 'api')->getJson('/api/staff/memos/pickup-staff')->assertOk()->json('data'))->pluck('name');
        $this->assertTrue($names->contains($this->technician->name));
        $leader = $this->user('installer_leader');
        $names = collect($this->actingAs($this->admin, 'api')->getJson('/api/staff/memos/pickup-staff')->json('data'))->pluck('name');
        $this->assertTrue($names->contains($leader->name), 'Leader installer ikut.');
        $this->assertFalse($names->contains($this->manager->name), 'Role lain tidak muncul.');
        $this->assertFalse($names->contains($this->warehouse->name), 'Role lain tidak muncul.');
        $this->assertFalse($names->contains($this->admin->name));
        $this->actingAs($this->technician, 'api')->getJson('/api/staff/memos/pickup-staff')->assertForbidden();

        // Karyawan banyak: hasil dibatasi 20 dan bisa dicari lewat nama.
        foreach (range(1, 25) as $i) {
            $this->user('installer')->update(['name' => "Karyawan Uji {$i}"]);
        }
        $this->assertCount(20, $this->actingAs($this->admin, 'api')->getJson('/api/staff/memos/pickup-staff')->json('data'));
        $found = collect($this->actingAs($this->admin, 'api')->getJson('/api/staff/memos/pickup-staff?search=Uji 25')->json('data'))->pluck('name');
        $this->assertSame(['Karyawan Uji 25'], $found->all());
    }

    public function test_api_submit_needs_lines_and_technician_and_installers_cannot_submit(): void
    {
        $admin = $this->actingAs($this->admin, 'api');
        $admin->postJson('/api/staff/memos', $this->payload(['lines' => []]))->assertStatus(422);
        $admin->postJson('/api/staff/memos', array_diff_key($this->payload(), ['taken_by_user_id' => 1]))->assertStatus(422);
        $admin->postJson('/api/staff/memos', $this->payload(['lines' => [['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => 0]]]))->assertStatus(422);
        $admin->postJson('/api/staff/memos', $this->payload(['lines' => [['item_type' => 'inventory_item', 'item_id' => 1, 'qty' => 1]]]))->assertStatus(422);
        $this->assertSame(0, MaterialMemo::withoutGlobalScopes()->count());

        $this->actingAs($this->technician, 'api')->postJson('/api/staff/memos', $this->payload())->assertForbidden();
    }

    public function test_api_full_flow_approve_then_serahkan_reduces_stock(): void
    {
        $id = $this->actingAs($this->admin, 'api')->postJson('/api/staff/memos', $this->payload())->assertCreated()->json('data.id');

        $this->actingAs($this->warehouse, 'api')->postJson("/api/staff/memos/{$id}/serahkan")->assertStatus(422);
        $this->actingAs($this->manager, 'api')->postJson("/api/staff/memos/{$id}/approve")->assertOk();

        $shape = $this->actingAs($this->warehouse, 'api')->getJson("/api/staff/memos/{$id}/request")->assertOk()->json('data');
        $this->assertTrue($shape['can_serahkan']);

        $this->actingAs($this->admin, 'api')->postJson("/api/staff/memos/{$id}/serahkan")->assertStatus(422);
        $this->actingAs($this->warehouse, 'api')->postJson("/api/staff/memos/{$id}/serahkan")->assertOk()->assertJsonPath('data.request_status', 'fulfilled');
        $this->assertEquals([8, 3], [(float) $this->slip->fresh()->current_stock, (float) $this->tape->fresh()->current_stock]);
    }

    public function test_api_warehouse_returns_to_admin_who_resubmits_new_lines(): void
    {
        $id = $this->actingAs($this->admin, 'api')->postJson('/api/staff/memos', $this->payload())->assertCreated()->json('data.id');
        $this->actingAs($this->manager, 'api')->postJson("/api/staff/memos/{$id}/approve")->assertOk();

        $this->actingAs($this->warehouse, 'api')->postJson("/api/staff/memos/{$id}/return-to-requester", [])->assertStatus(422);
        $this->actingAs($this->warehouse, 'api')->postJson("/api/staff/memos/{$id}/return-to-requester", ['reason' => 'Lakban tinggal 4'])
            ->assertOk()->assertJsonPath('data.request_status', 'rejected');

        $this->actingAs($this->admin, 'api')->postJson("/api/staff/memos/{$id}/resubmit", [])->assertStatus(422);
        $this->actingAs($this->admin, 'api')->postJson("/api/staff/memos/{$id}/resubmit", ['lines' => $this->lines(1, 4)])->assertOk()->assertJsonPath('data.request_status', 'pending');
        $this->assertSame([1.0, 4.0], MaterialMemo::withoutGlobalScopes()->find($id)->requestLines()->pluck('qty')->map(fn ($q) => (float) $q)->all());
    }

    public function test_panel_admin_creates_a_memo_with_lines_and_technician(): void
    {
        config(['features.booking_required_for_spk_memo' => false]);
        $this->admin->update(['menu_access' => ['MaterialMemoResource'], 'menu_permissions' => ['MaterialMemoResource' => ['create', 'view']]]);
        $this->actingAs($this->admin);

        Livewire::test(\App\Filament\Resources\MaterialMemoResource\Pages\CreateMaterialMemo::class)
            ->fillForm(['vehicle_brand' => 'Toyota', 'vehicle_model' => 'Avanza', 'vehicle_plate' => 'B 1 AB', 'taken_by_user_id' => $this->technician->id,
                'lines' => [['item_type' => 'raw_material', 'item_id' => $this->slip->id, 'qty' => 2, 'note' => null]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $memo = MaterialMemo::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('pending', $memo->request_status);
        $this->assertSame($this->technician->id, (int) $memo->taken_by_user_id);
        $this->assertSame(1, $memo->requestLines()->count());
        $this->assertEquals(10, (float) $this->slip->fresh()->current_stock);

        Livewire::test(\App\Filament\Resources\MaterialMemoResource\Pages\CreateMaterialMemo::class)
            ->fillForm(['vehicle_brand' => 'Toyota', 'vehicle_model' => 'Avanza', 'vehicle_plate' => 'B 2 AB', 'lines' => []])
            ->call('create')
            ->assertHasFormErrors(['taken_by_user_id', 'lines']);
    }

    public function test_panel_warehouse_serahkan_and_return_actions(): void
    {
        $memo = $this->approved();
        $this->warehouse->update(['menu_access' => ['RawMaterialResource', 'MaterialMemoResource'], 'menu_permissions' => ['RawMaterialResource' => ['update', 'view'], 'MaterialMemoResource' => ['view']]]);
        $this->actingAs($this->warehouse->fresh());

        Livewire::test(\App\Filament\Resources\MaterialMemoResource\Pages\ViewMaterialMemo::class, ['record' => $memo->getKey()])
            ->assertActionVisible('serahkan')
            ->assertActionVisible('return_to_requester')
            ->assertActionHidden('complete_handover')
            ->callAction('serahkan');

        $this->assertSame('fulfilled', $memo->fresh()->request_status);
        $this->assertEquals(8, (float) $this->slip->fresh()->current_stock);

        $other = $this->approved();
        Livewire::test(\App\Filament\Resources\MaterialMemoResource\Pages\ViewMaterialMemo::class, ['record' => $other->getKey()])
            ->callAction('return_to_requester', ['reason' => 'Tidak sesuai']);
        $this->assertSame('rejected', $other->fresh()->request_status);

        $this->actingAs($this->admin);
        $this->admin->update(['menu_access' => ['MaterialMemoResource'], 'menu_permissions' => ['MaterialMemoResource' => ['view']]]);
        Livewire::test(\App\Filament\Resources\MaterialMemoResource\Pages\ViewMaterialMemo::class, ['record' => $other->getKey()])
            ->assertActionVisible('request_more')
            ->callAction('request_more', ['note' => 'sudah dicek']);
        $this->assertSame('pending', $other->fresh()->request_status);
        // Daftar yang ditolak terisi otomatis di form Ajukan Ulang (diganti, bukan ditumpuk).
        $this->assertSame([2.0, 1.0], $other->fresh()->requestLines()->pluck('qty')->map(fn ($q) => (float) $q)->all());
    }
}
