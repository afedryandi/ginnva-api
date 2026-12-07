<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SharedMaterialCycleResource\Pages;
use App\Models\SharedMaterialCycle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Siklus Kemasan" (permintaan pemilik 2026-11-30): berapa booking yang dilayani satu kemasan bahan pakai bersama (tabung semprot, clay) sampai habis, dan
 * biaya per booking. Hanya baca: siklus dibuka saat kemasan diambil lewat memo dan ditutup saat kemasan berikutnya diambil; booking ditautkan installer di SPK.
 */
class SharedMaterialCycleResource extends Resource
{
    protected static ?string $model = SharedMaterialCycle::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $cluster = \App\Filament\Clusters\InventarisCluster::class;

    protected static ?string $navigationGroup = 'Master Data Stok';

    protected static ?int $navigationSort = 21;

    protected static ?string $navigationLabel = 'Siklus Kemasan';

    protected static ?string $modelLabel = 'Siklus Kemasan';

    protected static ?string $pluralModelLabel = 'Siklus Kemasan';

    /** Memuat harga modal bahan, jadi sama dengan Daftar Bahan Baku: akses penuh atau menu yang dicentang eksplisit. */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasExplicitMenuAccess(static::class) ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['material:id,name,unit', 'store:id,name', 'memoItem.memo:id,memo_number']);
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('opened_at', 'desc')
            ->emptyStateHeading('Belum ada siklus kemasan')
            ->emptyStateDescription('Nyalakan Bahan Pakai Bersama di Daftar Bahan Baku; siklus muncul saat kemasan pertama diambil lewat memo.')
            ->emptyStateIcon('heroicon-o-arrow-path-rounded-square')
            ->columns([
                Tables\Columns\TextColumn::make('material.name')->label('Bahan')->weight('semibold')->searchable(),
                Tables\Columns\TextColumn::make('store.name')->label('Toko')->toggleable(),
                Tables\Columns\TextColumn::make('memoItem.memo.memo_number')->label('No Memo')->toggleable(),
                Tables\Columns\TextColumn::make('opened_at')->label('Dibuka')->dateTime('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('closed_at')->label('Habis')->dateTime('d M Y')->placeholder('Masih dipakai')->sortable(),
                Tables\Columns\TextColumn::make('quantity')->alignEnd()->label('Isi Kemasan')->formatStateUsing(fn ($state, SharedMaterialCycle $record) => rtrim(rtrim(number_format((float) $state, 2, ',', '.'), '0'), ',') . ' ' . ($record->material?->unit ?? '')),
                Tables\Columns\TextColumn::make('total_cost')->alignEnd()->label('Biaya Kemasan')->money('IDR')->placeholder('Harga belum diisi')
                    ->visible(fn () => auth()->user()?->isFullAccess() || (auth()->user()?->hasModuleAction(static::class, 'view', false) ?? false)),
                Tables\Columns\TextColumn::make('booking_count')->label('Booking Dilayani')->state(fn (SharedMaterialCycle $record) => $record->bookingCount())->badge()->color(fn ($state) => $state > 0 ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('cost_per_booking')->alignEnd()->label('Biaya per Booking')->state(fn (SharedMaterialCycle $record) => $record->costPerBooking())->money('IDR')->placeholder('Belum dibagi')
                    ->visible(fn () => auth()->user()?->isFullAccess() || (auth()->user()?->hasModuleAction(static::class, 'view', false) ?? false)),
                Tables\Columns\TextColumn::make('status')->label('Status')->state(fn (SharedMaterialCycle $record) => $record->isOpen() ? 'Masih dipakai' : 'Habis')->badge()->color(fn ($state) => $state === 'Habis' ? 'gray' : 'warning'),
            ])
            ->actions([
                // Jalur kedua menutup siklus (selain mengambil kemasan baru lewat memo): kemasan habis tapi kemasan berikutnya belum diambil.
                // Siapa pun yang punya akses menu ini boleh memakainya, terbatas pada toko yang terlihat di daftar.
                Tables\Actions\Action::make('mark_finished')
                    ->label('Tandai Habis')
                    ->icon('heroicon-o-check-circle')
                    ->color('warning')
                    ->visible(fn (SharedMaterialCycle $record) => $record->isOpen())
                    ->requiresConfirmation()
                    ->modalHeading('Tandai kemasan ini habis?')
                    ->modalDescription('Biaya kemasan langsung dibagi ke booking yang dilayani. Siklus yang sudah ditandai habis tidak bisa dibuka lagi; kalau salah, koreksi lewat memonya.')
                    ->modalSubmitActionLabel('Tandai Habis')
                    ->action(function (SharedMaterialCycle $record) {
                        try {
                            app(\App\Services\SharedMaterialCycleService::class)->closeManually($record, auth()->user());
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Kemasan ditandai habis.')->success()->send();
                    }),
                // Daftar booking yang dilayani satu kemasan: kolom "Booking Dilayani" hanya menampilkan jumlah.
                Tables\Actions\Action::make('bookings')
                    ->label('Lihat Booking')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (SharedMaterialCycle $record) => 'Booking yang dilayani: ' . ($record->material?->name ?? 'Kemasan'))
                    ->modalContent(function (SharedMaterialCycle $record) {
                        $bookings = $record->bookings()
                            ->select('bookings.id', 'bookings.booking_number', 'bookings.customer_name', 'bookings.vehicle_brand', 'bookings.vehicle_model', 'bookings.vehicle_plate', 'bookings.preferred_date', 'bookings.status')
                            ->orderBy('bookings.preferred_date')
                            ->get()
                            ->each(fn ($b) => $b->canOpen = \App\Filament\Resources\BookingResource::canView($b));

                        $user = auth()->user();

                        return view('filament.resources.shared-cycle-bookings', [
                            'cycle' => $record->loadMissing('material:id,name,unit'),
                            'bookings' => $bookings,
                            'showCost' => $user?->isFullAccess() || ($user?->hasModuleAction(static::class, 'view', false) ?? false),
                        ]);
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('raw_material_id')->label('Bahan')->relationship('material', 'name'),
                Tables\Filters\TernaryFilter::make('open')->label('Status')->placeholder('Semua')->trueLabel('Masih dipakai')->falseLabel('Habis')
                    ->queries(true: fn (Builder $q) => $q->whereNull('closed_at'), false: fn (Builder $q) => $q->whereNotNull('closed_at'), blank: fn (Builder $q) => $q),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSharedMaterialCycles::route('/'),
        ];
    }
}
