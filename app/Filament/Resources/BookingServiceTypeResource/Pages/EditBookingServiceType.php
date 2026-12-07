<?php

namespace App\Filament\Resources\BookingServiceTypeResource\Pages;

use App\Filament\Resources\BookingServiceTypeResource;
use Filament\Resources\Pages\EditRecord;

class EditBookingServiceType extends EditRecord
{
    protected static string $resource = BookingServiceTypeResource::class;

    // Judul = nama layanan, subjudul = dampaknya ke pelanggan, bukan "Ubah Layanan Booking" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->record->label ?: parent::getTitle();
    }

    public function getSubheading(): ?string
    {
        return 'Perubahan langsung terbaca di aplikasi pelanggan. Booking lama tidak berubah.';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
