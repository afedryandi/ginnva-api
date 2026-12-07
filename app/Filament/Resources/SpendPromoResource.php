<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SpendPromoResource\Pages;
use App\Filament\Resources\SpendPromoResource\RelationManagers\BookingsRelationManager;
use App\Models\SpendPromo;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * "Promo Per Total Pembelian" — aturan potongan flat Rp untuk booking
 * yang total (kotor) transaksinya >= ambang. Diterapkan MANUAL oleh staf
 * di form Booking (field "Promo Total Pembelian"). Diminta 2026-09-10,
 * analog menu Majoo "Promo > Per Total Pembelian".
 */
class SpendPromoResource extends Resource
{
    protected static ?string $model = SpendPromo::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $cluster = \App\Filament\Clusters\MarketingKontenCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Promo & Voucher".
    protected static ?string $navigationGroup = 'Promo & Loyalti';

    protected static ?int $navigationSort = 150;

    protected static ?string $navigationLabel = 'Promo Total Pembelian';

    protected static ?string $modelLabel = 'Promo Total Pembelian';

    protected static ?string $pluralModelLabel = 'Promo Total Pembelian';

    public static function canViewAny(): bool
    {
        // Menu uang disembunyikan (keputusan pemilik 2026-12-16). Nyalakan lagi lewat FEATURE_MONEY_MENUS=true di .env.
        if (! config('features.money_menus')) {
            return false;
        }

        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false)
            && $user->hasMenuAccess(static::class);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny()
            && (auth()->user()?->hasModuleAction(static::class, 'create', true) ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny()
            && (auth()->user()?->hasModuleAction(static::class, 'update', true) ?? false);
    }

    public static function canDelete($record): bool
    {
        $user = auth()->user();

        return $user?->isFullAccess()
            || ($user?->hasMenuAccess(static::class) && $user->hasModuleAction(static::class, 'delete', false));
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Aturan Promo')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nama Promo')
                        ->required()
                        ->maxLength(255)
                        ->placeholder('Mis. Cashback PPF Full Body'),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true),

                    Forms\Components\TextInput::make('min_purchase_amount')
                        ->label('Minimal Pembelian (kotor)')
                        ->helperText('Nilai transaksi SEBELUM potongan harus mencapai angka ini.')
                        ->numeric()
                        ->prefix('Rp')
                        // Gap diperbaiki 2026-09-26 (audit Promo Total
                        // Pembelian) -- SEBELUMNYA minValue(0), ambang Rp0
                        // tidak masuk akal (berarti SEMUA booking otomatis
                        // "memenuhi syarat").
                        ->minValue(1)
                        // Kolom decimal(14,2): angka lebih besar dari ini meluap dan ditolak database dengan error mentah.
                        ->maxValue(999999999999)
                        ->required(),

                    Forms\Components\TextInput::make('discount_amount')
                        ->label('Potongan Harga')
                        ->helperText('Potongan flat yang diberikan ke booking yang memenuhi syarat.')
                        ->numeric()
                        ->prefix('Rp')
                        // Gap diperbaiki 2026-09-26 -- SEBELUMNYA minValue(0),
                        // potongan Rp0 adalah promo no-op (tidak ada
                        // gunanya dibuat).
                        ->minValue(1)
                        // Potongan tidak boleh melebihi ambang pembeliannya sendiri -- kalau lebih besar, booking yang baru
                        // memenuhi syarat justru bernilai bersih nol (atau gratis).
                        ->maxValue(fn (Forms\Get $get) => filled($get('min_purchase_amount'))
                            ? min((float) $get('min_purchase_amount'), 999999999999)
                            : 999999999999)
                        ->required(),

                    Forms\Components\DatePicker::make('starts_on')
                        ->label('Mulai Berlaku')
                        ->native(false)
                        ->helperText('Kosongkan = tanpa batas awal.')
                        ->live(),

                    Forms\Components\DatePicker::make('ends_on')
                        ->label('Berakhir')
                        ->native(false)
                        ->helperText('Kosongkan = tanpa batas akhir.')
                        // Gap diperbaiki 2026-09-26 -- SEBELUMNYA tidak ada
                        // validasi ends_on >= starts_on, staff bisa isi
                        // tanggal berakhir sebelum mulai tanpa peringatan,
                        // promo itu jadi silently "tidak pernah berjalan"
                        // (lihat SpendPromo::isRunning()) dan membingungkan
                        // saat promo tidak muncul di dropdown Booking.
                        // Verifikasi API: DateTimePicker/DatePicker TIDAK
                        // punya method afterOrEqual() (dicek langsung ke
                        // source Filament v3) -- minDate() adalah yang
                        // menghasilkan rule after_or_equal, dan menerima
                        // Closure dengan $get untuk baca field sibling.
                        ->minDate(fn (Forms\Get $get) => $get('starts_on')),

                    Forms\Components\Textarea::make('description')
                        ->label('Deskripsi')
                        ->rows(2)
                        ->maxLength(500)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('min_purchase_amount')->alignEnd()
                    ->label('Min. Pembelian')
                    ->money('IDR')
                    ->sortable(),

                Tables\Columns\TextColumn::make('discount_amount')->alignEnd()
                    ->label('Potongan')
                    ->money('IDR')
                    ->sortable(),

                Tables\Columns\TextColumn::make('period')
                    ->label('Periode')
                    ->state(fn (SpendPromo $r) => trim(
                        ($r->starts_on?->translatedFormat('d M Y') ?? '—') . '  s/d  ' . ($r->ends_on?->translatedFormat('d M Y') ?? '—')
                    )),

                Tables\Columns\TextColumn::make('bookings_count')
                    ->label('Dipakai')
                    ->counts('bookings')
                    ->badge()
                    ->suffix(' booking'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (SpendPromo $r) => ! $r->is_active ? 'Nonaktif' : ($r->isRunning() ? 'Berjalan' : 'Terjadwal / Lewat'))
                    ->color(fn (SpendPromo $r) => ! $r->is_active ? 'gray' : ($r->isRunning() ? 'success' : 'warning')),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')->label('Aktif'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
                Tables\Actions\DeleteAction::make()->iconButton()->tooltip('Hapus')
                    ->modalDescription(fn (SpendPromo $record) => $record->bookings()->exists()
                        ? "{$record->bookings()->count()} booking pernah memakai promo ini. Potongan di booking itu tetap tersimpan, tapi tautan ke promo ini hilang (tampil \"promo dihapus\"). Nonaktifkan saja kalau cuma tidak mau dipakai lagi."
                        : null),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            BookingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSpendPromos::route('/'),
            'create' => Pages\CreateSpendPromo::route('/create'),
            'edit' => Pages\EditSpendPromo::route('/{record}/edit'),
        ];
    }
}
