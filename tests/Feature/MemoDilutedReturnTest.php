<?php

namespace Tests\Feature;

use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\Store;
use App\Models\User;
use App\Services\MaterialMemoStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Pengembalian bahan campur air diisi dalam ml campuran; stok tetap dicatat dalam ml murni (permintaan pemilik 2026-12-29). */
class MemoDilutedReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MaterialMemo $memo;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Ginnva House', 'is_active' => true]);
        Role::findOrCreate('super_admin', 'web');
        $this->user = User::create(['name' => 'Gudang', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store->id, 'is_active' => true]);
        $this->user->assignRole('super_admin');
        $this->memo = MaterialMemo::create(['memo_number' => 'MEMO-1', 'store_id' => $store->id, 'created_by' => $this->user->id, 'vehicle_info' => 'Innova']);
    }

    private function taken(array $attributes, float $qty): MaterialMemoItem
    {
        $material = RawMaterial::create(array_merge(['name' => 'Sonax', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'ml', 'current_stock' => 0], $attributes));
        $material->recordMovement('in', 1000, $this->user->id, null, '2026-01-01');
        MaterialMemoStockService::addMaterial($material->fresh(), 'raw_material', $this->memo, $qty, $this->user->id, null);

        return $this->memo->items()->latest('id')->firstOrFail();
    }

    /** 1 botol = 50 ml murni = 150 ml campuran. */
    private function diluted(): MaterialMemoItem
    {
        return $this->taken(['withdrawal_multiple' => 50, 'diluted_volume' => 150], 100);
    }

    private function send(MaterialMemoItem $item, string $action, array $body)
    {
        return $this->actingAs($this->user, 'api')->postJson("/api/staff/memos/{$this->memo->id}/items/{$item->id}/{$action}", $body + ['input_unit' => 'mixed']);
    }

    public function test_a_return_of_a_diluted_material_is_entered_in_mixed_ml(): void
    {
        $item = $this->diluted();

        $this->send($item, 'return', ['qty_returned' => 75])->assertOk()->assertJsonPath('data.items.0.mix_ratio', 3);

        $this->assertSame([25.0, 75.0], [(float) $item->fresh()->qty_returned, (float) $item->fresh()->qty_used]);
        $this->assertSame(925.0, (float) RawMaterial::find($item->item_id)->current_stock);
    }

    public function test_the_mixed_amount_cannot_exceed_what_was_taken_after_mixing(): void
    {
        $item = $this->diluted();

        $this->send($item, 'return', ['qty_returned' => 301])->assertStatus(422)->assertJsonPath('message', 'Jumlah dikembalikan harus antara 0 dan 300 ml campur air.');

        $this->send($item, 'return', ['qty_returned' => 300])->assertOk();
        $this->assertSame(100.0, (float) $item->fresh()->qty_returned);
    }

    public function test_a_correction_is_also_entered_in_mixed_ml(): void
    {
        $item = $this->diluted();
        $this->send($item, 'return', ['qty_returned' => 75])->assertOk();

        $this->send($item, 'correct-return', ['qty_returned' => 150, 'note' => 'salah hitung'])->assertOk();

        $this->assertSame(50.0, (float) $item->fresh()->qty_returned);
    }

    public function test_an_old_app_without_the_marker_still_sends_pure_ml(): void
    {
        $item = $this->diluted();

        $this->actingAs($this->user, 'api')->postJson("/api/staff/memos/{$this->memo->id}/items/{$item->id}/return", ['qty_returned' => 25])->assertOk();
        $this->actingAs($this->user, 'api')->postJson("/api/staff/memos/{$this->memo->id}/items/{$item->id}/correct-return", ['qty_returned' => 40, 'note' => 'salah hitung'])->assertOk();

        $this->assertSame(40.0, (float) $item->fresh()->qty_returned);
    }

    public function test_a_material_without_water_is_entered_as_is(): void
    {
        $item = $this->taken([], 100);

        $this->send($item, 'return', ['qty_returned' => 30])->assertOk()->assertJsonPath('data.items.0.mix_ratio', 1);

        $this->assertSame(30.0, (float) $item->fresh()->qty_returned);
    }
}
