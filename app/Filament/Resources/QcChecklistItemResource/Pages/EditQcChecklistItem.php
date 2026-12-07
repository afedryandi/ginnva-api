<?php

namespace App\Filament\Resources\QcChecklistItemResource\Pages;

use App\Filament\Resources\QcChecklistItemResource;
use Filament\Resources\Pages\EditRecord;

class EditQcChecklistItem extends EditRecord
{
    protected static string $resource = QcChecklistItemResource::class;

    public static bool $formActionsAreSticky = true;

    public function getTitle(): string
    {
        return 'Ubah butir periksa';
    }

    public function getSubheading(): ?string
    {
        return \Illuminate\Support\Str::limit($this->getRecord()->label, 90) . ' · Berlaku untuk pemeriksaan berikutnya; hasil lama tidak berubah.';
    }
}
