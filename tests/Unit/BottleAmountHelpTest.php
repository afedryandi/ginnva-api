<?php

namespace Tests\Unit;

use App\Models\RawMaterial;
use Tests\TestCase;

class BottleAmountHelpTest extends TestCase
{
    public function test_shows_bottles_pure_and_diluted_amounts(): void
    {
        $diluted = new RawMaterial(['unit' => 'ml', 'withdrawal_multiple' => 50, 'diluted_volume' => 150]);
        $plain = new RawMaterial(['unit' => 'ml', 'withdrawal_multiple' => 250]);

        $this->assertSame('= 2 botol · 100 ml murni · 300 ml campuran air', $diluted->amountHelp(100));
        $this->assertSame('= 2 botol · 500 ml', $plain->amountHelp(500));
        $this->assertSame('Isi dalam ml, kelipatan 50 (1 botol = 50 ml murni · 150 ml campuran air).', $diluted->amountHelp(null));
        $this->assertSame('Isi dalam ml, kelipatan 250 (1 botol = 250 ml).', $plain->amountHelp(''));
        $this->assertNull((new RawMaterial(['unit' => 'pcs']))->amountHelp(3));
    }

    public function test_uses_the_package_name_of_the_material(): void
    {
        $clay = new RawMaterial(['unit' => 'gram', 'withdrawal_multiple' => 200, 'package_label' => 'pcs']);

        $this->assertSame('= 2 pcs · 400 gram', $clay->amountHelp(400));
        $this->assertSame('Isi dalam gram, kelipatan 200 (1 pcs = 200 gram).', $clay->amountHelp(null));
        $this->assertSame('botol', (new RawMaterial(['package_label' => '']))->packageLabel());
    }
}
