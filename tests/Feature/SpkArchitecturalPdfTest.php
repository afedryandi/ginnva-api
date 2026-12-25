<?php

namespace Tests\Feature;

use App\Models\Spk;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SPK kaca film arsitektur (gedung/rumah) punya lembar cetak sendiri tanpa bagian kendaraan (permintaan 2026-12-24). */
class SpkArchitecturalPdfTest extends TestCase
{
    use RefreshDatabase;

    private function html(string $checked): string
    {
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $spk = Spk::create(['spk_number' => 'SPK-' . uniqid(), 'store_id' => $store->id, 'customer_name' => 'Edy', 'checked_in_at' => '2026-12-24 14:00:00', 'notes' => "- Seri D15.\n- Luas 1 m²."]);
        $spk->checklistItems()->createMany([
            ['category' => 'pekerjaan', 'label' => 'PPF', 'is_checked' => $checked === 'PPF'],
            ['category' => 'pekerjaan', 'label' => 'Kaca Film Arsitektur', 'is_checked' => $checked !== 'PPF'],
            ['category' => 'extra_service', 'label' => 'Wheel Cleaning', 'is_checked' => false],
            ['category' => 'perlengkapan', 'label' => 'Ban Serep', 'is_checked' => false],
        ]);

        return view('pdf.spk', ['spk' => $spk->fresh(), 'isReprint' => false])->render();
    }

    public function test_architectural_spk_drops_the_vehicle_parts(): void
    {
        $html = $this->html('Kaca Film Arsitektur');

        $this->assertMatchesRegularExpression('/Tanggal<br>Pemasangan<\/td><td>: 24 \w{3} 2026<\/td>/', $html);

        $this->assertMatchesRegularExpression('/- Seri D15\.<br \/>\s+- Luas/', $html);

        $this->assertSame(5, substr_count($html, 'class="write-line"'));

        foreach (['Kondisi Kaca', 'Kaca Film Arsitektur', 'kondisi kaca, diketahui'] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }

        foreach (['Kondisi Kendaraan', 'kondisi kendaraan', 'width="250"', 'Kode Kerusakan', 'titik kerusakan', 'PPF', 'Extra Services', 'Wheel Cleaning', 'Perlengkapan Kendaraan', 'Ban Serep', 'STNK Asli', 'barang berharga', 'No. Polisi', 'No. Rangka', 'Merek / Model', '>Tahun<', '>Jenis<', 'Kilometer', 'BBM', '>Masuk<', '>Keluar<', '14:00'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
    }

    public function test_vehicle_spk_stays_as_before(): void
    {
        $html = $this->html('PPF');

        foreach (['Kondisi Kendaraan', 'Kode Kerusakan', 'Extra Services', 'Perlengkapan Kendaraan', 'STNK Asli', 'No. Polisi', '>Masuk<', '>Keluar<', '14:00'] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
    }
}
