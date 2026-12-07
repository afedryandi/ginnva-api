<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RewardRedemptionResource\Pages;
use App\Models\RewardRedemption;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Read-only-ish — admin cuma bisa lihat siapa yang redeem apa & ubah
 * status (pending -> fulfilled/cancelled) setelah hadiahnya dikirim.
 * Tidak ada create (redemption hanya dibuat lewat mobile app oleh
 * partner/customer sendiri, bukan diinput manual admin).
 */
class RewardRedemptionResource extends Resource
{
    protected static ?string $model = RewardRedemption::class;

    protected static ?string $navigationIcon = 'heroicon-o-gift-top';

    // 2026-09-10: dipindah dari Marketing/Konten ke Penjualan > Promosi.
    protected static ?string $cluster = \App\Filament\Clusters\MarketingKontenCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Loyalti & Poin".
    protected static ?string $navigationGroup = 'Promo & Loyalti';

    protected static ?int $navigationSort = 152;

    protected static ?string $navigationLabel = 'Klaim Reward';

    protected static ?string $modelLabel = 'Klaim Reward';

    protected static ?string $pluralModelLabel = 'Klaim Reward';

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Riwayat penukaran tidak pernah dihapus (poin & stok terikat ke baris ini; membatalkan dilakukan lewat status
     * "Dibatalkan"). Tidak ada tombol hapus di UI, tapi tanpa override ini izin hapus bawaan Resource mengikuti Gate dan
     * bisa terbuka untuk staf.
     */
    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * Gap diperbaiki 2026-09-26 (audit Katalog Reward) -- kolom
     * 'reward.name' (dot-notation) di table() TIDAK auto-eager-load
     * sendiri di Filament v3 (pola yang sama ditemukan di 13 resource
     * lain, audit "N+1 eager loading sweep" 2026-09-14), jadi tanpa ini
     * 1 query tambahan per baris.
     */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()->with('reward:id,name');
    }

    /**
     * SEBELUMNYA tidak ada override di sini dan tidak ada
     * RewardRedemptionPolicy terdaftar — canEdit() bawaan Resource selalu
     * FALSE untuk siapa pun tanpa policy (default-deny Laravel). Ini
     * KRITIS karena mengubah status (pending -> fulfilled/cancelled)
     * ADALAH satu-satunya tugas admin di resource ini (lihat komentar
     * class di atas) — tanpa fix ini, admin sama sekali tidak bisa
     * memproses klaim reward yang masuk, dan refund/reversal otomatis di
     * RewardRedemptionObserver (poin & stok) tidak akan pernah
     * ter-trigger. Sama bug class dengan Partner/Voucher/PointTransaction
     * yang ditemukan di audit-audit sebelumnya.
     */
    public static function canEdit($record): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'update', true);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('status')
                ->label('Status')
                ->options(function (?\App\Models\RewardRedemption $record): array {
                    $all = [
                        'pending'   => 'Menunggu Diproses',
                        'fulfilled' => 'Sudah Dikirim',
                        'cancelled' => 'Dibatalkan',
                    ];

                    // Voucher terbit otomatis: tidak ada "menunggu"; batal hanya selama belum dipakai di booking, dan
                    // penukaran yang sudah batal tidak bisa dihidupkan lagi.
                    if ($record?->reward?->isVoucher()) {
                        if ($record->status === 'cancelled') {
                            return ['cancelled' => $all['cancelled']];
                        }

                        return $record->voucherClaim?->status === 'used'
                            ? ['fulfilled' => 'Voucher Sudah Dipakai']
                            : ['fulfilled' => 'Voucher Terbit', 'cancelled' => $all['cancelled']];
                    }

                    return $all;
                })
                ->in(['pending', 'fulfilled', 'cancelled'])
                ->required(),

            Forms\Components\Textarea::make('notes')
                ->label('Catatan Admin')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('redeemer_name')
                    ->label('Ditukar Oleh'),

                Tables\Columns\TextColumn::make('reward.name')
                    ->label('Reward')
                    ->searchable(),

                Tables\Columns\TextColumn::make('points_spent')->alignEnd()
                    ->label('Poin')
                    ->numeric(),

                Tables\Columns\TextColumn::make('voucherClaim.code')
                    ->label('Kode Voucher')
                    ->placeholder('—')
                    ->copyable(),

                Tables\Columns\BadgeColumn::make('status')
                    ->label('Status')
                    ->tooltip(fn (?string $state): ?string => \App\Support\Tooltips::rewardRedemptionStatus($state))
                    ->colors([
                        'warning' => 'pending',
                        'success' => 'fulfilled',
                        'danger'  => 'cancelled',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'pending'   => 'Menunggu Diproses',
                        'fulfilled' => 'Sudah Dikirim',
                        'cancelled' => 'Dibatalkan',
                        default     => $state,
                    }),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending'   => 'Menunggu Diproses',
                        'fulfilled' => 'Sudah Dikirim',
                        'cancelled' => 'Dibatalkan',
                    ]),
                Tables\Filters\SelectFilter::make('redeemer_type')
                    ->label('Tipe')
                    ->options([
                        'partner'  => 'Partner',
                        'customer' => 'Pelanggan',
                    ]),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', 'pending')->count();

        return $count > 0 ? (string) $count : null;
    }

    protected static ?string $navigationBadgeColor = 'warning';

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRewardRedemptions::route('/'),
            'edit'  => Pages\EditRewardRedemption::route('/{record}/edit'),
        ];
    }
}
