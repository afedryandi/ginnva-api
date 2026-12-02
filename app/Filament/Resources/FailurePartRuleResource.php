<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FailurePartRuleResource\Pages;
use App\Models\FailurePartRule;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * "Aturan Gagal Pasang" (Fase 2c rombakan alur, 2026-11-28): bagian kendaraan yang boleh diajukan sebagai gagal pasang dan penanda perlu persetujuan.
 * Perubahan berlaku untuk pengajuan BERIKUTNYA; pengajuan lama menyimpan salinan nama bagiannya. Hanya akses penuh yang boleh mengubah.
 */
class FailurePartRuleResource extends Resource
{
    protected static ?string $model = FailurePartRule::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $cluster = \App\Filament\Clusters\BookingCluster::class;

    // Grup sidebar "Operasional" (band 100-199), setelah "Checklist QC".
    protected static ?string $navigationGroup = 'Operasional';

    protected static ?string $navigationLabel = 'Aturan Gagal Pasang';

    protected static ?string $modelLabel = 'Aturan Bagian';

    protected static ?string $pluralModelLabel = 'Aturan Gagal Pasang';

    protected static ?int $navigationSort = 104;

    private static function accessGate(): bool
    {
        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false) && $user->hasMenuAccess(static::class);
    }

    private static function fullAccess(): bool
    {
        return static::accessGate() && (auth()->user()?->isFullAccess() ?? false);
    }

    public static function canViewAny(): bool
    {
        return static::accessGate();
    }

    public static function canCreate(): bool
    {
        return static::fullAccess();
    }

    public static function canEdit($record): bool
    {
        return static::fullAccess();
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->columns(1)->schema([
            Forms\Components\Section::make('Bagian kendaraan')
                ->description('Bagian yang boleh diajukan installer saat gagal pasang. Bagian yang tidak ada di daftar ini tidak bisa diajukan (mis. spion).')
                ->icon('heroicon-o-exclamation-triangle')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\TextInput::make('part')
                        ->label('Bagian')
                        ->required()
                        ->maxLength(120)
                        ->unique(ignoreRecord: true)
                        ->helperText('Ditulis sama dengan nama bagian di booking, mis. "Kap Mesin" atau "Kaca Depan".'),

                    Forms\Components\Select::make('product_type')
                        ->label('Jenis Produk')
                        ->options(['ppf' => 'PPF', 'window_film' => 'Kaca Film'])
                        ->required()
                        ->native(false),
                ]),

            Forms\Components\Section::make('Aturan')
                ->icon('heroicon-o-adjustments-horizontal')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\Toggle::make('requires_approval')
                        ->label('Perlu Persetujuan')
                        ->default(true)
                        ->helperText('Nyala: pengajuan melewati verifikasi leader installer dan persetujuan store manager. Mati: bagian ini langsung disetujui.'),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Dipakai')
                        ->default(true)
                        ->helperText('Matikan supaya bagian ini tidak bisa diajukan lagi tanpa menghapus riwayatnya.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->emptyStateHeading('Belum ada aturan bagian')
            ->emptyStateDescription('Tambahkan bagian kendaraan yang boleh diajukan sebagai gagal pasang.')
            ->emptyStateIcon('heroicon-o-exclamation-triangle')
            ->columns([
                Tables\Columns\TextColumn::make('part')->label('Bagian')->weight('semibold')->searchable(),
                Tables\Columns\TextColumn::make('product_type')
                    ->label('Jenis Produk')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => $state === 'ppf' ? 'PPF' : 'Kaca Film')
                    ->color(fn (string $state) => $state === 'ppf' ? 'info' : 'gray'),
                Tables\Columns\TextColumn::make('requires_approval')
                    ->label('Persetujuan')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Perlu persetujuan' : 'Langsung')
                    ->color(fn ($state) => $state ? 'warning' : 'success'),
                Tables\Columns\TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Dipakai' : 'Nonaktif')
                    ->color(fn ($state) => $state ? 'success' : 'gray'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('product_type')->label('Jenis Produk')->options(['ppf' => 'PPF', 'window_film' => 'Kaca Film']),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFailurePartRules::route('/'),
            'create' => Pages\CreateFailurePartRule::route('/create'),
            'edit' => Pages\EditFailurePartRule::route('/{record}/edit'),
        ];
    }
}
