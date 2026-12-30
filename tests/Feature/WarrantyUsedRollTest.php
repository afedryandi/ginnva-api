<?php

namespace Tests\Feature;

use App\Models\ScrollCode;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Roll yang baru habis masih bisa dipilih di garansi selama 30 hari, karena garansi dibuat sesudah pemasangan (2026-12-29). */
class WarrantyUsedRollTest extends TestCase
{
    use RefreshDatabase;

    private function roll(string $code, array $attributes): void
    {
        ScrollCode::create(array_merge(['code' => $code, 'status' => 'allocated'], $attributes));
    }

    /** @return list<string> */
    private function selectable(?string $keep = null): array
    {
        return array_keys(ScrollCode::query()->selectableForWarranty($keep)->orderBy('code')->get()->mapWithKeys(fn (ScrollCode $roll) => [$roll->code => $roll->warrantyOptionLabel()])->all());
    }

    public function test_rolls_that_ran_out_within_30_days_stay_selectable(): void
    {
        $this->roll('A-OUT', []);
        $this->roll('B-RECENT', ['status' => 'used', 'used_at' => now()->subDays(29)]);
        $this->roll('C-OLD', ['status' => 'used', 'used_at' => now()->subDays(31)]);
        $this->roll('D-STORED', ['status' => 'unallocated']);
        $this->roll('E-SOLD', ['status' => 'sold', 'used_at' => now()]);
        $this->roll('F-FULL', ['status' => 'used', 'used_at' => now(), 'max_usage' => 2, 'usage_count' => 2]);

        $this->assertSame(['A-OUT', 'B-RECENT'], $this->selectable());
        $this->assertSame('B-RECENT (habis)', ScrollCode::where('code', 'B-RECENT')->first()->warrantyOptionLabel());
        $this->assertSame('A-OUT', ScrollCode::where('code', 'A-OUT')->first()->warrantyOptionLabel());
    }

    public function test_the_roll_already_on_the_warranty_stays_listed(): void
    {
        $this->roll('C-OLD', ['status' => 'used', 'used_at' => now()->subYear()]);

        $this->assertSame(['C-OLD'], $this->selectable('C-OLD'));
    }
}
