<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\Invoice;
use App\Services\InvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Modul Invoice (2026-09-15, analog "Daftar Invoice" Majoo). V1 murni
 * dokumen tagihan/cetak, TIDAK posting ke Jurnal Umum, TIDAK ada
 * perhitungan pajak/PPN (masih menunggu keputusan bisnis) -- lihat
 * InvoiceService & migrasi create_invoices_table untuk alasan lengkap.
 */
class InvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-currency-dollar';

    protected static ?string $cluster = \App\Filament\Clusters\BookingCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- band 200-299 "Dokumen".
    protected static ?string $navigationGroup = 'Order & Lead';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Invoice';

    protected static ?string $modelLabel = 'Invoice';

    protected static ?string $pluralModelLabel = 'Daftar Invoice';

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false) && $user->hasMenuAccess(static::class);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny()
            && (auth()->user()?->hasModuleAction(static::class, 'create', true) ?? false);
    }

    /** Harga produk menurut ukuran kendaraan (dan grup pelanggan bila ada); null bila produk tidak punya harga sama sekali. */
    /** Jenis Layanan baris => jenis produk yang boleh dipilih. */
    private const PRODUCT_TYPES = [
        'ppf' => ['ppf', 'color_change'],
        'kaca_film' => ['window_film'],
        'detailing' => ['detailing'],
        'premium_wash' => ['premium_wash'],
    ];

    /** Layanan dengan satu produk saja: tidak perlu dipilih. */
    private const SINGLE_PRODUCT_SERVICES = ['detailing', 'premium_wash'];

    /** @return array<int, string> produk untuk baris; produk yang sudah terpasang tetap ikut supaya data lama bisa disimpan lagi. */
    public static function productOptions(?string $serviceType, mixed $selectedId = null): array
    {
        $types = self::PRODUCT_TYPES[$serviceType] ?? null;

        return FilmProduct::query()
            ->when($types, fn ($q) => $q->where(fn ($w) => $w->whereIn('product_type', $types)->when($selectedId, fn ($s) => $s->orWhere('id', $selectedId))))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Roll utuh yang bisa dijual, ditambah yang sudah dipilih baris ini (supaya labelnya tetap tampil saat mengedit invoice terbit).
     *
     * @return array<int, string>
     */
    public static function rollOptions(mixed $selectedId): array
    {
        return \App\Models\ScrollCode::query()
            ->where(fn ($q) => $q->where(fn ($inner) => $inner->sellable())->when($selectedId, fn ($s) => $s->orWhere('id', $selectedId)))
            ->with('filmProduct')
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn ($roll) => [$roll->id => $roll->code . ($roll->filmProduct ? " · {$roll->filmProduct->name}" : '')
                . match ($roll->status) { 'unallocated' => ' (di gudang)', 'allocated' => ' (sudah keluar)', default => ' (terjual)' }])
            ->all();
    }

    public static function priceForProduct(FilmProduct $product, ?string $size, mixed $customerId = null): ?float
    {
        $groupId = filled($customerId) ? Customer::find($customerId)?->customer_group_id : null;

        return \App\Services\PriceCalculator::priceFor($product, filled($size) ? $size : null, $groupId ? (int) $groupId : null);
    }

    /**
     * Isian "Catat Pembayaran": ringkasan tagihan di atas (total, sudah dibayar, sisa) supaya nominal tidak perlu dihitung di kepala, lalu jenis
     * (Uang Muka atau Pelunasan) dan metode berdampingan, nominal dengan tombol "Isi sisa tagihan", tanggal, dan catatan (Fase 3, 2026-11-28).
     */
    public static function paymentFormFields(Invoice $record): array
    {
        $rp = fn (float $n) => 'Rp' . number_format($n, 0, ',', '.');
        $remaining = max(0.0, (float) $record->remainingAmount());

        return [
            Forms\Components\Placeholder::make('payment_summary')
                ->hiddenLabel()
                ->content(new \Illuminate\Support\HtmlString(
                    '<dl style="display:grid;gap:.5rem;margin:0;font-variant-numeric:tabular-nums">'
                    . '<div style="display:flex;justify-content:space-between"><dt style="color:rgb(var(--gray-500))">Total tagihan</dt><dd style="margin:0">' . e($rp((float) $record->total)) . '</dd></div>'
                    . '<div style="display:flex;justify-content:space-between"><dt style="color:rgb(var(--gray-500))">Sudah dibayar</dt><dd style="margin:0">' . e($rp((float) $record->amount_paid)) . '</dd></div>'
                    . '<div style="display:flex;justify-content:space-between;padding-top:.5rem;border-top:1px solid rgba(var(--gray-200),.8);font-weight:600"><dt>Sisa tagihan</dt><dd style="margin:0">' . e($rp($remaining)) . '</dd></div>'
                    . '</dl>'
                )),

            Forms\Components\Grid::make(['default' => 1, 'sm' => 2])->schema([
                Forms\Components\Select::make('type')
                    ->label('Jenis')
                    ->options(\App\Models\InvoicePayment::TYPES)
                    ->default(fn () => $record->status === 'draft' || (float) $record->amount_paid <= 0 ? 'dp' : 'settlement')
                    ->required()
                    ->native(false),
                Forms\Components\Select::make('method')
                    ->label('Metode')
                    ->options(\App\Models\Booking::PAYMENT_METHOD_LABELS)
                    ->default('transfer')
                    ->required()
                    ->native(false),
                Forms\Components\TextInput::make('amount')
                    ->label('Nominal')
                    ->numeric()
                    ->minValue(0.01)
                    ->required()
                    ->prefix('Rp')
                    ->extraInputAttributes(['style' => 'text-align:right;font-variant-numeric:tabular-nums'])
                    ->suffixAction(
                        Forms\Components\Actions\Action::make('fill_remaining')
                            ->label('Isi sisa tagihan')
                            ->icon('heroicon-m-arrow-down-tray')
                            ->tooltip('Isi sebesar sisa tagihan (' . $rp($remaining) . ')')
                            ->visible($remaining > 0)
                            ->action(fn (Forms\Set $set) => $set('amount', $remaining))
                    ),
                Forms\Components\DatePicker::make('paid_at')
                    ->label('Tanggal Bayar')
                    ->default(now())
                    ->maxDate(now())
                    ->required(),
            ]),

            Forms\Components\TextInput::make('notes')->label('Catatan (opsional)')->placeholder('Mis. transfer BCA a.n. pelanggan, bukti terlampir')->maxLength(500),
        ];
    }

    /** Menjalankan "Catat Pembayaran" dan memberi tahu hasilnya; true bila berhasil. */
    public static function recordPaymentFromForm(Invoice $record, array $data): bool
    {
        try {
            app(InvoiceService::class)->addPayment($record, $data['type'], $data['method'], (float) $data['amount'], $data['paid_at'] ?? null, $data['notes'] ?? null, auth()->id());
        } catch (RuntimeException $e) {
            Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();

            return false;
        }

        Notification::make()->title('Pembayaran dicatat.')->success()->send();

        return true;
    }

    /** Menerbitkan invoice draf (Draf menjadi Belum Lunas); true bila berhasil. */
    /** Terbitkan: draf menjadi tagihan resmi; modal menyebut nomor, total, dan akibat penerbitan. */
    public static function configureIssueModal($action)
    {
        return $action
            ->requiresConfirmation()
            ->modalHeading(fn (Invoice $record) => 'Terbitkan invoice ' . $record->invoice_number . '?')
            ->modalDescription(fn (Invoice $record) => 'Total tagihan Rp' . number_format((float) $record->total, 0, ',', '.')
                . '. Tanggal terbit hari ini, dan status menjadi Belum Lunas (atau Lunas bila pembayaran yang tercatat sudah menutup total). '
                . 'Cek dulu harga dan baris produknya.')
            ->modalSubmitActionLabel('Terbitkan invoice')
            ->modalWidth('md');
    }

    /** Void: pembatalan tagihan yang riwayatnya tetap tersimpan; modal menyebut apa yang berubah. */
    public static function configureVoidModal($action)
    {
        return $action
            ->requiresConfirmation()
            ->modalHeading(fn (Invoice $record) => 'Void invoice ' . $record->invoice_number . '?')
            ->modalDescription(fn (Invoice $record) => 'Invoice tidak lagi dihitung sebagai tagihan, tetapi baris dan riwayat pembayarannya tetap tersimpan.'
                . ($record->booking_id && in_array($record->status, ['unpaid', 'paid'], true) ? ' Angka penjualan booking yang bersumber dari invoice ini ikut ditarik kembali.' : '')
                . ((float) $record->amount_paid > 0 ? ' Pembayaran Rp' . number_format((float) $record->amount_paid, 0, ',', '.') . ' sudah tercatat: urus pengembaliannya ke pelanggan.' : ''))
            ->modalSubmitActionLabel('Void invoice')
            ->modalWidth('md');
    }

    public static function issueInvoice(Invoice $record): bool
    {
        try {
            app(InvoiceService::class)->issue($record);
        } catch (RuntimeException $e) {
            Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();

            return false;
        }

        Notification::make()->title('Invoice diterbitkan.')->success()->send();

        return true;
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny()
            && $record->isEditable()
            && (auth()->user()?->hasModuleAction(static::class, 'update', true) ?? false);
    }

    /**
     * hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
     * default FALSE (tetap ketat spt sebelumnya, isFullAccess()-only).
     */
    public static function canDelete($record): bool
    {
        $user = auth()->user();

        $allowed = $user?->isFullAccess()
            || ($user?->hasMenuAccess(static::class) && $user->hasModuleAction(static::class, 'delete', false));

        return $allowed && $record->status === 'draft';
    }

    public static function getEloquentQuery(): Builder
    {
        // GAP DIPERBAIKI 2026-09-25 (audit Invoice) -- 'items' SEBELUMNYA
        // ikut di-eager-load di sini, padahal tidak satu pun kolom tabel
        // index (invoice_number, customer_name, store.name, total,
        // remaining, status) butuh data item. Halaman yang genuinely
        // butuh (cetak PDF) sudah loadMissing(['items', ...]) sendiri
        // (lihat action 'print' di bawah) -- dihapus dari sini supaya
        // listing tidak menarik data item yang tidak dipakai tiap kali
        // dibuka.
        $query = parent::getEloquentQuery()->with(['store', 'customer', 'booking']);
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        // Dua kolom di layar lebar: kiri isi invoice (informasi, pelanggan, produk), kanan ringkasan total dan rincian tagihan.
        return $form->schema([
            Forms\Components\Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
            Forms\Components\Group::make()->columnSpan(['lg' => 2])->schema([
            Forms\Components\Section::make('Informasi Invoice')
                ->description('Toko, referensi booking, dan tanggal tagihan.')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\Select::make('store_id')
                        ->label('Toko')
                        ->relationship('store', 'name')
                        ->default(fn () => auth()->user()?->store_id)
                        ->disabled(fn () => ! (auth()->user()?->isFullAccess() ?? false))
                        ->dehydrated()
                        ->required(),

                    Forms\Components\Select::make('booking_id')
                        ->label('Referensi Booking (opsional)')
                        // BUG DIPERBAIKI 2026-09-25 (audit Invoice): SEBELUMNYA
                        // field ini TIDAK PERNAH dikunci saat edit (sama pola
                        // bug yang diperbaiki lebih dulu di SPK). Invoice
                        // adalah dokumen tagihan finansial — staff bisa tanpa
                        // sengaja mengganti referensi booking-nya setelah
                        // invoice dibuat (& sudah dikirim/dicetak ke
                        // customer), merusak traceability invoice-ke-booking
                        // tanpa jejak audit eksplisit (booking_id TIDAK
                        // termasuk kolom yang di-log, lihat
                        // getActivitylogOptions()). Kalau referensinya
                        // memang salah, buat invoice baru — bukan edit diam-
                        // diam yang tak tercatat.
                        ->disabledOn('edit')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search) => Booking::where('booking_number', 'like', "%{$search}%")
                            ->orWhere('customer_name', 'like', "%{$search}%")
                            ->limit(20)
                            ->get()
                            ->mapWithKeys(fn (Booking $b) => [$b->id => "{$b->booking_number} — {$b->customer_name}"]))
                        ->getOptionLabelUsing(fn ($value) => Booking::find($value)?->booking_number)
                        // Memilih booking menarik data pelanggan dan baris produknya ke form (lihat InvoiceBookingPrefill). Semuanya hanya
                        // isian awal dan tetap bisa diubah manual; harga yang belum ada di booking dikosongkan untuk diisi.
                        ->afterStateUpdated(fn (Forms\Set $set, $state) => static::pullFromBooking($set, $state))
                        ->live()
                        ->suffixAction(
                            Forms\Components\Actions\Action::make('pullFromBooking')
                                ->label('Tarik ulang dari Booking')
                                ->icon('heroicon-o-arrow-path')
                                ->tooltip('Isi ulang pelanggan dan produk dari booking (menimpa isian saat ini)')
                                ->visible(fn (Forms\Get $get, string $operation) => $operation === 'create' && filled($get('booking_id')))
                                ->requiresConfirmation()
                                ->modalHeading('Tarik ulang dari booking?')
                                ->modalDescription('Data pelanggan dan baris produk akan diganti dengan data dari booking. Perubahan manual Anda pada bagian itu hilang.')
                                ->action(fn (Forms\Set $set, Forms\Get $get) => static::pullFromBooking($set, $get('booking_id'))),
                        )
                        ->helperText('Memilih booking mengisi pelanggan dan produk otomatis, dan semuanya tetap bisa diubah. Kosongkan kalau invoice ini tidak terkait booking ("Tanpa Nomor Referensi").'),

                    Forms\Components\DatePicker::make('issue_date')
                        ->label('Tanggal Dibuat')
                        ->default(now())
                        ->required(),

                    Forms\Components\DatePicker::make('due_date')
                        ->label('Jatuh Tempo')
                        ->minDate(fn (Forms\Get $get) => $get('issue_date')),
                ]),

            Forms\Components\Section::make('Informasi Pelanggan')
                ->description('Terisi dari booking atau akun pelanggan, tetap bisa diubah.')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Forms\Components\Select::make('customer_id')
                        ->label('Akun Pelanggan (opsional)')
                        ->relationship('customer', 'name')
                        ->searchable()
                        // Daftar langsung tampil saat diklik (50 pertama); ketik untuk mencari pelanggan lain.
                        ->preload()
                        ->live()
                        ->afterStateUpdated(function (Forms\Set $set, $state) {
                            $customer = Customer::find($state);
                            if ($customer) {
                                $set('customer_name', $customer->name);
                                $set('customer_phone', $customer->phone_number);
                                $set('customer_email', $customer->email);
                            }
                        }),

                    Forms\Components\TextInput::make('customer_name')
                        ->label('Nama Pelanggan')
                        ->required()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('customer_phone')
                        ->label('No. Telepon')
                        ->maxLength(30),

                    Forms\Components\TextInput::make('customer_email')
                        ->label('Email')
                        ->email()
                        ->maxLength(255),

                    Forms\Components\TextInput::make('vehicle_plate')
                        ->label('Plat Nomor')
                        ->maxLength(20)
                        ->dehydrateStateUsing(fn (?string $state) => \App\Support\VehicleFormat::normalizePlate($state)),

                    Forms\Components\TextInput::make('vehicle_name')
                        ->label('Kendaraan')
                        ->maxLength(160),

                    // Ukuran kendaraan menentukan harga produk yang punya harga per ukuran (menu Master Data, Produk). Begitu ukuran dipilih atau diganti,
                    // harga baris yang memakai produk dari daftar otomatis mengikuti; baris tanpa produk dari daftar tidak berubah.
                    Forms\Components\Select::make('vehicle_size')
                        ->label('Ukuran Kendaraan (opsional)')
                        ->options(\App\Services\PriceCalculator::VEHICLE_SIZE_LABELS)
                        ->native(false)
                        ->placeholder('Pilih ukuran')
                        ->live()
                        ->helperText('Harga produk dari daftar otomatis mengikuti ukuran ini. Kosong = harga dasar produk. Harga yang diketik manual pada baris produk akan diganti saat ukuran berubah.')
                        ->afterStateUpdated(function (Forms\Set $set, Forms\Get $get, $state) {
                            $items = $get('items') ?? [];

                            foreach ($items as $key => $row) {
                                $product = filled($row['film_product_id'] ?? null) ? FilmProduct::find($row['film_product_id']) : null;
                                $price = $product ? static::priceForProduct($product, $state, $get('customer_id')) : null;

                                if ($price !== null) {
                                    $items[$key]['price'] = $price;
                                }
                            }

                            $set('items', $items);
                        }),

                    Forms\Components\Textarea::make('billing_address')
                        ->label('Alamat Penagihan')
                        ->rows(2),

                    Forms\Components\Textarea::make('shipping_address')
                        ->label('Alamat Pengiriman')
                        ->rows(2),
                ]),

            Forms\Components\Section::make('Detail Produk')
                ->description('Produk atau jasa yang ditagihkan. Harga diisi manual kalau belum ada di booking.')
                ->schema([
                    // BUKAN ->relationship('items') SENGAJA -- item
                    // disimpan lewat InvoiceService (bukan auto-save
                    // bawaan Filament) supaya nomor invoice + rekalkulasi
                    // total selalu lewat satu jalur resmi, lihat
                    // CreateInvoice/EditInvoice::handleRecordCreation()/
                    // handleRecordUpdate().
                    Forms\Components\Repeater::make('items')
                        ->label('')
                        ->addActionLabel('Tambah Produk')
                        ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                        ->columns(['default' => 2, 'md' => 6])
                        ->live()
                        ->schema([
                            Forms\Components\Select::make('service_type')
                                ->label('Jenis Layanan')
                                ->options(\App\Models\BookingSaleLine::SERVICE_TYPES)
                                ->native(false)
                                ->placeholder('Pilih jenis layanan')
                                ->helperText('Dasar pembagian pendapatan per jenis layanan.')
                                ->live()
                                ->afterStateUpdated(function (Forms\Set $set, Forms\Get $get, $state) {
                                    $current = filled($get('film_product_id')) ? FilmProduct::find($get('film_product_id')) : null;

                                    // Produk yang tidak cocok dengan layanan baru dilepas.
                                    if ($current && isset(self::PRODUCT_TYPES[$state]) && ! in_array($current->product_type, self::PRODUCT_TYPES[$state], true)) {
                                        $set('film_product_id', null);
                                        $current = null;
                                    }

                                    if ($current || ! in_array($state, self::SINGLE_PRODUCT_SERVICES, true)) {
                                        return;
                                    }

                                    $product = $state === 'detailing' ? FilmProduct::detailing() : FilmProduct::premiumWash();

                                    if (! $product) {
                                        return;
                                    }

                                    $set('film_product_id', $product->id);

                                    // Baris kosong diisi dari produk; isian yang sudah ada (termasuk harga 0 paket) tidak diganti.
                                    if (blank($get('name'))) {
                                        $set('name', $product->name);
                                    }

                                    if (blank($get('price'))) {
                                        $set('price', static::priceForProduct($product, $get('../../vehicle_size'), $get('../../customer_id')) ?? $product->base_price);
                                    }
                                })
                                ->columnSpan(['default' => 2, 'md' => 2]),

                            Forms\Components\Select::make('film_product_id')
                                ->label('Produk (opsional)')
                                ->options(fn (Forms\Get $get, $state) => static::productOptions($get('service_type'), $state))
                                ->searchable()
                                ->live()
                                ->columnSpan(2)
                                ->visible(fn (Forms\Get $get) => ! in_array($get('service_type'), self::SINGLE_PRODUCT_SERVICES, true))
                                ->dehydratedWhenHidden()
                                ->afterStateUpdated(function (Forms\Set $set, Forms\Get $get, $state) {
                                    $product = FilmProduct::find($state);
                                    if ($product) {
                                        $set('name', $product->name);
                                        // Harga mengikuti Ukuran Kendaraan invoice (matriks per ukuran), lalu harga dasar produk.
                                        $set('price', static::priceForProduct($product, $get('../../vehicle_size'), $get('../../customer_id')) ?? $product->base_price);
                                    }
                                }),

                            Forms\Components\TextInput::make('name')
                                ->label('Nama')
                                ->required()
                                ->columnSpan(2),

                            // Jual roll utuh (2026-12-29): hanya invoice tanpa booking. Stok berubah saat invoice terbit.
                            Forms\Components\Select::make('scroll_code_id')
                                ->label('Kode Roll (kalau menjual roll)')
                                ->options(fn (Forms\Get $get) => static::rollOptions($get('scroll_code_id')))
                                ->searchable()
                                ->live()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                ->columnSpan(2)
                                ->visible(fn (Forms\Get $get) => blank($get('../../booking_id')))
                                ->afterStateUpdated(function (Forms\Set $set, $state) {
                                    $roll = $state ? \App\Models\ScrollCode::with('filmProduct')->find($state) : null;

                                    if ($roll) {
                                        $set('film_product_id', $roll->film_product_id);
                                        $set('name', trim('Roll ' . ($roll->filmProduct?->name ?? '') . " ({$roll->code})"));
                                        $set('quantity', 1);
                                        $set('unit', 'Roll');
                                    }
                                }),

                            Forms\Components\TextInput::make('quantity')
                                ->label('Jumlah')
                                ->numeric()
                                ->default(1)
                                ->required()
                                // Satu baris = satu roll.
                                ->disabled(fn (Forms\Get $get) => filled($get('scroll_code_id')))
                                ->dehydrated(),

                            Forms\Components\TextInput::make('unit')
                                ->label('Satuan')
                                ->default('Unit'),

                            Forms\Components\TextInput::make('price')
                                ->label('Harga')
                                ->numeric()
                                ->prefix('Rp')
                                ->required()
                                ->columnSpan(['default' => 1, 'md' => 2]),

                            Forms\Components\Grid::make(3)
                                ->schema([
                                    Forms\Components\TextInput::make('discount_percent')
                                        ->label('Diskon')
                                        ->numeric()
                                        ->suffix('%')
                                        ->default(0)
                                        ->minValue(0)
                                        ->maxValue(100)
                                        ->visible(fn (Forms\Get $get) => $get('discount_type') !== 'rp')
                                        ->columnSpan(2),
                                    Forms\Components\TextInput::make('discount_amount')
                                        ->label('Diskon')
                                        ->numeric()
                                        ->prefix('Rp')
                                        ->default(0)
                                        ->minValue(0)
                                        ->maxValue(fn (Forms\Get $get) => round((float) $get('price') * (float) $get('quantity'), 2))
                                        ->validationMessages(['max' => 'Diskon tidak boleh melebihi total baris.'])
                                        ->visible(fn (Forms\Get $get) => $get('discount_type') === 'rp')
                                        ->columnSpan(2),
                                    Forms\Components\Select::make('discount_type')
                                        ->label('Jenis')
                                        ->options(['percent' => '%', 'rp' => 'Rp'])
                                        ->default('percent')
                                        ->selectablePlaceholder(false)
                                        ->live(),
                                ])
                                ->columnSpan(['default' => 1, 'md' => 2]),

                            Forms\Components\TextInput::make('note')
                                ->label('Keterangan baris (opsional)')
                                ->maxLength(255)
                                ->columnSpanFull(),
                        ])
                        ->minItems(1)
                        ->required(),
                ]),

            ]),
            Forms\Components\Group::make()->columnSpan(['lg' => 1])->extraAttributes(['class' => 'qt-aside'])->schema([
            // Perkiraan total yang ikut berubah saat produk, diskon, atau biaya diubah. Rumusnya sama dengan InvoiceService::recalculateTotals();
            // angka resmi tetap dihitung server saat disimpan.
            Forms\Components\Section::make('Ringkasan')
                ->schema([
                    Forms\Components\Placeholder::make('summary')
                        ->hiddenLabel()
                        ->content(function (Forms\Get $get, ?Invoice $record) {
                            $subtotal = collect((array) $get('items'))->sum(fn ($row) => round(
                                (float) ($row['price'] ?? 0) * (float) ($row['quantity'] ?? 0) - \App\Models\InvoiceItem::discountRupiah($row),
                                2
                            ));
                            $discount = match ($get('transaction_discount_type')) {
                                'percent' => round($subtotal * (float) $get('transaction_discount_value') / 100, 2),
                                'rp' => (float) $get('transaction_discount_value'),
                                default => 0.0,
                            };
                            $shipping = (float) $get('shipping_cost');
                            $other = (float) $get('other_cost');
                            $voucher = $get('voucher_claim_id') ? (float) (\App\Models\VoucherClaim::with('voucher:id,discount_amount')->find($get('voucher_claim_id'))?->faceValue() ?? 0) : 0.0;
                            $total = max(0, $subtotal - $discount - $voucher + $shipping + $other);
                            $rp = fn (float $n) => 'Rp' . number_format($n, 0, ',', '.');

                            $row = fn (string $label, string $value, bool $strong = false) => '<div style="display:flex;justify-content:space-between;gap:1rem;padding:.35rem 0;'
                                . ($strong ? 'border-top:1px solid rgba(128,128,128,.25);margin-top:.35rem;padding-top:.75rem;font-weight:700;font-size:1.05rem;' : '')
                                . '"><span>' . e($label) . '</span><span style="font-variant-numeric:tabular-nums;">' . e($value) . '</span></div>';

                            return new \Illuminate\Support\HtmlString(
                                $row('Subtotal', $rp($subtotal))
                                . ($discount > 0 ? $row('Diskon transaksi', '- ' . $rp($discount)) : '')
                                . ($shipping > 0 ? $row('Biaya pengiriman', $rp($shipping)) : '')
                                . ($other > 0 ? $row('Biaya lainnya', $rp($other)) : '')
                                . $row('Total tagihan', $rp($total), true)
                                // Saat mengubah invoice yang sudah ada: yang sudah dibayar dan sisa terhadap total di layar.
                                . ($record?->exists ? $row('Sudah dibayar', $rp((float) $record->amount_paid)) . $row('Sisa tagihan', $rp(max(0, $total - (float) $record->amount_paid)), true) : '')
                            );
                        }),
                ]),

            Forms\Components\Section::make('Rincian Tagihan')
                ->description('Diskon, biaya tambahan, dan catatan di bawah total.')
                ->columns(1)
                ->schema([
                    Forms\Components\Select::make('transaction_discount_type')
                        ->label('Jenis Diskon')
                        ->options(['rp' => 'Rp', 'percent' => '%'])
                        ->native(false)
                        ->live(),

                    Forms\Components\TextInput::make('transaction_discount_value')
                        ->label('Nilai Diskon')
                        ->numeric()
                        ->default(0)
                        ->live(onBlur: true),

                    Forms\Components\TextInput::make('shipping_cost')
                        ->label('Biaya Pengiriman')
                        ->numeric()
                        ->prefix('Rp')
                        ->default(0)
                        ->live(onBlur: true),

                    Forms\Components\TextInput::make('other_cost')
                        ->label('Biaya Lainnya')
                        ->numeric()
                        ->prefix('Rp')
                        ->default(0)
                        ->live(onBlur: true),

                    Forms\Components\Select::make('voucher_claim_id')
                        ->label('Voucher (opsional)')
                        ->native(false)
                        ->searchable()
                        ->live()
                        ->placeholder('Tanpa voucher')
                        ->options(function (Forms\Get $get, ?Invoice $record) {
                            $customerId = $get('customer_id');
                            $phone = $get('customer_phone');
                            $selectedClaimId = $get('voucher_claim_id');

                            return \App\Models\VoucherClaim::query()
                                ->with('voucher:id,name,discount_amount')
                                ->where(function ($q) use ($customerId, $phone, $record, $selectedClaimId) {
                                    $q->where('status', 'active')
                                        ->where(fn ($inner) => $inner
                                            ->when($customerId, fn ($w) => $w->orWhere('customer_id', $customerId))
                                            ->when($phone, fn ($w) => $w->orWhere('walkin_phone', $phone)));
                                    if ($record?->voucher_claim_id) {
                                        $q->orWhere('id', $record->voucher_claim_id);
                                    }
                                    // Voucher yang terisi dari booking harus tetap tampil di pilihan.
                                    if ($selectedClaimId) {
                                        $q->orWhere('id', $selectedClaimId);
                                    }
                                })
                                ->get()
                                ->mapWithKeys(fn ($claim) => [$claim->id => $claim->code . ' · ' . $claim->displayName() . ' (Rp' . number_format($claim->faceValue(), 0, ',', '.') . ')'])
                                ->all();
                        })
                        ->helperText('Hanya voucher aktif milik pelanggan ini. Potongan mengurangi total tagihan; voucher baru ditandai terpakai saat booking selesai.'),

                    Forms\Components\TextInput::make('referral_code')
                        ->label('Kode Referral Partner (opsional)')
                        ->maxLength(50)
                        ->helperText('Poin diberikan ke partner pemilik kode saat booking selesai.'),

                    Forms\Components\Textarea::make('notes')
                        ->label('Keterangan')
                        ->columnSpanFull()
                        ->rows(2),

                    Forms\Components\Textarea::make('terms_conditions')
                        ->label('Syarat dan Ketentuan')
                        ->columnSpanFull()
                        ->rows(2),
                ]),
            ]),
            ]),
        ]);
    }

    /**
     * Isi form Invoice dari sebuah booking (pelanggan, referensi, baris produk). Hanya booking yang boleh dilihat pengguna
     * (BookingResource::getEloquentQuery() membatasi toko). Semua isian tetap bisa diubah manual setelahnya.
     */
    public static function pullFromBooking(Forms\Set $set, mixed $bookingId): void
    {
        if (blank($bookingId)) {
            return;
        }

        $booking = \App\Filament\Resources\BookingResource::getEloquentQuery()->find($bookingId);

        if (! $booking) {
            return;
        }

        foreach (\App\Services\InvoiceBookingPrefill::dataFor($booking) as $key => $value) {
            // Referensi booking dan tanggal tidak ditimpa. Toko ikut hanya untuk akses penuh (staf toko selalu terkunci ke tokonya).
            if (in_array($key, ['booking_id', 'issue_date'], true) || ($key === 'store_id' && ! (auth()->user()?->isFullAccess() ?? false))) {
                continue;
            }

            $set($key, $value);
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Nomor tegas dan bisa disalin, nama pelanggan sebagai keterangan di bawahnya (satu sel).
                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Invoice')
                    ->weight('medium')
                    ->description(fn (Invoice $r) => $r->customer_name)
                    ->searchable(['invoice_number', 'customer_name', 'customer_phone'])
                    ->sortable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('store.name')
                    ->label('Toko')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('issue_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    // Jatuh tempo di bawah tanggal; kalau sudah lewat dan belum lunas, tertulis berapa hari (itu yang perlu ditagih duluan).
                    ->description(function (Invoice $r) {
                        if (! $r->due_date) {
                            return null;
                        }

                        $overdue = in_array($r->status, ['draft', 'unpaid'], true) && $r->due_date->lt(today());

                        return $overdue
                            ? 'Lewat ' . $r->due_date->diffInDays(today()) . ' hari (tempo ' . $r->due_date->translatedFormat('d M') . ')'
                            : 'Jatuh tempo ' . $r->due_date->translatedFormat('d M Y');
                    })
                    ->color(fn (Invoice $r) => in_array($r->status, ['draft', 'unpaid'], true) && $r->due_date?->lt(today()) ? 'danger' : null)
                    ->sortable(),

                Tables\Columns\TextColumn::make('total')
                    ->label('Total')
                    ->formatStateUsing(fn ($state) => 'Rp' . number_format((float) $state, 0, ',', '.'))
                    ->alignEnd()
                    ->sortable(),

                // Sisa tagihan: merah hanya kalau sudah lewat jatuh tempo (yang mendesak); belum jatuh tempo tampil biasa, nol atau void abu-abu.
                Tables\Columns\TextColumn::make('remaining')
                    ->label('Sisa')
                    ->alignEnd()
                    ->getStateUsing(fn (Invoice $r) => 'Rp' . number_format($r->remainingAmount(), 0, ',', '.'))
                    ->color(function (Invoice $r) {
                        if (! in_array($r->status, ['draft', 'unpaid'], true) || $r->remainingAmount() <= 0) {
                            return 'gray';
                        }

                        return $r->due_date?->lt(today()) ? 'danger' : null;
                    })
                    ->weight(fn (Invoice $r) => $r->due_date?->lt(today()) && in_array($r->status, ['draft', 'unpaid'], true) ? 'medium' : null),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'draft' => 'gray',
                        'unpaid' => 'warning',
                        'paid' => 'success',
                        'void' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state) => Invoice::STATUS_LABELS[$state] ?? $state),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('store_id')
                    ->label('Toko')
                    ->searchable()
                    ->preload()
                    ->relationship('store', 'name')
                    ->visible(fn () => auth()->user()?->isFullAccess() ?? false),

                Tables\Filters\Filter::make('issue_range')
                    ->label('Tanggal invoice')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari'),
                        Forms\Components\DatePicker::make('until')->label('Sampai'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('issue_date', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('issue_date', '<=', $d)))
                    ->indicateUsing(function (array $data): array {
                        $out = [];
                        if ($data['from'] ?? null) {
                            $out[] = 'Dari ' . \Illuminate\Support\Carbon::parse($data['from'])->translatedFormat('d M Y');
                        }
                        if ($data['until'] ?? null) {
                            $out[] = 'Sampai ' . \Illuminate\Support\Carbon::parse($data['until'])->translatedFormat('d M Y');
                        }

                        return $out;
                    }),

                // Pilihan (bukan kotak centang) supaya tinggi dan labelnya sejajar dengan isian lain di baris filter.
                Tables\Filters\TernaryFilter::make('jatuh_tempo_lewat')
                    ->label('Jatuh tempo')
                    ->placeholder('Semua')
                    ->trueLabel('Sudah lewat')
                    ->falseLabel('Belum lewat')
                    ->queries(
                        true: fn (Builder $query) => $query->whereIn('status', ['draft', 'unpaid'])->whereNotNull('due_date')->whereDate('due_date', '<', today()),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('due_date')->orWhereDate('due_date', '>=', today())),
                        blank: fn (Builder $query) => $query,
                    ),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(3)
            // Aksi yang paling sering dipakai (Lihat, Ubah, Catat Pembayaran) berupa ikon; sisanya dikelompokkan di menu "...", supaya baris tidak penuh tombol.
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),
                // GAP DIPERBAIKI 2026-09-25 (audit Invoice) -- SEBELUMNYA
                // cuma ada "Tandai Lunas" (langsung set amount_paid =
                // total penuh), tidak ada cara mencatat pembayaran
                // bertahap/DP padahal skema data (amount_paid) sudah
                // mendukungnya. Lihat InvoiceService::recordPayment().
                static::configureIssueModal(Tables\Actions\Action::make('issue'))
                    ->label('Terbitkan')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->iconButton()
                    ->tooltip('Terbitkan invoice')
                    ->visible(fn (Invoice $r) => $r->status === 'draft')
                    ->action(fn (Invoice $r) => static::issueInvoice($r)),

                Tables\Actions\Action::make('record_payment')
                    ->label('Catat Pembayaran')
                    ->icon('heroicon-o-banknotes')
                    ->color('info')
                    ->iconButton()
                    ->tooltip('Catat Pembayaran')
                    ->visible(fn (Invoice $r) => in_array($r->status, ['draft', 'unpaid'], true))
                    ->form(fn (Invoice $r) => static::paymentFormFields($r))
                    ->modalHeading(fn (Invoice $r) => 'Catat pembayaran ' . $r->invoice_number)
                    ->modalWidth('lg')
                    ->modalSubmitActionLabel('Simpan pembayaran')
                    // Tombol simpan di modal berwarna utama (merah Ginnva), bukan biru mengikuti warna tombol pemicunya.
                    ->modalSubmitAction(fn (\Filament\Actions\StaticAction $action) => $action->color('primary'))
                    ->action(fn (Invoice $r, array $data) => static::recordPaymentFromForm($r, $data)),

                Tables\Actions\ActionGroup::make([
                // BUG DIPERBAIKI 2026-09-25 (audit Invoice): canDelete()
                // di atas (baris ~67) SUDAH punya logika otorisasi lengkap
                // (full-access, atau hasModuleAction 'delete', DAN status
                // harus 'draft') tapi TIDAK PERNAH terpasang jadi tombol —
                // dead code, tidak ada cara hapus invoice draft dari UI
                // sama sekali. DeleteAction otomatis menghormati
                // canDelete() static resource ini (Filament v3 memanggilnya
                // sebagai sumber otorisasi kalau tidak ada Policy class
                // terdaftar untuk model Invoice).
                \App\Support\ConfirmModal::delete(
                Tables\Actions\DeleteAction::make(),
                'invoice',
                fn ($record) => $record->invoice_number,
                'Hanya draf yang bisa dihapus. Baris produk dan pembayaran yang sudah tercatat di draf ini ikut terhapus.',
            ),

                static::configureVoidModal(Tables\Actions\Action::make('void'))
                    ->label('Void')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Invoice $r) => $r->status !== 'void' && (auth()->user()?->canVoidInvoices() ?? false))
                    ->action(function (Invoice $r) {
                        abort_unless(auth()->user()?->canVoidInvoices(), 403);

                        try {
                            app(InvoiceService::class)->void($r);
                        } catch (RuntimeException $e) {
                            Notification::make()->title('Gagal')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Invoice di-void.')->success()->send();
                    }),

                Tables\Actions\Action::make('print')
                    ->label('Cetak PDF')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->action(function (Invoice $r) {
                        $r->loadMissing(['items', 'store', 'payments']);
                        $pdf = Pdf::loadView('pdf.invoice', ['invoice' => $r])->setPaper('a4', 'portrait');
                        $filename = str_replace('/', '-', $r->invoice_number) . '.pdf';

                        return response()->streamDownload(fn () => print($pdf->output()), $filename);
                    }),
                ]),
            ]);
    }

    public static function infolist(\Filament\Infolists\Infolist $infolist): \Filament\Infolists\Infolist
    {
        $entry = \Filament\Infolists\Components\TextEntry::class;
        $money = fn ($state) => 'Rp' . number_format((float) $state, 0, ',', '.');

        return $infolist->schema([
            // Dua kolom: kiri pelanggan dan baris produk, kanan status, total, dan catatan.
            \Filament\Infolists\Components\Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                \Filament\Infolists\Components\Group::make()->columnSpan(['lg' => 2])->schema([
                    \Filament\Infolists\Components\Section::make('Pelanggan')
                        ->columns(2)
                        ->schema([
                            $entry::make('customer_name')->label('Nama')->placeholder('—'),
                            $entry::make('customer_phone')->label('Telepon')->placeholder('—'),
                            $entry::make('customer_email')->label('Email')->placeholder('—'),
                            $entry::make('booking.booking_number')->label('Referensi Booking')->placeholder('Tanpa nomor referensi'),
                            $entry::make('billing_address')->label('Alamat Penagihan')->placeholder('—'),
                            $entry::make('shipping_address')->label('Alamat Pengiriman')->placeholder('—'),
                        ]),

                    \Filament\Infolists\Components\Section::make('Detail Produk')
                        ->schema([
                            \Filament\Infolists\Components\ViewEntry::make('items_table')
                                ->hiddenLabel()
                                ->view('filament.infolists.invoice-items'),
                        ]),
                ]),

                \Filament\Infolists\Components\Group::make()->columnSpan(['lg' => 1])->schema([
                    \Filament\Infolists\Components\Section::make('Tagihan')
                        ->columns(1)
                        ->schema([
                            $entry::make('invoice_number')->label('No. Invoice')->copyable(),
                            $entry::make('status')
                                ->label('Status')
                                ->badge()
                                ->color(fn (string $state) => match ($state) {
                                    'draft' => 'gray', 'unpaid' => 'warning', 'paid' => 'success', 'void' => 'danger', default => 'gray',
                                })
                                ->formatStateUsing(fn (string $state) => Invoice::STATUS_LABELS[$state] ?? $state),
                            $entry::make('issue_date')->label('Tanggal Dibuat')->date('d M Y'),
                            $entry::make('due_date')->label('Jatuh Tempo')->date('d M Y')->placeholder('—'),
                            $entry::make('subtotal')->label('Subtotal')->formatStateUsing($money),
                            $entry::make('total')->label('Total Tagihan')->formatStateUsing($money)->weight('bold')->size('lg'),
                            $entry::make('amount_paid')->label('Terbayar')->formatStateUsing($money),
                            $entry::make('sisa')
                                ->label('Sisa Tagihan')
                                ->state(fn (Invoice $record) => $record->remainingAmount())
                                ->formatStateUsing($money)
                                ->weight('bold')
                                ->color(fn (Invoice $record) => in_array($record->status, ['draft', 'unpaid'], true) && $record->remainingAmount() > 0 ? 'danger' : 'gray'),
                        ]),

                    \Filament\Infolists\Components\Section::make('Catatan')
                        ->schema([
                            \Filament\Infolists\Components\RepeatableEntry::make('payments')
                                ->label('Pembayaran')
                                ->columnSpanFull()
                                ->columns(5)
                                ->placeholder('Belum ada pembayaran')
                                ->schema([
                                    $entry::make('paid_at')->label('Tanggal')->date('d M Y'),
                                    $entry::make('type')->label('Jenis')->formatStateUsing(fn ($state) => \App\Models\InvoicePayment::TYPES[$state] ?? $state),
                                    $entry::make('method')->label('Metode')->formatStateUsing(fn ($state) => \App\Models\Booking::PAYMENT_METHOD_LABELS[$state] ?? $state),
                                    $entry::make('amount')->label('Nominal')->formatStateUsing($money),
                                    $entry::make('notes')->label('Catatan')->placeholder('—'),
                                ]),
                            $entry::make('notes')->label('Keterangan')->placeholder('—'),
                            $entry::make('terms_conditions')->label('Syarat dan Ketentuan')->placeholder('—'),
                        ]),
                ]),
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
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'view' => Pages\ViewInvoice::route('/{record}'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
