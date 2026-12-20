<?php

namespace Tests\Feature;

use App\Models\RawMaterial;
use App\Models\RawMaterialPack;
use App\Models\Store;
use App\Models\User;
use App\Services\RawMaterialPackService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Kemasan bernomor Bahan Pakai Bersama (label QR, keputusan pemilik 2026-12-19): dibuat otomatis saat penerimaan, status baru/diambil/dibuka/habis,
 * tanpa angka sisa, dan tidak mengubah stok.
 */
class RawMaterialPackTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private RawMaterial $tank;
    private User $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('kasir', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->warehouse = $this->staff();
        $this->tank = RawMaterial::create(['name' => 'Tabung Semprot', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'pcs', 'current_stock' => 0, 'is_shared_pack' => true]);
    }

    private function staff(?Store $store = null, bool $menu = true): User
    {
        $user = User::create(['name' => 'Gudang ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id,
            'menu_access' => $menu ? ['RawMaterialResource'] : ['BookingResource'], 'menu_permissions' => ['RawMaterialResource' => ['update', 'view']]]);
        $user->assignRole('kasir');

        return $user;
    }

    private function receive(RawMaterial $material, float $qty, ?string $sourceType = null): void
    {
        $material->recordMovement('in', $qty, $this->warehouse->id, null, null, null, null, $this->store->id, $sourceType);
    }

    public function test_receiving_a_shared_pack_material_creates_one_numbered_pack_per_unit(): void
    {
        $this->receive($this->tank, 3);

        $packs = RawMaterialPack::orderBy('id')->get();
        $this->assertCount(3, $packs);
        $this->assertSame(['baru'], $packs->pluck('status')->unique()->all());
        $this->assertMatchesRegularExpression('/^PK-\d{6}$/', $packs[0]->code);
        $this->assertCount(3, $packs->pluck('code')->unique());
        $this->assertEquals(3, (float) $this->tank->fresh()->current_stock, 'Pelacakan kemasan tidak mengubah stok.');
    }

    public function test_other_materials_and_returns_do_not_create_packs(): void
    {
        $plain = RawMaterial::create(['name' => 'Cairan', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 0]);
        $this->receive($plain, 500);
        $this->receive($this->tank, 2, 'memo');

        $this->assertSame(0, RawMaterialPack::count());
    }

    public function test_packs_can_be_created_once_from_existing_stock(): void
    {
        $this->tank->update(['current_stock' => 5]);
        $service = app(RawMaterialPackService::class);

        $this->assertSame(['created' => 5, 'ended' => 0], $service->createFromStock($this->tank->fresh(), $this->warehouse->id));
        $this->assertSame(['created' => 0, 'ended' => 0], $service->createFromStock($this->tank->fresh(), $this->warehouse->id), 'Kedua kali tidak menggandakan.');

        $this->tank->update(['current_stock' => 7]);
        $this->assertSame(['created' => 2, 'ended' => 0], $service->createFromStock($this->tank->fresh(), $this->warehouse->id));
    }

    public function test_take_return_and_finish_follow_the_status_rules(): void
    {
        $this->receive($this->tank, 1);
        $code = RawMaterialPack::firstOrFail()->code;
        $this->actingAs($this->warehouse, 'api');

        $this->getJson("/api/staff/stock-packs/{$code}")->assertOk()->assertJsonPath('data.status', 'baru')->assertJsonPath('data.can_take', true);
        $this->postJson("/api/staff/stock-packs/{$code}/return")->assertStatus(422);

        $this->postJson("/api/staff/stock-packs/{$code}/take")->assertOk()->assertJsonPath('data.status', 'diambil');
        $this->assertNotNull(RawMaterialPack::firstOrFail()->opened_at);
        $this->postJson("/api/staff/stock-packs/{$code}/take")->assertStatus(422);

        $this->postJson("/api/staff/stock-packs/{$code}/return")->assertOk()->assertJsonPath('data.status', 'dibuka');
        $this->postJson("/api/staff/stock-packs/{$code}/take")->assertOk();
        $this->postJson("/api/staff/stock-packs/{$code}/finish")->assertOk()->assertJsonPath('data.status', 'habis');
        $this->postJson("/api/staff/stock-packs/{$code}/take")->assertStatus(422);

        $events = $this->getJson("/api/staff/stock-packs/{$code}")->json('data.events');
        $this->assertSame(['habis', 'diambil', 'dikembalikan', 'diambil', 'dibuat'], array_column($events, 'event'));
    }

    public function test_the_list_puts_opened_packs_first_and_hides_finished_ones(): void
    {
        $this->receive($this->tank, 3);
        [$a, $b, $c] = RawMaterialPack::orderBy('id')->get()->all();
        $service = app(RawMaterialPackService::class);
        $service->take($b, $this->warehouse->id);
        $service->returnToWarehouse($b->fresh(), $this->warehouse->id);
        $service->take($c, $this->warehouse->id);
        $service->finish($c->fresh(), $this->warehouse->id);

        $codes = collect($this->actingAs($this->warehouse, 'api')->getJson('/api/staff/stock-packs?raw_material_id=' . $this->tank->id)->assertOk()->json('data'))->pluck('code')->all();

        $this->assertSame([$b->code, $a->code], $codes, 'Yang sudah dibuka dipakai dulu; yang habis tidak tampil.');
    }

    public function test_access_is_limited_to_menu_holders_and_to_the_pack_store(): void
    {
        $this->receive($this->tank, 1);
        $code = RawMaterialPack::firstOrFail()->code;
        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);

        $this->actingAs($this->staff(null, false), 'api')->getJson("/api/staff/stock-packs/{$code}")->assertForbidden();
        $this->actingAs($this->staff($otherStore), 'api')->getJson("/api/staff/stock-packs/{$code}")->assertForbidden();
        $this->actingAs($this->warehouse, 'api')->getJson('/api/staff/stock-packs/PK-999999')->assertNotFound();
    }

    public function test_the_label_pdf_and_panel_tab_work_for_shared_pack_materials_only(): void
    {
        $this->receive($this->tank, 2);
        $plain = RawMaterial::create(['name' => 'Cairan', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 0]);

        $this->assertTrue(\App\Filament\Resources\RawMaterialResource\RelationManagers\PacksRelationManager::canViewForRecord($this->tank, 'view'));
        $this->assertFalse(\App\Filament\Resources\RawMaterialResource\RelationManagers\PacksRelationManager::canViewForRecord($plain, 'view'));

        $response = \App\Support\StockScanCode::packLabelsPdf(RawMaterialPack::with('material:id,name')->get());
        ob_start();
        $response->sendContent();
        $this->assertStringStartsWith('%PDF', (string) ob_get_clean());
    }

    private function memo(): \App\Models\MaterialMemo
    {
        return \App\Models\MaterialMemo::create(['memo_number' => 'MEMO-T-' . uniqid(), 'store_id' => $this->store->id, 'created_by' => $this->warehouse->id, 'taken_by_user_id' => $this->warehouse->id]);
    }

    public function test_a_memo_handover_marks_the_opened_pack_first_then_the_oldest_new_one(): void
    {
        $this->receive($this->tank, 3);
        [$a, $b, $c] = RawMaterialPack::orderBy('id')->get()->all();
        $service = app(RawMaterialPackService::class);
        $service->take($c, $this->warehouse->id);
        $service->returnToWarehouse($c->fresh(), $this->warehouse->id);

        $memo = $this->memo();
        \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo, 2, $this->warehouse->id, null);

        $this->assertSame('diambil', $c->fresh()->status, 'Yang sudah dibuka diambil lebih dulu.');
        $this->assertSame('diambil', $a->fresh()->status);
        $this->assertSame('baru', $b->fresh()->status);
        $this->assertSame($memo->id, $a->fresh()->material_memo_id);
        $this->assertEquals(1, (float) $this->tank->fresh()->current_stock, 'Stok tetap dikurangi memo seperti biasa.');
    }

    public function test_returning_a_memo_item_makes_the_carried_pack_opened_again_and_a_missing_pack_never_blocks(): void
    {
        $this->receive($this->tank, 2);
        $memo = $this->memo();
        $item = \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo, 2, $this->warehouse->id, null);

        \App\Services\MaterialMemoStockService::returnMaterial($item, 1, $this->warehouse->id, $memo);

        $this->assertSame(1, RawMaterialPack::where('status', 'dibuka')->count());
        $this->assertSame(1, RawMaterialPack::where('status', 'habis')->count(), 'Yang tidak kembali habis terpakai.');
        $this->assertNull(RawMaterialPack::where('status', 'dibuka')->first()->material_memo_id);

        // Stok tanpa kemasan bernomor (sebelum fitur ini) tetap bisa diambil memo.
        $legacy = RawMaterial::create(['name' => 'Clay', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'pcs', 'current_stock' => 4, 'is_shared_pack' => true]);
        \App\Services\MaterialMemoStockService::addMaterial($legacy, 'raw_material', $this->memo(), 2, $this->warehouse->id, null);
        $this->assertEquals(2, (float) $legacy->fresh()->current_stock);
    }

    public function test_cancelling_a_memo_line_releases_its_packs_with_their_earlier_state(): void
    {
        $this->receive($this->tank, 1);
        $memo = $this->memo();
        $item = \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo, 1, $this->warehouse->id, null);
        $this->assertSame('diambil', RawMaterialPack::firstOrFail()->status);

        \App\Services\MaterialMemoStockService::reverseItem($item, $this->warehouse->id, $memo);

        $pack = RawMaterialPack::firstOrFail();
        $this->assertSame('baru', $pack->status, 'Belum pernah dibuka, kembali menjadi baru.');
        $this->assertNull($pack->opened_at);
        $this->assertNull($pack->material_memo_id);
    }

    public function test_packs_not_returned_by_the_memo_are_marked_spent_while_the_cycle_stays_open(): void
    {
        $this->receive($this->tank, 2);
        $memo = $this->memo();
        $item = \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo, 2, $this->warehouse->id, null);
        app(\App\Services\SharedMaterialCycleService::class)->syncFromMemoItem($item->fresh());

        \App\Services\MaterialMemoStockService::returnMaterial($item->fresh(), 1, $this->warehouse->id, $memo);

        $this->assertSame(1, RawMaterialPack::where('status', 'dibuka')->count());
        $this->assertSame(1, RawMaterialPack::where('status', 'habis')->count(), 'Yang tidak kembali pasti habis.');
        $this->assertSame(0, RawMaterialPack::where('status', 'diambil')->count());
        $this->assertNotNull(\App\Models\SharedMaterialCycle::first(), 'Siklus tidak dihapus oleh pengembalian.');
    }

    public function test_finishing_the_carried_pack_closes_its_cycle_and_closing_the_cycle_finishes_the_pack(): void
    {
        $this->receive($this->tank, 2);
        $cycles = app(\App\Services\SharedMaterialCycleService::class);

        $memo = $this->memo();
        $item = \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo, 1, $this->warehouse->id, null);
        $cycles->syncFromMemoItem($item->fresh());
        $pack = RawMaterialPack::where('material_memo_id', $memo->id)->firstOrFail();
        $this->assertNull(\App\Models\SharedMaterialCycle::firstOrFail()->closed_at);

        app(RawMaterialPackService::class)->finish($pack, $this->warehouse->id);
        $this->assertNotNull(\App\Models\SharedMaterialCycle::firstOrFail()->closed_at, 'Kemasan habis menutup siklusnya.');

        $memo2 = $this->memo();
        $item2 = \App\Services\MaterialMemoStockService::addMaterial($this->tank->fresh(), 'raw_material', $memo2, 1, $this->warehouse->id, null);
        $cycles->syncFromMemoItem($item2->fresh());
        $cycle2 = \App\Models\SharedMaterialCycle::whereNull('closed_at')->firstOrFail();

        $cycles->closeManually($cycle2, $this->warehouse);
        $this->assertSame('habis', RawMaterialPack::where('material_memo_id', $memo2->id)->firstOrFail()->status, 'Siklus ditandai habis menghabiskan kemasannya.');
    }

    public function test_stock_adjustments_bring_the_packs_in_line_with_the_stock(): void
    {
        $this->receive($this->tank, 4);
        $this->tank->fresh()->adjustStock(2, $this->warehouse->id, 'opname', $this->store->id);

        $this->assertSame(2, RawMaterialPack::whereIn('status', ['baru', 'dibuka'])->count());
        $this->assertSame(2, RawMaterialPack::where('status', 'habis')->count());

        $this->tank->fresh()->adjustStock(3, $this->warehouse->id, 'opname', $this->store->id);
        $this->assertSame(3, RawMaterialPack::whereIn('status', ['baru', 'dibuka'])->count());
    }

    public function test_the_memo_shows_which_packs_to_hand_over_and_which_were_carried(): void
    {
        $this->receive($this->tank, 2);
        $first = RawMaterialPack::orderBy('id')->first();
        $suggested = app(RawMaterialPackService::class)->suggestForMemo($this->tank->fresh(), 1, $this->store->id);
        $this->assertSame([$first->code], $suggested, 'Tanpa yang dibuka, kemasan terlama diterima ditunjuk.');
        $this->assertSame('baru', $first->fresh()->status, 'Menunjuk tidak mengubah status.');
    }
}
