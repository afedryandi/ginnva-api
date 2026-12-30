<?php

namespace Tests\Feature;

use App\Exports\WarrantyExport;
use App\Filament\Resources\WarrantyResource\Pages\CreateWarranty;
use App\Models\FilmProduct;
use App\Models\ScrollCode;
use App\Models\Store;
use App\Models\User;
use App\Models\Warranty;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Roll kaca film untuk sunroof dicatat terpisah di garansi (keputusan pemilik 2026-12-29). */
class WarrantySunroofTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    private function roll(string $code, string $position = 'side_rear'): ScrollCode
    {
        $film = FilmProduct::create(['sku' => 'WF-' . $code, 'name' => 'H15 ' . $code, 'product_type' => 'window_film', 'position' => $position, 'base_price' => 1000, 'is_active' => true]);

        return ScrollCode::create(['code' => $code, 'status' => 'allocated', 'store_id' => $this->store->id, 'film_product_id' => $film->id, 'total_length_meters' => 30]);
    }

    private function warranty(array $overrides = []): Warranty
    {
        return Warranty::create(array_merge([
            'customer_name' => 'Budi', 'phone_number' => '081234567890', 'car_plate' => 'B 1 AZL', 'car_type' => 'Jazz',
            'product_series' => 'Ginnva WF', 'product_category' => 'window_film', 'installation_date' => now()->toDateString(),
            'expiry_date' => now()->addYears(5)->toDateString(), 'dealer_name' => 'Ginnva House', 'store_id' => $this->store->id,
            'status' => 'active', 'review_status' => 'approved',
        ], $overrides));
    }

    private function used(string $code): int
    {
        return (int) ScrollCode::where('code', $code)->value('usage_count');
    }

    public function test_a_sunroof_roll_counts_like_any_other_and_fills_the_film_type(): void
    {
        $this->roll('SR-1');

        $warranty = $this->warranty(['warranty_code' => null, 'roll_number_sunroof' => 'SR-1']);

        $this->assertMatchesRegularExpression('/^GNV-WF-\d{5}$/', $warranty->warranty_code);
        $this->assertSame('H15 SR-1', $warranty->film_model_sunroof);
        $this->assertSame(1, $this->used('SR-1'));
        $this->assertSame(1, ScrollCode::where('code', 'SR-1')->first()->warranties()->count());

        $warranty->delete();
        $this->assertSame(0, $this->used('SR-1'));
    }

    public function test_one_roll_on_side_and_sunroof_is_one_use_and_later_edits_do_not_count_again(): void
    {
        $this->roll('SR-2');
        $this->roll('SR-3');
        $warranty = $this->warranty(['roll_number_side_rear' => 'SR-2']);

        $warranty->update(['roll_number_sunroof' => 'SR-2']);
        $this->assertSame(1, $this->used('SR-2'), 'Roll yang sama di mobil yang sama = satu pemakaian.');

        $warranty->update(['roll_number_sunroof' => 'SR-3']);
        $this->assertSame([1, 1], [$this->used('SR-2'), $this->used('SR-3')]);

        $warranty->update(['roll_number_sunroof' => null]);
        $this->assertSame([1, 0], [$this->used('SR-2'), $this->used('SR-3')]);
    }

    public function test_the_form_offers_every_window_film_roll_for_the_sunroof_and_the_outputs_show_it(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->roll('SR-4');
        $this->roll('FR-4', 'front');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');

        Livewire::test(CreateWarranty::class)
            ->fillForm(['store_id' => $this->store->id, 'product_category' => 'window_film'])
            ->assertFormFieldExists('roll_number_sunroof', fn ($field) => collect($field->getOptions())->keys()->sort()->values()->all() === ['FR-4', 'SR-4']); // kaca depan (mis. H70) juga bisa dipakai di sunroof

        $warranty = $this->warranty(['roll_number_sunroof' => 'SR-4']);
        $export = new WarrantyExport();
        $row = array_combine($export->headings(), $export->map($warranty));
        $this->assertSame('SR-4', $row['Roll Number Sunroof (Window Film)']);
        $this->assertSame('H15 SR-4', $row['Tipe Film Sunroof (Window Film)']);

        $html = view('pdf.warranty_card', ['warranty' => $warranty->load('store'), 'qrCodeDataUri' => ''])->render();
        $this->assertStringContainsString('Sunroof', $html);
        $this->assertStringContainsString('SR-4', $html);
    }
}
