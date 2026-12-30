<?php

namespace App\Filament\Pages;

use App\Models\VehicleExitPermit;
use App\Services\VehicleExitPermitService;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use RuntimeException;

/**
 * Verifikasi surat izin keluar kendaraan dari panel (2026-12-29). Sama dengan layar penjaga di aplikasi karyawan: hanya surat yang
 * masih berlaku, hanya toko sendiri (akses penuh: semua), dan seluruh aturan kode ada di VehicleExitPermitService::verify().
 */
class ExitPermitVerification extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $cluster = \App\Filament\Clusters\BookingCluster::class;

    protected static ?string $navigationGroup = 'Order & Lead';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Verifikasi Izin Keluar';

    protected static ?string $title = 'Verifikasi Surat Izin Keluar';

    protected static string $view = 'filament.pages.exit-permit-verification';

    public static function canAccess(): bool
    {
        return auth()->user()?->canVerifyAnyExitPermit() ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function () {
                $user = auth()->user();

                return VehicleExitPermit::query()->active()
                    ->with(['booking' => fn ($q) => $q->withoutGlobalScopes(), 'issuer:id,name'])
                    ->when(! $user->isFullAccess(), fn ($q) => $q->whereHas('booking', fn ($b) => $b->withoutGlobalScopes()->where('store_id', $user->store_id)));
            })
            ->defaultSort('expires_at')
            ->columns([
                Tables\Columns\TextColumn::make('booking.vehicle_plate')->label('No. Polisi')->weight('bold')->searchable()->placeholder('—')
                    ->description(fn (VehicleExitPermit $record) => trim(($record->booking?->vehicle_brand ?? '') . ' ' . ($record->booking?->vehicle_model ?? '')) ?: null),
                Tables\Columns\TextColumn::make('pickup_name')->label('Pengambil')->searchable()
                    ->description(fn (VehicleExitPermit $record) => $record->relationLabel()),
                Tables\Columns\TextColumn::make('permit_number')->label('No. Surat')->searchable()
                    ->description(fn (VehicleExitPermit $record) => $record->booking?->booking_number),
                Tables\Columns\TextColumn::make('issuer.name')->label('Diterbitkan oleh'),
                Tables\Columns\TextColumn::make('expires_at')->label('Berlaku sampai')->dateTime('d M Y H:i'),
            ])
            ->actions([
                Tables\Actions\Action::make('verify')
                    ->label('Verifikasi Kode')
                    ->icon('heroicon-o-key')
                    ->button()
                    ->modalHeading(fn (VehicleExitPermit $record) => 'Verifikasi ' . ($record->booking?->vehicle_plate ?? $record->permit_number))
                    ->modalDescription('Minta kode 6 angka dari orang yang mengambil kendaraan.')
                    ->modalSubmitActionLabel('Verifikasi')
                    ->form([TextInput::make('code')->label('Kode')->required()->maxLength(20)->autocomplete(false)->extraInputAttributes(['inputmode' => 'numeric'])])
                    ->action(function (VehicleExitPermit $record, array $data) {
                        try {
                            $booking = $record->booking()->withoutGlobalScopes()->firstOrFail();
                            app(VehicleExitPermitService::class)->verify($booking, auth()->user(), $data['code']);
                        } catch (RuntimeException $e) {
                            Notification::make()->title('Verifikasi ditolak')->body($e->getMessage())->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('Kode cocok. Mobil boleh keluar.')->success()->send();
                    }),
            ])
            ->emptyStateHeading('Tidak ada surat izin keluar yang menunggu diperiksa');
    }
}
