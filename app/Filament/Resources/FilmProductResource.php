<?php

namespace App\Filament\Resources;

use App\Filament\Resources\FilmProductResource\Pages;
use App\Models\FilmProduct;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;

class FilmProductResource extends Resource
{
    protected static ?string $model = FilmProduct::class;

    protected static ?string $navigationIcon = 'heroicon-o-swatch';

    protected static ?string $navigationGroup = 'Produk';

    // 2026-09-10: dipindah dari Lainnya > Master Data ke Penjualan >
    // Produk (cluster ProdukCluster), = "Daftar Produk" di menu Produk
    // Majoo. Ditaruh bareng "Master Resep" (MasterResepResource).
    protected static ?string $cluster = \App\Filament\Clusters\MasterDataCluster::class;

    protected static ?int $navigationSort = 100;

    // Label menu = "Daftar Produk" (samakan dengan Majoo; katalog ini
    // juga sudah tidak film-only sejak ada product_type 'detailing').
    protected static ?string $navigationLabel = 'Daftar Produk';

    protected static ?string $modelLabel = 'Produk';

    protected static ?string $pluralModelLabel = 'Produk';

    /**
     * Data master nasional, tidak ber-scope toko — super_admin dan
     * staff toko sama-sama lihat & bisa edit semua baris.
     * Dipakai untuk dropdown pilihan produk di form quotation.
     */
    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class);
    }

    /**
     * SEBELUMNYA cuma canViewAny() yang ada, dan tidak ada
     * FilmProductPolicy terdaftar — Gate default-deny bikin CreateAction,
     * EditAction, dan DeleteAction (row) TIDAK PERNAH muncul untuk siapa
     * pun, termasuk super_admin — bertentangan LANGSUNG dengan komentar
     * canViewAny() di atas ("staff toko sama-sama lihat & bisa edit semua
     * baris"). LEBIH PARAH: bulk action "Hapus" di bawah itu custom
     * BulkAction (bukan DeleteBulkAction bawaan Filament), jadi TIDAK
     * ikut auto-wired ke Gate sama sekali — staff mana pun yang punya
     * akses lihat menu ini SELALU bisa mass-delete data master Produk
     * Film lewat situ, walau tombol Delete satuan tidak pernah muncul.
     * Disamakan seluas canViewAny() (persis niat desain yang sudah
     * didokumentasikan), sekaligus menutup celah privilege-escalation
     * di bulk delete tadi — orang yang SEBELUMNYA sudah bisa bulk-delete
     * tetap bisa (breadth sama persis), tapi sekarang row Delete/Edit/
     * Create ikut konsisten muncul untuk mereka juga.
     */
    public static function canCreate(): bool
    {
        // hasModuleAction(..., true) (audit Majoo f64, 2026-09-23) —
        // default TRUE, sama luasnya dgn canViewAny() spt sebelumnya;
        // admin baru bisa MEMPERKETAT lewat "Hak Akses Detail" kalau perlu.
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
        return static::canViewAny()
            && (auth()->user()?->hasModuleAction(static::class, 'delete', true) ?? false);
    }

    public static function canDeleteAny(): bool
    {
        return static::canViewAny()
            && (auth()->user()?->hasModuleAction(static::class, 'delete', true) ?? false);
    }

    public static function form(Form $form): Form
    {
        // Dua kolom di layar lebar: kiri data produk dan harga, kanan pengaturan (aktif dan lacak roll).
        return $form->schema([
            Forms\Components\Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
            Forms\Components\Group::make()->columnSpan(['lg' => 2])->schema([
            Forms\Components\Section::make('Data Produk')
                ->icon('heroicon-o-cube')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    Forms\Components\TextInput::make('sku')
                        ->label('SKU')
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->maxLength(255),

                    Forms\Components\TextInput::make('name')
                        ->label('Nama Produk')
                        ->placeholder('Contoh: Ginnva A70')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\Select::make('product_type')
                        ->label('Tipe Produk')
                        ->options([
                            'window_film'  => 'Kaca Film',
                            'ppf'          => 'Paint Protection Film (PPF)',
                            'detailing'    => 'Detailing (jasa, bukan film)',
                            'premium_wash' => 'Premium Wash (jasa, bukan film)',
                            'color_change' => 'Ganti Warna',
                        ])
                        ->live()
                        ->required(),

                    // Kaca depan & samping/belakang SELALU produk (seri)
                    // yang berbeda — tidak ada produk Kaca Film yang sama
                    // untuk kedua posisi, jadi cuma 2 opsi.
                    Forms\Components\Select::make('position')
                        ->label('Posisi Kaca')
                        ->options([
                            'front'     => 'Kaca Depan (Windshield)',
                            'side_rear' => 'Kaca Samping & Belakang',
                        ])
                        ->default('front')
                        ->visible(fn (Forms\Get $get) => $get('product_type') === 'window_film')
                        ->required(fn (Forms\Get $get) => $get('product_type') === 'window_film'),

                    Forms\Components\TextInput::make('base_price')
                        ->label('Harga Jual (Dasar / Flat)')
                        ->helperText(fn (Forms\Get $get) => $get('product_type') === 'window_film'
                            ? 'Kaca film tidak perlu harga di sini. Harganya dihitung dari luas kaca tiap mobil di kalkulator Price List.'
                            : 'Internal, tidak tampil ke pelanggan. Isi kalau harga sama untuk semua ukuran. Kalau beda per ukuran, isi di bagian Harga Jual per Ukuran Kendaraan.')
                        ->numeric()
                        ->prefix('Rp')
                        ->minValue(0)
                        // Wajib hanya bila belum ada harga per ukuran sama sekali.
                        ->required(fn (Forms\Get $get) => $get('product_type') !== 'window_film' && collect($get('prices') ?? [])->filter(fn ($row) => filled($row['price'] ?? null))->isEmpty())
                        ->dehydrateStateUsing(fn ($state) => filled($state) ? $state : 0),
                ]),

            // Matriks harga per ukuran kendaraan (film_product_prices).
            // Model base_price × koefisien DITINGGALKAN 2026-09-10 — harga
            // Majoo tidak mengikuti koefisien tunggal. Baris di sini MENANG
            // atas base_price untuk ukuran yang diisi. Harga INTERNAL saja.
            Forms\Components\Section::make('Harga Jual per Ukuran Kendaraan')
                ->icon('heroicon-o-banknotes')
                ->description('Isi kalau harga beda per ukuran mobil. Kosongkan untuk produk harga flat.')
                ->visible(fn (Forms\Get $get) => in_array($get('product_type'), ['ppf', 'detailing', 'premium_wash', 'color_change'], true))
                ->schema([
                    Forms\Components\Repeater::make('prices')
                        ->relationship()
                        ->live()
                        ->hiddenLabel()
                        ->addActionLabel('Tambah harga per ukuran')
                        ->reorderable(false)
                        ->defaultItems(0)
                        ->columns(2)
                        ->itemLabel(fn (array $state): ?string => filled($state['vehicle_size'] ?? null)
                            ? $state['vehicle_size'].(filled($state['price'] ?? null) ? ' — Rp'.number_format((float) $state['price'], 0, ',', '.') : '')
                            : null)
                        ->schema([
                            Forms\Components\Select::make('vehicle_size')
                                ->label('Ukuran Kendaraan')
                                ->options([
                                    'S' => 'S — City Car (Agya, Brio)',
                                    'M' => 'M — Sedan / Hatchback',
                                    'L' => 'L — SUV / MPV (Fortuner, Innova)',
                                    'XL' => 'XL — Large SUV / Van (Alphard)',
                                    'XXL' => 'XXL — Bus / Truck',
                                ])
                                ->required()
                                ->distinct()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),

                            Forms\Components\TextInput::make('price')
                                ->label('Harga Jual')
                                ->numeric()
                                ->prefix('Rp')
                                ->minValue(0)
                                ->required(),
                        ]),
                ]),

            // Harga khusus per Grup Pelanggan (audit Majoo f40) — SENGAJA
            // flat (bukan matriks per ukuran lagi) supaya tetap sederhana;
            // MENANG atas harga per-ukuran/flat normal di atas kalau
            // customer booking ini tergabung di grup tsb. Lihat
            // PriceCalculator::priceFor().
            Forms\Components\Section::make('Harga Khusus per Grup Pelanggan')
                ->icon('heroicon-o-user-group')
                ->description('Opsional — isi kalau grup pelanggan tertentu (mis. Member/Korporat) dapat harga berbeda dari harga normal di atas untuk produk ini.')
                ->visible(fn (Forms\Get $get) => in_array($get('product_type'), ['ppf', 'detailing', 'premium_wash', 'color_change'], true))
                ->collapsed()
                ->schema([
                    Forms\Components\Repeater::make('groupPrices')
                        ->relationship()
                        ->hiddenLabel()
                        ->addActionLabel('Tambah harga per grup')
                        ->reorderable(false)
                        ->defaultItems(0)
                        ->columns(2)
                        ->itemLabel(fn (array $state): ?string => filled($state['customer_group_id'] ?? null)
                            ? (\App\Models\CustomerGroup::find($state['customer_group_id'])?->name ?? '—') . (filled($state['price'] ?? null) ? ' — Rp' . number_format((float) $state['price'], 0, ',', '.') : '')
                            : null)
                        ->schema([
                            Forms\Components\Select::make('customer_group_id')
                                ->label('Grup Pelanggan')
                                ->options(fn () => \App\Models\CustomerGroup::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id'))
                                ->required()
                                ->distinct()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),

                            Forms\Components\TextInput::make('price')
                                ->label('Harga Jual')
                                ->numeric()
                                ->prefix('Rp')
                                ->minValue(0)
                                ->required(),
                        ]),
                ]),
            ]),
            Forms\Components\Group::make()->columnSpan(['lg' => 1])->schema([
            // Panduan singkat hanya saat membuat produk baru; isinya mengikuti aturan harga di PriceCalculator dan teks bantuan tiap isian.
            Forms\Components\Section::make('Panduan Pengisian')
                ->icon('heroicon-o-light-bulb')
                ->visible(fn (string $operation) => $operation === 'create')
                ->schema([
                    Forms\Components\Placeholder::make('create_tips')
                        ->hiddenLabel()
                        ->content(new \Illuminate\Support\HtmlString(
                            '<ul style="margin:0;padding-left:1.1rem;list-style:disc;line-height:1.7;">'
                            . '<li><strong>SKU</strong> harus unik dan dipakai untuk mencocokkan Import Excel.</li>'
                            . '<li><strong>Harga Dasar</strong> untuk harga yang sama di semua ukuran mobil.</li>'
                            . '<li>Harga <strong>per ukuran</strong> mengalahkan harga dasar untuk ukuran yang diisi.</li>'
                            . '<li>Harga bersifat <strong>internal</strong>, tidak tampil ke pelanggan.</li>'
                            . '<li>Produk <strong>nonaktif</strong> tidak muncul di pilihan quotation, booking, dan penjualan.</li>'
                            . '</ul>'
                        )),
                ]),

            Forms\Components\Section::make('Pengaturan')
                ->icon('heroicon-o-adjustments-horizontal')
                ->schema([
                    Forms\Components\Toggle::make('is_active')
                        ->label('Aktif (tampil di pilihan produk)')
                        ->helperText('Nonaktif: produk tidak muncul di pilihan quotation, booking, dan penjualan, dan tidak ikut perubahan harga massal.')
                        ->default(true),

                    // f28 — opt-in per produk (default false, tidak
                    // mengubah perilaku produk yang sudah ada). Kalau
                    // aktif, SPK booking yang memakai produk ini TIDAK
                    // bisa ditandai selesai (checked_out_at) sebelum ada
                    // minimal 1 "Catat Pemakaian" roll yang tertaut ke
                    // booking itu — lihat SpkService::assertBatchTrackingSatisfied().
                    Forms\Components\Toggle::make('tracks_batch')
                        ->label('Wajib Lacak Roll (Batch Number)')
                        ->helperText('Kalau aktif, SPK booking dengan produk ini baru bisa ditandai selesai setelah roll gulungan yang dipakai dicatat (Produk PPF/WF, Catat Pemakaian).')
                        ->default(false),
                ]),
            ]),
            ]),
        ]);
    }

    /** Halaman Lihat: dua kolom, kiri data dan harga, kanan status dan pelacakan. */
    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        $entry = \Filament\Infolists\Components\TextEntry::class;

        return $infolist->schema([
            \Filament\Infolists\Components\Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                \Filament\Infolists\Components\Group::make()->columnSpan(['lg' => 2])->schema([
                    \Filament\Infolists\Components\Section::make('Data Produk')
                        ->icon('heroicon-o-cube')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            $entry::make('name')->label('Nama Produk')->weight('semibold'),
                            $entry::make('sku')->label('SKU')->copyable(),
                            $entry::make('product_type')
                                ->label('Tipe')
                                ->badge()
                                ->formatStateUsing(fn (string $state): string => match ($state) {
                                    'window_film'  => 'Kaca Film',
                                    'ppf'          => 'PPF',
                                    'detailing'    => 'Detailing',
                                    'premium_wash' => 'Premium Wash',
                                    'color_change' => 'Ganti Warna',
                                    default        => $state,
                                }),
                            $entry::make('position')
                                ->label('Posisi Kaca')
                                ->visible(fn (FilmProduct $record) => $record->product_type === 'window_film')
                                ->formatStateUsing(fn (?string $state): string => match ($state) {
                                    'front'     => 'Kaca Depan',
                                    'side_rear' => 'Samping & Belakang',
                                    default     => '—',
                                }),
                        ]),

                    \Filament\Infolists\Components\Section::make('Harga Jual')
                        ->icon('heroicon-o-banknotes')
                        ->description('Internal, tidak tampil ke pelanggan.')
                        ->schema([
                            \Filament\Infolists\Components\ViewEntry::make('prices_overview')
                                ->hiddenLabel()
                                ->view('filament.infolists.film-product-prices'),
                        ]),
                ]),

                \Filament\Infolists\Components\Group::make()->columnSpan(['lg' => 1])->schema([
                    \Filament\Infolists\Components\Section::make('Status')
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->columns(1)
                        ->schema([
                            $entry::make('is_active')
                                ->label('Aktif')
                                ->badge()
                                ->state(fn (FilmProduct $record) => $record->is_active ? 'Aktif' : 'Nonaktif')
                                ->color(fn (string $state) => $state === 'Aktif' ? 'success' : 'gray'),
                            $entry::make('price_status')
                                ->label('Status Harga')
                                ->badge()
                                ->state(fn (FilmProduct $record) => static::hasPrice($record) ? 'Terisi' : 'Belum diisi')
                                ->color(fn (string $state) => $state === 'Terisi' ? 'success' : 'warning'),
                            $entry::make('tracks_batch')
                                ->label('Wajib Lacak Roll')
                                ->badge()
                                ->state(fn (FilmProduct $record) => $record->tracks_batch ? 'Ya' : 'Tidak')
                                ->color(fn (string $state) => $state === 'Ya' ? 'info' : 'gray'),
                            $entry::make('created_at')->label('Dibuat')->dateTime('d M Y'),
                        ]),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Nama tegas dengan SKU sebagai keterangan di bawahnya (satu sel); kolom SKU terpisah tersedia lewat pemilih kolom.
                Tables\Columns\TextColumn::make('name')
                    ->label('Produk')
                    ->weight('semibold')
                    ->description(fn (FilmProduct $record): string => (string) $record->sku)
                    ->searchable(['name', 'sku'])
                    ->sortable(),

                Tables\Columns\TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('product_type')
                    ->label('Tipe')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'window_film'  => 'Kaca Film',
                        'ppf'          => 'PPF',
                        'detailing'    => 'Detailing',
                        'premium_wash' => 'Premium Wash',
                        'color_change' => 'Ganti Warna',
                        default        => $state,
                    })
                    ->sortable(),

                // Posisi kaca cuma relevan untuk Kaca Film — PPF itu produk
                // untuk body mobil, bukan kaca, jadi nilai `position`-nya
                // (sisa default kolom, bukan input asli) tidak boleh
                // ditampilkan sama sekali supaya tidak membingungkan.
                Tables\Columns\TextColumn::make('position')
                    ->label('Posisi Kaca')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(function (?string $state, FilmProduct $record): string {
                        if ($record->product_type !== 'window_film') {
                            return '—';
                        }

                        return match ($state) {
                            'front'     => 'Kaca Depan',
                            'side_rear' => 'Samping & Belakang',
                            default     => '—',
                        };
                    })
                    ->toggleable(),

                // Harga yang BERLAKU: rentang harga per ukuran bila ada (yang menang atas harga dasar), selain itu harga dasar.
                Tables\Columns\TextColumn::make('price_range')
                    ->label('Harga Jual')
                    ->state(fn (FilmProduct $record): string => static::priceLabel($record))
                    ->alignEnd()
                    ->description(fn (FilmProduct $record): ?string => $record->prices->isNotEmpty() ? 'per ukuran kendaraan' : null),

                Tables\Columns\TextColumn::make('base_price')->alignEnd()
                    ->label('Harga Dasar (flat)')
                    ->money('IDR')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('price_status')
                    ->label('Status Harga')
                    ->badge()
                    ->state(fn (FilmProduct $record): string => static::hasPrice($record) ? 'Terisi' : 'Belum diisi')
                    ->color(fn (FilmProduct $record): string => static::hasPrice($record) ? 'success' : 'gray'),

                Tables\Columns\IconColumn::make('tracks_batch')
                    ->label('Lacak Roll')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('product_type')
                    ->label('Tipe Produk')
                    ->options([
                        'window_film'  => 'Kaca Film',
                        'ppf'          => 'PPF',
                        'detailing'    => 'Detailing',
                        'premium_wash' => 'Premium Wash',
                        'color_change' => 'Ganti Warna',
                    ]),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Status Aktif')
                    ->placeholder('Semua')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),

                // Pilihan (bukan kotak centang) supaya tinggi dan labelnya sejajar dengan isian lain di baris filter.
                Tables\Filters\TernaryFilter::make('price_missing')
                    ->label('Status Harga')
                    ->placeholder('Semua')
                    ->trueLabel('Belum diisi')
                    ->falseLabel('Sudah terisi')
                    ->queries(
                        true: fn (Builder $query) => $query->where('product_type', '!=', 'window_film')->where('base_price', '<=', 0)->whereDoesntHave('prices'),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('product_type', 'window_film')->orWhere('base_price', '>', 0)->orWhereHas('prices')),
                        blank: fn (Builder $query) => $query,
                    ),

                Tables\Filters\TernaryFilter::make('tracks_batch')
                    ->label('Wajib Lacak Roll')
                    ->placeholder('Semua')
                    ->trueLabel('Ya')
                    ->falseLabel('Tidak'),

                // SoftDeletes ditambahkan 2026-09-25 (audit Daftar Produk) --
                // supaya produk yang dihapus tetap bisa dicari & dipulihkan
                // dari sini, bukan hilang tanpa jejak dari sisi Filament.
                Tables\Filters\TrashedFilter::make(),
            ], layout: \Filament\Tables\Enums\FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(3)
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
                // Sekarang scroll_codes.film_product_id restrictOnDelete()
                // (bukan lagi nullOnDelete) — hapus produk yang masih
                // dipakai ScrollCode akan ditolak database. Ditangkap di
                // sini supaya staff dapat pesan yang jelas, bukan error
                // mentah.
                Tables\Actions\DeleteAction::make()->iconButton()->tooltip('Hapus')
                    ->action(function (FilmProduct $record) {
                        if (! static::guardDelete($record)) {
                            return;
                        }

                        try {
                            $record->delete();
                        } catch (QueryException $e) {
                            Notification::make()
                                ->title('Tidak bisa menghapus produk ini')
                                ->body('Produk ini masih dipakai kode gulungan. Hapus atau pindahkan kode gulungannya dulu, atau nonaktifkan produk lewat toggle Aktif.')
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()->title('Produk dihapus')->success()->send();
                    }),

                // Muncul hanya untuk baris yang sudah soft-deleted (lewat
                // filter "Deleted records" di atas) -- supaya staff bisa
                // pulihkan produk yang salah hapus tanpa perlu ke database.
                // RestoreAction TIDAK auto-wired ke Gate/canDelete (beda
                // dari DeleteAction) -- ->visible() eksplisit di sini
                // supaya tetap setara hak akses "delete", bukan terbuka ke
                // siapapun yang bisa lihat menu ini.
                // ->hidden() (bukan ->visible()): di Filament v3 ->visible() MENIMPA kondisi bawaan RestoreAction
                // "sembunyikan kalau baris belum terhapus", jadi tombol Pulihkan sebelumnya tampil di SEMUA baris produk
                // aktif. Kondisi bawaan itu sekarang dipertahankan sambil tetap menuntut hak "hapus".
                Tables\Actions\RestoreAction::make()
                    ->hidden(fn (FilmProduct $record): bool => ! $record->trashed() || ! static::canDeleteAny()),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // SEBELUMNYA DeleteBulkAction::make() bawaan — beda
                    // dari DeleteAction satuan di atas yang sudah
                    // menangkap QueryException dengan pesan ramah, bulk
                    // delete TIDAK punya proteksi sama sekali. Kalau 1
                    // saja dari baris terpilih masih direferensikan
                    // ScrollCode (restrictOnDelete), staff dapat error
                    // mentah alih-alih pesan jelas. Custom action ini
                    // proses satu-satu supaya baris yang AMAN tetap
                    // terhapus, baris yang masih dipakai dilewati dengan
                    // laporan jumlahnya (pola sama dengan perbaikan
                    // VehicleResource). Ditemukan & diperbaiki
                    // 2026-08-29, audit modul Produk Film.
                    Tables\Actions\BulkAction::make('delete')
                        ->label('Hapus')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        // BulkAction custom TIDAK auto-wired ke Gate
                        // (beda dari DeleteBulkAction bawaan) — ->visible()
                        // eksplisit di sini supaya tetap tunduk ke
                        // canDeleteAny(), bukan cuma mengandalkan
                        // canViewAny() (lihat catatan di canDeleteAny() di
                        // atas). Ditemukan & diperbaiki 2026-09-07.
                        ->visible(fn () => static::canDeleteAny())
                        ->requiresConfirmation()
                        ->action(function (\Illuminate\Support\Collection $records) {
                            $deleted = 0;
                            $blocked = 0;

                            foreach ($records as $record) {
                                // Produk yang masih dipakai roll aktif dilewati (lihat FilmProduct::canBeDeleted()).
                                if (! $record->canBeDeleted()) {
                                    $blocked++;

                                    continue;
                                }

                                try {
                                    $record->delete();
                                    $deleted++;
                                } catch (QueryException $e) {
                                    $blocked++;
                                }
                            }

                            if ($blocked > 0) {
                                Notification::make()
                                    ->title($deleted > 0
                                        ? "{$deleted} produk dihapus, {$blocked} tidak bisa dihapus"
                                        : 'Tidak ada produk yang bisa dihapus')
                                    ->body("{$blocked} produk masih dipakai roll aktif, jadi dilewati. Habiskan atau pindahkan rollnya dulu, atau nonaktifkan lewat toggle Aktif.")
                                    ->warning()
                                    ->send();

                                return;
                            }

                            Notification::make()->title("{$deleted} produk dihapus")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('name');
    }

    /** Tolak penghapusan produk yang masih dipakai roll aktif, dengan pesan jelas. True = boleh dihapus. */
    public static function guardDelete(FilmProduct $record): bool
    {
        if ($record->canBeDeleted()) {
            return true;
        }

        Notification::make()
            ->title('Tidak bisa menghapus produk ini')
            ->body($record->deletionBlockedMessage())
            ->danger()
            ->send();

        return false;
    }

    /** Harga dianggap terisi kalau harga dasar > 0 atau ada minimal satu harga per ukuran (prices_count dari withCount; kalau tidak ada, dihitung langsung). */
    public static function hasPrice(FilmProduct $record): bool
    {
        // Kaca film tidak berharga di produk (dihitung kalkulator Price List), jadi tidak ditandai "belum diisi".
        if ($record->product_type === 'window_film') {
            return true;
        }

        return (float) $record->base_price > 0 || (int) ($record->prices_count ?? $record->prices()->count()) > 0;
    }

    /** Harga jual yang berlaku untuk tampilan tabel: rentang harga per ukuran bila ada, selain itu harga dasar; "—" bila belum diisi. */
    public static function priceLabel(FilmProduct $record): string
    {
        if ($record->product_type === 'window_film') {
            return 'Dari kalkulator';
        }

        $rp = fn (float $n) => 'Rp' . number_format($n, 0, ',', '.');
        $sizes = $record->prices->pluck('price')->map(fn ($p) => (float) $p)->filter(fn (float $p) => $p > 0);

        if ($sizes->isNotEmpty()) {
            return $sizes->min() === $sizes->max() ? $rp($sizes->min()) : $rp($sizes->min()) . ' – ' . $rp($sizes->max());
        }

        return (float) $record->base_price > 0 ? $rp((float) $record->base_price) : '—';
    }

    public static function getEloquentQuery(): Builder
    {
        // vehicle_size WAJIB ikut: halaman Lihat dan Ubah memakai query ini, dan form harga per ukuran membaca relasi `prices` dari sini.
        // Tanpa kolom itu ukuran terbaca kosong dan menimpa data saat disimpan (bug 2026-12-02).
        return parent::getEloquentQuery()->withCount('prices')->with('prices:id,film_product_id,vehicle_size,price');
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
            'index' => Pages\ListFilmProducts::route('/'),
            'create' => Pages\CreateFilmProduct::route('/create'),
            'view' => Pages\ViewFilmProduct::route('/{record}'),
            'edit' => Pages\EditFilmProduct::route('/{record}/edit'),
        ];
    }
}