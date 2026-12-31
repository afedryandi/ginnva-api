<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialPack;
use App\Models\SharedMaterialCycle;
use App\Models\Store;
use App\Models\User;
use App\Services\MaterialMemoStockService;
use App\Services\SharedMaterialCycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Koreksi data lama: kemasan yang sama tercatat diambil sebagai kemasan baru berulang-ulang. */
class FixSharedPackHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $admin;
    private RawMaterial $clay;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'a@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $this->clay = RawMaterial::create(['name' => 'Clay', 'code' => 'CLAY', 'category' => 'chemical', 'unit' => 'gram', 'current_stock' => 800, 'unit_cost' => 100, 'withdrawal_multiple' => 200, 'is_shared_pack' => true]);
    }

    private function booking(): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(['booking_number' => 'BKG-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id, 'service_type' => 'Detailing',
            'product_detailing' => true, 'preferred_date' => now()->toDateString(), 'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812']);
    }

    private function take(string $number): MaterialMemoItem
    {
        $this->travel(1)->hours();
        $memo = MaterialMemo::create(['memo_number' => $number, 'created_by' => $this->admin->id, 'store_id' => $this->store->id, 'booking_id' => $this->booking()->id]);

        return MaterialMemoStockService::addMaterial($this->clay->fresh(), 'raw_material', $memo, 200, $this->admin->id, null);
    }

    /** Riwayat seperti di lapangan: empat pengambilan "baru", padahal hanya M1 dan M3 yang benar-benar baru. */
    private function history(): array
    {
        $items = [$this->take('M1'), $this->take('M2'), $this->take('M3'), $this->take('M4')];
        // Cara lama menutup kemasan sebelumnya tiap kali ada pengambilan.
        SharedMaterialCycle::orderBy('id')->get()->slice(0, 3)->each->update(['closed_at' => now()]);

        return $items;
    }

    private function stock(): float
    {
        return (float) $this->clay->fresh()->current_stock;
    }

    public function test_the_preview_changes_nothing(): void
    {
        $this->history();

        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--baru' => ['CLAY:M3']])->expectsOutputToContain('PRATINJAU')->assertSuccessful();

        $this->assertSame(0.0, $this->stock());
        $this->assertSame(0, MaterialMemoItem::where('use_opened', true)->count());
        $this->assertSame(4, SharedMaterialCycle::count());
    }

    public function test_apply_turns_repeat_takes_into_used_packs_and_shares_the_cost(): void
    {
        [$a, $b, $c, $d] = $this->history();

        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--baru' => ['CLAY:M3'], '--apply' => true])->assertSuccessful();

        $this->assertSame(400.0, $this->stock(), 'Dua kemasan benar-benar keluar.');
        $this->assertFalse($a->fresh()->use_opened);
        $this->assertTrue($b->fresh()->use_opened);
        $this->assertFalse($c->fresh()->use_opened);
        $this->assertTrue($d->fresh()->use_opened);
        $cycles = SharedMaterialCycle::orderBy('id')->get();
        $this->assertCount(2, $cycles);
        $this->assertSame([2, 2], $cycles->map->bookingCount()->all());
        $this->assertNotNull($cycles[0]->closed_at, 'Kemasan pertama habis saat yang kedua diambil.');
        $this->assertNull($cycles[1]->closed_at);
        $this->assertSame(10000.0, $cycles[0]->costPerBooking(), 'Rp20.000 dibagi 2 booking.');
        $this->assertSame(2, RawMaterialPack::where('status', 'baru')->count());
        $this->assertSame(1, RawMaterialPack::where('status', 'dibuka')->where('outside_stock', true)->count());

        // Dijalankan lagi tidak mengubah apa pun.
        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--baru' => ['CLAY:M3'], '--apply' => true])->assertSuccessful();
        $this->assertSame(400.0, $this->stock());
        $this->assertSame(2, SharedMaterialCycle::count());
    }

    public function test_a_returned_but_opened_first_take_leaves_the_stock(): void
    {
        $item = $this->take('M1');
        $item->memo->update(['booking_id' => null]);
        // Cara lama: pengembalian penuh menambah stok dan menghapus siklusnya.
        $this->clay->fresh()->recordMovement('in', 200, $this->admin->id, 'pengembalian lama', storeId: $this->store->id, sourceType: 'memo', sourceId: $item->material_memo_id);
        $item->update(['qty_returned' => 200, 'qty_used' => 0]);
        $this->assertSame(800.0, $this->stock());

        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--dibuka' => ['CLAY:M1'], '--apply' => true])->assertSuccessful();

        $this->assertSame(600.0, $this->stock());
        $this->assertSame('used', $item->fresh()->return_condition);
        $this->assertNotNull(app(SharedMaterialCycleService::class)->openCycle($this->clay->id, $this->store->id));
    }

    public function test_a_first_take_recorded_before_the_material_was_shared_gets_its_pack(): void
    {
        $this->clay->forceFill(['is_shared_pack' => false])->saveQuietly();
        $first = $this->take('M1');
        $this->clay->forceFill(['is_shared_pack' => true])->saveQuietly();
        $this->take('M2');

        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--apply' => true])->assertSuccessful();

        $this->assertSame(600.0, $this->stock());
        $this->assertSame(1, SharedMaterialCycle::count());
        $this->assertSame($first->id, SharedMaterialCycle::first()->material_memo_item_id);
        $this->assertSame(2, SharedMaterialCycle::first()->bookingCount());
    }

    public function test_an_unknown_code_or_memo_is_refused(): void
    {
        $this->history();

        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['TIDAKADA'], '--apply' => true])->assertFailed();
        $this->artisan('stok:koreksi-kemasan', ['--bahan' => ['CLAY'], '--baru' => ['CLAY:M9'], '--apply' => true])->assertFailed();
        $this->assertSame(0.0, $this->stock());
    }
}
