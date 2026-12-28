<?php

namespace Tests\Feature;

use App\Models\FilmProduct;
use App\Models\InventoryItem;
use App\Models\ScrollCode;
use App\Models\ScrollCodeOffcut;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** API aplikasi staff untuk potongan roll kaca film: catat pakai ukuran, pratinjau gambar, pakai dan buang sisa. */
class WindowFilmCutApiTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        Role::findOrCreate('kasir', 'web');
        config(['features.usage_spk_required' => false, 'features.wf_cut_required' => false]);
        $this->storeA = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->storeB = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
    }

    private function staff(?Store $store = null): User
    {
        return tap(User::create(['name' => 'Staff ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->storeA)->id, 'menu_access' => ['InventoryItemResource'], 'menu_permissions' => ['InventoryItemResource' => ['update']], 'is_active' => true]), fn (User $u) => $u->assignRole('kasir'));
    }

    private function roll(string $item = 'INV-WF', string $type = 'window_film'): ScrollCode
    {
        $product = FilmProduct::create(['sku' => 'F-' . uniqid(), 'name' => 'Film Uji', 'product_type' => $type, 'position' => 'front', 'base_price' => 100000, 'is_active' => true]);
        $roll = ScrollCode::create(['code' => 'ROLL-' . $item, 'film_product_id' => $product->id, 'store_id' => $this->storeA->id, 'status' => 'allocated', 'usage_count' => 0, 'total_length_meters' => 30, 'remaining_length_meters' => 30]);
        InventoryItem::create(['code' => $item, 'name' => 'Film', 'category' => 'Film', 'status' => 'in_stock', 'scroll_code_id' => $roll->id]);

        return $roll;
    }

    private function call_(string $path, array $body = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->staff(), 'api')->postJson("/api/staff/inventory/INV-WF{$path}", $body);
    }

    private const PIECE = [['length_cm' => 150, 'width_cm' => 50]];

    public function test_recording_pieces_stores_the_leftover(): void
    {
        $roll = $this->roll();

        $this->call_('/record-usage', ['pieces' => self::PIECE, 'offcut_count' => 3])->assertOk();

        $this->assertSame('28.50', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame([[150, 102]], $roll->offcuts()->get()->map(fn ($o) => [$o->length_cm, $o->width_cm])->all());
    }

    public function test_the_preview_draws_without_saving(): void
    {
        $roll = $this->roll();

        $this->call_('/cut-preview', ['pieces' => self::PIECE])->assertOk()->assertJsonPath('data.leftovers.0.width_cm', 102);

        $this->assertSame('30.00', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame(0, $roll->offcuts()->count());

        $response = $this->call_('/cut-preview', ['pieces' => [['length_cm' => 150, 'width_cm' => 200]]])->assertStatus(422);
        $this->assertStringContainsString('152', $response->json('message'));
    }

    public function test_old_apps_may_still_send_meters_until_sizes_are_required(): void
    {
        $roll = $this->roll();

        $this->call_('/record-usage', ['meters' => 1])->assertOk();

        config(['features.wf_cut_required' => true]);
        $this->call_('/record-usage', ['meters' => 1])->assertStatus(422)->assertJsonPath('message', 'Isi ukuran potongan.');
        $this->assertSame('29.00', (string) $roll->fresh()->remaining_length_meters);
    }

    public function test_ppf_rolls_keep_using_meters(): void
    {
        config(['features.wf_cut_required' => true]);
        $roll = $this->roll('INV-WF', 'ppf');

        $this->call_('/record-usage', ['meters' => 2])->assertOk();
        $this->call_('/record-usage', ['pieces' => self::PIECE])->assertStatus(422);

        $this->assertSame('28.00', (string) $roll->fresh()->remaining_length_meters);
    }

    public function test_leftovers_list_their_size_and_drawing_and_need_pieces_to_be_used(): void
    {
        $roll = $this->roll();
        $roll->recordCut(self::PIECE, null);
        $offcut = $roll->offcuts()->sole();
        $user = $this->staff();

        $row = $this->actingAs($user, 'api')->getJson('/api/staff/inventory/INV-WF/offcuts')->assertOk()->json('data.0');
        $this->assertSame('ROLL-INV-WF #1', $row['code']);
        $this->assertSame([150, 102], [$row['length_cm'], $row['width_cm']]);
        $this->assertSame(102, $row['layout']['leftovers'][0]['width_cm']);

        $this->call_("/cut-preview", ['pieces' => [['length_cm' => 100, 'width_cm' => 50]], 'offcut_id' => $offcut->id], $user)->assertOk()->assertJsonPath('data.width_cm', 102);
        $this->call_("/offcuts/{$offcut->id}/use", ['car_part' => 'Kaca Depan', 'spk_number' => 'SPK-1'], $user)->assertStatus(422);
        $this->call_("/offcuts/{$offcut->id}/use", ['car_part' => 'Kaca Depan', 'spk_number' => 'SPK-1', 'pieces' => [['length_cm' => 100, 'width_cm' => 50]]], $user)
            ->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(ScrollCodeOffcut::USED, $offcut->fresh()->status);
    }

    public function test_a_sized_leftover_can_be_discarded_by_the_own_store_only(): void
    {
        $roll = $this->roll();
        $roll->recordCut(self::PIECE, null);
        $offcut = $roll->offcuts()->sole();

        $this->call_("/offcuts/{$offcut->id}/discard", ['reason' => 'Terlalu kecil'], $this->staff($this->storeB))->assertStatus(403);
        $this->call_("/offcuts/{$offcut->id}/discard", [])->assertStatus(422);
        $this->call_("/offcuts/{$offcut->id}/discard", ['reason' => 'Terlalu kecil'])->assertOk()->assertJsonCount(0, 'data');

        $this->assertSame(ScrollCodeOffcut::DISCARDED, $offcut->fresh()->status);
    }
}
