<?php

namespace App\Filament\Resources\FailurePartRuleResource\Pages;

use App\Filament\Resources\FailurePartRuleResource;
use App\Models\FailurePartRule;
use Filament\Resources\Pages\CreateRecord;

class CreateFailurePartRule extends CreateRecord
{
    protected static string $resource = FailurePartRuleResource::class;

    public static bool $formActionsAreSticky = true;

    public function getTitle(): string
    {
        return 'Tambah aturan bagian';
    }

    public function getSubheading(): ?string
    {
        return 'Bagian baru ditaruh di urutan terakhir untuk jenis produknya.';
    }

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
