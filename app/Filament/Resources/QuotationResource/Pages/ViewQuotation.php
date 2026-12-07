<?php

namespace App\Filament\Resources\QuotationResource\Pages;

use App\Filament\Resources\QuotationResource;
use App\Models\Quotation;
use App\Support\PhoneFormatter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ViewRecord;

class ViewQuotation extends ViewRecord
{
    protected static string $resource = QuotationResource::class;

    // Judul memakai nama pelanggan (yang dicari staf), bukan "Lihat Quotation" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->getRecord()->customer_name ?: parent::getTitle();
    }

    protected function getHeaderActions(): array
    {
        // Aksi yang paling sering dipakai saat membuka sebuah lead ada di kepala halaman, sejajar dengan judul: hubungi lewat WhatsApp dan ubah
        // status (sama dengan ikon di baris daftar), lalu Ubah dan Hapus.
        return [
            Actions\Action::make('whatsapp')
                ->label('WhatsApp')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('success')
                ->visible(fn (Quotation $record) => filled($record->customer_phone))
                ->url(fn (Quotation $record) => 'https://wa.me/' . PhoneFormatter::toWhatsAppNumber($record->customer_phone))
                ->openUrlInNewTab(),

            Actions\Action::make('quickStatus')
                ->label('Ubah Status')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->modalHeading(fn (Quotation $record) => 'Ubah status ' . $record->customer_name)
                ->modalWidth('md')
                ->modalSubmitActionLabel('Simpan status')
                ->form(QuotationResource::quickStatusForm())
                ->fillForm(fn (Quotation $record) => ['status' => $record->status])
                // Memicu event 'updating' yang sama dengan ubah status di daftar, jadi contacted_at tetap terisi otomatis (QuotationObserver).
                ->action(fn (Quotation $record, array $data) => $record->update(['status' => $data['status']])),

            Actions\EditAction::make(),
            \App\Support\ConfirmModal::delete(
                Actions\DeleteAction::make(),
                'quotation',
                fn ($record) => $record->customer_name,
                'Data lead, kebutuhan pelanggan, dan catatan follow-up ikut terhapus.',
            ),
        ];
    }
}
