<?php

namespace App\Filament\Resources\RawMaterialResource\RelationManagers;

use App\Models\RawMaterial;
use App\Models\RawMaterialPack;
use App\Services\RawMaterialPackService;
use App\Support\StockScanCode;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Kemasan bernomor Bahan Pakai Bersama (tabung, clay): dibuat otomatis saat penerimaan stok, dicetak sebagai label QR, dan dipindai di aplikasi saat
 * diambil, dikembalikan, atau habis (keputusan pemilik 2026-12-19). Hanya pelacakan fisik; jumlah stok tetap dari stok bahan dan memo.
 */
class PacksRelationManager extends RelationManager
{
    protected static string $relationship = 'packs';

    protected static ?string $title = 'Kemasan Bernomor (Label QR)';

    public static function canViewForRecord(Model $ownerRecord, string $pageName): bool
    {
        return $ownerRecord instanceof RawMaterial && (bool) $ownerRecord->is_shared_pack;
    }

    /** Pembuatan dan ubah status lewat aplikasi dan tombol di bawah, bukan form biasa. */
    public function isReadOnly(): bool
    {
        return true;
    }

    private function canManage(): bool
    {
        $user = auth()->user();

        return $user && ($user->isFullAccess() || $user->hasModuleAction(\App\Filament\Resources\RawMaterialResource::class, 'update', false));
    }

    /** Peringatan kalau jumlah label tidak bisa dihitung atau stoknya tidak genap per kemasan. */
    public static function stockNote(RawMaterial $material): ?string
    {
        $size = $material->packSize();

        if ($size === null) {
            return 'Isi Kelipatan Pengambilan dengan isi satu kemasan supaya label bisa dibuat.';
        }

        $rest = round((float) $material->current_stock - $material->packCount((float) $material->current_stock) * $size, 2);

        return $rest > 0.001 ? 'Sisa ' . rtrim(rtrim(number_format($rest, 2, ',', '.'), '0'), ',') . " {$material->unit} tidak genap satu kemasan. Koreksi lewat stok opname." : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('code')
            ->description(fn () => self::stockNote($this->getOwnerRecord()->fresh()))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('takenBy:id,name'))
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('Kode')->weight('semibold')->searchable()->copyable(),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->color(fn (string $state) => match ($state) {
                        RawMaterialPack::STATUS_BARU => 'gray',
                        RawMaterialPack::STATUS_DIAMBIL => 'warning',
                        RawMaterialPack::STATUS_DIBUKA => 'info',
                        default => 'success',
                    })
                    ->formatStateUsing(fn (string $state) => RawMaterialPack::STATUS_LABELS[$state] ?? $state),
                Tables\Columns\TextColumn::make('received_date')->label('Diterima')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('opened_at')->label('Dibuka')->dateTime('d M Y, H:i')->placeholder('—'),
                Tables\Columns\TextColumn::make('takenBy.name')->label('Dibawa Oleh')->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Status')->options(RawMaterialPack::STATUS_LABELS)
                    ->default(null),
            ])
            ->headerActions([
                // Stok yang sudah ada sebelum fitur ini belum punya kemasan bernomor; sekali jalan membuatkan sebanyak stok yang belum punya kemasan.
                Tables\Actions\Action::make('from_stock')
                    ->label('Sinkronkan dengan Stok')
                    ->icon('heroicon-o-plus-circle')
                    ->visible(fn () => $this->canManage())
                    ->requiresConfirmation()
                    ->modalDescription('Menyamakan jumlah kemasan bernomor di gudang dengan stok: yang kurang dibuatkan (lalu cetak labelnya dan tempel), yang berlebih ditandai habis.')
                    ->action(function () {
                        $r = app(RawMaterialPackService::class)->createFromStock($this->getOwnerRecord()->fresh(), auth()->id());

                        Notification::make()
                            ->title($r['created'] + $r['ended'] > 0 ? "{$r['created']} kemasan dibuat, {$r['ended']} ditandai habis" : 'Kemasan sudah sama dengan stok')
                            ->success()->send();
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('label')
                    ->label('Cetak Label')
                    ->icon('heroicon-o-qr-code')
                    ->iconButton()
                    ->tooltip('Cetak Label')
                    ->action(fn (RawMaterialPack $record) => StockScanCode::packLabelsPdf(collect([$record->load('material:id,name')]))),

                Tables\Actions\Action::make('finish')
                    ->label('Tandai Habis')
                    ->icon('heroicon-o-check-circle')
                    ->iconButton()
                    ->tooltip('Tandai Habis')
                    ->color('success')
                    ->visible(fn (RawMaterialPack $record) => $this->canManage() && in_array($record->status, [RawMaterialPack::STATUS_DIAMBIL, RawMaterialPack::STATUS_DIBUKA], true))
                    ->requiresConfirmation()
                    ->action(function (RawMaterialPack $record) {
                        try {
                            app(RawMaterialPackService::class)->finish($record, auth()->id());
                            Notification::make()->title('Kemasan ditandai habis')->success()->send();
                        } catch (\RuntimeException $e) {
                            Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('print_labels')
                        ->label('Cetak Label QR')
                        ->icon('heroicon-o-qr-code')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (\Illuminate\Support\Collection $records) => StockScanCode::packLabelsPdf($records->load('material:id,name')->values())),
                ]),
            ]);
    }
}
