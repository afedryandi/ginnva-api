<?php

namespace App\Filament\Resources\FailurePartRuleResource\Pages;

use App\Filament\Resources\FailurePartRuleResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListFailurePartRules extends ListRecords
{
    protected static string $resource = FailurePartRuleResource::class;

    public function getSubheading(): ?string
    {
        return 'Bagian kendaraan yang boleh diajukan installer sebagai gagal pasang, dan apakah perlu persetujuan. Perubahan berlaku untuk pengajuan berikutnya.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Tambah Bagian'),
        ];
    }
}
