<?php

namespace App\Filament\Resources\ScrollCodeResource\RelationManagers;

use App\Models\ScrollCode;
use App\Models\ScrollCodeUsage;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class UsagesRelationManager extends RelationManager
{
    protected static string $relationship = 'usages';

    protected static ?string $title = 'Riwayat Pemakaian';

    /**
     * Baris di sini cuma pernah dibuat lewat "Catat Pemakaian"
     * (ScrollCode::recordUsage()) — TIDAK bisa diedit manual, tapi admin
     * (full-access) tetap bisa membatalkan 1 baris yang salah input lewat
     * aksi "Batalkan" di bawah (lihat ScrollCode::reverseUsage()).
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                Tables\Columns\TextColumn::make('meters')->alignEnd()
                    ->label('Meter Dipakai')
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2) . ' m')
                    ->badge()
                    ->color('warning'),

                // SPK terkait: nomor dari daftar atau yang diketik bebas (nomor bebas tampil apa adanya).
                Tables\Columns\TextColumn::make('spk_display')
                    ->label('SPK')
                    ->state(fn ($record) => $record->spk?->spk_number ?? $record->spk_number)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('booking.booking_number')
                    ->label('Booking')
                    ->placeholder('—')
                    ->description(fn ($record) => $record->booking?->customer_name)
                    ->url(fn ($record) => $record->booking
                        ? \App\Filament\Resources\BookingResource::getUrl('edit', ['record' => $record->booking])
                        : null),

                Tables\Columns\TextColumn::make('note')
                    ->label('Catatan')
                    ->placeholder('—')
                    ->wrap(),

                Tables\Columns\TextColumn::make('user.name')
                    ->label('Dicatat Oleh')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y, H:i')
                    ->sortable(),
            ])
            ->actions([
                \App\Filament\Support\CutFields::viewAction(fn (ScrollCodeUsage $record) => $record->cut_layout),

                // Koreksi kalau staff salah input meter di lapangan —
                // TERBATAS full-access, mengembalikan meternya ke sisa
                // panjang gulungan dan menghapus baris ini (lihat
                // ScrollCode::reverseUsage()). Sebelumnya satu-satunya
                // jalan koreksi adalah "Edit Panjang" manual yang membuat
                // remaining_length_meters tidak sinkron lagi dengan
                // riwayat pemakaian.
                Tables\Actions\Action::make('reverse')
                    ->label('Batalkan')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->requiresConfirmation()
                    ->modalDescription('Batalkan pemakaian ini? Meternya dikembalikan ke sisa gulungan dan baris dihapus dari riwayat. Untuk mengoreksi salah input, bukan membatalkan pekerjaan.')
                    ->action(function (ScrollCodeUsage $record) {
                        /** @var ScrollCode $scrollCode */
                        $scrollCode = $record->scrollCode;

                        try {
                            $scrollCode->reverseUsage($record);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Pemakaian tidak bisa dibatalkan')->body($e->getMessage())->danger()->send();

                            return;
                        }


                        Notification::make()->title('Pemakaian dibatalkan, meter dikembalikan')->success()->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('Belum ada riwayat pemakaian')
            ->emptyStateDescription('Riwayat otomatis muncul di sini setiap kali "Catat Pemakaian" dicatat.');
    }
}
