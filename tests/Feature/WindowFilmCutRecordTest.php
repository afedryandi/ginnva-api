<?php

namespace Tests\Feature;

use App\Models\FilmProduct;
use App\Models\MaterialMemo;
use App\Models\ScrollCode;
use App\Models\ScrollCodeOffcut;
use App\Models\Store;
use App\Models\User;
use App\Services\MaterialMemoStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Pemakaian roll kaca film sebagai ukuran potongan: sisanya berukuran, berkode, bisa dipotong lagi, dan bisa dibatalkan selama belum dipakai. */
class WindowFilmCutRecordTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate('super_admin', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->admin = tap(User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x', 'is_active' => true]), fn (User $u) => $u->assignRole('super_admin'));
    }

    private function roll(string $code = 'WF-001', string $type = 'window_film'): ScrollCode
    {
        $product = FilmProduct::create(['sku' => 'F-' . uniqid(), 'name' => 'Film Uji', 'product_type' => $type, 'position' => 'front', 'base_price' => 100000, 'is_active' => true]);

        return ScrollCode::create(['code' => $code, 'film_product_id' => $product->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'usage_count' => 0, 'total_length_meters' => 30, 'remaining_length_meters' => 30]);
    }

    private function pieces(array ...$pieces): array
    {
        return array_map(fn (array $p) => ['length_cm' => $p[0], 'width_cm' => $p[1]], $pieces);
    }

    private function sizes($offcuts): array
    {
        return collect($offcuts)->map(fn (ScrollCodeOffcut $o) => [$o->length_cm, $o->width_cm])->values()->all();
    }

    private function assertRejected(callable $action, string $expected): void
    {
        try {
            $action();
            $this->fail("Seharusnya ditolak: {$expected}");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function test_a_cut_shortens_the_roll_and_stores_the_sized_leftover(): void
    {
        $roll = $this->roll();
        $usage = $roll->recordCut($this->pieces([150, 50]), $this->admin->id);

        $this->assertSame('28.50', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame('1.50', (string) $usage->meters);

        $offcut = $roll->offcuts()->sole();
        $this->assertSame([150, 102], [$offcut->length_cm, $offcut->width_cm]);
        $this->assertSame(1, $offcut->piece_no);
        $this->assertSame('WF-001 #1', $offcut->code());
        $this->assertStringContainsString('150 x 102 cm', $offcut->label());
        $this->assertSame($usage->id, $offcut->scroll_code_usage_id);
        $this->assertSame($offcut->id, $usage->fresh()->cut_layout['leftovers'][0]['offcut_id']);
        $this->assertSame('WF-001 #1', $usage->fresh()->cut_layout['leftovers'][0]['code']);
    }

    public function test_a_cut_longer_than_the_roll_changes_nothing(): void
    {
        $roll = $this->roll();

        $this->assertRejected(fn () => $roll->recordCut($this->pieces([3100, 50]), $this->admin->id), 'Meter tidak cukup');
        $this->assertSame('30.00', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame(0, $roll->offcuts()->count());
    }

    public function test_only_window_film_rolls_are_cut_by_size(): void
    {
        $this->assertRejected(fn () => $this->roll('PPF-1', 'ppf')->recordCut($this->pieces([150, 50]), $this->admin->id), 'kaca film');
    }

    public function test_a_leftover_can_be_cut_again_once(): void
    {
        $roll = $this->roll();
        $roll->recordCut($this->pieces([150, 50]), $this->admin->id);
        $parent = $roll->offcuts()->sole();

        $children = $parent->cut($this->pieces([100, 50]), null, 'SPK-1', 'Kaca Depan', $this->admin->id);

        $this->assertSame(ScrollCodeOffcut::USED, $parent->fresh()->status);
        $this->assertSame('Kaca Depan', $parent->fresh()->car_part);
        $this->assertSame([[150, 52], [50, 50]], $this->sizes($children));
        $this->assertSame([2, 3], $children->pluck('piece_no')->all());
        $this->assertSame([$parent->id], $children->pluck('parent_offcut_id')->unique()->values()->all());
        $this->assertSame('28.50', (string) $roll->fresh()->remaining_length_meters);
        $this->assertRejected(fn () => $parent->cut($this->pieces([10, 10]), null, 'SPK-1', 'Kaca Belakang', $this->admin->id), 'tidak tersimpan');
    }

    public function test_a_usage_with_a_used_leftover_cannot_be_reversed(): void
    {
        $roll = $this->roll();
        $usage = $roll->recordCut($this->pieces([150, 50]), $this->admin->id);
        $parent = $roll->offcuts()->sole();
        $parent->cut($this->pieces([100, 50]), null, 'SPK-1', 'Kaca Depan', $this->admin->id);

        $this->assertRejected(fn () => $roll->reverseUsage($usage), 'sisa');
        $this->assertSame('28.50', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame(3, $roll->offcuts()->count());
    }

    public function test_reversing_an_untouched_usage_removes_its_leftovers(): void
    {
        $roll = $this->roll();
        $usage = $roll->recordCut($this->pieces([150, 50]), $this->admin->id);

        $roll->reverseUsage($usage);

        $this->assertSame('30.00', (string) $roll->fresh()->remaining_length_meters);
        $this->assertSame(0, $roll->offcuts()->count());
    }

    public function test_reversing_a_leftover_use_restores_it_until_a_child_is_used(): void
    {
        $roll = $this->roll();
        $roll->recordCut($this->pieces([150, 50]), $this->admin->id);
        $parent = $roll->offcuts()->sole();
        $parent->cut($this->pieces([100, 50]), null, 'SPK-1', 'Kaca Depan', $this->admin->id);

        $parent->reverseUse();

        $this->assertSame(ScrollCodeOffcut::STORED, $parent->fresh()->status);
        $this->assertNull($parent->fresh()->car_part);
        $this->assertSame(1, $roll->offcuts()->count());

        $child = $parent->cut($this->pieces([100, 50]), null, 'SPK-1', 'Kaca Depan', $this->admin->id)->first();
        $child->cut($this->pieces([20, 20]), null, 'SPK-2', 'Kaca Samping', $this->admin->id);
        $this->assertRejected(fn () => $parent->reverseUse(), 'sisa');
    }

    public function test_a_sized_leftover_is_not_taken_without_a_size_or_through_a_memo(): void
    {
        $roll = $this->roll();
        $roll->recordCut($this->pieces([150, 50]), $this->admin->id);
        $offcut = $roll->offcuts()->sole();
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-T-1', 'store_id' => $this->store->id, 'created_by' => $this->admin->id]);

        $this->assertRejected(fn () => $offcut->markUsed(null, 'SPK-1', 'Kaca Depan', $this->admin->id), 'ukuran potongan');
        $this->assertRejected(fn () => MaterialMemoStockService::addOffcut($offcut, $memo, 'Kaca Depan', $this->admin->id, null), 'ukuran potongan');
        $this->assertSame(ScrollCodeOffcut::STORED, $offcut->fresh()->status);
    }

    public function test_stored_leftovers_can_be_given_a_size_and_old_ones_keep_their_number(): void
    {
        $roll = $this->roll();
        $old = $roll->storeOffcuts(1, null, null, $this->admin->id)->first();
        $sized = $roll->storeOffcuts(1, null, null, $this->admin->id, null, 200, 60)->first();

        $this->assertFalse($old->hasSize());
        $this->assertTrue($sized->hasSize());
        $this->assertNotSame($old->code(), $sized->code());
        $this->assertRejected(fn () => $roll->storeOffcuts(1, null, null, $this->admin->id, null, 200, 153), '152');
        $this->assertRejected(fn () => $roll->storeOffcuts(1, null, null, $this->admin->id, null, 200), 'lebar');
    }
}
