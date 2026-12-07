<?php

namespace App\Filament\Resources\AppSettingResource\Pages;

use App\Filament\Resources\AppSettingResource;
use Filament\Resources\Pages\EditRecord;

class EditAppSetting extends EditRecord
{
    protected static string $resource = AppSettingResource::class;

    public static bool $formActionsAreSticky = true;

    public function getTitle(): string
    {
        return \App\Models\AppSetting::DEFINITIONS[$this->getRecord()->key]['label'] ?? 'Ubah teks';
    }

    public function getSubheading(): ?string
    {
        return 'Teks untuk pelanggan di aplikasi. Perubahan langsung terbaca tanpa rilis.';
    }
}
