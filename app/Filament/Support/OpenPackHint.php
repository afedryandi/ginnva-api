<?php

namespace App\Filament\Support;

use App\Models\RawMaterial;
use App\Services\SharedMaterialCycleService;
use Filament\Forms;

/** Pilihan "Barang baru / Yang sudah dipakai" di isian memo panel (bahan pakai bersama, 2026-12-31). */
class OpenPackHint
{
    public static function available(mixed $materialId, mixed $storeId): bool
    {
        return $materialId && $storeId && RawMaterial::whereKey($materialId)->where('is_shared_pack', true)->exists()
            && app(SharedMaterialCycleService::class)->openCycle((int) $materialId, (int) $storeId) !== null;
    }

    public static function choice(string $materialField, \Closure $storeId): Forms\Components\Radio
    {
        return Forms\Components\Radio::make('use_opened')
            ->label('Barang yang Diambil')
            ->options([0 => 'Barang baru', 1 => 'Yang sudah dipakai (stok tidak berkurang)'])
            ->default(0)
            ->live()
            ->visible(fn (Forms\Get $get, $livewire) => self::available($get($materialField), $storeId($get, $livewire)));
    }
}
