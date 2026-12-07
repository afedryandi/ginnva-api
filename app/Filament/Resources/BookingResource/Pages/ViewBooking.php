<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\Concerns\HasRescheduleRequestActions;
use App\Filament\Resources\SpkResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewBooking extends ViewRecord
{
    use HasRescheduleRequestActions;

    protected static string $resource = BookingResource::class;

    // Judul = nomor booking (sama dengan halaman Ubah), bukan "Lihat Booking" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->record->booking_number ?: parent::getTitle();
    }

    /** Ringkas siapa dan kendaraan apa di bawah judul, supaya konteks langsung terbaca tanpa menggulir. */
    public function getSubheading(): ?string
    {
        $record = $this->record;

        return collect([$record->display_customer_name, $record->vehicle_plate, $record->store?->name])
            ->filter()
            ->implode(' · ') ?: null;
    }

    protected function getHeaderActions(): array
    {
        return [
            // Booking::spk() sudah ada di model sejak SPK dibangun
            // (2026-09-16), tapi TIDAK PERNAH ditautkan ke UI Booking --
            // sebelumnya cuma bisa dicari manual dari menu SPK sendiri
            // pakai nomor booking/nama customer. Tombol ini buka
            // langsung ke SPK terkait, kalau sudah ada.
            Actions\Action::make('lihatSpk')
                ->label('Lihat SPK')
                ->icon('heroicon-o-clipboard-document-check')
                ->color('gray')
                ->visible(fn () => $this->record->spk !== null)
                ->url(fn () => $this->record->spk ? SpkResource::getUrl('edit', ['record' => $this->record->spk]) : null),

            Actions\Action::make('cetakBooking')
                ->label('Cetak Booking')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->action(fn () => BookingResource::downloadBookingPdf($this->record)),

            // Setujui/Tolak pengajuan jadwal ulang customer (dipakai bersama
            // halaman Edit, lihat trait).
            ...$this->bookingInvoiceActions(),
            ...$this->rescheduleRequestActions(),
            ...$this->cancellationRequestActions(),

            Actions\EditAction::make(),
            \App\Support\ConfirmModal::delete(
                Actions\DeleteAction::make()
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
                'booking',
                fn ($record) => $record->booking_number,
                'Booking hilang dari daftar. Poin referral partner yang sudah masuk tidak ikut ditarik. Untuk membatalkan booking tanpa menghapusnya, pakai Batalkan.',
                permanent: false,
            )
        ];
    }
}
