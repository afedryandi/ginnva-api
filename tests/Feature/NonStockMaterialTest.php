<?php

namespace Tests\Feature;

use App\Exports\StockOpnameSheetExport;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\Store;
use App\Models\User;
use App\Services\MaterialMemoRequestService;
use App\Services\MaterialMemoStockService;
use App\Services\StockCardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Bahan Non Stok: jumlah pengambilan dicatat lewat memo, stoknya tidak dipantau (permintaan 2026-12-22). */
class NonStockMaterialTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private User $manager;

    private User $warehouse;

    private RawMaterial $glove;

    private RawMaterial $liquid;

    private MaterialMemoRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('kasir', 'web');
        Role::findOrCreate('admin', 'web');
        RawMaterial::query()->delete();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->admin = $this->user('admin');
        $this->manager = $this->user('store_manager');
        $this->warehouse = $this->user('kasir', ['RawMaterialResource'], ['RawMaterialResource' => ['update', 'view']]);
        $this->glove = RawMaterial::create(['name' => 'Sarung Tangan', 'code' => 'NS-1', 'category' => 'Non Stok', 'unit' => 'pcs', 'current_stock' => 0, 'is_non_stock' => true, 'reorder_point' => 10, 'unit_cost' => 1000]);
        $this->liquid = RawMaterial::create(['name' => 'Cairan', 'code' => 'RM-1', 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 100]);
        $this->service = app(MaterialMemoRequestService::class);
    }

    private function user(string $role, ?array $menus = null, ?array $permissions = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => $menus, 'menu_permissions' => $permissions, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function memo(): MaterialMemo
    {
        return MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->admin->id]);
    }

    private function take(MaterialMemo $memo, RawMaterial $material, float $qty): MaterialMemoItem
    {
        return MaterialMemoStockService::addMaterial($material->fresh(), 'raw_material', $memo, $qty, $this->warehouse->id, null);
    }

    private function refused(callable $action, string $needle = 'Non Stok'): void
    {
        try {
            $action();
            $this->fail('Seharusnya ditolak.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_a_memo_request_cannot_ask_for_more_than_the_current_stock(): void
    {
        $line = fn (RawMaterial $material, float $qty) => ['item_type' => 'raw_material', 'item_id' => $material->id, 'qty' => $qty];

        $this->refused(fn () => $this->service->replaceLines($this->memo(), [$line($this->liquid, 101)], 0), 'melebihi stok');
        // Barang yang sama di dua baris dijumlahkan.
        $this->refused(fn () => $this->service->replaceLines($this->memo(), [$line($this->liquid, 60), $line($this->liquid, 60)], 0), 'melebihi stok');

        $memo = $this->memo();
        $this->service->replaceLines($memo, [$line($this->liquid, 100), $line($this->glove, 999)], 0);
        $this->assertSame(2, $memo->requestLines()->count());
    }

    public function test_movement_and_opname_are_refused(): void
    {
        $this->refused(fn () => $this->glove->recordMovement('in', 5, $this->warehouse->id));
        $this->refused(fn () => $this->glove->adjustStock(5, $this->warehouse->id));
        $this->assertEquals(0, (float) $this->glove->fresh()->current_stock);
        $this->assertSame(0, $this->glove->movements()->count());
    }

    public function test_flag_cannot_be_enabled_with_history_or_shared_pack(): void
    {
        $this->liquid->recordMovement('in', 5, $this->warehouse->id);
        $this->refused(fn () => $this->liquid->fresh()->update(['is_non_stock' => true]));

        $tank = RawMaterial::create(['name' => 'Tabung', 'code' => 'RM-2', 'category' => 'chemical', 'unit' => 'pcs', 'current_stock' => 0, 'is_shared_pack' => true]);
        $this->refused(fn () => $tank->update(['is_non_stock' => true]));
    }

    public function test_never_low_stock(): void
    {
        $this->assertFalse($this->glove->isLowStock());
    }

    public function test_memo_takes_non_stock_without_stock(): void
    {
        $item = $this->take($this->memo(), $this->glove, 2);

        $this->assertEquals(2, (float) $item->qty_taken);
        $this->assertTrue($item->fresh()->is_non_stock);
        $this->assertSame(0, $this->glove->movements()->count());
    }

    public function test_mixed_memo_is_done_after_stock_item_returned(): void
    {
        $memo = $this->memo();
        $this->take($memo, $this->glove, 2);
        $stock = $this->take($memo, $this->liquid, 30);
        $this->assertSame(1, MaterialMemo::query()->hasUnreturned()->count());

        MaterialMemoStockService::returnMaterial($stock, 0, $this->warehouse->id, $memo);

        $this->assertSame(0, MaterialMemo::query()->hasUnreturned()->count());
        $this->assertEquals(70, (float) $this->liquid->fresh()->current_stock);
    }

    public function test_return_refused_and_edit_delete_keep_stock_zero(): void
    {
        $memo = $this->memo();
        $item = $this->take($memo, $this->glove, 2);

        $this->refused(fn () => MaterialMemoStockService::returnMaterial($item, 1, $this->warehouse->id, $memo));

        MaterialMemoStockService::updateMaterialQty($item, 5, $this->warehouse->id, $memo);
        $this->assertEquals(5, (float) $item->fresh()->qty_taken);

        MaterialMemoStockService::reverseItem($item->fresh(), $this->warehouse->id, $memo);
        $this->assertEquals(0, (float) $this->glove->fresh()->current_stock);
        $this->assertSame(0, $this->glove->movements()->count());
    }

    public function test_old_line_stays_non_stock_after_flag_off(): void
    {
        $memo = $this->memo();
        $item = $this->take($memo, $this->glove, 2);
        $this->glove->update(['is_non_stock' => false]);

        MaterialMemoStockService::reverseItem($item->fresh(), $this->warehouse->id, $memo);

        $this->assertEquals(0, (float) $this->glove->fresh()->current_stock);
    }

    public function test_request_handover_accepts_non_stock(): void
    {
        $technician = $this->user('installer');
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->admin->id, 'taken_by_user_id' => $technician->id, 'vehicle_info' => 'Avanza']);
        $this->service->submitWithLines($memo, [['item_type' => 'raw_material', 'item_id' => $this->glove->id, 'qty' => 3]], null);
        $this->service->approve($memo, $this->manager);

        $this->service->handOverLines($memo->fresh(), $this->warehouse);

        $this->assertEquals(3, (float) $memo->items()->sole()->qty_taken);
    }

    public function test_not_counted_in_job_cost(): void
    {
        $item = $this->take($this->memo(), $this->glove, 2);

        $this->assertFalse($item->fresh()->countsForCost());
    }

    public function test_absent_from_stock_surfaces_but_listed_for_picking(): void
    {
        $this->assertFalse(RawMaterial::query()->stocked()->whereKey($this->glove->id)->exists());
        $this->assertFalse(StockOpnameSheetExport::rows('raw_material')->contains('id', $this->glove->id));

        $report = app(StockCardService::class)->build(now()->subDay(), now()->addDay(), 'raw_material');
        $this->assertFalse($report['rows']->contains('name', $this->glove->name));

        $response = $this->actingAs($this->warehouse, 'api')->getJson('/api/staff/materials')->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $this->glove->id);
        $this->assertTrue((bool) ($row['is_non_stock'] ?? false));
        $this->assertSame(0, $response->json('summary.low'));
    }

    public function test_opname_and_purchase_from_the_app_are_refused_readably(): void
    {
        $this->actingAs($this->warehouse, 'api');

        $this->postJson("/api/staff/materials/{$this->glove->id}/adjust", ['actual_quantity' => 3])->assertStatus(422);
        $this->assertArrayNotHasKey($this->glove->id, \App\Filament\Resources\StockOpnameResource::searchItems('raw_material', ''));
    }

    public function test_seed_command_is_idempotent(): void
    {
        $before = RawMaterial::count();

        $this->artisan('bahan:tambah-non-stok')->assertSuccessful();
        $this->assertSame($before, RawMaterial::count());

        $this->artisan('bahan:tambah-non-stok --apply')->assertSuccessful();
        $this->artisan('bahan:tambah-non-stok --apply')->assertSuccessful();

        // "Sarung Tangan" sudah ada dari setUp: 18 barang dikurangi 1 yang dilewati.
        $this->assertSame($before + 17, RawMaterial::count());
    }

    public function test_the_app_list_can_be_split_into_stock_and_non_stock(): void
    {
        $this->actingAs($this->warehouse, 'api');
        $names = fn (string $query) => collect($this->getJson("/api/staff/materials{$query}")->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Sarung Tangan'], $names('?non_stock=1'));
        $this->assertSame(['Cairan'], $names('?non_stock=0'));
        $this->assertSame(['Cairan', 'Sarung Tangan'], $names(''));
    }
}
