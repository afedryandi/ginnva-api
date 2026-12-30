<?php

namespace Tests\Feature;

use App\Filament\Resources\ScrollCodeResource;
use App\Models\InventoryItem;
use App\Models\ScrollCode;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Keluarkan dari Gudang / Masukkan ke Gudang: tanpa pilih toko, untuk staff gudang dan akses penuh (keputusan pemilik 2026-12-29). */
class RollMovementTest extends TestCase
{
    use RefreshDatabase;

    private Store $house;

    private Store $other;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('kasir', 'web');
        InventoryItem::query()->delete();
        $this->house = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Ginnva House', 'is_active' => true]);
        $this->other = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
    }

    private function staff(string $role = 'kasir', bool $canEdit = true): User
    {
        $full = $role === 'super_admin';
        $user = User::create(['name' => 'S ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->house->id, 'menu_access' => $full ? null : ['InventoryItemResource', 'ScrollCodeResource'], 'menu_permissions' => ! $full && $canEdit ? ['InventoryItemResource' => ['update']] : null, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function roll(string $code, string $status = 'unallocated', float $remaining = 15): ScrollCode
    {
        return ScrollCode::create(['code' => $code, 'status' => $status, 'usage_count' => 0, 'total_length_meters' => 15, 'remaining_length_meters' => $remaining, 'store_id' => $status === 'unallocated' ? null : $this->house->id, 'allocated_at' => $status === 'unallocated' ? null : now()]);
    }

    private function item(string $code, ScrollCode $roll): InventoryItem
    {
        return InventoryItem::create(['code' => $code, 'name' => 'Film', 'category' => 'PPF', 'status' => $roll->status === 'unallocated' ? 'in_stock' : 'out', 'scroll_code_id' => $roll->id]);
    }

    public function test_warehouse_staff_takes_a_roll_out_to_ginnva_house(): void
    {
        $roll = $this->roll('R-1');
        $item = $this->item('INV-1', $roll);
        $user = $this->staff();
        $this->actingAs($user, 'api');

        $this->getJson('/api/staff/inventory/INV-1')->assertJsonPath('can_move', 'out');
        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'out', 'store_id' => $this->other->id])->assertSuccessful()->assertJsonPath('can_move', 'in');

        $this->assertSame('allocated', $roll->fresh()->status);
        $this->assertSame($this->house->id, $roll->fresh()->store_id);
        $this->assertSame('out', $item->fresh()->status);
        $this->assertSame($user->id, $item->movements()->first()->user_id);
    }

    public function test_returning_a_partly_used_roll_keeps_its_remaining_length(): void
    {
        $roll = $this->roll('R-1', 'allocated', 9.5);
        $item = $this->item('INV-1', $roll);
        $this->actingAs($this->staff('super_admin'), 'api');

        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'in'])->assertSuccessful();

        $this->assertSame('unallocated', $roll->fresh()->status);
        $this->assertSame(9.5, (float) $roll->fresh()->remaining_length_meters);
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'in'])->assertStatus(422);
    }

    public function test_warehouse_account_attached_to_another_store_can_still_return_the_roll(): void
    {
        $this->item('INV-1', $this->roll('R-1'));
        $user = $this->staff();
        $user->update(['store_id' => $this->other->id]);
        $this->actingAs($user, 'api');

        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'out'])->assertSuccessful()->assertJsonPath('can_move', 'in');
        $this->getJson('/api/staff/inventory/INV-1')->assertJsonPath('can_move', 'in');
        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'in'])->assertSuccessful();
    }

    public function test_account_without_the_edit_right_is_refused_and_a_used_up_roll_cannot_move(): void
    {
        $this->item('INV-1', $this->roll('R-1'));
        $this->actingAs($this->staff('kasir', false), 'api');
        $this->getJson('/api/staff/inventory/INV-1')->assertJsonPath('can_move', null);
        $this->postJson('/api/staff/inventory/INV-1/movement', ['type' => 'out'])->assertStatus(403);

        $used = $this->roll('R-2', 'used', 0);
        $this->item('INV-2', $used);
        $this->actingAs($this->staff(), 'api');
        $this->getJson('/api/staff/inventory/INV-2')->assertJsonPath('can_move', null);
        $this->postJson('/api/staff/inventory/INV-2/movement', ['type' => 'in'])->assertStatus(422);
    }

    public function test_panel_takes_out_and_returns_several_rolls_without_choosing_a_store(): void
    {
        $withItem = $this->roll('R-1');
        $item = $this->item('INV-1', $withItem);
        $bare = $this->roll('R-2');
        $this->actingAs($this->staff('super_admin'));

        Livewire::test(ScrollCodeResource\Pages\ListScrollCodes::class)->callTableBulkAction('allocate', [$withItem, $bare]);

        foreach ([$withItem, $bare] as $roll) {
            $this->assertSame('allocated', $roll->fresh()->status);
            $this->assertSame($this->house->id, $roll->fresh()->store_id);
        }
        $this->assertSame('out', $item->fresh()->status);

        Livewire::test(ScrollCodeResource\Pages\ListScrollCodes::class)->callTableBulkAction('return_to_warehouse', [$withItem, $bare]);

        $this->assertSame(['unallocated', 'unallocated'], [$withItem->fresh()->status, $bare->fresh()->status]);
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->assertSame(2, $item->movements()->count());
    }
}
