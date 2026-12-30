<?php

namespace Tests\Feature;

use App\Services\GoogleSheetsService;
use App\Services\PricelistDataService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Dua baris "J5 (p. ... A70/H70)" tampil sebagai satu tipe J5; ukuran kaca depan mengikuti produk depan (2026-12-30). */
class PricelistFrontVariantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['features.pricelist_from_database' => false]);
        Cache::flush();
        $this->mock(GoogleSheetsService::class, function ($mock) {
            $mock->shouldReceive('getValues')->andReturn([
                ['JAECOO', 'J5 (p. Serat A70)', 1.131, 1.7136, 0.38, 0, '78x145x1', '53x100x2', '38x100x1'],
                ['JAECOO', 'J5 (p. biasa H70)', 1.216, 1.7136, 0.38, 0, '152x80x1', '53x100x2', '38x100x1'],
                ['JAECOO', 'J7 HYBIRD 2025', 1.275, 2.025, 0.4725, 1.2325],
            ]);
        });
    }

    public function test_the_two_front_variants_are_listed_as_one_model(): void
    {
        $this->assertSame(['J5', 'J7 HYBIRD 2025'], app(PricelistDataService::class)->getModels('JAECOO'));
    }

    public function test_the_merged_model_carries_the_front_size_of_each_product(): void
    {
        $car = app(PricelistDataService::class)->getCarSqm('JAECOO', 'J5');

        $this->assertSame([1.216, '152x80x1', 1.7136], [$car['sqmDepan'], $car['ukuranDepan'], $car['sqmSamping']]);
        $this->assertSame(['sqmDepan' => 1.131, 'ukuranDepan' => '78x145x1'], $car['depanVarian']['A70']);
    }

    public function test_an_ordinary_model_has_no_front_variants(): void
    {
        $this->assertArrayNotHasKey('depanVarian', app(PricelistDataService::class)->getCarSqm('JAECOO', 'J7 HYBIRD 2025'));
    }
}
