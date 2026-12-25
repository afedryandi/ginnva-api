<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerVehicle;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateVehicleCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Vehicle::query()->delete(); // migrasi lama menanam satu kendaraan
    }

    private function vehicle(string $brand, string $model, string $size): Vehicle
    {
        return Vehicle::create(['brand' => $brand, 'model' => $model, 'size_category' => $size, 'is_active' => true]);
    }

    private function csv(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kat');
        file_put_contents($path, "merek,model,ukuran\nTOYOTA,FORTUNER,L\n\"MERCEDES BENZ\",\"C CLASS\",L\nFERRARI,\"ALL TYPE\",XXL\n");

        return $path;
    }

    public function test_tanpa_apply_tidak_mengubah_apa_pun(): void
    {
        $fortuner = $this->vehicle('TOYOTA', 'FORTUNER', 'XL');

        $this->artisan('kendaraan:perbarui-kategori', ['--file' => $this->csv()])->assertSuccessful();

        $this->assertSame('XL', $fortuner->fresh()->size_category);
        $this->assertSame(1, Vehicle::count());
    }

    public function test_apply_ubah_ukuran_ganti_ejaan_tambah_dan_nonaktifkan(): void
    {
        $fortuner = $this->vehicle('TOYOTA', 'FORTUNER', 'XL');
        $mercy = $this->vehicle('MERCY', 'C CLASS', 'M');
        $ferrari = $this->vehicle('FERRARI', 'ROMA', 'XL');
        $placeholder = Vehicle::create(['brand' => 'FERRARI', 'model' => null, 'size_category' => 'XL', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Budi', 'phone' => '081200000001']);
        $mine = CustomerVehicle::create([
            'customer_id' => $customer->id, 'vehicle_id' => $mercy->id, 'brand' => 'MERCY', 'model' => 'C CLASS',
            'plate' => 'B1234XY', 'plate_normalized' => 'B1234XY', 'size_category' => 'M',
        ]);

        $this->artisan('kendaraan:perbarui-kategori', ['--file' => $this->csv(), '--apply' => true])->assertSuccessful();

        $this->assertSame('L', $fortuner->fresh()->size_category);
        $this->assertSame('MERCEDES BENZ', $mercy->fresh()->brand);
        $this->assertSame('L', $mercy->fresh()->size_category);
        $this->assertSame('L', $mine->fresh()->size_category);
        $this->assertFalse($ferrari->fresh()->is_active);
        $this->assertTrue($placeholder->fresh()->is_active);
        $this->assertDatabaseHas('vehicles', ['brand' => 'FERRARI', 'model' => 'ALL TYPE', 'size_category' => 'XXL', 'is_active' => true]);
        $this->assertSame(5, Vehicle::count());
    }

    public function test_berkas_bawaan_bisa_dibaca_dan_dijalankan_dua_kali(): void
    {
        $this->artisan('kendaraan:perbarui-kategori', ['--apply' => true])->assertSuccessful();
        $count = Vehicle::active()->count();
        $this->artisan('kendaraan:perbarui-kategori', ['--apply' => true])->assertSuccessful();

        $this->assertGreaterThan(600, $count);
        $this->assertSame($count, Vehicle::count());
    }
}
