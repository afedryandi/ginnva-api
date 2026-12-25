<?php

namespace App\Console\Commands;

use App\Models\CustomerVehicle;
use App\Models\Vehicle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sekali jalan (keputusan pemilik 2026-12-23): katalog kendaraan mengikuti daftar "Kategori Size Mobil Ginnva (Nov 2026)".
 * Ejaan lama diganti namanya (id tetap, tautan kendaraan pelanggan tidak putus), mobil di luar daftar dinonaktifkan (bukan dihapus),
 * merek "ALL TYPE" menjadi satu baris. Ukuran kendaraan pelanggan yang tertaut ikut diperbarui; booking lama tidak disentuh.
 * Tanpa --apply hanya menampilkan rencana.
 */
class UpdateVehicleCategories extends Command
{
    protected $signature = 'kendaraan:perbarui-kategori {--apply : Simpan perubahan} {--file= : CSV merek,model,ukuran}';

    protected $description = 'Perbarui kategori ukuran katalog kendaraan sesuai daftar Nov 2026';

    /** Ejaan lama di katalog => ejaan di daftar baru, untuk mobil yang sama. */
    private const ALIASES = [
        'AION|HYPTEC' => 'GAC|AION HYPTEC HT', 'AION|UT' => 'GAC|AION UT', 'AION|V PLUS' => 'GAC|AION V', 'AION|Y PLUS' => 'GAC|AION Y PLUS',
        'BAIC|X55' => 'BAIC|X55 II', 'BMW|IX 1' => 'BMW|IX1', 'BMW|I3S 120' => 'BMW|I3', 'BYD|SEALION' => 'BYD|SEALION 7',
        'CHERRY|J6' => 'CHERY|J6', 'CHERRY|OMODA 5' => 'CHERY|OMODA 5', 'CHERRY|OMODA 5 EV' => 'CHERY|OMODA E5 EV',
        'CHERRY|TIGGO 7' => 'CHERY|TIGGO 7 PRO', 'CHERRY|TIGGO 8' => 'CHERY|TIGGO 8', 'CHERRY|TIGGO CROSS' => 'CHERY|TIGGO CROSS',
        'DENZA|D9' => 'BYD|DENZA D9', 'FIAT|ABARTHA 2011' => 'FIAT|ABBARTH', 'FORD|RAPTOR' => 'FORD|RANGER RAPTOR', 'GEELY|EX 5' => 'GEELY|EX5',
        'GWM|HAVAL H6' => 'GWM|HAVAL H6 HEV', 'GWM|HAVAL JULION' => 'GWM|HAVAL JOLION', 'GWM|TANK 300' => 'GWM|TANK 300 HEV',
        'GWM|TANK 500' => 'GWM|TANK 500 HEV', 'KIA|EV 6' => 'KIA|EV6', 'KIA|EV 9' => 'KIA|EV9',
        'LAND ROVER|RANGE ROVER EVOQUE' => 'LAND ROVER|EVOGUE', 'LAND ROVER|RANGE ROVER VOGUE' => 'LAND ROVER|VOGUE',
        'LEXUS|RX 450' => 'LEXUS|RX 450H', 'LEXUS|UX 300' => 'LEXUS|UX 300E', 'MAZDA|6 ESTATE' => 'MAZDA|6 ELITE ESTATE',
        'MERCY|A CLASS' => 'MERCEDES BENZ|A CLASS OLD', 'MERCY|C CLASS' => 'MERCEDES BENZ|C CLASS', 'MERCY|E CLASS' => 'MERCEDES BENZ|E CLASS',
        'MERCY|G CLASS' => 'MERCEDES BENZ|G CLASS', 'MERCY|S CLASS' => 'MERCEDES BENZ|S CLASS', 'MERCY|SL' => 'MERCEDES BENZ|SL CLASS',
        'MERCY|V CLASS' => 'MERCEDES BENZ|V CLASS', 'MERCY|GLS' => 'MERCEDES BENZ|GLS CLASS', 'MERCY|CLS 350' => 'MERCEDES BENZ|CLS CLASS',
        'MERCY|GLA' => 'MERCEDES BENZ|GLA 200', 'MERCY|GLC' => 'MERCEDES BENZ|MERCY GLC', 'MERCY|GLE' => 'MERCEDES BENZ|GLE 400',
        'MG|4 EV' => 'MORRIS GARAGE|MG 4 EV', 'MG|ZS' => 'MORRIS GARAGE|ZS', 'NISSAN|KICK' => 'NISSAN|KICKS',
        'PEUGEOT|5008' => 'PEUGEOT|SERIES 5008', 'SUZUKI|JIMNY 5 DOORS' => 'SUZUKI|JIMNY 5 PINTU', 'TESLA|MODEL Y' => 'TESLA|MODEL Y',
        'TOYOTA|CAMRY ALL' => 'TOYOTA|CAMRY', 'TOYOTA|CHR 2020' => 'TOYOTA|CHR', 'TOYOTA|FT86' => 'TOYOTA|FT 86',
        'TOYOTA|HILUX DOUBLE CABIN' => 'TOYOTA|HI LUX DOUBLE CABIN', 'TOYOTA|LAND CRUISER PRADO' => 'TOYOTA|PRADO',
        'TOYOTA|COROLLA ALTIS' => 'TOYOTA|ALTIS', 'VINFAST|VF3' => 'VINFAST|VF 3', 'VOLVO|XC40' => 'VOLVO|XC 40', 'VOLVO|XC90' => 'VOLVO|XC 90',
        'WULING|AIR EV' => 'WULING|AIR EV LITE', 'WULING|BINGUO' => 'WULING|BINGUO EV', 'WULING|CONFERO' => 'WULING|CORTEZ/CONFERO',
        'WULING|DARION' => 'WULING|DARION PHEV/EV',
    ];

