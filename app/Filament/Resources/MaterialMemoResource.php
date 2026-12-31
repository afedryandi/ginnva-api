<?php

namespace App\Filament\Resources;

use App\Exports\MaterialMemoItemExport;
use App\Filament\Resources\MaterialMemoResource\Pages;
use App\Filament\Resources\MaterialMemoResource\RelationManagers\ItemsRelationManager;
use App\Models\MaterialMemo;
use App\Models\Store;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Facades\Excel;

class MaterialMemoResource extends Resource
{
    protected static ?string $model = MaterialMemo::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $cluster = \App\Filament\Clusters\InventarisCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Permintaan & Memo".
    protected static ?string $navigationGroup = 'Permintaan & Memo';

    protected static ?string $navigationLabel = 'Memo Pengambilan/Pengembalian';

    protected static ?string $modelLabel = 'Memo Pengambilan/Pengembalian';

    protected static ?string $pluralModelLabel = 'Memo Pengambilan/Pengembalian';

    protected static ?int $navigationSort = 80;

    /**
     * Memo mengubah stok (bahan, barang habis pakai, dan panjang gulungan film), jadi tidak terbuka lewat akses bawaan akun baru
     * (menu_access kosong): hanya akses penuh atau staf yang menunya dicentang eksplisit (audit Memo, 2026-11-02). Membuat memo
     * butuh izin Tambah; mengubah memo dan mencatat/mengoreksi/mengembalikan/menghapus barangnya butuh izin Ubah.
     */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasExplicitMenuAccess(static::class) ?? false;
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    /**
     * SEBELUMNYA tidak ada override sama sekali di sini dan tidak ada
     * MaterialMemoPolicy terdaftar — canCreate()/canEdit() bawaan
     * Resource selalu FALSE untuk siapa pun tanpa policy (default-deny
     * Laravel). Sama bug class dengan Resource lain di modul Inventaris
     * (audit-audit sebelumnya). Akibatnya CreateAction & EditAction
     * (tombol "New"/"Edit") tidak pernah muncul, DAN halaman Edit 403
     * kalau diakses langsung — termasuk tombol "Hapus" custom di
     * EditMaterialMemo (yang membalik stok dulu via
     * MaterialMemoStockService sebelum benar-benar menghapus) jadi ikut
     * tidak terjangkau sama sekali walau tombolnya sendiri tidak
     * memakai DeleteAction bawaan Filament (tidak kena canDelete()).
     * Dibiarkan seluas canViewAny() — tidak ada ->visible() tambahan
     * apa pun di kode aslinya untuk Create/Edit/Hapus resource ini.
     */
    public static function canCreate(): bool
    {
        // Rombakan alur (Fase 6): memo dibuat di aplikasi staf (dari SPK); panel untuk melihat dan koreksi darurat akses penuh.
        if (config('features.booking_required_for_spk_memo')) {
            return false;
        }

        return static::canViewAny() && auth()->user()->hasModuleAction(static::class, 'create', false);
    }

    // Memo terkunci begitu booking-nya Selesai (lihat MaterialMemo::isLocked()): Ubah, tambah/ubah/hapus barang, dan catat pengembalian tidak
    // tersedia sampai akses penuh membuka kunci (tombol Buka Kunci di halaman Lihat). Semua aksi barang membaca canEdit() ini.
    /** Tautan ke data ini: halaman edit kalau boleh mengubah, selain itu halaman lihat (supaya tidak 403). */
    public static function openUrl($record): string
    {
        return static::getUrl(static::canEdit($record) ? 'edit' : 'view', ['record' => $record]);
    }

    public static function canEdit($record): bool
    {
        if (config('features.booking_required_for_spk_memo') && ! (auth()->user()?->isFullAccess() ?? false)) {
            return false;
        }

        // Memo pengajuan: info memo tidak diubah lewat form Ubah (hanya akses penuh, dan hanya saat tidak terkunci); barangnya dicatat
        // gudang lewat canHandoverEdit() setelah disetujui.
        if ($record instanceof MaterialMemo && $record->isRequestFlow()) {
            return (auth()->user()?->isFullAccess() ?? false) && ! $record->isLocked();
        }

        return static::canViewAny()
            && auth()->user()->hasModuleAction(static::class, 'update', false)
            && ! ($record instanceof MaterialMemo && $record->isLocked());
    }

