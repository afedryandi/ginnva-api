<?php

namespace App\Filament\Resources\FailurePartRuleResource\Pages;

use App\Filament\Resources\FailurePartRuleResource;
use App\Models\FailurePartRule;
use Filament\Resources\Pages\CreateRecord;

class CreateFailurePartRule extends CreateRecord
{
    protected static string $resource = FailurePartRuleResource::class;

    // Bagian baru ditaruh di urutan paling akhir untuk jenis produknya.
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['sort_order'] = (int) FailurePartRule::where('product_type', $data['product_type'])->max('sort_order') + 1;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
