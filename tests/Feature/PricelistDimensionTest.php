<?php

namespace Tests\Feature;

use App\Services\GoogleSheetsService;
use App\Services\PricelistDataService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PricelistDimensionTest extends TestCase
{
    public function test_car_area_includes_dimension_text_from_the_sheet(): void
    {
        config(['features.pricelist_from_database' => false]);
        Cache::flush();

        $this->mock(GoogleSheetsService::class, function ($mock) {
            $mock->shouldReceive('getValues')->once()->with('Data Ukuran!A2:J2000')->andReturn([
                ['JETOUR', 'T1', 1.2, 1.332, 0.3675, 0, '75x160x1', '45x85x2 + 63x45x2', '105x35x1'],
                ['AUDI', 'A-2', 1.302, 2.1432, 0.8816, 0.5976],
            ]);
        });

        $service = app(PricelistDataService::class);
        $t1 = $service->getCarSqm('JETOUR', 'T1');

        $this->assertSame(1.332, $t1['sqmSamping']);
        $this->assertSame('45x85x2 + 63x45x2', $t1['ukuranSamping']);
        $this->assertSame('105x35x1', $t1['ukuranBelakang']);
        $this->assertSame('', $t1['ukuranSunroof']);
        // baris lama tanpa kolom ukuran tetap terbaca
        $this->assertSame('', $service->getCarSqm('AUDI', 'A-2')['ukuranDepan']);
    }
}
