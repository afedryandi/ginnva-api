<?php

namespace App\Filament\Resources;

use App\Exports\InventoryItemImportTemplateExport;
use App\Filament\Resources\InventoryItemResource\Pages;
use App\Filament\Resources\InventoryItemResource\RelationManagers\MovementsRelationManager;
use App\Filament\Resources\InventoryItemResource\RelationManagers\ScrollCodeUsagesRelationManager;
use App\Models\FilmProduct;
use App\Models\InventoryItem;
use App\Models\ScrollCode;
use App\Services\QrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class InventoryItemResource extends Resource
{
    protected static ?string $model = InventoryItem::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $cluster = \App\Filament\Clusters\InventarisCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Master Data Stok", sejajar grup "Riwayat"/
    // "Kelola Stok" yang sudah ada.
    protected static ?string $navigationGroup = 'Master Data Stok';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Produk PPF/WF';

    protected static ?string $modelLabel = 'Produk PPF/WF';

    protected static ?string $pluralModelLabel = 'Produk PPF/WF';

    /**
     * Produk PPF/WF menentukan stok dan pergerakan gulungan film, jadi tidak terbuka lewat akses bawaan akun baru (menu_access kosong):
     * hanya akses penuh atau staf yang menunya dicentang eksplisit. Membuat dan mengubah (termasuk Catat Pemakaian dan Tandai Habis)
     * masing-masing butuh izin aksi eksplisit (audit Produk PPF/WF, 2026-11-02).
     */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasExplicitMenuAccess(static::class) ?? false;
    }

    /**
     * SEBELUMNYA tidak ada override sama sekali di sini dan tidak ada
     * InventoryItemPolicy terdaftar — canCreate()/canEdit()/canDelete()/
     * canDeleteAny() bawaan Resource selalu FALSE untuk siapa pun tanpa
     * policy (default-deny Laravel). Akibatnya tombol "New", "Edit", DAN
     * "Hapus" (single maupun bulk) tidak pernah muncul — admin sama
     * sekali tidak bisa kelola Produk PPF/WF lewat Filament. Sama bug
     * class yang berulang di banyak audit sebelumnya.
     *
     * canCreate()/canEdit() dibiarkan seluas canViewAny() — EditAction di
     * table() sebelumnya memang tidak punya ->visible() tambahan apa pun,
     * beda dari DeleteAction/DeleteBulkAction yang SUDAH eksplisit
     * ->visible(isFullAccess()) di kedua halaman (lihat EditInventoryItem
     * & bulkActions() di table()) — canDelete()/canDeleteAny() dibatasi
     * isFullAccess() supaya konsisten dengan guard yang sudah ada itu.
     */
    public static function canCreate(): bool
    {
        return static::canViewAny() && (auth()->user()?->hasModuleAction(static::class, 'create', false) ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny() && (auth()->user()?->hasModuleAction(static::class, 'update', false) ?? false);
    }

    /**
     * hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
     * default FALSE (tetap ketat spt sebelumnya, isFullAccess()-only).
     */
    public static function canDelete($record): bool
    {
        return static::canDeleteAny();
    }

    public static function canDeleteAny(): bool
    {
        $user = auth()->user();

        return ($user?->isFullAccess() ?? false)
            || (static::canViewAny() && $user->hasModuleAction(static::class, 'delete', false));
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        // Eager-load scrollCode — dipakai kolom "Kode Gulungan" DAN
        // visibility tombol "Tandai Habis", hindari N+1 per baris.
        return parent::getEloquentQuery()->with(['scrollCode.store', 'stockBatch:id,batch_number']);
    }

    /**
     * Barang (kardus fisik) sendiri memang company-wide (gudang pusat,
     * belum tentu teralokasi ke toko manapun) — TIDAK di-scope per toko
     * di getEloquentQuery(), beda dari ScrollCodeResource. Tapi begitu
     * kode gulungan terkaitnya SUDAH dialokasi/dipakai oleh 1 toko
     * (scroll_code.store_id terisi), staff toko LAIN tidak boleh
     * mencatat pemakaian/menandai habis kode itu lewat menu ini — dulu
     * tidak ada pengecekan ini sama sekali, staff toko A bisa beraksi
     * terhadap kode gulungan toko B lewat menu Produk PPF/WF.
     */
    /** "Belum dialokasikan" / "Dialokasikan ke Toko A" / "Terpakai", untuk label pilihan gulungan. */
    private static function rollStatusLabel(ScrollCode $roll): string
    {
        return match ($roll->status) {
            'used' => 'Terpakai',
            'allocated' => 'Dialokasikan' . ($roll->store?->name ? " ke {$roll->store->name}" : ''),
            default => 'Belum dialokasikan',
        };
    }

    private static function canActOnScrollCode(?ScrollCode $scrollCode): bool
    {
        if (! $scrollCode || $scrollCode->store_id === null) {
            return true;
        }

        $user = auth()->user();

        return ($user?->isFullAccess() ?? false) || $scrollCode->store_id === $user?->store_id;
    }

    /**
     * Catat Keluar/Masuk dari panel. Jalurnya sama dengan StaffInventoryController::storeMovement(): gulungan yang sudah dialokasikan ke satu
     * toko hanya boleh digerakkan staf toko itu atau akses penuh, dan toko tujuan keluar milik akses penuh dipilih manual.
     */
    public static function applyMovement(InventoryItem $record, string $type, array $data): void
    {
        $user = auth()->user();

        if (! static::canActOnScrollCode($record->scrollCode)) {
            Notification::make()->title('Tidak bisa mencatat')->body('Kode gulungan ini teralokasi ke toko lain.')->danger()->send();

            return;
        }

        $storeId = ($user?->isFullAccess() ?? false) ? ($data['store_id'] ?? null) : $user?->store_id;

        if ($type === 'out' && ($user?->isFullAccess() ?? false) && blank($storeId)) {
            Notification::make()->title('Pilih toko tujuan dulu.')->danger()->send();

            return;
        }

        try {
            $record->recordMovement($type, $user?->id, $data['note'] ?? null, $storeId ? (int) $storeId : null, $user?->store_id);
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title('Tidak bisa mencatat')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title($type === 'out' ? 'Barang keluar dicatat' : 'Barang masuk dicatat')
            ->success()
            ->send();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Detail Produk')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nama Produk')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\Select::make('category')
                        ->label('Kategori')
                        ->options([
                            'PPF' => 'PPF',
                            'Window Film' => 'Window Film',
                        ])
                        // Select tidak otomatis menolak nilai di luar pilihan -- request yang diubah tangan bisa menyimpan
                        // kategori liar yang tidak muncul di filter.
                        ->in(['PPF', 'Window Film'])
                        ->required(),

                    Forms\Components\DatePicker::make('received_date')
                        ->label('Tanggal Masuk')
                        ->native(false)
                        ->displayFormat('d M Y')
                        ->default(now())
                        ->maxDate(now())
                        ->required()
                        ->helperText(fn (?InventoryItem $record) => $record !== null && $record->received_date === null
                            ? 'Data lama belum punya tanggal ini — isi tanggal perkiraan (boleh hari ini kalau tidak tahu pastinya).'
                            : null),

                    Forms\Components\TextInput::make('code')
                        ->label('Kode / QR')
                        ->disabled()
                        ->dehydrated(false)
                        ->visible(fn (?InventoryItem $record) => $record !== null)
                        ->helperText('Kode ini otomatis dibuat sistem dan tidak bisa diubah — tempel QR-nya ke kardus fisik.'),

                    Forms\Components\Select::make('scroll_code_id')
                        ->label('Kode Gulungan')
                        ->searchable()
                        ->preload()
                        // Hanya gulungan yang sejalan dengan status barang: barang baru/Ada Stok -> belum dialokasikan; barang Sudah Keluar
                        // -> sudah dialokasikan ke toko. Yang sudah Terpakai tidak ditawarkan. Gulungan yang sedang dikaitkan tetap muncul.
                        ->getSearchResultsUsing(fn (string $search, ?InventoryItem $record) => ScrollCode::query()
                            ->where('code', 'like', "%{$search}%")
                            ->where(fn ($q) => $q->where(fn ($free) => $free->doesntHave('inventoryItem')
                                ->where('status', $record?->status === 'out' ? 'allocated' : 'unallocated'))
                                ->when($record?->scroll_code_id, fn ($q) => $q->orWhere('id', $record->scroll_code_id)))
                            ->with(['filmProduct', 'store:id,name'])
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn (ScrollCode $sc) => [$sc->id => $sc->code . ' — ' . ($sc->filmProduct?->name ?? '—') . ' · ' . static::rollStatusLabel($sc)]))
                        ->getOptionLabelUsing(function ($value) {
                            $scrollCode = ScrollCode::with(['filmProduct', 'store:id,name'])->find($value);

                            return $scrollCode ? $scrollCode->code . ' — ' . ($scrollCode->filmProduct?->name ?? '—') . ' · ' . static::rollStatusLabel($scrollCode) : null;
                        })
                        // Kalau kodenya belum pernah didaftarkan (mis. belum
                        // sempat diimpor lewat menu Kode Gulungan), bisa
                        // langsung dibuat dari sini juga — supaya staff
                        // cukup isi 1 form saja, tidak perlu bolak-balik ke
                        // menu Kode Gulungan dulu baru balik ke sini.
                        ->createOptionForm([
                            Forms\Components\Select::make('film_product_id')
                                ->label('Produk Film')
                                ->options(fn () => FilmProduct::whereNotIn('product_type', ['detailing', 'premium_wash'])->pluck('name', 'id'))
                                ->required()
                                ->searchable()
                                // Isi otomatis Total Panjang begitu produk
                                // dipilih — standar PPF 15m, Window Film
                                // 30m, tetap bisa diedit manual.
                                ->live()
                                ->afterStateUpdated(function ($state, Forms\Set $set) {
                                    $product = $state ? FilmProduct::find($state) : null;
                                    if ($product) {
                                        $set('total_length_meters', $product->product_type === 'ppf' ? 15 : 30);
                                    }
                                }),

                            Forms\Components\TextInput::make('code')
                                ->label('Kode Gulungan')
                                ->required()
                                ->unique(table: 'scroll_codes', column: 'code')
                                ->helperText('Kode fisik yang tercetak di gulungan.'),

                            Forms\Components\TextInput::make('total_length_meters')
                                ->label('Total Panjang (meter)')
                                ->helperText('Terisi otomatis dari produk (PPF 15 m, Window Film 30 m). Ubah manual kalau gulungan ini berbeda.')
                                ->numeric()
                                ->required()
                                ->minValue(0.01),
                        ])
                        ->createOptionUsing(fn (array $data) => ScrollCode::create([
                            'code' => $data['code'],
                            'film_product_id' => $data['film_product_id'],
                            'total_length_meters' => $data['total_length_meters'] ?? null,
                            'remaining_length_meters' => $data['total_length_meters'] ?? null,
                            'status' => 'unallocated',
                        ])->id)
                        ->helperText('Cari kode yang sudah ada, atau buat baru langsung dari sini kalau belum terdaftar.'),

                    // Batch Penerimaan (2026-11-23): nomor batch dibuat otomatis saat barang ditambahkan; pemasok dan faktur opsional.
                    Forms\Components\Select::make('batch_supplier_id')
                        ->label('Pemasok (opsional)')
                        ->options(fn () => \App\Models\Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->visibleOn('create'),

                    Forms\Components\TextInput::make('batch_invoice_number')
                        ->label('No. Faktur/Surat Jalan (opsional)')
                        ->maxLength(80)
                        ->visibleOn('create'),

                    Forms\Components\Textarea::make('notes')
                        ->label('Catatan')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')
                    ->label('Kode')
                    ->badge()
                    ->color('gray')
                    ->copyable()
                    ->copyMessage('Kode disalin')
                    ->searchable(),

                Tables\Columns\TextColumn::make('stockBatch.batch_number')
                    ->label('Batch')
                    ->placeholder('—')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Nama Produk')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('category')
                    ->label('Kategori')
                    ->placeholder('—')
                    ->searchable(),

                Tables\Columns\TextColumn::make('scrollCode.code')
                    ->label('Kode Gulungan')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable()
                    // Klik langsung ke halaman detail Kode Gulungan (tab
                    // Riwayat Pemakaian dst) — sebelumnya cuma teks, staff
                    // harus cari manual sendiri di menu Kode Gulungan.
                    // Tautan hanya bagi yang boleh membuka halaman Kode Gulungan (tanpa itu berujung 403).
                    ->url(fn (InventoryItem $record) => $record->scroll_code_id && ScrollCodeResource::canViewAny()
                        ? ScrollCodeResource::getUrl('view', ['record' => $record->scroll_code_id])
                        : null)
                    ->color(fn (InventoryItem $record) => $record->scroll_code_id && ScrollCodeResource::canViewAny() ? 'primary' : null),

                // Status dan toko gulungan terlihat langsung di daftar (sebelumnya harus membuka barangnya satu per satu).
                Tables\Columns\TextColumn::make('scrollCode.status')
                    ->label('Status Gulungan')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => match ($state) {
                        'unallocated' => 'Belum dialokasikan',
                        'allocated' => 'Dialokasikan',
                        'used' => 'Terpakai',
                        default => $state,
                    })
                    ->color(fn (?string $state) => match ($state) {
                        'unallocated' => 'success',
                        'allocated' => 'info',
                        default => 'gray',
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('scrollCode.store.name')
                    ->label('Toko Gulungan')
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('scrollCode.remaining_length_meters')->alignEnd()
                    ->label('Sisa Panjang')
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, InventoryItem $record) => $record->scrollCode?->total_length_meters !== null
                        ? number_format((float) $state, 2) . ' / ' . number_format((float) $record->scrollCode->total_length_meters, 2) . ' m'
                        : null)
                    // Sama gaya dengan kolom yang sama di ScrollCodeResource
                    // — sebelumnya teks polos di sini, badge di sana.
                    ->badge()
                    // Merah bila habis, kuning bila sisa 20% atau kurang dari total (hampir habis), selain itu biru.
                    ->color(function (InventoryItem $record) {
                        $roll = $record->scrollCode;

                        if ($roll?->total_length_meters === null) {
                            return 'info';
                        }

                        if ((float) $roll->remaining_length_meters <= 0) {
                            return 'danger';
                        }

                        return (float) $roll->total_length_meters > 0 && (float) $roll->remaining_length_meters <= (float) $roll->total_length_meters * 0.2
                            ? 'warning'
                            : 'info';
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('received_date')
                    ->label('Tanggal Masuk')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state) => $state === 'in_stock' ? 'success' : 'danger')
                    // "Sudah Keluar" — BUKAN "Habis". Status ini cuma
                    // berarti barangnya sudah keluar dari gudang, TIDAK
                    // berarti materialnya sudah habis terpakai — 1
                    // gulungan PPF (±15m)/Window Film (±30m) bisa dipakai
                    // untuk banyak mobil setelah keluar gudang. "Habis"
                    // yang sebenarnya (materialnya sudah tidak cukup lagi)
                    // ditandai lewat status Kode Gulungan ("Terpakai"),
                    // bukan status barang ini.
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'in_stock' => 'Ada Stok',
                        'out' => 'Sudah Keluar',
                        default => $state,
                    }),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Didaftarkan')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('stock_batch_id')
                    ->label('Batch Penerimaan')
                    ->relationship('stockBatch', 'batch_number', fn ($query) => $query->where('type', \App\Models\StockBatch::TYPE_PPF_WF)->orderByDesc('id'))
                    ->searchable(),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'in_stock' => 'Ada Stok',
                        'out' => 'Sudah Keluar',
                    ]),
                Tables\Filters\SelectFilter::make('category')
                    ->label('Kategori')
                    ->options([
                        'PPF' => 'PPF',
                        'Window Film' => 'Window Film',
                    ]),

                Tables\Filters\SelectFilter::make('roll_status')
                    ->label('Status Gulungan')
                    ->options([
                        'none' => 'Tanpa kode gulungan',
                        'unallocated' => 'Belum dialokasikan',
                        'allocated' => 'Dialokasikan',
                        'used' => 'Terpakai',
                    ])
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => match ($data['value'] ?? null) {
                        'none' => $query->whereNull('scroll_code_id'),
                        'unallocated', 'allocated', 'used' => $query->whereHas('scrollCode', fn ($roll) => $roll->where('status', $data['value'])),
                        default => $query,
                    }),

                Tables\Filters\SelectFilter::make('roll_store')
                    ->label('Toko Gulungan')
                    ->options(fn () => \App\Models\Store::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('scrollCode', fn ($roll) => $roll->where('store_id', $data['value']))
                        : $query),

                // Gulungan yang hampir habis (sisa 20% atau kurang dari total, belum ditandai Terpakai) supaya bisa dipesan ulang tepat waktu.
                Tables\Filters\Filter::make('low_roll')
                    ->label('Sisa gulungan menipis (≤ 20%)')
                    ->query(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->whereHas('scrollCode', fn ($roll) => $roll
                        ->whereNotNull('total_length_meters')
                        ->where('total_length_meters', '>', 0)
                        ->where('status', '!=', 'used')
                        ->whereRaw('remaining_length_meters <= total_length_meters * 0.2'))),
            ])
            ->headerActions([
                // Template dan Import Excel dikelompokkan jadi satu dropdown "Import" (toolbar sebelumnya terlalu penuh).
                Tables\Actions\ActionGroup::make([
                Tables\Actions\Action::make('download_template')
                    ->label('Download Template')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->action(fn () => Excel::download(
                        new InventoryItemImportTemplateExport(),
                        'Template-Import-Produk-PPF-WF.xlsx'
                    )),

                // Import massal — 1 baris file = 1 unit fisik baru. Kalau
                // kolom Kode Gulungan diisi, otomatis dikaitkan/dibuatkan
                // ScrollCode-nya juga (lihat importItems()), jadi barang
                // hasil import langsung tercatat di 2 menu sekaligus tanpa
                // kerja dobel.
                Tables\Actions\Action::make('import')
                    ->label('Import Excel')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->form([
                        Forms\Components\FileUpload::make('file')
                            ->label('File Excel')
                            ->required()
                            ->disk('local')
                            ->directory('inventory-item-imports')
                            ->visibility('private')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                                'text/csv',
                            ])
                            ->helperText('Pakai format dari tombol Download Template. Baris pertama dilewati. Kode Gulungan opsional. Produk hasil import berstatus Ada Stok.'),

                        // Batch Penerimaan (2026-11-23): satu import = satu batch dengan nomor otomatis; pemasok dan faktur opsional.
                        Forms\Components\Select::make('supplier_id')
                            ->label('Pemasok (opsional)')
                            ->options(fn () => \App\Models\Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable(),
                        Forms\Components\TextInput::make('invoice_number')
                            ->label('No. Faktur/Surat Jalan (opsional)')
                            ->maxLength(80),
                    ])
                    ->action(fn (array $data) => static::importItems($data['file'], $data))
                    ->modalSubmitActionLabel('Import'),
                ])
                    ->label('Import')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),

                // Menu "Kode Gulungan" tersendiri SENGAJA disembunyikan
                // dari navigasi (lihat ScrollCodeResource::shouldRegisterNavigation())
                // supaya staff cuma lihat 1 menu untuk semua urusan PPF/WF.
                // Aksi-aksi yang tadinya cuma ada di sana dipindah/ditautkan
                // ke sini — data model & pencocokan garansi (string match ke
                // scroll_codes.code) TIDAK ikut diubah sama sekali.
                //
                // Dikelompokkan jadi 1 dropdown (BUKAN tombol lepas satu-satu)
                // supaya jelas ini kelompok terpisah (data Kode Gulungan,
                // beda dari "Download Template"/"Import Excel" yang murni
                // data Produk PPF/WF) — sekaligus supaya toolbar tidak
                // overflow/terpotong begitu tombolnya makin banyak.
                Tables\Actions\ActionGroup::make([
                Tables\Actions\Action::make('add_scroll_code')
                    ->label('Tambah Kode Gulungan')
                    ->icon('heroicon-o-plus-circle')
                    ->color('primary')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->form([
                        Forms\Components\TextInput::make('code')
                            ->label('Kode Gulungan')
                            ->placeholder('Masukkan kode dari gulungan fisik')
                            ->required(),

                        Forms\Components\Select::make('film_product_id')
                            ->label('Produk Film')
                            ->options(fn () => \App\Models\FilmProduct::where('is_active', true)
                                ->whereNotIn('product_type', ['detailing', 'premium_wash'])
                                ->get()
                                ->mapWithKeys(function (\App\Models\FilmProduct $fp) {
                                    $type = $fp->product_type === 'ppf' ? 'PPF' : 'Kaca Film';

                                    $detail = $fp->product_type === 'window_film'
                                        ? ($fp->position === 'front' ? 'Kaca Depan' : 'Samping & Belakang')
                                        : null;

                                    $label = $detail ? "{$fp->name} — {$type} ({$detail})" : "{$fp->name} — {$type}";

                                    return [$fp->id => $label];
                                })
                            )
                            ->searchable()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set) {
                                $product = $state ? \App\Models\FilmProduct::find($state) : null;
                                if ($product) {
                                    $set('total_length_meters', $product->product_type === 'ppf' ? 15 : 30);
                                }
                            }),

                        Forms\Components\TextInput::make('max_usage')
                            ->label('Kapasitas Gulungan (opsional)')
                            ->helperText('Boleh dikosongkan — kode akan tetap muncul di pilihan warranty baru sampai ditandai habis manual lewat "Tandai Habis".')
                            ->numeric()
                            ->minValue(1),

                        Forms\Components\TextInput::make('total_length_meters')
                            ->label('Total Panjang (meter)')
                            ->helperText('Terisi otomatis dari produk yang dipilih (PPF 15m, Window Film 30m) — ubah manual kalau gulungan ini beda.')
                            ->numeric()
                            ->required()
                            ->minValue(0.01),
                    ])
                    ->action(function (array $data) {
                        $code = trim($data['code']);

                        if (ScrollCode::where('code', $code)->exists()) {
                            Notification::make()
                                ->title('Kode gulungan sudah terdaftar')
                                ->body("Kode \"{$code}\" sudah ada di sistem.")
                                ->danger()
                                ->send();

                            return;
                        }

                        // Batch Penerimaan: tiap gulungan yang didaftarkan sendiri membuka satu batch (nomor otomatis).
                        $batch = \App\Models\StockBatch::open(\App\Models\StockBatch::TYPE_PPF_WF, ['created_by' => auth()->id()]);

                        try {
                            ScrollCode::create([
                                'stock_batch_id' => $batch->id,
                                'code' => $code,
                                'film_product_id' => $data['film_product_id'],
                                'max_usage' => $data['max_usage'] ?? null,
                                'total_length_meters' => $data['total_length_meters'] ?? null,
                                'remaining_length_meters' => $data['total_length_meters'] ?? null,
                                'status' => 'unallocated',
                            ]);

                            Notification::make()->title('Kode gulungan ditambahkan')->success()->send();
                        } catch (\Illuminate\Database\QueryException $e) {
                            $batch->delete();

                            Notification::make()
                                ->title('Kode gulungan sudah terdaftar')
                                ->body("Kode \"{$code}\" baru saja ditambahkan oleh proses lain.")
                                ->danger()
                                ->send();
                        }
                    }),

                Tables\Actions\Action::make('export_scroll_codes')
                    ->label('Export Kode Gulungan')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->action(fn () => Excel::download(
                        new \App\Exports\ScrollCodeExport(),
                        'scroll-codes-' . now()->format('Ymd') . '.xlsx'
                    )),

                Tables\Actions\Action::make('reconcile_scroll_codes')
                    ->label('Cek Rekonsiliasi Kode Gulungan')
                    ->icon('heroicon-o-scale')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->action(function () {
                        $mismatches = [];

                        ScrollCode::query()
                            ->whereNotNull('total_length_meters')
                            ->chunkById(100, function ($codes) use (&$mismatches) {
                                foreach ($codes as $code) {
                                    $expectedRemaining = $code->expectedRemainingLength();
                                    $diff = round((float) $code->remaining_length_meters - $expectedRemaining, 2);

                                    if (abs($diff) > 0.01) {
                                        $mismatches[] = "{$code->code}: sistem {$code->remaining_length_meters}m, seharusnya {$expectedRemaining}m (selisih {$diff}m)";
                                    }
                                }
                            });

                        if (empty($mismatches)) {
                            Notification::make()
                                ->title('Rekonsiliasi bersih')
                                ->body('Sisa panjang semua kode gulungan cocok dengan Total Panjang dikurangi riwayat pemakaian.')
                                ->success()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(count($mismatches) . ' kode gulungan tidak cocok')
                            ->body(implode("\n", array_slice($mismatches, 0, 15)) . (count($mismatches) > 15 ? "\n… dan " . (count($mismatches) - 15) . ' lainnya.' : ''))
                            ->danger()
                            ->persistent()
                            ->send();
                    }),

                // Alokasi massal ke toko / isi Total Panjang standar / hapus
                // kode belum terpakai HANYA relevan untuk kode gulungan yang
                // BELUM dikaitkan ke barang manapun (mis. hasil "Tambah Kode
                // Gulungan" massal dari China) — tidak ada baris InventoryItem
                // yang jadi konteksnya, jadi tetap paling wajar dikerjakan
                // dari daftar Kode Gulungan sendiri. Tombol ini cuma
                // penunjuk jalan (bukan duplikasi UI) supaya admin tidak
                // perlu tahu URL-nya secara manual.
                Tables\Actions\Action::make('manage_scroll_codes')
                    ->label('Kelola Kode Gulungan Lanjutan')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                    ->url(fn () => ScrollCodeResource::getUrl('index'))
                    ->openUrlInNewTab(),
                ])
                    ->label('Kode Gulungan')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),

                Tables\Actions\Action::make('download_qr')
                    ->label('Download QR')
                    ->icon('heroicon-o-qr-code')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Download QR')
                    ->action(fn (InventoryItem $record) => static::downloadQrPdf(new Collection([$record]))),

                // Catat Keluar / Catat Masuk barang (kardus fisik): logika SAMA dengan aplikasi karyawan (scan QR, tombol "Catat Keluar" dan
                // "Catat Masuk"), lewat InventoryItem::recordMovement(). Keluar mengalokasikan gulungan terkait ke toko tujuan; Masuk
                // mengembalikannya ke gudang. Akses penuh memilih toko tujuan; karyawan lain otomatis memakai tokonya sendiri.
                Tables\Actions\Action::make('record_out')
                    ->label('Catat Keluar')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->iconButton()
                    ->tooltip('Catat Keluar')
                    ->color('danger')
                    ->visible(fn (InventoryItem $record) => static::canEdit($record)
                        && $record->status === 'in_stock'
                        && static::canActOnScrollCode($record->scrollCode))
                    ->modalHeading(fn (InventoryItem $record) => "Catat barang keluar: {$record->name}")
                    ->modalDescription(fn (InventoryItem $record) => $record->scrollCode
                        ? "Gulungan {$record->scrollCode->code} ikut dialokasikan ke toko tujuan."
                        : 'Barang ini belum punya kode gulungan, jadi hanya statusnya yang berubah menjadi Sudah Keluar.')
                    ->form([
                        Forms\Components\Select::make('store_id')
                            ->label('Toko Tujuan')
                            ->options(fn () => \App\Models\Store::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->required()
                            ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
                        Forms\Components\Textarea::make('note')
                            ->label('Catatan (opsional)')
                            ->maxLength(500),
                    ])
                    ->action(fn (InventoryItem $record, array $data) => static::applyMovement($record, 'out', $data)),

                Tables\Actions\Action::make('record_in')
                    ->label('Catat Masuk')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->iconButton()
                    ->tooltip('Catat Masuk')
                    ->visible(fn (InventoryItem $record) => static::canEdit($record)
                        && $record->status === 'out'
                        && static::canActOnScrollCode($record->scrollCode))
                    ->modalHeading(fn (InventoryItem $record) => "Catat barang masuk: {$record->name}")
                    ->modalDescription(fn (InventoryItem $record) => $record->scrollCode && $record->scrollCode->status === 'allocated'
                        ? "Gulungan {$record->scrollCode->code} kembali menjadi belum dialokasikan."
                        : 'Barang kembali berstatus Ada Stok di gudang.')
                    ->form([
                        Forms\Components\Textarea::make('note')
                            ->label('Catatan (opsional)')
                            ->maxLength(500),
                    ])
                    ->action(fn (InventoryItem $record, array $data) => static::applyMovement($record, 'in', $data)),

                // Aksi gulungan dikelompokkan di menu "...", supaya baris tidak penuh tombol.
                Tables\Actions\ActionGroup::make([
                // Aksi ini yang jadi rujukan utama untuk mencatat pemakaian
                // meter — TIDAK ada duplikat lagi di menu Kode Gulungan
                // (lihat catatan di ScrollCodeResource).
                Tables\Actions\Action::make('record_scroll_code_usage')
                    ->label('Catat Pemakaian')
                    ->icon('heroicon-o-scissors')
                    ->color('warning')
                    ->visible(fn (InventoryItem $record) => static::canEdit($record)
                        && $record->scrollCode?->total_length_meters !== null
                        && $record->scrollCode->status !== 'used'
                        && static::canActOnScrollCode($record->scrollCode))
                    ->form(fn (InventoryItem $record) => [
                        // Kaca film diisi sebagai ukuran potongan (meter dihitung dari potongan terpanjang); PPF tetap meter.
                        Forms\Components\TextInput::make('meters')
                            ->label('Meter Dipakai')
                            ->numeric()
                            ->required()
                            ->minValue(0.01)
                            ->suffix('meter')
                            ->visible(! $record->scrollCode->isWindowFilm())
                            ->helperText('Sisa saat ini: ' . number_format((float) $record->scrollCode->remaining_length_meters, 2) . ' meter.'),

                        ...\App\Filament\Support\CutFields::pieces(visible: $record->scrollCode->isWindowFilm()),

                        Forms\Components\Textarea::make('note')
                            ->label('Catatan (opsional)')
                            ->placeholder('Mis. dipakai untuk mobil apa, no. polisi, nama pelanggan'),

                        // Traceability roll -> SPK (permintaan pemilik 2026-12-20, menggantikan Booking terkait): WAJIB pilih SPK toko gulungan ini atau ketik
                        // nomornya. Nomor yang cocok dengan SPK ikut tertaut ke SPK itu, dan booking SPK-nya ikut tercatat untuk penelusuran roll cacat
                        // (ScrollCodeResource > Riwayat Pemakaian).
                        Forms\Components\Select::make('spk_id')
                            ->label('SPK Terkait')
                            ->options(fn (InventoryItem $record) => \App\Models\Spk::withoutGlobalScopes()
                                ->when($record->scrollCode?->store_id, fn ($q, $storeId) => $q->where('store_id', $storeId))
                                ->orderByRaw('checked_out_at IS NULL DESC')
                                ->orderByDesc('created_at')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(fn ($s) => [$s->id => "{$s->spk_number} — {$s->customer_name}"]))
                            ->getSearchResultsUsing(fn (string $search, InventoryItem $record) => \App\Models\Spk::withoutGlobalScopes()
                                ->when($record->scrollCode?->store_id, fn ($q, $storeId) => $q->where('store_id', $storeId))
                                ->where(fn ($q) => $q->where('spk_number', 'like', "%{$search}%")
                                    ->orWhere('customer_name', 'like', "%{$search}%")
                                    ->orWhere('vehicle_plate', 'like', "%{$search}%"))
                                ->orderByDesc('created_at')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(fn ($s) => [$s->id => "{$s->spk_number} — {$s->customer_name}"]))
                            ->searchable()
                            ->placeholder('Pilih SPK dari daftar')
                            ->required(fn (Forms\Get $get) => blank($get('spk_number')))
                            ->live(),

                        Forms\Components\TextInput::make('spk_number')
                            ->label('Atau ketik nomor SPK')
                            ->maxLength(100)
                            ->required(fn (Forms\Get $get) => blank($get('spk_id')))
                            ->live(onBlur: true)
                            ->helperText('Isi salah satu: pilih SPK di atas, atau ketik nomornya bila tidak ada di daftar.'),

                        // Potongan sisa (wasted) yang disimpan setelah pemakaian ini; gantinya "Simpan Potongan Sisa" dari baris roll di memo.
                        Forms\Components\TextInput::make('offcut_count')
                            ->label('Potongan Sisa yang Disimpan (opsional)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(50)
                            ->visible(! $record->scrollCode->isWindowFilm())
                            ->helperText('Isi jumlah potongan besar yang disimpan gudang; kosongkan kalau tidak ada.'),
                    ])
                    ->action(function (InventoryItem $record, array $data) {
                        if (! static::canActOnScrollCode($record->scrollCode)) {
                            Notification::make()
                                ->title('Tidak bisa mencatat pemakaian')
                                ->body('Kode gulungan ini teralokasi ke toko lain.')
                                ->danger()
                                ->send();

                            return;
                        }

                        $trace = [
                            auth()->id(),
                            $data['note'] ?? null,
                            null,
                            filled($data['spk_id'] ?? null) ? (int) $data['spk_id'] : null,
                            filled($data['spk_number'] ?? null) ? trim((string) $data['spk_number']) : null,
                        ];

                        try {
                            $record->scrollCode->isWindowFilm()
                                ? $record->scrollCode->recordCut(array_values($data['pieces']), ...$trace)
                                : $record->scrollCode->recordUsage((float) $data['meters'], ...$trace);

                            if ((int) ($data['offcut_count'] ?? 0) > 0) {
                                $record->scrollCode->storeOffcuts((int) $data['offcut_count'], null, 'Disimpan saat Catat Pemakaian', auth()->id());
                            }
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Tidak bisa mencatat pemakaian')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()->title('Pemakaian dicatat')->success()->send();
                    }),

                // "Kumpulkan Sisa" / fitur "Sisa Roll" (RollScrapPool)
                // DIHAPUS TOTAL 2026-09-15 (diminta user, dibatalkan --
                // ada gap arsitektur traceability roll_number vs Garansi
                // yang belum terselesaikan, tim memutuskan tidak jadi
                // dilanjutkan). Backend (model/resource/controller/route),
                // Filament, dan mobile semua ikut dihapus.

                Tables\Actions\Action::make('mark_scroll_code_used')
                    ->label('Tandai Habis')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (InventoryItem $record) => static::canEdit($record)
                        && $record->scrollCode?->status === 'allocated'
                        && static::canActOnScrollCode($record->scrollCode))
                    ->requiresConfirmation()
                    ->modalDescription('Tandai gulungan ini habis? Kodenya tidak muncul lagi di pilihan garansi baru.')
                    ->action(function (InventoryItem $record) {
                        if (! static::canActOnScrollCode($record->scrollCode)) {
                            Notification::make()
                                ->title('Tidak bisa menandai habis')
                                ->body('Kode gulungan ini teralokasi ke toko lain.')
                                ->danger()
                                ->send();

                            return;
                        }

                        DB::transaction(function () use ($record) {
                            $scrollCode = ScrollCode::where('id', $record->scroll_code_id)->lockForUpdate()->first();
                            if (! $scrollCode || $scrollCode->status !== 'allocated') return;

                            $scrollCode->update(['status' => 'used', 'used_at' => now()]);
                        });

                        Notification::make()->title('Kode gulungan ditandai habis')->success()->send();
                    }),

                // Satu-satunya jalan mengisi/koreksi Total & Sisa Panjang
                // untuk kode gulungan yang statusnya sudah allocated/used
                // sebelum fitur meter ada — dipindah dari menu Kode
                // Gulungan (lihat catatan header actions di atas).
                Tables\Actions\Action::make('edit_scroll_code_length')
                    ->label('Edit Panjang Gulungan')
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->visible(fn (InventoryItem $record) => $record->scroll_code_id !== null
                        && (auth()->user()?->isFullAccess() ?? false))
                    ->fillForm(fn (InventoryItem $record) => [
                        'total_length_meters' => $record->scrollCode?->total_length_meters,
                        'remaining_length_meters' => $record->scrollCode?->remaining_length_meters,
                    ])
                    ->form([
                        Forms\Components\TextInput::make('total_length_meters')
                            ->label('Total Panjang (meter)')
                            ->numeric()
                            ->minValue(0.01),

                        Forms\Components\TextInput::make('remaining_length_meters')
                            ->label('Sisa Panjang (meter)')
                            ->numeric()
                            ->minValue(0)
                            // Sisa tidak boleh melebihi Total Panjang yang diisi di form yang sama.
                            ->maxValue(fn (Forms\Get $get) => filled($get('total_length_meters')) ? (float) $get('total_length_meters') : null)
                            ->helperText('Perkirakan sisa fisik gulungan sekarang kalau kode ini sudah pernah dipakai sebelum fitur ini ada.'),
                    ])
                    ->action(function (InventoryItem $record, array $data) {
                        // Selisih terhadap riwayat pemakaian dicatat sebagai koreksi, supaya "Cek Rekonsiliasi" tetap bersih.
                        $record->scrollCode?->correctLength(
                            filled($data['total_length_meters'] ?? null) ? (float) $data['total_length_meters'] : null,
                            filled($data['remaining_length_meters'] ?? null) ? (float) $data['remaining_length_meters'] : null
                        );

                        Notification::make()->title('Data panjang diperbarui')->success()->send();
                    }),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('download_qr_bulk')
                        ->label('Download QR (PDF Massal)')
                        ->icon('heroicon-o-qr-code')
                        ->action(fn (Collection $records) => static::downloadQrPdf($records))
                        ->deselectRecordsAfterCompletion(),

                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Baca file Excel/CSV hasil isian template (baris pertama = header,
     * dilewati) lalu bikin 1 InventoryItem baru per baris valid — kode
     * QR-nya digenerate sistem seperti input manual biasa. Kalau kolom
     * Kode Gulungan diisi: dicari dulu apakah kodenya sudah terdaftar di
     * scroll_codes (tinggal dikaitkan), atau belum ada sama sekali (dibuat
     * baru, kode modelnya dicocokkan ke FilmProduct lewat SUFFIX sku, sama
     * seperti pola di ScrollCodeResource). Baris tidak valid/bentrok
     * DILEWATI diam-diam, ringkasannya dilaporkan lewat notifikasi.
     */
    private static function importItems(string $uploadedPath, array $meta = []): void
    {
        $fullPath = Storage::disk('local')->path($uploadedPath);

        try {
            $sheets = Excel::toArray(null, $fullPath);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($uploadedPath);

            Notification::make()
                ->title('Gagal membaca file')
                ->body('File tidak bisa dibaca sebagai Excel/CSV yang valid: ' . $e->getMessage())
                ->danger()
                ->send();

            return;
        }

        Storage::disk('local')->delete($uploadedPath);

        $rows = $sheets[0] ?? [];
        array_shift($rows); // baris pertama = header

        $createdCount = 0;
        $importBatchId = null;
        $problems = [];          // "Baris N: ..." untuk baris yang dilewati
        $unknownModels = [];
        $scrollCodeConflicts = 0;
        $scrollCodeUnavailable = 0;
        $productCache = [];
        $seenScrollCodesInFile = [];

        // Satu transaksi untuk seluruh file: galat di tengah tidak meninggalkan sebagian barang (audit Produk PPF/WF, 2026-11-02).
        try {
            DB::transaction(function () use ($rows, $meta, &$createdCount, &$problems, &$unknownModels, &$scrollCodeConflicts, &$scrollCodeUnavailable, &$productCache, &$seenScrollCodesInFile, &$importBatchId) {
                // Satu import = satu Batch Penerimaan. Seluruh import satu transaksi, jadi batch ikut tergulung bila import dibatalkan.
                $importBatchId = \App\Models\StockBatch::open(\App\Models\StockBatch::TYPE_PPF_WF, [
                    'supplier_id' => isset($meta['supplier_id']) && $meta['supplier_id'] !== '' ? (int) $meta['supplier_id'] : null,
                    'invoice_number' => $meta['invoice_number'] ?? null,
                    'notes' => 'Import Excel',
                    'created_by' => auth()->id(),
                ])->id;

                foreach ($rows as $index => $row) {
                    $line = $index + 2; // nomor baris di spreadsheet (header = baris 1)
                    $name = isset($row[0]) ? trim((string) $row[0]) : '';

                    if ($name === '') {
                        $problems[] = "Baris {$line}: Nama kosong.";
                        continue;
                    }

                    if (mb_strlen($name) > 255) {
                        $problems[] = "Baris {$line} ({$name}): Nama lebih dari 255 karakter.";
                        continue;
                    }

                    $category = static::normalizeImportedCategory($row[1] ?? null);

                    if ($category === null) {
                        $problems[] = "Baris {$line} ({$name}): Kategori harus PPF atau Window Film.";
                        continue;
                    }

                    $rawDate = $row[4] ?? null;
                    $receivedDate = static::normalizeImportedDate($rawDate);

                    if ($rawDate !== null && $rawDate !== '' && $receivedDate === null) {
                        $problems[] = "Baris {$line} ({$name}): Tanggal Masuk tidak valid (format DD/MM/YYYY).";
                        continue;
                    }

                    if ($receivedDate !== null && $receivedDate > now()->toDateString()) {
                        $problems[] = "Baris {$line} ({$name}): Tanggal Masuk tidak boleh di masa depan.";
                        continue;
                    }

                    $receivedDate ??= now()->toDateString();
                    $modelCode = isset($row[2]) ? trim((string) $row[2]) : '';
                    $scrollCodeValue = static::normalizeImportedScrollCode($row[3] ?? null);
                    $notes = isset($row[5]) ? trim((string) $row[5]) : '';

                    $scrollCodeId = null;

                    if ($scrollCodeValue !== null) {
                        if (isset($seenScrollCodesInFile[$scrollCodeValue])) {
                            $scrollCodeConflicts++;
                        } else {
                            $seenScrollCodesInFile[$scrollCodeValue] = true;
                            $existing = ScrollCode::where('code', $scrollCodeValue)->first();

                            if ($existing) {
                                if ($existing->inventoryItem()->exists()) {
                                    $scrollCodeConflicts++;
                                } elseif ($existing->status !== 'unallocated') {
                                    // Barang hasil import berstatus Ada Stok (di gudang): gulungan yang sudah dialokasikan atau Terpakai tidak
                                    // boleh dikaitkan, kalau tidak alokasinya terhapus diam-diam saat riwayat masuk dicatat.
                                    $scrollCodeUnavailable++;
                                } else {
                                    $scrollCodeId = $existing->id;
                                }
                            } elseif ($modelCode !== '') {
                                if (! array_key_exists($modelCode, $productCache)) {
                                    $productCache[$modelCode] = FilmProduct::where('sku', 'like', "%-{$modelCode}")->first();
                                }
                                $product = $productCache[$modelCode];

                                if ($product) {
                                    $defaultLength = $product->product_type === 'ppf' ? 15 : 30;

                                    $scrollCodeId = ScrollCode::create([
                                        'stock_batch_id' => $importBatchId,
                                        'code' => $scrollCodeValue,
                                        'film_product_id' => $product->id,
                                        'total_length_meters' => $defaultLength,
                                        'remaining_length_meters' => $defaultLength,
                                        'status' => 'unallocated',
                                    ])->id;
                                } else {
                                    $unknownModels[$modelCode] = ($unknownModels[$modelCode] ?? 0) + 1;
                                }
                            }
                        }
                    }

                    // Status dibuat 'out' dulu (bukan langsung 'in_stock') supaya recordMovement('in', ...) di bawah bisa jalan dan mencatat 1
                    // baris riwayat "Import Excel" — supaya barang hasil import punya jejak kapan/oleh siapa pertama tercatat masuk.
                    $item = InventoryItem::create([
                        'code' => InventoryItem::generateCode(),
                        'name' => $name,
                        'category' => $category,
                        'received_date' => $receivedDate,
                        'scroll_code_id' => $scrollCodeId,
                        'stock_batch_id' => $importBatchId,
                        'status' => 'out',
                        'notes' => $notes ?: null,
                        'created_by' => auth()->id(),
                    ]);
                    $item->recordMovement('in', auth()->id(), 'Import Excel', null, auth()->user()?->store_id);
                    $createdCount++;
                }
            });
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Import dibatalkan')
                ->body('Terjadi kesalahan di tengah import, jadi tidak ada barang yang tersimpan: ' . $e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        // Import yang tidak membuat satu barang pun tidak meninggalkan batch kosong.
        if ($importBatchId && ! \App\Models\InventoryItem::where('stock_batch_id', $importBatchId)->exists()) {
            \App\Models\StockBatch::whereKey($importBatchId)->delete();
        }

        $unknownSummary = collect($unknownModels)
            ->map(fn (int $count, string $model) => "{$model} ({$count})")
            ->implode(', ');

        $bodyLines = ["{$createdCount} barang berhasil didaftarkan."];
        if ($problems !== []) {
            $bodyLines[] = count($problems) . ' baris dilewati: ' . implode(' ', array_slice($problems, 0, 15)) . (count($problems) > 15 ? ' … dan ' . (count($problems) - 15) . ' lainnya.' : '');
        }
        if ($scrollCodeConflicts > 0) $bodyLines[] = "{$scrollCodeConflicts} kode gulungan dilewati (sudah dipakai barang lain / duplikat dalam file).";
        if ($scrollCodeUnavailable > 0) $bodyLines[] = "{$scrollCodeUnavailable} kode gulungan dilewati karena sudah dialokasikan ke toko atau sudah habis (barang tetap dibuat tanpa gulungan).";
        if ($unknownSummary !== '') $bodyLines[] = "Barang tetap dibuat tapi TANPA kode gulungan karena kode model tidak dikenali: {$unknownSummary}.";

        Notification::make()
            ->title('Import selesai')
            ->body(implode(' ', $bodyLines))
            ->color($createdCount > 0 && $problems === [] ? 'success' : 'warning')
            ->persistent()
            ->send();
    }

    /** "ppf" -> PPF; "window film"/"wf"/"kaca film" -> Window Film; selain itu null (kategori form hanya dua itu). */
    private static function normalizeImportedCategory(mixed $raw): ?string
    {
        $value = mb_strtolower(trim((string) $raw));

        return match (true) {
            $value === 'ppf' => 'PPF',
            in_array($value, ['window film', 'windowfilm', 'wf', 'kaca film'], true) => 'Window Film',
            default => null,
        };
    }
    /**
     * Sama seperti normalisasi di fitur import Kode Gulungan yang lama —
     * Excel/PhpSpreadsheet bisa mengembalikan kode sebagai float kalau
     * kolomnya format Number/General di file sumber.
     */
    private static function normalizeImportedScrollCode(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $code = is_float($raw) ? number_format($raw, 0, '', '') : trim((string) $raw);

        return $code !== '' ? $code : null;
    }

    /**
     * Parse tanggal dari import Excel/CSV — format kolom di template
     * DD/MM/YYYY (sama dengan tampilan di UI), tapi Excel bisa juga
     * mengembalikan cell bertipe Date sebagai serial number float. Null
     * kalau kosong/tidak valid.
     */
    private static function normalizeImportedDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_float($raw) || is_int($raw)) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($raw)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        $date = \DateTime::createFromFormat('d/m/Y', trim((string) $raw));

        return $date instanceof \DateTime ? $date->format('Y-m-d') : null;
    }

    /**
     * QR berisi KODE POLOS (mis. "INV-A1B2C3D4"), bukan URL — beda dari
     * QR referral GIIAS. App mobile staff yang scan langsung query
     * GET /api/staff/inventory/{code} pakai isi QR-nya, tidak perlu buka
     * browser sama sekali (QR ini tidak dimaksudkan untuk publik/customer).
     */
    private static function downloadQrPdf(Collection $items)  // lembar sticker A4, sticker 25 mm (2026-11-23)
    {
        $items->loadMissing(['scrollCode.stockBatch', 'stockBatch']);

        $rows = SupportCollection::make($items)->map(function (InventoryItem $item) {
            return [
                'name' => $item->name,
                'meta' => $item->category,
                'code' => $item->code,
                'scroll_code' => $item->scrollCode?->code,
                // Batch Penerimaan barang ini; barang lama tanpa batch memakai batch gulungannya bila ada.
                'batch' => $item->stockBatch?->batch_number ?? $item->scrollCode?->stockBatch?->batch_number,
                'qr'   => QrCodeService::generateDataUri($item->code, 260),
            ];
        });

        $pdf = Pdf::loadView('pdf.inventory_qr_sticker', ['items' => $rows])->setPaper('a4', 'portrait');

        $filename = $items->count() === 1
            ? "QR-Inventaris-{$items->first()->code}.pdf"
            : 'QR-Inventaris-Batch-' . now()->format('Ymd-His') . '.pdf';

        return response()->streamDownload(fn () => print($pdf->output()), $filename);
    }

    public static function getRelations(): array
    {
        return [
            MovementsRelationManager::class,
            ScrollCodeUsagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListInventoryItems::route('/'),
            'create' => Pages\CreateInventoryItem::route('/create'),
            'edit'   => Pages\EditInventoryItem::route('/{record}/edit'),
        ];
    }
}