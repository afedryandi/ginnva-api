<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RewardResource\Pages;
use App\Models\Reward;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\QueryException;

class RewardResource extends Resource
{
    protected static ?string $model = Reward::class;

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    // 2026-09-10: dipindah dari Marketing/Konten ke Penjualan > Promosi.
    protected static ?string $cluster = \App\Filament\Clusters\MarketingKontenCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Loyalti & Poin".
    protected static ?string $navigationGroup = 'Promo & Loyalti';

    protected static ?int $navigationSort = 151;

    protected static ?string $navigationLabel = 'Katalog Reward';

    protected static ?string $modelLabel = 'Reward';

    protected static ?string $pluralModelLabel = 'Reward';

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class);
    }

    /**
     * SEBELUMNYA tidak ada override sama sekali di sini dan tidak ada
     * RewardPolicy terdaftar — canCreate()/canEdit()/canDelete() bawaan
     * Resource selalu FALSE untuk siapa pun tanpa policy (default-deny
     * Laravel). Akibatnya tombol "New", "Edit", DAN "Hapus" tidak pernah
     * muncul — admin sama sekali tidak bisa kelola katalog reward lewat
     * Filament. Sama bug class dengan Partner/Voucher/PointTransaction
     * yang ditemukan di audit-audit sebelumnya. Dibiarkan seluas
     * canViewAny() (bukan isFullAccess()) karena kelola katalog reward
     * adalah tugas rutin staff yang sudah diberi akses menu ini, sama
     * seperti resource katalog lain (Berita, Galeri, dst).
     */
    public static function canCreate(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'create', true);
    }

    public static function canEdit($record): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'update', true);
    }

    public static function canDelete($record): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'delete', true);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Data Reward')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nama Reward')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),

                    // Voucher dipindah ke menu Reward (2026-10-10): tipe "Voucher" otomatis menerbitkan voucher diskon
                    // ke akun customer yang menukar poinnya. Tipe tidak bisa diubah setelah reward pernah ditukar.
                    Forms\Components\Select::make('type')
                        ->label('Jenis Reward')
                        ->options([
                            Reward::TYPE_ITEM    => 'Barang / Layanan (diproses staff)',
                            Reward::TYPE_VOUCHER => 'Voucher Diskon (langsung masuk "Voucher Saya")',
                        ])
                        ->in([Reward::TYPE_ITEM, Reward::TYPE_VOUCHER])
                        ->default(Reward::TYPE_ITEM)
                        ->required()
                        ->live()
                        ->disabled(fn (?Reward $record) => $record?->redemptions()->exists() ?? false)
                        ->columnSpanFull(),

                    Forms\Components\TextInput::make('voucher_discount')
                        ->label('Nominal Diskon Voucher (Rp)')
                        ->numeric()
                        ->minValue(1000)
                        ->maxValue(1000000000)
                        ->required(fn (Forms\Get $get) => $get('type') === Reward::TYPE_VOUCHER)
                        ->visible(fn (Forms\Get $get) => $get('type') === Reward::TYPE_VOUCHER)
                        ->helperText('Potongan harga yang didapat pelanggan saat voucher dipakai di booking.'),

                    Forms\Components\TextInput::make('voucher_valid_days')
                        ->label('Masa Berlaku Voucher (hari)')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(3650)
                        ->required(fn (Forms\Get $get) => $get('type') === Reward::TYPE_VOUCHER)
                        ->visible(fn (Forms\Get $get) => $get('type') === Reward::TYPE_VOUCHER)
                        ->helperText('Dihitung sejak pelanggan menukar poin. Voucher yang lewat masa berlaku tidak bisa dipakai.'),

                    Forms\Components\Textarea::make('description')
                        ->label('Deskripsi')
                        ->columnSpanFull(),

                    Forms\Components\FileUpload::make('image')
                        ->label('Gambar')
                        ->image()
                        ->directory('rewards')
                        ->columnSpanFull(),

                    Forms\Components\TextInput::make('points_cost')
                        ->label('Harga (Poin)')
                        ->numeric()
                        // Kolom integer: nilai desimal sebelumnya terpotong diam-diam, nilai raksasa meluap di database.
                        ->integer()
                        ->required()
                        ->minValue(1)
                        ->maxValue(100000000)
                        // Gap diperbaiki 2026-09-26 (audit Katalog Reward)
                        // -- riwayat penukaran LAMA tetap aman (points_spent
                        // sudah di-snapshot ke RewardRedemption, TIDAK
                        // retroaktif berubah), tapi staff sebelumnya tidak
                        // diberi peringatan apa pun kalau reward yang
                        // sedang diedit ini sudah pernah ditukar customer
                        // -- mengubah harga tanpa sadar itu memengaruhi
                        // ekspektasi customer yang sudah lihat harga lama
                        // di katalog.
                        ->helperText(fn (?Reward $record) => ($record && $record->redemptions()->exists())
                            ? '⚠️ Reward ini sudah pernah ditukar. Riwayat lama tidak berubah, tapi perubahan harga bisa membingungkan pelanggan.'
                            : null),

                    Forms\Components\TextInput::make('stock')
                        ->label('Stok')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->maxValue(1000000)
                        ->helperText('Kosongkan kalau stok tidak dibatasi (mis. voucher diskon).'),

                    Forms\Components\Toggle::make('is_active')
                        ->label('Aktif')
                        ->default(true)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label('')
                    ->square(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === Reward::TYPE_VOUCHER ? 'Voucher' : 'Barang/Layanan')
                    ->color(fn (?string $state): string => $state === Reward::TYPE_VOUCHER ? 'info' : 'gray'),

                Tables\Columns\TextColumn::make('voucher_discount')->alignEnd()
                    ->label('Diskon Voucher')
                    ->money('IDR', locale: 'id')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('points_cost')->alignEnd()
                    ->label('Harga Poin')
                    ->numeric()
                    ->sortable(),

                Tables\Columns\TextColumn::make('stock')
                    ->label('Stok')
                    ->placeholder('Tanpa batas')
                    ->sortable(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Ditambahkan')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
                // reward_redemptions.reward_id sekarang restrictOnDelete()
                // — hapus reward yang masih punya riwayat penukaran akan
                // ditolak database. Ditangkap di sini supaya staff dapat
                // pesan jelas ("nonaktifkan saja"), bukan error mentah.
                Tables\Actions\DeleteAction::make()->iconButton()->tooltip('Hapus')
                    ->action(function (Reward $record) {
                        try {
                            $record->delete();
                        } catch (QueryException $e) {
                            Notification::make()
                                ->title('Tidak bisa menghapus reward ini')
                                ->body('Reward ini punya riwayat penukaran. Nonaktifkan lewat toggle Aktif supaya tidak bisa ditukar lagi.')
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()->title('Reward dihapus')->success()->send();
                    }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('Jenis')
                    ->options([
                        Reward::TYPE_ITEM    => 'Barang/Layanan',
                        Reward::TYPE_VOUCHER => 'Voucher',
                    ]),
            ])
            ->defaultSort('points_cost');
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\RelationManagers\ActivityHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListRewards::route('/'),
            'create' => Pages\CreateReward::route('/create'),
            'edit'   => Pages\EditReward::route('/{record}/edit'),
        ];
    }
}
