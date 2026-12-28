<?php

namespace App\Filament\Actions;

use App\Models\Booking;
use App\Models\VehicleExitPermit;
use App\Services\VehicleExitCodeDelivery;
use App\Services\VehicleExitPermitService;
use Filament\Forms;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;
use RuntimeException;

/**
 * Aksi panel untuk surat izin keluar kendaraan (rancangan 2026-12-15), dipasang di daftar Booking. Kode dikirim ke pemilik mobil dan sejak
 * 2026-12-28 juga ditampilkan sekali di panel (permintaan pemilik: perangkat kasir tidak punya WhatsApp). Penjaga tetap harus akun lain.
 */
class ExitPermitActions
{
    public static function issue(): Action
    {
        return Action::make('exit_permit')
            ->label('Surat Izin Keluar')
            ->icon('heroicon-o-key')
            ->color('warning')
            ->visible(fn (Booking $record) => $record->isReadyForExit() && (auth()->user()?->canIssueExitPermit($record) ?? false))
            ->modalHeading('Terbitkan Surat Izin Keluar')
            ->modalDescription(function (Booking $record) {
                $active = static::activePermit($record);

                return $active
                    ? "Sudah ada surat {$active->permit_number} untuk {$active->pickup_name}. Menerbitkan lagi membatalkan surat itu dan membuat kode baru."
                    : null;
            })
            ->modalSubmitActionLabel('Terbitkan dan kirim kode')
            ->form([
                Forms\Components\TextInput::make('pickup_name')->label('Nama pengambil')->required()->maxLength(120),
                Forms\Components\Select::make('pickup_relation')->label('Hubungan dengan pemilik')->options(VehicleExitPermit::RELATIONS)->required()->native(false),
            ])
            ->action(function (Booking $record, array $data) {
                try {
                    $issued = app(VehicleExitPermitService::class)->issue($record, auth()->user(), $data['pickup_name'], $data['pickup_relation']);
                } catch (RuntimeException $e) {
                    Notification::make()->title('Gagal menerbitkan surat')->body($e->getMessage())->danger()->send();

                    return;
                }

                $delivery = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);
                $permit = $issued['permit'];

                $owner = $record->ownerContact();
                $sentVia = implode(' dan ', array_map(fn ($c) => $c === 'push' ? 'aplikasi' : 'email', $delivery['channels']));

                // Kode tampil di panel karena perangkat kasir tidak selalu punya WhatsApp. Tidak disimpan: hanya terlihat sekali ini.
                $note = Notification::make()
                    ->title("Surat {$permit->permit_number} diterbitkan")
                    ->body(
                        'Kode izin keluar: <strong>' . e($issued['code']) . '</strong><br>'
                        . 'Pemilik: ' . e(trim(($owner['name'] ?? '') . ', ' . ($owner['phone'] ?? ''), ', ')) . '<br>'
                        . ($sentVia !== '' ? "Sudah dikirim lewat {$sentVia}. " : 'Beri tahu pemilik lewat telepon, SMS, atau WhatsApp. ')
                        . 'Kode hanya tampil sekali.'
                    )
                    ->persistent();

                if ($delivery['whatsapp_url']) {
                    $note->actions([NotificationAction::make('whatsapp')->label('Kirim lewat WhatsApp')->url($delivery['whatsapp_url'], shouldOpenInNewTab: true)->button()]);
                }

                $sentVia !== '' ? $note->success()->send() : $note->warning()->send();
            });
    }

    public static function print(): Action
    {
        return Action::make('print_exit_permit')
            ->label('Cetak Surat Izin Keluar')
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->visible(fn (Booking $record) => (auth()->user()?->canIssueExitPermit($record) ?? false) && static::activePermit($record) !== null)
            ->url(fn (Booking $record) => static::activePermit($record)?->pdfUrl())
            ->openUrlInNewTab();
    }

    public static function void(): Action
    {
        return Action::make('void_exit_permit')
            ->label('Batalkan Surat Izin Keluar')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (Booking $record) => (auth()->user()?->canIssueExitPermit($record) ?? false) && static::activePermit($record) !== null)
            ->requiresConfirmation()
            ->modalHeading('Batalkan surat izin keluar?')
            ->modalDescription('Kode yang sudah dikirim ke pemilik tidak berlaku lagi. Terbitkan surat baru bila mobil masih akan diambil.')
            ->action(function (Booking $record) {
                $permit = static::activePermit($record);

                if (! $permit) {
                    return;
                }

                try {
                    app(VehicleExitPermitService::class)->void($permit, auth()->user());
                } catch (RuntimeException $e) {
                    Notification::make()->title('Gagal membatalkan')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Surat dibatalkan')->success()->send();
            });
    }

    private static function activePermit(Booking $booking): ?VehicleExitPermit
    {
        return VehicleExitPermit::where('booking_id', $booking->id)->active()->latest('id')->first();
    }
}