    /** Mencatat/mengubah/menghapus barang: memo langsung ikut canEdit(); memo pengajuan hanya gudang saat memo sudah disetujui dan belum selesai diserahkan. */
    public static function canHandoverEdit($record): bool
    {
        if (! ($record instanceof MaterialMemo && $record->isRequestFlow())) {
            return static::canEdit($record);
        }

        $user = auth()->user();

        return $user !== null
            && $record->request_status === MaterialMemo::REQ_APPROVED
            && app(\App\Services\MaterialMemoRequestService::class)->canHandOver($user, $record);
    }

    /** Mencatat pengembalian bahan: memo pengajuan boleh sesudah disetujui, juga setelah terkunci penyerahan (hanya kunci booking yang menahan). */
    public static function canRecordReturn($record): bool
    {
        if (! ($record instanceof MaterialMemo && $record->isRequestFlow())) {
            return static::canEdit($record);
        }

        return static::canViewAny()
            && auth()->user()->hasModuleAction(static::class, 'update', false)
            && in_array($record->request_status, [MaterialMemo::REQ_APPROVED, MaterialMemo::REQ_FULFILLED], true)
            && ! $record->isBookingLocked();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('booking:id,status');
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        $isSuperAdmin = auth()->user()?->isFullAccess();

        return $form->schema([
            Forms\Components\Section::make('Info Memo')->schema([
                Forms\Components\Select::make('store_id')
                    ->label('Toko / Workshop')
                    ->options(fn () => Store::where('is_active', true)->pluck('name', 'id'))
                    ->searchable()
                    ->required()
                    ->default(fn () => $isSuperAdmin ? null : auth()->user()?->store_id)
                    ->disabled(fn (?MaterialMemo $record) => ! $isSuperAdmin || ($record !== null && $record->items()->exists()))
                    ->helperText(fn (?MaterialMemo $record) => $record !== null && $record->items()->exists()
                        ? 'Toko terkunci karena memo ini sudah punya barang: pergerakan stoknya sudah bertanda toko ini.'
                        : null)
                    ->dehydrated(),
                // Opsional (diminta 2026-09-09) -- supaya Detail Penjualan/
                // View Booking bisa menampilkan inventori yang benar-benar
                // terpakai untuk 1 transaksi (produk+seri roll, bahan
                // baku, barang habis pakai). UNIQUE per booking (1
                // booking = 1 memo) -- kalau booking yang dipilih sudah
                // punya memo lain, error di-tampilkan lewat validationMessages.
                Forms\Components\Select::make('booking_id')
                    ->visible(fn () => (bool) config('features.memo_booking_link'))
                    ->label('Booking Terkait (opsional)')
                    ->relationship('booking', 'booking_number', function ($query) {
                        $user = auth()->user();
                        if ($user && ! $user->isFullAccess()) {
                            $query->where('store_id', $user->store_id);
                        }
                    })
                    ->getOptionLabelFromRecordUsing(fn (\App\Models\Booking $record) => "{$record->booking_number} — {$record->customer_name}")
                    ->searchable(['booking_number', 'customer_name'])
                    ->preload()
                    ->unique(ignoreRecord: true)
                    ->validationMessages([
                        'unique' => 'Booking ini sudah tertaut ke Memo Barang lain.',
                    ])
                    ->helperText(fn (?MaterialMemo $record) => 'Hubungkan ke booking supaya bahan/produk yang dipakai muncul di Detail Penjualan booking itu.'
                        . ($record !== null && $record->items()->exists()
                            ? ' Perhatian: mengganti booking memindahkan seluruh biaya bahan di memo ini ke booking yang baru (perubahannya tercatat di riwayat).'
                            : '')),
                // Istilah dan batas yang sama dengan Booking dan SPK (VehicleFormat): Merek, Model, Varian, Tahun, Plat Nomor.
                Forms\Components\Grid::make(3)->schema([
                    Forms\Components\TextInput::make('vehicle_brand')->label('Merek')->placeholder('Mis. Toyota')->maxLength(\App\Support\VehicleFormat::MAX_BRAND),
                    Forms\Components\TextInput::make('vehicle_model')->label('Model')->placeholder('Mis. Avanza')->maxLength(\App\Support\VehicleFormat::MAX_MODEL),
                    Forms\Components\TextInput::make('vehicle_variant')->label('Varian')->placeholder('Mis. 1.5 G')->maxLength(\App\Support\VehicleFormat::MAX_VARIANT),
                    Forms\Components\TextInput::make('vehicle_year')->label('Tahun')->placeholder('Mis. 2022')->numeric()
                        ->minValue(\App\Support\VehicleFormat::MIN_YEAR)->maxValue(\App\Support\VehicleFormat::maxYear()),
                    Forms\Components\TextInput::make('vehicle_plate')->label('Plat Nomor')->placeholder('Mis. B 1234 XYZ')->maxLength(\App\Support\VehicleFormat::MAX_PLATE)
                        ->dehydrateStateUsing(fn (?string $state) => MaterialMemo::normalizePlate($state)),
                ]),
                // Memo dibuat dari SPK (alur Booking -> SPK -> Memo): pilih SPK untuk menautkan (cari nomor atau nama pelanggan), atau ketik
                // nomor SPK bebas di bawahnya untuk memo tanpa SPK terdaftar. Memilih SPK mengisi nomor, kendaraan, dan toko.
                Forms\Components\Select::make('spk_id')
                    ->label('SPK Terkait (opsional)')
                    ->relationship('spk', 'spk_number', function ($query) {
                        $user = auth()->user();
                        if ($user && ! $user->isFullAccess()) {
                            $query->where('store_id', $user->store_id);
                        }
                    })
                    ->getOptionLabelFromRecordUsing(fn (\App\Models\Spk $record) => "{$record->spk_number} — {$record->customer_name}")
                    ->searchable(['spk_number', 'customer_name', 'vehicle_plate'])
                    ->preload()
                    ->live()
                    ->afterStateUpdated(function (Forms\Set $set, $state) use ($isSuperAdmin) {
                        $spk = filled($state) ? \App\Models\Spk::withoutGlobalScopes()->find($state) : null;

                        if (! $spk) {
                            return;
                        }

                        $set('spk_number', $spk->spk_number);
                        if (filled($spk->vehicle_plate)) {
                            $set('vehicle_plate', $spk->vehicle_plate);
                        }
                        foreach (['vehicle_brand', 'vehicle_model', 'vehicle_variant', 'vehicle_year'] as $field) {
                            if (filled($spk->{$field})) {
                                $set($field, $spk->{$field});
                            }
                        }
                        if ($isSuperAdmin && $spk->store_id) {
                            $set('store_id', $spk->store_id);
                        }
                    })
                    ->helperText('Pilih SPK supaya memo tertaut ke SPK dan booking-nya. Tidak ada di daftar? Ketik nomor SPK di bawah.'),
                Forms\Components\TextInput::make('spk_number')
                    ->label('SPK No (ketik bebas, opsional)')
                    ->maxLength(100),
                Forms\Components\Textarea::make('request_note')
                    ->label('Keperluan Pengambilan')
                    ->placeholder('Mis. PPF full body, atau tambahan cairan')
                    ->rows(2)
                    ->maxLength(500)
                    ->visible(fn (?MaterialMemo $record) => $record === null && ! $isSuperAdmin)
                    ->helperText(fn () => auth()->user()?->canRequestMemo()
                        ? 'Memo diajukan ke store manager. Gudang menyerahkan barang sesuai daftar di bawah.'
                        : 'Memo diajukan ke store manager. Barang dan jumlahnya dicatat gudang setelah disetujui.'),
                // Alur admin (2026-12-17): teknisi yang mengambil dan daftar barangnya diisi admin saat mengajukan.
                Forms\Components\Select::make('taken_by_user_id')
                    ->label('Installer Pengambil')
                    // Dicari lewat nama (maksimal 20 hasil), bukan memuat seluruh karyawan.
                    ->getSearchResultsUsing(fn (string $search) => \App\Models\User::query()->where('is_active', true)
                        ->when(! auth()->user()?->isFullAccess(), fn ($q) => $q->where('store_id', auth()->user()?->store_id))
                        ->role(['installer', 'installer_leader'])
                        ->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%')
                        ->orderBy('name')->limit(20)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => \App\Models\User::find($value)?->name)
                    ->searchable()
                    ->required(fn (?MaterialMemo $record) => $record === null)
                    ->disabled(fn (?MaterialMemo $record) => $record !== null)
                    ->dehydrated(fn (?MaterialMemo $record) => $record === null)
                    ->visible(fn (?MaterialMemo $record) => $record === null ? (bool) auth()->user()?->canRequestMemo() : filled($record->taken_by_user_id))
                    ->helperText('Karyawan yang meminta dan mengambil barang.'),
                Forms\Components\Repeater::make('lines')
                    ->label('Barang yang Diminta')
                    ->schema([
                        Forms\Components\Select::make('item_type')
                            ->label('Jenis')
                            ->options(fn () => collect(['raw_material' => 'Bahan Baku', 'consumable_item' => 'Barang Habis Pakai'])
                                ->only(\App\Support\HiddenInventoryTypes::allowed(['raw_material', 'consumable_item']))->all())
                            ->default('raw_material')
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('item_id', null)),
                        Forms\Components\Select::make('item_id')
                            ->label('Barang')
                            ->options(fn (Forms\Get $get) => match ($get('item_type')) {
                                'raw_material' => \App\Models\RawMaterial::query()->active()->orderBy('name')->get()->mapWithKeys(fn ($m) => [$m->id => "{$m->name} ({$m->unit})"])->all(),
                                'consumable_item' => \App\Models\ConsumableItem::query()->active()->orderBy('name')->get()->mapWithKeys(fn ($m) => [$m->id => "{$m->name} ({$m->unit})"])->all(),
                                default => [],
                            })
                            ->getOptionLabelUsing(fn ($value, Forms\Get $get) => match ($get('item_type')) {
                                'raw_material' => \App\Models\RawMaterial::find($value)?->name,
                                'consumable_item' => \App\Models\ConsumableItem::find($value)?->name,
                                default => null,
                            })
                            ->searchable()
                            ->live()
                            ->required(),
                        \App\Filament\Support\OpenPackHint::choice('item_id', fn (Forms\Get $get) => $get('../../store_id') ?: auth()->user()?->store_id),
                        Forms\Components\TextInput::make('qty')->label('Jumlah')->numeric()->minValue(0.001)->required()->live(onBlur: true)
                            ->visible(fn (Forms\Get $get) => ! ($get('use_opened') && \App\Filament\Support\OpenPackHint::available($get('item_id'), $get('../../store_id') ?: auth()->user()?->store_id)))
                           ->helperText(function (\Filament\Forms\Get $get) {
                            $m = $get('item_type') === 'raw_material' && filled($get('item_id')) ? \App\Models\RawMaterial::find($get('item_id')) : null;

                            return $m?->amountHelp($get('qty'));
                        }),
                        Forms\Components\TextInput::make('note')->label('Catatan')->maxLength(255),
                    ])
                    ->columns(4)
                    ->minItems(1)
                    ->maxItems(50)
                    ->addActionLabel('Tambah Barang')
                    ->required(fn (?MaterialMemo $record) => $record === null)
                    ->disabled(fn (?MaterialMemo $record) => $record !== null)
                    ->dehydrated(fn (?MaterialMemo $record) => $record === null)
                    ->visible(fn (?MaterialMemo $record) => $record === null ? (bool) auth()->user()?->canRequestMemo() : $record->usesRequestLines())
                    ->helperText('Stok baru berkurang saat gudang menekan Serahkan. Gudang tidak mengubah isi daftar ini.')
                    ->columnSpanFull(),
                Forms\Components\Textarea::make('notes')
                    ->label('Catatan')
                    ->rows(2)
                    ->maxLength(500)
                    ->columnSpanFull(),
            ])->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Jumlah baris bahan/barang habis pakai yang belum dicatat pengembaliannya, satu subquery untuk seluruh halaman.
            ->modifyQueryUsing(fn ($query) => $query->withCount(['items as unreturned_count' => fn ($items) => $items
                ->where('is_non_stock', false)
                ->whereIn('item_type', ['raw_material', 'consumable_item'])
                ->whereNull('qty_returned')]))
            ->columns([
                Tables\Columns\TextColumn::make('memo_number')
                    ->label('No Memo')
                    ->searchable()
                    ->weight('semibold'),
                // Status pengajuan (memo langsung tidak punya status, kolom kosong).
                Tables\Columns\TextColumn::make('request_status')
                    ->label('Pengajuan')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => MaterialMemo::REQUEST_STATUS_LABELS[$state] ?? $state)
                    ->color(fn (?string $state) => match ($state) {
                        MaterialMemo::REQ_PENDING => 'warning',
                        MaterialMemo::REQ_APPROVED => 'info',
                        MaterialMemo::REQ_FULFILLED => 'success',
                        MaterialMemo::REQ_REJECTED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('store.name')
                    ->label('Toko')
                    ->searchable(),
                // Ikon gembok: memo terkunci karena booking-nya Selesai (MaterialMemo::isLocked()).
                Tables\Columns\IconColumn::make('lock')
                    ->label('')
                    ->state(fn (MaterialMemo $record) => $record->isLocked() ? 'locked' : null)
                    ->icon(fn (?string $state) => $state ? 'heroicon-o-lock-closed' : null)
                    ->color('gray')
                    ->tooltip(fn (MaterialMemo $record) => $record->isLocked() ? 'Terkunci: booking sudah selesai' : null),
                Tables\Columns\TextColumn::make('booking.booking_number')
                    ->visible(fn () => (bool) config('features.memo_booking_link'))
                    ->label('Booking')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('vehicle_info')
                    ->label('Kendaraan')
                    ->searchable()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('spk_number')
                    ->label('SPK No')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('items_count')
                    ->label('Jumlah Barang')
                    ->counts('items')
                    ->badge(),
                Tables\Columns\TextColumn::make('unreturned_count')
                    ->label('Masih Digunakan')
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'warning' : 'gray')
                    ->formatStateUsing(fn (int $state) => $state > 0 ? "{$state} baris" : '—')
                    ->tooltip(config('features.consumables') ? 'Baris bahan/barang habis pakai yang stoknya sudah keluar tapi pengembaliannya belum dicatat (isi 0 kalau habis terpakai).' : 'Baris bahan yang stoknya sudah keluar tapi pengembaliannya belum dicatat (isi 0 kalau habis terpakai).'),
                Tables\Columns\TextColumn::make('creator.name')
                    ->label('Dibuat Oleh')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->filters([
                // Gap ditutup 2026-09-30 (audit Memo Pengambilan/Pengembalian) -- SEBELUMNYA
                // filter ini selalu tampil ke semua user, padahal getEloquentQuery() sudah
                // membatasi non-full-access ke 1 toko duluan -- staff toko bisa pilih toko lain
                // di sini tapi hasilnya tidak pernah berubah (membingungkan, bukan bug keamanan).
                Tables\Filters\Filter::make('unreturned')
                    ->label('Ada Barang Belum Dikembalikan')
                    ->query(fn (Builder $query) => $query->hasUnreturned()),

                Tables\Filters\TernaryFilter::make('has_booking')
                    ->visible(fn () => (bool) config('features.memo_booking_link'))
                    ->label('Tertaut Booking')
                    ->placeholder('Semua')
                    ->trueLabel('Sudah tertaut')
                    ->falseLabel('Belum tertaut')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('booking_id'),
                        false: fn (Builder $query) => $query->whereNull('booking_id'),
                        blank: fn (Builder $query) => $query,
                    ),

                Tables\Filters\Filter::make('created_between')
                    ->label('Tanggal Dibuat')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari Tanggal'),
                        Forms\Components\DatePicker::make('until')->label('Sampai Tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date))),

                Tables\Filters\SelectFilter::make('store_id')
                    ->label('Toko')
                    ->options(fn () => Store::pluck('name', 'id'))
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                // 1 baris = 1 barang di 1 memo (bukan 1 baris = 1 memo) —
                // supaya bisa langsung dipakai buat laporan pemakaian bahan,
                // bukan cuma daftar memo tanpa rincian isinya.
                Tables\Actions\Action::make('export')
                    ->label('Export Excel')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->action(function () {
                        $user = auth()->user();
                        $storeId = $user->isFullAccess() ? null : $user->store_id;

                        // Log ekspor (audit 2026-09-30), konsisten dengan laporan lain.
                        try {
                            activity('report_export')
                                ->causedBy($user)
                                ->withProperties(['report' => 'material_memo', 'format' => 'xlsx', 'store_id' => $storeId])
                                ->log('Export Memo Pengambilan/Pengembalian (xlsx)');
                        } catch (\Throwable $e) {
                            report($e);
                        }

                        return Excel::download(
                            new MaterialMemoItemExport($storeId),
                            'memo-pengambilan-pengembalian-' . now()->format('Ymd') . '.xlsx'
                        );
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMaterialMemos::route('/'),
            'create' => Pages\CreateMaterialMemo::route('/create'),
            'view' => Pages\ViewMaterialMemo::route('/{record}'),
            'edit' => Pages\EditMaterialMemo::route('/{record}/edit'),
        ];
    }
}