    public function handle(): int
    {
        $file = $this->option('file') ?: database_path('data/kategori-mobil-202611.csv');
        $list = $this->readList($file);
        if ($list === []) {
            $this->error("Daftar kosong atau tidak terbaca: {$file}");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        DB::transaction(function () use ($list, $apply) {
            // Baris khusus merek (tanpa model) tidak disentuh.
            $vehicles = Vehicle::query()->whereNotNull('model')->orderBy('id')->get()->groupBy(fn (Vehicle $v) => self::key($v->brand, $v->model));
            $renamed = $resized = $created = $disabled = [];

            foreach (self::ALIASES as $old => $new) {
                if ($old !== $new && isset($list[$new]) && $vehicles->has($old) && ! $vehicles->has($new)) {
                    foreach ($vehicles[$old] as $vehicle) {
                        [$vehicle->brand, $vehicle->model] = [$list[$new]['brand'], $list[$new]['model']];
                    }
                    $vehicles[$new] = $vehicles->pull($old);
                    $renamed[] = "{$old} -> {$new}";
                }
            }

            $customerCount = 0;
            foreach ($list as $key => $row) {
                if (! $vehicles->has($key)) {
                    $created[] = "{$key} ({$row['size']})";
                    if ($apply) {
                        Vehicle::create(['brand' => $row['brand'], 'model' => $row['model'], 'size_category' => $row['size'], 'is_active' => true]);
                    }

                    continue;
                }

                foreach ($vehicles[$key] as $vehicle) {
                    if ($vehicle->size_category !== $row['size']) {
                        $resized[] = "{$key}: {$vehicle->size_category} -> {$row['size']}";
                    }
                    $vehicle->size_category = $row['size'];
                    $vehicle->is_active = true;

                    $linked = CustomerVehicle::where('vehicle_id', $vehicle->id)->where(fn ($q) => $q->whereNull('size_category')->orWhere('size_category', '!=', $row['size']));
                    $customerCount += (clone $linked)->count();
                    if ($apply) {
                        $vehicle->save();
                        $linked->get()->each->update(['size_category' => $row['size']]);
                    }
                }
            }

            foreach ($vehicles as $key => $group) {
                if (isset($list[$key])) {
                    continue;
                }
                foreach ($group->where('is_active', true) as $vehicle) {
                    $disabled[] = $key;
                    if ($apply) {
                        $vehicle->update(['is_active' => false]);
                    }
                }
            }

            foreach (['Ganti ejaan' => $renamed, 'Ganti ukuran' => $resized, 'Dinonaktifkan' => $disabled] as $title => $lines) {
                $this->info("{$title}: ".count($lines));
                foreach ($lines as $line) {
                    $this->line("  {$line}");
                }
            }
            $this->info('Ditambahkan: '.count($created));
            $this->info("Kendaraan pelanggan yang ukurannya ikut berubah: {$customerCount}");
        });

        $this->comment($apply ? 'Perubahan disimpan.' : 'Belum ada yang diubah. Jalankan lagi dengan --apply untuk menyimpan.');

        return self::SUCCESS;
    }

    /** @return array<string, array{brand: string, model: string, size: string}> */
    private function readList(string $file): array
    {
        if (! is_readable($file)) {
            return [];
        }

        $handle = fopen($file, 'r');
        fgetcsv($handle, escape: '');
        $list = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if (count($row) >= 3 && in_array($row[2], ['S', 'M', 'L', 'XL', 'XXL'], true)) {
                $list[self::key($row[0], $row[1])] = ['brand' => $row[0], 'model' => $row[1], 'size' => $row[2]];
            }
        }
        fclose($handle);

        return $list;
    }

    private static function key(string $brand, string $model): string
    {
        $n = fn (string $s) => mb_strtoupper(trim(preg_replace('/\s+/', ' ', $s)));

        return $n($brand).'|'.$n($model);
    }
}
