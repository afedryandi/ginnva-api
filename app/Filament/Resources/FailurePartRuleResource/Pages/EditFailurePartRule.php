<?php

namespace App\Filament\Resources\FailurePartRuleResource\Pages;

use App\Filament\Resources\FailurePartRuleResource;
use Filament\Resources\Pages\EditRecord;

class EditFailurePartRule extends EditRecord
{
    protected static string $resource = FailurePartRuleResource::class;

    public static bool $formActionsAreSticky = true;

    public function getTitle(): string
    {
        return $this->getRecord()->part;
    }

    public function getSubheading(): ?string
    {
        return 'Berlaku untuk pengajuan gagal pasang berikutnya; pengajuan lama tidak berubah.';
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
