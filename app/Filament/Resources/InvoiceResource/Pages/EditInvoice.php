<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Services\InvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use RuntimeException;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    // Tombol Simpan dan Batal menempel di bawah layar saat form digulir.
    public static bool $formActionsAreSticky = true;

    // Judul = nomor invoice, bukan "Ubah/Lihat Invoice" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->record->invoice_number ?: parent::getTitle();
    }

    /** Konteks di bawah judul: pelanggan dan toko. */
    public function getSubheading(): ?string
    {
        return collect([$this->record->customer_name, $this->record->store?->name])->filter()->implode(' · ') ?: null;
    }

    /** Aksi utama di kepala halaman, sejajar dengan judul: cetak, catat pembayaran, dan hapus (draf). */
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

            \App\Filament\Resources\InvoiceResource::configureIssueModal(Actions\Action::make('issue')->record($this->record))
                ->label('Terbitkan')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn () => $this->record->status === 'draft')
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
                ->modalHeading(fn () => 'Catat pembayaran ' . $this->record->invoice_number)
                ->modalWidth('lg')
                ->modalSubmitActionLabel('Simpan pembayaran')
                // Tombol simpan di modal berwarna utama (merah Ginnva), bukan biru mengikuti warna tombol pemicunya.
                ->modalSubmitAction(fn (\Filament\Actions\StaticAction $action) => $action->color('primary'))
                ->action(function (array $data) {
                    if (\App\Filament\Resources\InvoiceResource::recordPaymentFromForm($this->record, $data)) {
                        $this->record->refresh();
                    }
                }),

            \App\Support\ConfirmModal::delete(
                Actions\DeleteAction::make(),
                'invoice',
                fn ($record) => $record->invoice_number,
                'Hanya draf yang bisa dihapus. Baris produk dan pembayaran yang sudah tercatat di draf ini ikut terhapus.',
            ),
        ];
    }

    /**
     * Repeater "items" SENGAJA bukan ->relationship() bawaan Filament
     * (lihat InvoiceResource::form()) -- jadi WAJIB diisi manual di
     * sini dari relasi asli record, atau form muncul kosong saat edit.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->record->items()->get()->map(fn ($item) => [
            'film_product_id' => $item->film_product_id,
            'scroll_code_id' => $item->scroll_code_id,
            'service_type' => $item->service_type,
            'name' => $item->name,
            'quantity' => $item->quantity,
            'unit' => $item->unit,
            'price' => $item->price,
            'discount_type' => $item->discount_type,
            'discount_percent' => $item->discount_percent,
            'discount_amount' => $item->discount_amount,
            'note' => $item->note,
        ])->toArray();

        return $data;
    }

    protected function handleRecordUpdate($record, array $data): \Illuminate\Database\Eloquent\Model
    {
        $items = $data['items'] ?? [];
        unset($data['items']);

        try {
            return app(InvoiceService::class)->update($record, $data, $items);
        } catch (RuntimeException $e) {
            Notification::make()
                ->title('Invoice tidak bisa disimpan')
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }
    }
}
