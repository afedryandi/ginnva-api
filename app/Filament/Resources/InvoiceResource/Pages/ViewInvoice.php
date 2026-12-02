<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Services\InvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use RuntimeException;

class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    /** Konteks di bawah judul: pelanggan dan toko. */
    public function getSubheading(): ?string
    {
        return collect([$this->record->customer_name, $this->record->store?->name])->filter()->implode(' · ') ?: null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('print')
                ->label('Cetak PDF')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->action(function () {
                    $record = $this->record->loadMissing(['items', 'store', 'payments']);
                    $pdf = Pdf::loadView('pdf.invoice', ['invoice' => $record])->setPaper('a4', 'portrait');

                    return response()->streamDownload(fn () => print($pdf->output()), str_replace('/', '-', $record->invoice_number) . '.pdf');
                }),

            // Aksi yang paling sering dipakai setelah melihat tagihan: mencatat pembayaran.
            Actions\Action::make('issue')
                ->label('Terbitkan')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn () => $this->record->status === 'draft')
                ->requiresConfirmation()
                ->modalDescription('Invoice menjadi Belum Lunas. Pastikan harga sudah diisi.')
                ->action(function () {
                    if (\App\Filament\Resources\InvoiceResource::issueInvoice($this->record)) {
                        $this->record->refresh();
                    }
                }),

            Actions\Action::make('record_payment')
                ->label('Catat Pembayaran')
                ->icon('heroicon-o-banknotes')
                ->color('info')
                ->visible(fn () => in_array($this->record->status, ['draft', 'unpaid'], true))
                ->form(fn () => \App\Filament\Resources\InvoiceResource::paymentFormFields($this->record))
                ->action(function (array $data) {
                    if (\App\Filament\Resources\InvoiceResource::recordPaymentFromForm($this->record, $data)) {
                        $this->record->refresh();
                    }
                }),

            Actions\EditAction::make(),
        ];
    }
}
