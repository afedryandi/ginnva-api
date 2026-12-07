<?php

namespace App\Filament\Resources\BookingResource\Pages\Concerns;

use App\Filament\Resources\BookingResource;
use App\Services\BookingCancellationService;
use App\Services\BookingRescheduleService;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;

/**
 * Aksi Setujui/Tolak pengajuan jadwal ulang customer -- dipakai bersama oleh
 * halaman View dan Edit booking (2026-10-03: sebelumnya hanya View).
 */
trait HasRescheduleRequestActions
{
    /**
     * Setujui/Tolak pengajuan PEMBATALAN customer (booking confirmed,
     * 2026-10-05) -- hanya Store Manager / akses penuh, sama dengan aksi Batalkan.
     */
    protected function cancellationRequestActions(): array
    {
        $allowed = fn () => $this->record->pendingCancellationRequest !== null
            && (auth()->user()?->isFullAccess() || auth()->user()?->isStoreManager());

        return [
            Actions\Action::make('approveCancellation')
                ->label('Setujui Pembatalan')
                ->icon('heroicon-o-check')
                ->color('danger')
                ->visible($allowed)
                ->requiresConfirmation()
                ->modalHeading('Setujui pembatalan booking?')
                ->modalDescription(fn () => 'Alasan pelanggan: ' . $this->record->pendingCancellationRequest?->reason . ' — booking akan dibatalkan dan DP (kalau ada) dikembalikan penuh.')
                ->action(function () {
                    try {
                        app(BookingCancellationService::class)->approve($this->record->pendingCancellationRequest, auth()->id(), null);
                        Notification::make()->title('Booking dibatalkan.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                    }
                    $this->record->refresh();
                }),

            Actions\Action::make('rejectCancellation')
                ->label('Tolak Pembatalan')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->visible($allowed)
                ->form([
                    Forms\Components\Textarea::make('note')
                        ->label('Alasan penolakan (dikirim ke pelanggan)')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data) {
                    try {
                        app(BookingCancellationService::class)->reject($this->record->pendingCancellationRequest, auth()->id(), $data['note']);
                        Notification::make()->title('Pengajuan pembatalan ditolak.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                    }
                    $this->record->refresh();
                }),
        ];
    }

    /**
     * "Buat Invoice" di halaman booking: membuka form Invoice yang sudah terisi dari booking ini (pelanggan, referensi, produk). Hanya untuk
     * booking Confirmed/Completed dan pengguna yang boleh membuat invoice. Lencana menunjukkan jumlah invoice yang sudah ada untuk booking ini.
     */
    protected function bookingInvoiceActions(): array
    {
        return [
            Actions\Action::make('buatInvoice')
                ->label('Buat Invoice')
                ->icon('heroicon-o-document-currency-dollar')
                ->color('gray')
                ->visible(fn () => in_array($this->record->status, ['confirmed', 'completed'], true) && \App\Filament\Resources\InvoiceResource::canCreate())
                ->badge(fn () => $this->record->invoices()->count() ?: null)
                ->tooltip(fn () => ($count = $this->record->invoices()->count()) > 0 ? "Sudah ada {$count} invoice untuk booking ini" : 'Buat invoice dari data booking ini')
                ->url(fn () => \App\Filament\Resources\InvoiceResource::getUrl('create', ['booking' => $this->record->getKey()])),
        ];
    }

    protected function rescheduleRequestActions(): array
    {
        return [
            // Jadwal booking terkonfirmasi terkunci di form Ubah; ganti jadwal lewat tombol ini (alasan wajib, pelanggan diberi tahu).
            Actions\Action::make('rescheduleNow')
                ->label('Pindah Jadwal')
                ->icon('heroicon-o-calendar-days')
                ->color('gray')
                ->visible(fn () => in_array($this->record->status, ['pending', 'confirmed'], true) && BookingResource::canEdit($this->record))
                ->modalHeading(fn () => 'Pindah jadwal ' . $this->record->booking_number)
                ->modalDescription(fn () => $this->record->status === 'confirmed'
                    ? 'Booking sudah dikonfirmasi: kapasitas seluruh durasi dicek ulang dan pelanggan diberi tahu beserta alasannya.'
                    : 'Booking masih pending: hanya tanggal mulai yang dicek ke kapasitas toko.')
                ->modalWidth('xl')
                ->modalSubmitActionLabel('Pindahkan jadwal')
                ->form(fn () => [
                    Forms\Components\Placeholder::make('current')
                        ->label('Jadwal sekarang')
                        ->content(function () {
                            $b = $this->record;
                            $date = $b->preferred_date?->locale('id')->translatedFormat('l, d M Y') ?? '—';
                            $time = $b->preferred_time ? ' · ' . substr((string) $b->preferred_time, 0, 5) : '';
                            $days = (int) ($b->duration_days ?: 1);
                            $who = collect([$b->display_customer_name, $b->vehicle_plate])->filter(fn ($v) => filled($v) && $v !== '—')->implode(' · ');

                            return new \Illuminate\Support\HtmlString(
                                '<strong>' . e($date . $time) . '</strong>'
                                . ($days > 1 ? ' <span style="opacity:.65">(' . $days . ' hari kerja)</span>' : '')
                                . ($who ? '<div style="opacity:.65;margin-top:.15rem">' . e($who) . '</div>' : '')
                            );
                        }),
                    Forms\Components\DatePicker::make('preferred_date')
                        ->label('Tanggal baru')
                        ->required()
                        ->native(false)
                        ->displayFormat('d M Y')
                        ->minDate(now()->startOfDay())
                        ->helperText('Toko yang tutup atau penuh pada tanggal itu akan ditolak saat disimpan.'),
                    Forms\Components\Textarea::make('reason')
                        ->label($this->record->status === 'confirmed' ? 'Alasan pindah jadwal' : 'Alasan (opsional)')
                        ->rows(3)
                        ->required($this->record->status === 'confirmed')
                        ->maxLength(500)
                        ->placeholder('Mis. unit belum siap, pelanggan minta mundur satu minggu')
                        ->helperText('Alasan ini dikirim ke pelanggan.'),
                ])
                ->action(function (array $data) {
                    try {
                        app(BookingRescheduleService::class)->apply(
                            $this->record,
                            \Illuminate\Support\Carbon::parse($data['preferred_date']),
                            auth()->id(),
                            null,
                            $data['reason'] ?? null,
                        );
                        Notification::make()->title('Jadwal booking diubah.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                    }
                    $this->record->refresh();
                }),

            Actions\Action::make('approveReschedule')
                ->label(fn () => 'Setujui Jadwal Ulang (' . $this->record->pendingRescheduleRequest?->requested_date?->format('d M Y') . ')')
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn () => $this->record->pendingRescheduleRequest !== null && BookingResource::canEdit($this->record))
                ->requiresConfirmation()
                ->modalDescription(fn () => $this->record->pendingRescheduleRequest?->reason
                    ? 'Alasan pelanggan: ' . $this->record->pendingRescheduleRequest->reason
                    : null)
                ->action(function () {
                    try {
                        app(BookingRescheduleService::class)->approve($this->record->pendingRescheduleRequest, auth()->id(), null);
                        Notification::make()->title('Jadwal ulang disetujui.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                    }
                    $this->record->refresh();
                }),

            Actions\Action::make('rejectReschedule')
                ->label('Tolak Jadwal Ulang')
                ->icon('heroicon-o-x-mark')
                ->color('danger')
                ->visible(fn () => $this->record->pendingRescheduleRequest !== null && BookingResource::canEdit($this->record))
                ->form([
                    Forms\Components\Textarea::make('note')
                        ->label('Alasan penolakan (dikirim ke pelanggan)')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data) {
                    try {
                        app(BookingRescheduleService::class)->reject($this->record->pendingRescheduleRequest, auth()->id(), $data['note']);
                        Notification::make()->title('Pengajuan ditolak.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                    }
                    $this->record->refresh();
                }),
        ];
    }
}
