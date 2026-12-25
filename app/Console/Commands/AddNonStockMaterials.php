<?php

namespace App\Console\Commands;

use App\Models\RawMaterial;
use Illuminate\Console\Command;

/** Pendaftaran awal barang Non Stok (daftar dari pemilik, 2026-12-22). Tanpa --apply hanya menampilkan pratinjau. */
class AddNonStockMaterials extends Command
{
    protected $signature = 'bahan:tambah-non-stok {--apply : Benar-benar menambahkan}';

    protected $description = 'Daftarkan barang Non Stok ke Bahan Baku';

    private const ITEMS = [
        'ml' => ['Alkohol', 'HW 02-04', 'Plastic Protectant Exterior', 'Anti Jamur Kaca Cair'],
        'pcs' => ['Refill Cutter', 'Sarung Tangan', 'Kuas Detailing', 'Kuas Brushing', 'Suntikan', 'Pad 143', 'Lap Microfiber', 'Sponge Kotak', 'Pad Kaca', 'Polishing Sponge Red DA', 'Polishing Sponge Yellow DA'],
        'roll' => ['Masking Tape/Lakban Kertas', 'Double Tape 3M'],
        'pak' => ['Tisu/Wypall'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $added = 0;

        foreach (self::ITEMS as $unit => $names) {
            foreach ($names as $name) {
                $existing = RawMaterial::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

                if ($existing) {
                    $this->line("Dilewati (sudah ada): {$existing->name}" . ($existing->is_non_stock ? '' : ' — belum Non Stok, cek di panel'));

                    continue;
                }

                if ($apply) {
                    RawMaterial::create(['name' => $name, 'category' => 'Non Stok', 'unit' => $unit, 'current_stock' => 0, 'is_non_stock' => true]);
                }

                $added++;
                $this->line(($apply ? 'Ditambahkan: ' : 'Akan ditambahkan: ') . "{$name} ({$unit})");
            }
        }

        $this->info($apply ? "{$added} barang ditambahkan." : "{$added} barang akan ditambahkan. Jalankan dengan --apply untuk menyimpan.");

        return self::SUCCESS;
    }
}
