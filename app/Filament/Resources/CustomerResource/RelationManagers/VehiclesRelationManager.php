<?php

namespace App\Filament\Resources\CustomerResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/** Mobil yang disimpan pelanggan di aplikasi ("Kendaraan Saya"), hanya untuk dibaca. */
class VehiclesRelationManager extends RelationManager
{
    protected static string $relationship = 'vehicles';

    protected static ?string $title = 'Kendaraan';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('plate')
            ->columns([
                Tables\Columns\TextColumn::make('plate')->label('Plat')->placeholder('—')->searchable(),
                Tables\Columns\TextColumn::make('brand')->label('Merek')->placeholder('—'),
                Tables\Columns\TextColumn::make('model')->label('Model')->placeholder('—'),
                Tables\Columns\TextColumn::make('variant')->label('Varian')->placeholder('—'),
                Tables\Columns\TextColumn::make('color')->label('Warna')->placeholder('—'),
                Tables\Columns\TextColumn::make('year')->label('Tahun')->placeholder('—'),
                Tables\Columns\TextColumn::make('size_category')->label('Ukuran')->placeholder('—'),
            ])
            ->emptyStateHeading('Belum ada mobil yang disimpan di aplikasi')
            ->paginated([10, 25]);
    }
}
