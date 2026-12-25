<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use App\Models\FilmProduct;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Pilihan produk di baris invoice mengikuti Jenis Layanan; Detailing dan Premium Wash tidak perlu dipilih. */
class InvoiceProductPickerTest extends TestCase
{
    use RefreshDatabase;

    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');
        FilmProduct::query()->delete();

        foreach (['ppf' => 'PPF A', 'window_film' => 'Kaca A', 'detailing' => 'Detailing', 'premium_wash' => 'Premium Wash'] as $type => $name) {
            $this->products[$type] = FilmProduct::forceCreate(['name' => $name, 'sku' => strtoupper($type), 'product_type' => $type, 'base_price' => 500_000, 'is_active' => true]);
        }
    }

    public function test_the_product_list_follows_the_service_type_of_the_row(): void
    {
        $names = fn (?string $service) => array_values(\App\Filament\Resources\InvoiceResource::productOptions($service));

        $this->assertSame(['Kaca A'], $names('kaca_film'));
        $this->assertSame(['PPF A'], $names('ppf'));
        $this->assertCount(4, $names(null), 'Tanpa jenis layanan semua produk tampil.');
    }

    public function test_detailing_rows_have_no_picker_and_take_the_single_product(): void
    {
        $page = Livewire::test(CreateInvoice::class);
        $key = array_key_first($page->get('data.items'));

        $page->set("data.items.{$key}.service_type", 'detailing')
            ->assertFormSet(function (array $state) use ($key) {
                $row = $state['items'][$key];
                $this->assertSame($this->products['detailing']->id, (int) $row['film_product_id']);
                $this->assertSame('Detailing', $row['name']);
                $this->assertEquals(500_000, (float) $row['price']);
            })
            ->assertFormFieldExists('items', fn ($repeater) => ! collect($repeater->getChildComponentContainers()[$key]->getComponents())
                ->contains(fn ($c) => $c instanceof Select && $c->getName() === 'film_product_id' && $c->isVisible()));

        // Pindah ke PPF: produk detailing yang menempel dilepas.
        $page->set("data.items.{$key}.service_type", 'ppf')->assertSet("data.items.{$key}.film_product_id", null);
    }

    public function test_an_existing_price_is_not_replaced(): void
    {
        $page = Livewire::test(CreateInvoice::class);
        $key = array_key_first($page->get('data.items'));

        $page->set("data.items.{$key}.price", 0)->set("data.items.{$key}.name", 'Detailing (paket)')->set("data.items.{$key}.service_type", 'detailing')
            ->assertSet("data.items.{$key}.price", 0)
            ->assertSet("data.items.{$key}.name", 'Detailing (paket)');
    }
}
