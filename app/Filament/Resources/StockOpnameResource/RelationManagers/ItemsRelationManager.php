<?php

namespace App\Filament\Resources\StockOpnameResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Read-only -- baris cuma dibuat lewat aksi "Buat Sesi Stok Opname"
 * (StockOpnameService), sama pola dengan UsagesRelationManager/
 * TransfersRelationManager di ScrollCodeResource.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Item yang Dihitung';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('item_name')
            ->columns([
                Tables\Columns\TextColumn::make('item_name')
                    ->label('Item'),

                Tables\Columns\TextColumn::make('item_type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => \App\Models\StockOpnameItem::typeLabel($state)),

                Tables\Columns\TextColumn::make('system_quantity')->alignEnd()
                    ->label('Stok Sistem')
                    ->formatStateUsing(fn ($state, $record) => number_format((float) $state, 2) . ' ' . $record->unit),

                Tables\Columns\TextColumn::make('actual_quantity')->alignEnd()
                    ->label('Hasil Hitung Fisik')
                    ->formatStateUsing(fn ($state, $record) => number_format((float) $state, 2) . ' ' . $record->unit),

                Tables\Columns\TextColumn::make('delta')->alignEnd()
                    ->label('Selisih')
                    ->formatStateUsing(fn ($state, $record) => ($state > 0 ? '+' : '') . number_format((float) $state, 2) . ' ' . $record->unit)
                    ->color(fn ($state) => match (true) {
                        (float) $state > 0 => 'success',
                        (float) $state < 0 => 'danger',
                        default => 'gray',
                    })
                    ->badge(),

                Tables\Columns\TextColumn::make('note')
                    ->label('Catatan')
                    ->placeholder('—')
                    ->limit(40)
                    ->tooltip(fn ($record) => filled($record->note) && mb_strlen($record->note) > 40 ? $record->note : null),

                // Hanya untuk draf: stok sekarang dibanding stok saat dihitung. Selisih diterapkan relatif, jadi ini sekadar informasi.
                Tables\Columns\TextColumn::make('stock_moved')->alignEnd()
                    ->label('Stok berubah sejak dihitung')
                    ->state(function ($record) {
                        if (! $this->getOwnerRecord()->isDraft()) {
                            return null;
                        }

                        $now = $record->currentQuantity();

                        if ($now === null) {
                            return 'Barang dihapus';
                        }

                        $moved = $now - (float) $record->system_quantity;

                        return abs($moved) < 0.01 ? null : ($moved > 0 ? '+' : '') . number_format($moved, 2) . ' ' . $record->unit;
                    })
                    ->placeholder('—')
                    ->color('warning'),

                Tables\Columns\TextColumn::make('applied_system_quantity')->alignEnd()
                    ->label('Stok saat diterapkan')
                    ->formatStateUsing(fn ($state, $record) => number_format((float) $state, 2) . ' ' . $record->unit)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('has_difference')
                    ->label('Selisih')
                    ->placeholder('Semua item')
                    ->trueLabel('Hanya yang berselisih')
                    ->falseLabel('Yang cocok')
                    ->queries(
                        true: fn ($query) => $query->where('delta', '!=', 0),
                        false: fn ($query) => $query->where('delta', 0),
                        blank: fn ($query) => $query,
                    ),
            ])
            ->emptyStateHeading('Belum ada item');
    }
}
