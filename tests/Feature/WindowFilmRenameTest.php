<?php

namespace Tests\Feature;

use App\Models\FilmProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WindowFilmRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_are_renamed_by_sku(): void
    {
        $make = fn (string $sku, string $name) => FilmProduct::withoutGlobalScopes()->updateOrCreate(['sku' => $sku], ['name' => $name, 'product_type' => 'window_film', 'base_price' => 0, 'is_active' => true]);
        $signature = $make('WF-A70', 'Ginnva Signature');
        $h15 = $make('WF-H15', 'Ginnva H15 (Samping/Belakang)');
        $other = $make('WF-PANORAMIC', 'Panoramic H15/H30');

        (require database_path('migrations/2027_01_09_000002_rename_window_film_products.php'))->up();

        $this->assertSame(['Ailux A70', 'H-Series H15', 'Panoramic H15/H30'], [$signature->fresh()->name, $h15->fresh()->name, $other->fresh()->name]);
    }
}
