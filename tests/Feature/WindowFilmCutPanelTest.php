<?php

namespace Tests\Feature;

use App\Filament\Resources\InventoryItemResource\Pages\ListInventoryItems;
use App\Filament\Resources\ScrollCodeResource\Pages\ViewScrollCode;
use App\Filament\Resources\ScrollCodeResource\RelationManagers\OffcutsRelationManager;
use App\Filament\Resources\ScrollCodeResource\RelationManagers\UsagesRelationManager;
use App\Models\FilmProduct;
use App\Models\InventoryItem;
use App\Models\ScrollCode;
use App\Models\ScrollCodeOffcut;
use App\Models\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Admin panel: catat pemakaian kaca film sebagai ukuran potongan, pakai dan batalkan sisa, dan gambarnya. */
class WindowFilmCutPanelTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate('super_admin', 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $this->actingAs(tap(User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x', 'is_active' => true]), fn (User $u) => $u->assignRole('super_admin')), 'web');
    }

    private function roll(string $code = 'WF-001', string $type = 'window_film'): ScrollCode
    {
        $product = FilmProduct::create(['sku' => 'F-' . uniqid(), 'name' => 'Film Uji', 'product_type' => $type, 'position' => 'front', 'base_price' => 100000, 'is_active' => true]);

        return ScrollCode::create(['code' => $code, 'film_product_id' => $product->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'usage_count' => 0, 'total_length_meters' => 30, 'remaining_length_meters' => 30]);
    }

    private const PIECE = [['length_cm' => 150, 'width_cm' => 50]];

    private function offcuts(ScrollCode $roll)
    {
        return Livewire::test(OffcutsRelationManager::class, ['ownerRecord' => $roll, 'pageClass' => ViewScrollCode::class]);
    }

    public function test_recording_usage_asks_pieces_for_window_film_and_meters_for_ppf(): void
    {
        $undo = Repeater::fake();
        $film = $this->roll();
        $ppf = $this->roll('PPF-1', 'ppf');
        $filmItem = InventoryItem::create(['code' => 'INV-WF', 'name' => 'Film', 'category' => 'Film', 'status' => 'in_stock', 'scroll_code_id' => $film->id]);
        $ppfItem = InventoryItem::create(['code' => 'INV-PPF', 'name' => 'PPF', 'category' => 'PPF', 'status' => 'in_stock', 'scroll_code_id' => $ppf->id]);

        Livewire::test(ListInventoryItems::class)
            ->callTableAction('record_scroll_code_usage', $filmItem->getKey(), data: ['pieces' => self::PIECE, 'spk_number' => 'SPK-1'])
            ->assertHasNoTableActionErrors()
            ->callTableAction('record_scroll_code_usage', $ppfItem->getKey(), data: ['meters' => 2, 'spk_number' => 'SPK-1'])
            ->assertHasNoTableActionErrors();

        $undo();
        $this->assertSame('28.50', (string) $film->fresh()->remaining_length_meters);
        $this->assertSame(1, $film->offcuts()->count());
        $this->assertSame('28.00', (string) $ppf->fresh()->remaining_length_meters);
    }

    public function test_leftovers_can_be_stored_with_a_size_cut_and_undone(): void
    {
        $undo = Repeater::fake();
        $roll = $this->roll();

        $this->offcuts($roll)->callTableAction('store_offcuts', data: ['count' => 1])->assertHasTableActionErrors(['length_cm', 'width_cm']);
        $this->offcuts($roll)->callTableAction('store_offcuts', data: ['count' => 1, 'length_cm' => 200, 'width_cm' => 102])->assertHasNoTableActionErrors();
        $offcut = $roll->offcuts()->sole();

        $this->offcuts($roll)->callTableAction('use_offcut', $offcut, data: ['pieces' => self::PIECE, 'spk_number' => 'SPK-1', 'car_part' => 'Kaca Depan'])->assertHasNoTableActionErrors();
        $undo();
        $this->assertSame(ScrollCodeOffcut::USED, $offcut->fresh()->status);
        $this->assertSame(3, $roll->offcuts()->count());

        $this->offcuts($roll)->callTableAction('reverse_use', $offcut->fresh())->assertHasNoTableActionErrors();
        $this->assertSame(ScrollCodeOffcut::STORED, $offcut->fresh()->status);
        $this->assertSame(1, $roll->offcuts()->count());
    }

    public function test_undoing_a_usage_with_a_used_leftover_only_warns(): void
    {
        $roll = $this->roll();
        $usage = $roll->recordCut(self::PIECE, null);
        $roll->offcuts()->sole()->cut([['length_cm' => 50, 'width_cm' => 50]], null, 'SPK-1', 'Kaca Depan', auth()->id());

        Livewire::test(UsagesRelationManager::class, ['ownerRecord' => $roll, 'pageClass' => ViewScrollCode::class])
            ->assertTableActionVisible('view_cut', $usage)
            ->callTableAction('reverse', $usage)
            ->assertNotified('Pemakaian tidak bisa dibatalkan');

        $this->assertSame('28.50', (string) $roll->fresh()->remaining_length_meters);
    }

    public function test_the_drawing_shows_the_piece_and_the_leftover(): void
    {
        $usage = $this->roll()->recordCut(self::PIECE, null);

        $html = view('filament.window-film-cut', ['layout' => $usage->cut_layout])->render();

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString('WF-001 #1', $html);
        $this->assertStringContainsString('150 x 102', $html);
        $this->assertStringContainsString('150 x 50', $html);
    }
}
