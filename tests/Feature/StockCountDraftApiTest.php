<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Draf hitung stok di server: disimpan per akun dan jenis, bisa dimuat lagi (mis. dari HP lain), ditimpa saat disimpan ulang,
 * dihapus, dan tidak pernah terlihat oleh akun lain.
 */
class StockCountDraftApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'super_admin'): User
    {
        Role::findOrCreate($role, 'web');
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko ' . uniqid(), 'is_active' => true]);

        return tap(User::create(['name' => 'U ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store->id, 'is_active' => true]), fn (User $u) => $u->assignRole($role));
    }

    private function payload(?array $rows = null): array
    {
        return ['kind' => 'materials', 'store_id' => null, 'rows' => $rows ?? [
            ['id' => 11, 'name' => 'Adhesive', 'unit' => 'liter', 'counted' => '4,5', 'note' => 'rak A'],
            ['id' => 12, 'name' => 'Cleaner', 'unit' => 'liter', 'counted' => '', 'note' => ''],
        ]];
    }

    public function test_draft_can_be_saved_and_loaded_back(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', $this->payload())->assertOk();

        $res = $this->actingAs($user, 'api')->getJson('/api/staff/stock-count-draft?kind=materials')->assertOk();
        $res->assertJsonPath('data.rows.0.name', 'Adhesive')->assertJsonPath('data.rows.0.counted', '4,5');
        $this->assertCount(2, $res->json('data.rows'));
        $this->assertNotNull($res->json('data.saved_at'));
    }

    public function test_saving_again_replaces_the_previous_draft_instead_of_adding_one(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', $this->payload())->assertOk();
        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', $this->payload([['id' => 99, 'name' => 'Baru', 'unit' => 'ml', 'counted' => '1']]))->assertOk();

        $this->assertSame(1, \App\Models\StockCountDraft::where('user_id', $user->id)->count());
        $rows = $this->actingAs($user, 'api')->getJson('/api/staff/stock-count-draft?kind=materials')->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('Baru', $rows[0]['name']);
    }

    public function test_draft_is_private_to_its_owner(): void
    {
        $owner = $this->user();
        $other = $this->user();

        $this->actingAs($owner, 'api')->putJson('/api/staff/stock-count-draft', $this->payload())->assertOk();

        $this->actingAs($other, 'api')->getJson('/api/staff/stock-count-draft?kind=materials')->assertOk()->assertJsonPath('data', null);
    }

    public function test_draft_can_be_deleted(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', $this->payload())->assertOk();

        $this->actingAs($user, 'api')->deleteJson('/api/staff/stock-count-draft?kind=materials')->assertOk();

        $this->actingAs($user, 'api')->getJson('/api/staff/stock-count-draft?kind=materials')->assertJsonPath('data', null);
    }

    public function test_invalid_kind_and_empty_rows_are_rejected(): void
    {
        $user = $this->user();

        $this->actingAs($user, 'api')->getJson('/api/staff/stock-count-draft?kind=bogus')->assertForbidden();
        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', ['kind' => 'materials', 'rows' => []])->assertStatus(422);
    }

    public function test_account_without_menu_access_cannot_use_drafts(): void
    {
        $user = $this->user('kasir');

        $this->actingAs($user, 'api')->putJson('/api/staff/stock-count-draft', $this->payload())->assertForbidden();
    }
}
