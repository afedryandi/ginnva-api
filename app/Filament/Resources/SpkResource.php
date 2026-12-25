<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SpkResource\Pages;
use App\Models\Booking;
use App\Models\Spk;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digitalisasi form kertas "Surat Perintah Kerja" (SPK) -- 2026-09-16,
 * V1 murni dokumen isi + cetak PDF (analog InvoiceResource). Checklist
 * (Uraian Pekerjaan/Extra Services/Perlengkapan Kendaraan) SENGAJA
 * bukan ->relationship() bawaan Filament -- disimpan lewat SpkService
 * (lihat CreateSpk/EditSpk) supaya nomor SPK selalu lewat satu jalur
 * resmi, sama pola dengan InvoiceResource "items".
 */
class SpkResource extends Resource
{
    protected static ?string $model = Spk::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $cluster = \App\Filament\Clusters\BookingCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- band 0-99 "Order & Lead".
    protected static ?string $navigationGroup = 'Order & Lead';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'SPK';

    protected static ?string $modelLabel = 'SPK';

    protected static ?string $pluralModelLabel = 'SPK';

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false) && $user->hasMenuAccess(static::class);
    }

    /**
     * Rombakan alur (Fase 6, keputusan pemilik 2026-11-27): SPK dibuat dan diisi di aplikasi staf; panel untuk melihat dan koreksi darurat akses penuh.
     * Berlaku sejak saklar FEATURE_BOOKING_REQUIRED_FOR_SPK_MEMO menyala (aplikasi baru beredar).
     */
    private static function appOnly(): bool
    {
        return (bool) config('features.booking_required_for_spk_memo');
    }

    public static function canCreate(): bool
    {
        return ! static::appOnly()
            && static::canViewAny()
            && (auth()->user()?->canCreateSpk() ?? false)
            && (auth()->user()?->hasModuleAction(static::class, 'create', true) ?? false);
    }

    /**
     * Data lembar penerimaan tidak bisa diubah dari aplikasi; koreksi hanya lewat panel oleh akun akses penuh (keputusan pemilik 2026-12-05).
     */
    /** Tautan ke data ini: halaman edit kalau boleh mengubah, selain itu halaman lihat (supaya tidak 403). */
    public static function openUrl($record): string
    {
        return static::getUrl(static::canEdit($record) ? 'edit' : 'view', ['record' => $record]);
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny() && (auth()->user()?->isFullAccess() ?? false);
    }

    public static function canDelete($record): bool
    {
        $user = auth()->user();

        return $user?->isFullAccess()
            || ($user?->hasMenuAccess(static::class) && $user->hasModuleAction(static::class, 'delete', false));
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['store', 'booking', 'checklistItems', 'damageMarks']);
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    private static function checklistRepeater(string $category, string $label): Forms\Components\Repeater
    {
        return Forms\Components\Repeater::make("checklist_{$category}")
            ->label($label)
            ->addActionLabel('Tambah Item')
            ->columns(3)
            ->schema([
                // Satu baris ringkas per butir: nama di kiri, sakelar di kanan. Label disembunyikan karena kolomnya sudah jelas dari judul bagian.
                Forms\Components\TextInput::make('label')
                    ->hiddenLabel()
                    ->placeholder('Nama item')
                    ->required()
                    ->columnSpan(2),

                Forms\Components\Toggle::make('is_checked')
                    ->hiddenLabel()
                    ->columnSpan(1),
            ])
            ->default(collect(Spk::DEFAULT_CHECKLIST[$category] ?? [])
                ->map(fn ($item) => ['label' => $item, 'is_checked' => false])
                ->toArray())
            ->reorderable();
    }

    public static function form(Form $form): Form
    {
        // Dua kolom di layar lebar: kiri identitas SPK, pelanggan, dan kendaraan; kanan checklist dan catatan. Tanpa tab, supaya
        // semua isian terlihat dan terisi dalam satu gulir.
        return $form->schema([
            Forms\Components\Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Forms\Components\Group::make()
                        ->columnSpan(['lg' => 2])
                        ->schema([
                            ...static::informationTabSchema(),

                            // Di kolom kiri bersama data kendaraan (sebelumnya selebar layar di bawah dua kolom, merusak tata letak 2:1).
                            Forms\Components\Section::make('Kondisi Kendaraan')
                                ->description('Titik kerusakan ditandai dari aplikasi karyawan.')
                                ->visible(fn (?Spk $record) => $record !== null)
                                ->schema([
                                    Forms\Components\ViewField::make('damage_diagram')
                                        ->label('')
                                        ->view('filament.spk.damage-diagram')
                                        ->viewData(fn (?Spk $record) => ['record' => $record]),

                                    static::damageMarksPlaceholder(),
                                ]),
                        ]),

                    Forms\Components\Group::make()
                        ->columnSpan(['lg' => 1])
                        ->schema([
                            ...static::checklistTabSchema(),

                            Forms\Components\Section::make('Catatan')
                                ->schema([
                                    Forms\Components\Textarea::make('notes')
                                        ->hiddenLabel()
                                        ->placeholder('Catatan tambahan untuk pengerjaan')
                                        ->rows(4),
                                ]),
                        ]),
                ]),
        ]);
    }

    /**
     * Dipecah jadi Tabs (Informasi/Checklist/Catatan) supaya halaman
     * tidak terlalu panjang -- sebelumnya semua section ditumpuk
     * vertikal sekaligus (diminta user 2026-09-16).
     */
    /** Tarik data booking ke form SPK (lihat SpkService::prefillFromBooking). Booking dibatasi ke yang boleh dilihat pengguna. */
    public static function pullFromBooking(Forms\Set $set, Forms\Get $get, mixed $bookingId): void
    {
        if (blank($bookingId)) {
            return;
        }

        $booking = Booking::query()
            ->when(! (auth()->user()?->isFullAccess() ?? false), fn (Builder $q) => $q->where('store_id', auth()->user()?->store_id))
            ->find($bookingId);

        if (! $booking) {
            return;
        }

        foreach (\App\Services\SpkService::prefillFromBooking($booking) as $field => $value) {
            $set($field, $value);
        }

        // Layanan yang dipilih customer di booking langsung tercentang di Uraian Pekerjaan (tetap bisa diubah staf).
        $labels = \App\Services\SpkService::workItemLabels($booking);
        $set('checklist_pekerjaan', collect($get('checklist_pekerjaan') ?? [])
            ->map(fn ($row) => ['label' => $row['label'] ?? '', 'is_checked' => in_array($row['label'] ?? '', $labels, true)])
            ->all());
    }

    private static function informationTabSchema(): array
    {
        return [
            Forms\Components\Section::make('Informasi SPK')
                ->description('Toko, booking asal, dan jam kendaraan masuk dan keluar. Nomor SPK dibuat otomatis.')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('booking_id')
                        ->label('Booking')
                        ->columnSpanFull()
                        // Rombakan alur (Fase 0): bila diwajibkan, SPK baru harus terikat booking. Pelanggan dan kendaraan mengikuti booking.
                        ->required(fn (string $operation) => $operation === 'create' && (bool) config('features.booking_required_for_spk_memo'))
                        // BUG DIPERBAIKI 2026-09-25 (audit SPK): SEBELUMNYA
                        // field ini TIDAK PERNAH dikunci saat edit, beda
                        // dari store_id di atas yang sudah benar. Padahal
                        // endpoint mobile (Api\Staff\SpkController::update())
                        // sudah eksplisit melarang booking_id diubah setelah
                        // SPK dibuat ("1 booking = 1 SPK", invarian bisnis).
                        // Tanpa ini, admin bisa memindahkan SPK yang sudah
                        // dicetak/ditandatangani fisik ke booking lain lewat
                        // Filament — merusak jejak dokumen fisik vs digital.
                        // SPK manual (tanpa booking, 2026-11-17) boleh ditautkan ke booking SEKALI belakangan; yang sudah terikat tetap terkunci.
                        ->disabled(fn (string $operation, ?Spk $record) => $operation === 'edit' && filled($record?->booking_id))
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search, ?Spk $record) => Booking::where('status', 'confirmed')
                            ->when(! (auth()->user()?->isFullAccess() ?? false), fn (Builder $q) => $q->where('store_id', auth()->user()?->store_id))
                            ->where(fn (Builder $q) => $q->where('booking_number', 'like', "%{$search}%")
                                ->orWhere('customer_name', 'like', "%{$search}%"))
                            ->where(fn (Builder $q) => $q->doesntHave('spk')->orWhere('id', $record?->booking_id))
                            ->limit(20)
                            ->get()
                            ->mapWithKeys(fn (Booking $b) => [$b->id => "{$b->booking_number} — {$b->customer_name}"]))
                        ->getOptionLabelUsing(fn ($value) => Booking::find($value)?->booking_number)
                        // Memilih booking menarik data pelanggan, kendaraan, dan catatan ke detail SPK, serta mencentang layanan di Uraian
                        // Pekerjaan. Semuanya hanya isian awal dan tetap bisa diubah manual.
                        // Saat menautkan SPK manual yang sudah ada (edit), isian yang sudah diketik tidak ditimpa.
                        ->afterStateUpdated(fn (Forms\Set $set, Forms\Get $get, $state, string $operation) => $operation === 'create' ? static::pullFromBooking($set, $get, $state) : null)
                        ->suffixAction(
                            Forms\Components\Actions\Action::make('pullFromBooking')
                                ->label('Tarik ulang dari Booking')
                                ->icon('heroicon-o-arrow-path')
                                ->tooltip('Isi ulang data pelanggan dan kendaraan dari booking (menimpa isian saat ini)')
                                ->visible(fn (Forms\Get $get, string $operation) => $operation === 'create' && filled($get('booking_id')))
                                ->requiresConfirmation()
                                ->modalHeading('Tarik ulang dari booking?')
                                ->modalDescription('Data pelanggan, kendaraan, dan catatan akan diganti dengan data dari booking. Perubahan manual pada bagian itu hilang.')
                                ->action(fn (Forms\Set $set, Forms\Get $get) => static::pullFromBooking($set, $get, $get('booking_id'))),
                        )
                        ->live()
                        ->helperText('Pelanggan dan kendaraan mengikuti booking; koreksi di booking. Boleh kosong untuk SPK manual (bisa ditautkan belakangan). Hanya booking "Dikonfirmasi" yang belum punya SPK.'),

                    Forms\Components\Select::make('store_id')
                        ->label('Toko')
                        ->relationship('store', 'name')
                        ->default(fn () => auth()->user()?->store_id)
                        ->disabled(fn () => ! (auth()->user()?->isFullAccess() ?? false))
                        ->dehydrated()
                        ->required(),

                    Forms\Components\Select::make('installers')
                        ->label('Installer')
                        ->relationship('installers', 'name', fn (Builder $query, Forms\Get $get) => $query
                            ->where('store_id', $get('store_id') ?: auth()->user()?->store_id)
                            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['installer', 'installer_leader'])))
                        ->multiple()
                        ->preload()
                        ->visible(fn (Forms\Get $get, ?Spk $record) => blank($get('booking_id')) && blank($record?->booking_id))
                        ->helperText('SPK muncul di akun installer yang dipilih.'),

                    Forms\Components\DateTimePicker::make('checked_in_at')
                        ->label('Jam Masuk')
                        ->seconds(false)
                        ->default(now()),

                    Forms\Components\DateTimePicker::make('checked_out_at')
                        ->label('Jam Keluar')
                        ->seconds(false)
                        ->minDate(fn (Forms\Get $get) => $get('checked_in_at')),
                ]),

            Forms\Components\Section::make('Data Pelanggan')
                ->description('Terisi dari booking, tetap bisa diubah.')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('customer_name')
                        ->label('Nama')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('phone_number')
                        ->label('Telepon')
                        ->maxLength(30),

                    Forms\Components\Textarea::make('address')
                        ->label('Alamat')
                        ->rows(2)
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Data Kendaraan')
                ->description('Identitas dan kondisi awal kendaraan saat masuk.')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Forms\Components\TextInput::make('vehicle_plate')
                        ->label('No. Polisi')
                        ->maxLength(\App\Support\VehicleFormat::MAX_PLATE),

                    Forms\Components\TextInput::make('vehicle_vin')
                        ->label('No. Rangka')
                        ->maxLength(50),

                    // Merek, Model, Varian, dan Tahun: istilah dan batas sama dengan Booking dan Memo (VehicleFormat).
                    Forms\Components\TextInput::make('vehicle_brand')
                        ->label('Merek')
                        ->placeholder('Mis. Toyota')
                        ->maxLength(\App\Support\VehicleFormat::MAX_BRAND),

                    Forms\Components\TextInput::make('vehicle_model')
                        ->label('Model')
                        ->placeholder('Mis. Fortuner')
                        ->maxLength(\App\Support\VehicleFormat::MAX_MODEL),

                    Forms\Components\TextInput::make('vehicle_variant')
                        ->label('Varian')
                        ->placeholder('Mis. VRZ')
                        ->maxLength(\App\Support\VehicleFormat::MAX_VARIANT),

                    Forms\Components\TextInput::make('vehicle_year')
                        ->label('Tahun')
                        ->numeric()
                        ->minValue(\App\Support\VehicleFormat::MIN_YEAR)
                        ->maxValue(\App\Support\VehicleFormat::maxYear()),

                    Forms\Components\Select::make('vehicle_type')
                        ->label('Jenis')
                        ->options(Spk::VEHICLE_TYPE_LABELS)
                        ->native(false),

                    Forms\Components\TextInput::make('vehicle_km')
                        ->label('Kilometer')
                        ->numeric(),

                    Forms\Components\Select::make('fuel_level')
                        ->label('BBM')
                        ->options(Spk::FUEL_LEVEL_LABELS)
                        ->native(false),

                    Forms\Components\TextInput::make('battery_note')
                        ->label('Battery')
                        ->maxLength(100),
                ]),
        ];
    }

    private static function checklistTabSchema(): array
    {
        return [
            Forms\Components\Section::make('Uraian Pekerjaan')
                ->description('Pekerjaan yang dikerjakan. Untuk SPK dari booking, otomatis mengikuti layanan di booking dan tidak bisa diubah di sini.')
                ->schema([
                    static::checklistRepeater('pekerjaan', '')
                        ->disabled(fn (Forms\Get $get, ?Spk $record) => filled($get('booking_id')) || filled($record?->booking_id))
                        ->dehydrated(fn (Forms\Get $get, ?Spk $record) => blank($get('booking_id')) && blank($record?->booking_id)),
                ]),

            Forms\Components\Section::make('Extra Services')
                ->description('Layanan tambahan di luar paket utama.')
                ->collapsed()
                ->schema([static::checklistRepeater('extra_service', '')]),

            Forms\Components\Section::make('Perlengkapan Kendaraan')
                ->description('Barang di dalam kendaraan saat diterima.')
                ->collapsed()
                ->schema([static::checklistRepeater('perlengkapan', '')]),
        ];
    }

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        $entry = \Filament\Infolists\Components\TextEntry::class;
        $checked = fn (string $category) => fn (Spk $record) => $record->checklistItems
            ->where('category', $category)->where('is_checked', true)->pluck('label')->values()->all();

        return $infolist->schema([
            // Dua kolom: kiri pelanggan, kendaraan, kondisi; kanan ringkasan, checklist tercentang, catatan.
            \Filament\Infolists\Components\Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    \Filament\Infolists\Components\Group::make()
                        ->columnSpan(['lg' => 2])
                        ->schema([
                            \Filament\Infolists\Components\Section::make('Pelanggan')
                                ->columns(2)
                                ->schema([
                                    $entry::make('customer_name')->label('Nama')->placeholder('—'),
                                    $entry::make('phone_number')->label('Telepon')->placeholder('—'),
                                    $entry::make('address')->label('Alamat')->placeholder('—')->columnSpanFull(),
                                ]),

                            \Filament\Infolists\Components\Section::make('Kendaraan')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    $entry::make('vehicle_plate')->label('No. Polisi')->placeholder('—'),
                                    $entry::make('vehicle_vin')->label('No. Rangka')->placeholder('—'),
                                    $entry::make('vehicle_brand')->label('Merek')->placeholder('—'),
                                    $entry::make('vehicle_model')->label('Model')->placeholder('—'),
                                    $entry::make('vehicle_variant')->label('Varian')->placeholder('—'),
                                    $entry::make('vehicle_year')->label('Tahun')->placeholder('—'),
                                    $entry::make('vehicle_type')->label('Jenis')->placeholder('—')->formatStateUsing(fn ($state) => Spk::VEHICLE_TYPE_LABELS[$state] ?? $state),
                                    $entry::make('vehicle_km')->label('Kilometer')->placeholder('—')->numeric(),
                                    $entry::make('fuel_level')->label('BBM')->placeholder('—')->formatStateUsing(fn ($state) => Spk::FUEL_LEVEL_LABELS[$state] ?? $state),
                                    $entry::make('battery_note')->label('Battery')->placeholder('—'),
                                ]),

                            \Filament\Infolists\Components\Section::make('Kondisi Kendaraan')
                                ->description('Titik kerusakan ditandai dari aplikasi karyawan.')
                                ->schema([
                                    \Filament\Infolists\Components\ViewEntry::make('damage_diagram')
                                        ->hiddenLabel()
                                        ->view('filament.spk.damage-diagram')
                                        ->viewData(fn (Spk $record) => ['record' => $record]),

                                    $entry::make('damage_list')
                                        ->hiddenLabel()
                                        // Diberi nomor urut supaya dua titik dengan kode yang sama (mis. dua "C") tidak tampak seperti baris ganda.
                                        ->state(fn (Spk $record) => $record->damageMarks
                                            ->values()
                                            ->map(fn ($mark, $i) => ($i + 1) . '. ' . $mark->code . ' — ' . (Spk::DAMAGE_CODE_LABELS[$mark->code] ?? $mark->code) . ($mark->note ? ' — ' . $mark->note : ''))
                                            ->all())
                                        ->listWithLineBreaks()
                                        ->placeholder('Belum ada titik kerusakan ditandai dari aplikasi.'),
                                ]),
                        ]),

                    \Filament\Infolists\Components\Group::make()
                        ->columnSpan(['lg' => 1])
                        ->schema([
                            \Filament\Infolists\Components\Section::make('Ringkasan')
                                ->columns(1)
                                ->schema([
                                    $entry::make('spk_number')->label('No. SPK')->copyable(),
                                    $entry::make('status_kerja')
                                        ->label('Status')
                                        ->badge()
                                        ->state(fn (Spk $record) => $record->checked_out_at ? 'Sudah keluar' : 'Dikerjakan')
                                        ->color(fn (string $state) => $state === 'Sudah keluar' ? 'success' : 'warning'),
                                    $entry::make('store.name')->label('Toko')->placeholder('—'),
                                    $entry::make('booking.booking_number')->label('Booking')->placeholder('SPK manual (tanpa booking)'),
                                    $entry::make('installers.name')->label('Installer')->badge()->color('gray')->placeholder('—')
                                        ->visible(fn (Spk $record) => blank($record->booking_id)),
                                    $entry::make('booking_installers')->label('Installer')->badge()->color('gray')->placeholder('—')
                                        ->state(fn (Spk $record) => $record->booking?->installers->pluck('name')->all())
                                        ->helperText('Mengikuti booking; ubah penugasan di booking.')
                                        ->visible(fn (Spk $record) => filled($record->booking_id)),
                                    $entry::make('checked_in_at')->label('Jam Masuk')->dateTime('d M Y, H:i')->placeholder('—'),
                                    $entry::make('checked_out_at')->label('Jam Keluar')->dateTime('d M Y, H:i')->placeholder('Belum keluar'),
                                ]),

                            \Filament\Infolists\Components\Section::make('Checklist')
                                ->description('Hanya butir yang tercentang.')
                                ->columns(1)
                                ->schema([
                                    $entry::make('c_pekerjaan')->label('Uraian Pekerjaan')->state($checked('pekerjaan'))->badge()->color('success')->placeholder('—'),
                                    $entry::make('c_extra')->label('Extra Services')->state($checked('extra_service'))->badge()->color('info')->placeholder('—'),
                                    $entry::make('c_perlengkapan')->label('Perlengkapan Kendaraan')->state($checked('perlengkapan'))->badge()->color('gray')->placeholder('—'),
                                ]),

                            \Filament\Infolists\Components\Section::make('Memo Barang')
                                ->description('Bahan dan barang yang diambil untuk SPK ini.')
                                ->schema([
                                    \Filament\Infolists\Components\ViewEntry::make('memos_list')
                                        ->hiddenLabel()
                                        ->view('filament.infolists.spk-memos'),
                                ]),

                            \Filament\Infolists\Components\Section::make('Pemakaian Roll')
                                ->description('Gulungan PPF/WF yang dipakai untuk SPK ini. Dicatat lewat menu Produk PPF/WF (Catat Pemakaian).')
                                ->schema([
                                    \Filament\Infolists\Components\ViewEntry::make('roll_usages_list')
                                        ->hiddenLabel()
                                        ->view('filament.infolists.spk-roll-usages'),
                                ]),

                            \Filament\Infolists\Components\Section::make('Catatan')
                                ->schema([
                                    $entry::make('notes')->hiddenLabel()->placeholder('Tidak ada catatan.'),
                                ]),
                        ]),
                ]),
        ]);
    }

    /**
     * Read-only -- titik kerusakan diisi dari mobile app (halaman
     * "Kondisi Kendaraan" tersendiri, lihat SpkController::
     * updateDamageMarks()), Filament belum punya UI diagram interaktif
     * buat menandainya (diminta user 2026-09-16: cukup versi baca-saja
     * dulu di sini, badge + daftar teks sama seperti di PDF).
     */
    private static function damageMarksPlaceholder(): Forms\Components\Placeholder
    {
        return Forms\Components\Placeholder::make('damage_marks_display')
            ->label('')
            ->content(function (?Spk $record) {
                if (! $record || $record->damageMarks->isEmpty()) {
                    return 'Belum ada titik kerusakan ditandai dari aplikasi.';
                }

                return new \Illuminate\Support\HtmlString(
                    '<ul style="margin:0;padding-left:1.1rem;list-style:disc;">' .
                    $record->damageMarks->map(fn ($mark) => sprintf(
                        '<li><strong>%s</strong> — %s (posisi %s%%, %s%%)%s</li>',
                        e($mark->code),
                        e(Spk::DAMAGE_CODE_LABELS[$mark->code] ?? $mark->code),
                        number_format($mark->x_percent, 0),
                        number_format($mark->y_percent, 0),
                        $mark->note ? ' — ' . e($mark->note) : ''
                    ))->implode('') .
                    '</ul>'
                );
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Nomor SPK dan nama pelanggan dalam satu sel (nomor tegas, pelanggan sebagai keterangan) supaya baris mudah dipindai.
                Tables\Columns\TextColumn::make('spk_number')
                    ->label('SPK')
                    ->weight('medium')
                    ->description(fn (Spk $record) => $record->customer_name)
                    ->searchable(['spk_number', 'customer_name', 'phone_number', 'vehicle_plate'])
                    ->sortable()
                    ->copyable(),

                // Plat sebagai identitas kendaraan (monospace, tebal), merek dan model di bawahnya; bukan badge abu-abu yang cuma menghias.
                Tables\Columns\TextColumn::make('vehicle_plate')
                    ->label('Kendaraan')
                    ->fontFamily('mono')
                    ->weight('medium')
                    ->placeholder('—')
                    ->description(fn (Spk $record) => trim(implode(' ', array_filter([$record->vehicle_brand, $record->vehicle_model]))) ?: null),

                Tables\Columns\TextColumn::make('booking.booking_number')
                    ->label('Booking')
                    ->placeholder('Manual')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('store.name')
                    ->label('Toko')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('checked_in_at')
                    ->label('Masuk')
                    ->dateTime('d M Y')
                    ->placeholder('—')
                    ->description(fn (Spk $record) => $record->checked_in_at?->format('H:i') . ($record->checked_out_at ? ' → ' . $record->checked_out_at->format('H:i') : ''))
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Spk $record) => $record->checked_out_at ? 'Selesai' : 'Dikerjakan')
                    ->color(fn (string $state) => $state === 'Selesai' ? 'success' : 'warning')
                    // Jumlah titik kerusakan tampil di bawah status, jadi tabel tidak perlu kolom Kerusakan sendiri (kolomnya tetap ada lewat tombol kolom).
                    ->description(fn (Spk $record) => $record->damageMarks->count() > 0 ? $record->damageMarks->count() . ' titik kerusakan' : null),

                Tables\Columns\TextColumn::make('damage_marks_count')
                    ->label('Kerusakan')
                    ->state(fn (Spk $record) => $record->damageMarks->count())
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn (int $state) => $state > 0 ? "{$state} titik" : 'Belum ada')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('store_id')
                    ->label('Toko')
                    ->searchable()
                    ->preload()
                    ->relationship('store', 'name')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),

                Tables\Filters\Filter::make('checked_in_range')
                    ->label('Tanggal masuk')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari'),
                        Forms\Components\DatePicker::make('until')->label('Sampai'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('checked_in_at', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('checked_in_at', '<=', $d)))
                    ->indicateUsing(function (array $data): array {
                        $out = [];
                        if ($data['from'] ?? null) {
                            $out[] = 'Masuk dari ' . \Illuminate\Support\Carbon::parse($data['from'])->translatedFormat('d M Y');
                        }
                        if ($data['until'] ?? null) {
                            $out[] = 'Masuk sampai ' . \Illuminate\Support\Carbon::parse($data['until'])->translatedFormat('d M Y');
                        }

                        return $out;
                    }),

                // Kotak pilih (Semua / Ada / Belum ada), bukan kotak centang: tingginya sama dengan isian lain di baris filter, jadi baris rapi dan
                // sejajar (kotak centang tanpa label mengambang di atas isian bernama).
                Tables\Filters\TernaryFilter::make('ada_kerusakan')
                    ->label('Titik kerusakan')
                    ->placeholder('Semua')
                    ->trueLabel('Ada titik kerusakan')
                    ->falseLabel('Belum ada titik kerusakan')
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('damageMarks'),
                        false: fn (Builder $query) => $query->whereDoesntHave('damageMarks'),
                        blank: fn (Builder $query) => $query,
                    ),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(3)
            ->defaultSort('created_at', 'desc')
            // Lihat dan Ubah sebagai ikon; cetak dikelompokkan di menu "...", supaya baris tidak penuh tombol.
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),

                Tables\Actions\ActionGroup::make([
                // Alur Booking -> SPK -> Memo: memo dibuat dari SPK, jadi nomor, kendaraan, dan toko terisi dari SPK ini.
                Tables\Actions\Action::make('createMemo')
                    ->label('Buat Memo Barang')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->color('gray')
                    ->visible(fn () => \App\Filament\Resources\MaterialMemoResource::canCreate())
                    ->url(fn (Spk $record) => \App\Filament\Resources\MaterialMemoResource::getUrl('create', ['spk' => $record->id])),

                Tables\Actions\Action::make('print')
                    ->label('Cetak PDF')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->action(function (Spk $record) {
                        $record->loadMissing(['checklistItems', 'damageMarks', 'store', 'booking']);
                        $pdf = Pdf::loadView('pdf.spk', ['spk' => $record, 'isReprint' => false])->setPaper('a4', 'portrait');
                        $filename = str_replace('/', '-', $record->spk_number) . '.pdf';

                        return response()->streamDownload(fn () => print($pdf->output()), $filename);
                    }),

                // Salinan arsip digital SETELAH kendaraan sudah keluar &
                // lembar fisik sudah ditandatangani basah -- tanpa kolom
                // tanda tangan kosong, field "Keluar" tampil apa adanya
                // (bukan dikosongkan seperti lembar asli), lihat
                // pdf.spk::$isReprint (diminta user 2026-09-16).
                Tables\Actions\Action::make('reprint')
                    ->label('Cetak Ulang (Arsip)')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->visible(fn (Spk $record) => $record->checked_out_at !== null)
                    ->action(function (Spk $record) {
                        $record->loadMissing(['checklistItems', 'damageMarks', 'store', 'booking']);
                        $pdf = Pdf::loadView('pdf.spk', ['spk' => $record, 'isReprint' => true])->setPaper('a4', 'portrait');
                        $filename = str_replace('/', '-', $record->spk_number) . '-arsip.pdf';

                        return response()->streamDownload(fn () => print($pdf->output()), $filename);
                    }),
                ]),
            ]);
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
            'index' => Pages\ListSpks::route('/'),
            'create' => Pages\CreateSpk::route('/create'),
            'view' => Pages\ViewSpk::route('/{record}'),
            'edit' => Pages\EditSpk::route('/{record}/edit'),
        ];
    }
}
