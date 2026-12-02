<?php

namespace App\Filament\Resources\SharedMaterialCycleResource\Pages;

use App\Filament\Resources\SharedMaterialCycleResource;
use Filament\Resources\Pages\ListRecords;

class ListSharedMaterialCycles extends ListRecords
{
    protected static string $resource = SharedMaterialCycleResource::class;

    public function getSubheading(): ?string
    {
        return 'Satu kemasan bahan pakai bersama (tabung semprot, clay) melayani berapa booking sampai habis, dan biaya per booking-nya.';
    }
}
