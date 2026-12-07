<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\QuotationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditQuotation extends EditRecord
{
    protected static string $resource = QuotationResource::class;

    // Judul memakai nama pelanggan, sama dengan halaman Lihat, bukan "Ubah Quotation" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->getRecord()->customer_name ?: parent::getTitle();
    }

    protected function getHeaderActions(): array
    {
        // Lihat di kepala halaman supaya staf bisa kembali ke ringkasan tanpa lewat daftar.
        return [
            Actions\ViewAction::make(),
            \App\Support\ConfirmModal::delete(
                Actions\DeleteAction::make(),
                'quotation',
                fn ($record) => $record->customer_name,
                'Data lead, kebutuhan pelanggan, dan catatan follow-up ikut terhapus.',
            ),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Isi vehicle_brand otomatis dari relasi saat edit,
        // supaya dropdown tipe kendaraan bisa terbuka dengan benar.
        if (! empty($data['vehicle_id'])) {
            $vehicle = \App\Models\Vehicle::find($data['vehicle_id']);
            $data['vehicle_brand'] = $vehicle?->brand;
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $data['store_id'] = $user->store_id;
        }

        // vehicle_brand adalah field virtual, tidak perlu disimpan
        unset($data['vehicle_brand']);

        return $data;
    }
}
