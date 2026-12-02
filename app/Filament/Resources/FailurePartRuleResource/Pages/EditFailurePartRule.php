<?php

namespace App\Filament\Resources\FailurePartRuleResource\Pages;

use App\Filament\Resources\FailurePartRuleResource;
use Filament\Resources\Pages\EditRecord;

class EditFailurePartRule extends EditRecord
{
    protected static string $resource = FailurePartRuleResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
