<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InstallFailureRequestResource\Pages;
use App\Models\InstallFailureRequest;
use App\Services\InstallFailureService;
use App\Support\SensitiveFiles;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pengajuan Gagal Pasang di panel (2026-12-19): sebelumnya hanya bisa dilihat dan diputuskan di aplikasi staf, padahal store manager yang
 * memakai iPhone hanya punya panel. Pengajuan dibuat installer di aplikasi; di sini leader memverifikasi, store manager (atau akses penuh)
 * menyetujui atau menolak. Aturan siapa boleh apa ada di InstallFailureService, sama dengan aplikasi.
 */
class InstallFailureRequestResource extends Resource
{
    protected static ?string $model = InstallFailureRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $cluster = \App\Filament\Clusters\InventarisCluster::class;

    protected static ?string $navigationGroup = 'Permintaan & Memo';

    protected static ?string $navigationLabel = 'Pengajuan Gagal Pasang';

    protected static ?string $modelLabel = 'Pengajuan Gagal Pasang';

    protected static ?string $pluralModelLabel = 'Pengajuan Gagal Pasang';

    // Setelah Memo (80), sebelum Permohonan Pembelian (90).
    protected static ?int $navigationSort = 85;

    /** Bahan tambahan ikut mengubah stok roll, jadi seperti Memo: hanya akses penuh atau menu yang dicentang eksplisit. */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasExplicitMenuAccess(static::class) ?? false;
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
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

    /** Akses penuh melihat semua toko; lainnya hanya tokonya sendiri. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['requester:id,name', 'responsible:id,name', 'booking:id,booking_number', 'spk:id,spk_number']);
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    private static function statusOptions(): array
    {
        return [
            InstallFailureRequest::STATUS_DIAJUKAN => 'Menunggu Verifikasi',
            InstallFailureRequest::STATUS_DIVERIFIKASI => 'Menunggu Persetujuan',
            InstallFailureRequest::STATUS_DISETUJUI => 'Disetujui',
            InstallFailureRequest::STATUS_DIAMBIL => 'Bahan Diambil',
            InstallFailureRequest::STATUS_DITOLAK => 'Ditolak',
            InstallFailureRequest::STATUS_DIBATALKAN => 'Dibatalkan',
        ];
    }

    private static function canVerify(InstallFailureRequest $record): bool
    {
        $user = auth()->user();

        return $record->status === InstallFailureRequest::STATUS_DIAJUKAN && $user && app(InstallFailureService::class)->canVerify($user, $record);
    }

    private static function canApprove(InstallFailureRequest $record): bool
    {
        $user = auth()->user();

        return $record->status === InstallFailureRequest::STATUS_DIVERIFIKASI && $user && app(InstallFailureService::class)->canApprove($user, $record);
    }

    private static function canReject(InstallFailureRequest $record): bool
    {
        return static::canVerify($record) || static::canApprove($record);
    }

    /** Jalankan satu langkah layanan dan tampilkan hasilnya; aturan yang menolak ditampilkan sebagai pesan, bukan galat. */
    private static function run(callable $step, string $success, string $failure): void
    {
        try {
            $step();

            Notification::make()->title($success)->success()->send();
        } catch (\RuntimeException $e) {
            Notification::make()->title($failure)->body($e->getMessage())->danger()->send();
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Diajukan')->dateTime('d M Y, H:i')->sortable(),
                Tables\Columns\TextColumn::make('part')->label('Bagian')->weight('semibold')->searchable(),
                Tables\Columns\TextColumn::make('cause')->label('Penyebab')
                    ->formatStateUsing(fn (string $state) => InstallFailureRequest::CAUSES[$state] ?? $state),
                Tables\Columns\TextColumn::make('spk.spk_number')->label('SPK')->placeholder('—')->searchable(),
                Tables\Columns\TextColumn::make('requester.name')->label('Pengaju'),
                Tables\Columns\TextColumn::make('responsible.name')->label('Penanggung Jawab')->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->color(fn (string $state) => match ($state) {
                        InstallFailureRequest::STATUS_DIAJUKAN, InstallFailureRequest::STATUS_DIVERIFIKASI => 'warning',
                        InstallFailureRequest::STATUS_DISETUJUI, InstallFailureRequest::STATUS_DIAMBIL => 'success',
                        InstallFailureRequest::STATUS_DITOLAK => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state) => static::statusOptions()[$state] ?? $state),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Status')->options(static::statusOptions()),
            ])
            ->actions([
                Tables\Actions\Action::make('verify')
                    ->label('Verifikasi')
                    ->icon('heroicon-o-check-badge')
                    ->iconButton()
                    ->tooltip('Verifikasi')
                    ->color('info')
                    ->visible(fn (InstallFailureRequest $record) => static::canVerify($record))
                    ->requiresConfirmation()
                    ->modalDescription('Pastikan bagian yang gagal dan foto buktinya sesuai, lalu teruskan ke store manager.')
                    ->action(fn (InstallFailureRequest $record) => static::run(
                        fn () => app(InstallFailureService::class)->verify($record, auth()->user()),
                        'Pengajuan diverifikasi', 'Gagal memverifikasi',
                    )),

                Tables\Actions\Action::make('approve')
                    ->label('Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->iconButton()
                    ->tooltip('Setujui')
                    ->color('success')
                    ->visible(fn (InstallFailureRequest $record) => static::canApprove($record))
                    ->requiresConfirmation()
                    ->modalDescription('Pengajuan disetujui dan direksi diberi tahu. Gudang lalu menyiapkan bahannya.')
                    ->action(fn (InstallFailureRequest $record) => static::run(
                        fn () => app(InstallFailureService::class)->approve($record, auth()->user()),
                        'Pengajuan gagal pasang disetujui', 'Gagal menyetujui',
                    )),

                Tables\Actions\Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->iconButton()
                    ->tooltip('Tolak')
                    ->color('danger')
                    ->visible(fn (InstallFailureRequest $record) => static::canReject($record))
                    ->modalHeading('Tolak pengajuan gagal pasang?')
                    ->form([Forms\Components\Textarea::make('reason')->label('Alasan Penolakan')->required()->rows(2)])
                    ->action(fn (InstallFailureRequest $record, array $data) => static::run(
                        fn () => app(InstallFailureService::class)->reject($record, auth()->user(), (string) $data['reason']),
                        'Pengajuan gagal pasang ditolak', 'Gagal menolak',
                    )),

                Tables\Actions\Action::make('photo')
                    ->label('Foto Bukti')
                    ->icon('heroicon-o-photo')
                    ->iconButton()
                    ->tooltip('Foto Bukti')
                    ->color('gray')
                    ->visible(fn (InstallFailureRequest $record) => filled($record->photo))
                    ->url(fn (InstallFailureRequest $record) => SensitiveFiles::url($record->photo), shouldOpenInNewTab: true),

                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
            ]);
    }

    /** Jumlah pengajuan yang menunggu keputusan akun ini: verifikasi untuk leader, persetujuan untuk store manager. */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if (! $user) {
            return null;
        }

        $count = static::getEloquentQuery()
            ->whereIn('status', [InstallFailureRequest::STATUS_DIAJUKAN, InstallFailureRequest::STATUS_DIVERIFIKASI])
            ->get()
            ->filter(fn (InstallFailureRequest $r) => static::canVerify($r) || static::canApprove($r))
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    protected static ?string $navigationBadgeColor = 'warning';

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInstallFailureRequests::route('/'),
            'view' => Pages\ViewInstallFailureRequest::route('/{record}'),
        ];
    }
}
