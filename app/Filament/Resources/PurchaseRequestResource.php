<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PurchaseRequestResource\Pages;
use App\Models\ChartOfAccount;
use App\Models\ConsumableItem;
use App\Models\PurchaseRequest;
use App\Models\RawMaterial;
use App\Models\Store;
use App\Services\PurchaseRequestReceiveService;
use App\Services\PushNotificationService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PurchaseRequestResource extends Resource
{
    protected static ?string $model = PurchaseRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $cluster = \App\Filament\Clusters\InventarisCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- "Permintaan & Memo".
    protected static ?string $navigationGroup = 'Permintaan & Memo';

    protected static ?string $navigationLabel = 'Permohonan Pembelian';

    protected static ?string $modelLabel = 'Permohonan Pembelian';

    protected static ?string $pluralModelLabel = 'Permohonan Pembelian';

    protected static ?int $navigationSort = 90;

    /**
     * Permohonan memuat biaya aktual pembelian, jadi tidak terbuka lewat akses bawaan akun baru (menu_access kosong): hanya akses penuh
     * atau staf yang menunya dicentang eksplisit (audit Permohonan Pembelian, 2026-11-02). Mengajukan butuh izin Tambah, mengubah
     * (selagi menunggu) butuh izin Ubah, melihat biaya aktual butuh izin Lihat. Setujui/Tolak tetap hanya akses penuh; pemohon selalu
     * boleh membatalkan permohonannya sendiri selagi menunggu.
     */
    public static function canViewAny(): bool
    {
        return auth()->user()?->hasExplicitMenuAccess(static::class) ?? false;
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    public static function canSeeCost(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->isFullAccess() || $user->hasModuleAction(static::class, 'view', false));
    }

    /**
     * SEBELUMNYA tidak ada override sama sekali di sini dan tidak ada
     * PurchaseRequestPolicy terdaftar — canCreate()/canEdit()/canDelete()
     * bawaan Resource selalu FALSE untuk siapa pun tanpa policy
     * (default-deny Laravel). Sama bug class dengan Resource lain di
     * modul Inventaris (audit-audit sebelumnya). Akibatnya CreateAction,
     * EditAction (sudah ada guard ->visible(status==='pending')), dan
     * DeleteAction (sudah ada guard ->visible(isFullAccess() &&
     * status==='pending')) semuanya tidak pernah muncul. Aksi
     * approve/reject/fulfill AMAN dari bug ini — semuanya Action custom
     * yang di-gate manual lewat ->visible() inline, bukan lewat
     * canEdit()/canDelete() bawaan Filament.
     *
     * canCreate()/canEdit() dibiarkan seluas canViewAny() — tidak ada
     * ->visible() tambahan untuk Create, dan guard status di EditAction
     * sudah cukup sebagai pembatas sendiri. canDelete() dibatasi
     * isFullAccess() (menyamai guard ->visible() yang SUDAH ada eksplisit
     * di DeleteAction).
     */
    public static function canCreate(): bool
    {
        return static::canViewAny() && auth()->user()->hasModuleAction(static::class, 'create', false);
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny()
            && auth()->user()->hasModuleAction(static::class, 'update', false)
            && (($record?->status ?? 'pending') === 'pending');
    }

    /**
     * hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
     * default FALSE (tetap ketat spt sebelumnya, isFullAccess()-only).
     */
    public static function canDelete($record): bool
    {
        $user = auth()->user();

        return ($user?->isFullAccess() ?? false)
            || (static::canViewAny() && $user->hasModuleAction(static::class, 'delete', false));
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('group:id,group_number');
        $user  = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        $isSuperAdmin = auth()->user()?->isFullAccess();

        return $form->schema(\App\Support\FormLayout::twoOne([
            Forms\Components\Section::make('Detail Permohonan')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('store_id')
                        ->label('Toko / Workshop')
                        ->options(fn () => Store::where('is_active', true)->pluck('name', 'id'))
                        ->searchable()
                        ->required()
                        ->default(fn () => $isSuperAdmin ? null : auth()->user()?->store_id)
                        ->disabled(! $isSuperAdmin)
                        ->dehydrated(),

                    Forms\Components\Select::make('item_type')
                        ->label('Jenis Barang')
                        ->options(\App\Support\HiddenInventoryTypes::filter([
                            'raw_material'    => 'Bahan Baku (restock)',
                            'consumable_item' => 'Barang Habis Pakai (restock)',
                            'asset'           => 'Aset Baru (belum ada di katalog)',
                            'other'           => 'Lainnya (barang di luar stok inventori)',
                        ]))
                        ->in(\App\Support\HiddenInventoryTypes::allowed(['raw_material', 'consumable_item', 'asset', 'other']))
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Forms\Set $set) => $set('item_id', null)),

                    // Bahan Baku/Barang Habis Pakai: pilih dari katalog yang
                    // sudah ada (restock) — nama & satuan diambil OTOMATIS
                    // dari baris katalognya saat disimpan (lihat
                    // CreatePurchaseRequest), bukan diketik manual, supaya
                    // tidak mungkin typo beda dari nama aslinya di stok.
                    Forms\Components\Select::make('item_id')
                        ->label('Barang')
                        ->visible(fn (Forms\Get $get) => in_array($get('item_type'), ['raw_material', 'consumable_item']))
                        ->required(fn (Forms\Get $get) => in_array($get('item_type'), ['raw_material', 'consumable_item']))
                        ->searchable()
                        ->options(fn (Forms\Get $get) => match ($get('item_type')) {
                            'raw_material'    => RawMaterial::active()->stocked()->orderBy('name')->pluck('name', 'id'),
                            'consumable_item' => ConsumableItem::active()->orderBy('name')->pluck('name', 'id'),
                            default           => [],
                        })
                        ->in(fn (Forms\Get $get, ?PurchaseRequest $record) => static::allowedItemIds($get('item_type'), $record))
                        // Satu barang satu permohonan terbuka (menunggu/disetujui), sama dengan tombol Minta Beli dan pengajuan dari mobile.
                        ->rule(fn (Forms\Get $get, ?PurchaseRequest $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                            $type = $get('item_type');

                            if (! in_array($type, ['raw_material', 'consumable_item'], true) || ! filled($value)) {
                                return;
                            }

                            $open = PurchaseRequest::withoutGlobalScopes()
                                ->where('item_type', $type)
                                ->where('item_id', $value)
                                ->whereIn('status', ['pending', 'approved'])
                                ->when($record, fn ($q) => $q->where('id', '!=', $record->id))
                                ->first();

                            if ($open) {
                                $fail("Sudah ada permohonan untuk barang ini ({$open->request_number}, status " . ($open->status === 'approved' ? 'disetujui' : 'menunggu') . ').');
                            }
                        }),

                    // Aset baru: belum ada baris katalognya, jadi nama
                    // diketik manual di sini.
                    Forms\Components\TextInput::make('item_name')
                        ->label('Nama Barang / Aset yang Diminta')
                        ->visible(fn (Forms\Get $get) => in_array($get('item_type'), ['asset', 'other'], true))
                        ->required(fn (Forms\Get $get) => in_array($get('item_type'), ['asset', 'other'], true))
                        ->maxLength(255),

                    // Lainnya: barang di luar stok inventori, jadi satuannya diketik bebas (Bahan Baku mengambil satuan dari katalog).
                    Forms\Components\TextInput::make('unit')
                        ->label('Satuan')
                        ->placeholder('Mis. buah, paket, lembar')
                        ->visible(fn (Forms\Get $get) => $get('item_type') === 'other')
                        ->maxLength(30),

                    Forms\Components\TextInput::make('quantity')
                        ->label('Jumlah')
                        ->numeric()
                        ->minValue(0.01)
                        ->required()
                        ->default(1),

                    Forms\Components\Textarea::make('reason')
                        ->label('Alasan / Catatan')
                        ->placeholder('Contoh: stok tinggal 2 liter, dipakai rata-rata 5 liter/minggu')
                        ->rows(2)
                        ->columnSpanFull(),
                ]),
        ], [
            // Hanya di halaman Lihat/Ubah: riwayat pemrosesan permohonan.
            Forms\Components\Section::make('Proses Permohonan')
                ->columns(1)
                ->visible(fn (?PurchaseRequest $record) => $record !== null)
                ->schema([
                    Forms\Components\Placeholder::make('p_status')->label('Status')
                        ->content(fn (?PurchaseRequest $record) => static::statusLabel((string) $record?->status)),
                    Forms\Components\Placeholder::make('p_requester')->label('Diajukan Oleh')
                        ->content(fn (?PurchaseRequest $record) => ($record?->requester?->name ?? '—') . ($record?->created_at ? ' · ' . $record->created_at->format('d M Y H:i') : '')),
                    Forms\Components\Placeholder::make('p_reviewer')->label('Ditinjau Oleh')
                        ->content(fn (?PurchaseRequest $record) => $record?->reviewer ? $record->reviewer->name . ($record->reviewed_at ? ' · ' . $record->reviewed_at->format('d M Y H:i') : '') : '—'),
                    Forms\Components\Placeholder::make('p_note')->label('Catatan Peninjau')
                        ->content(fn (?PurchaseRequest $record) => $record?->review_note ?: '—'),
                    Forms\Components\Placeholder::make('p_approved')->label('Jumlah Disetujui')
                        ->content(fn (?PurchaseRequest $record) => $record === null || $record->quantity_approved === null
                            ? ($record?->status === 'pending' ? 'Belum ditinjau' : 'Sama dengan yang diminta')
                            : rtrim(rtrim(number_format((float) $record->quantity_approved, 2, ',', '.'), '0'), ',') . ($record->unit ? " {$record->unit}" : '')),
                    Forms\Components\Placeholder::make('p_received')->label('Jumlah Diterima')
                        ->content(fn (?PurchaseRequest $record) => $record?->quantity_received === null
                            ? '—'
                            : rtrim(rtrim(number_format((float) $record->quantity_received, 2, ',', '.'), '0'), ',') . ($record->unit ? " {$record->unit}" : '')
                                . ($record->fulfilled_at ? ' · ' . $record->fulfilled_at->format('d M Y') : '')),
                    Forms\Components\Placeholder::make('p_cost')->label('Biaya Aktual')
                        ->visible(fn () => static::canSeeCost())
                        ->content(fn (?PurchaseRequest $record) => $record?->actual_cost === null ? '—' : 'Rp ' . number_format((float) $record->actual_cost, 0, ',', '.')),
                    Forms\Components\Placeholder::make('p_recorded')->label('Tercatat ke Stok/Aset')
                        ->content(fn (?PurchaseRequest $record) => $record?->stock_recorded_at ? 'Ya, ' . $record->stock_recorded_at->format('d M Y H:i') : 'Belum'),
                ]),
        ]));
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'pending'   => 'Menunggu Persetujuan',
            'approved'  => 'Disetujui',
            'rejected'  => 'Ditolak',
            'fulfilled' => 'Terpenuhi',
            'cancelled' => 'Dibatalkan',
            default     => $status,
        };
    }

    /** Id barang yang boleh dipilih: yang aktif, ditambah barang yang sudah tercatat di permohonan ini (supaya permohonan lama tetap bisa disimpan). */
    public static function allowedItemIds(?string $type, ?PurchaseRequest $record): array
    {
        $ids = match ($type) {
            'raw_material'    => RawMaterial::active()->stocked()->pluck('id')->all(),
            'consumable_item' => ConsumableItem::active()->pluck('id')->all(),
            default           => [],
        };

        if ($record !== null && $record->item_type === $type && $record->item_id !== null) {
            $ids[] = (int) $record->item_id;
        }

        return $ids;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('request_number')
                    ->label('No. Permohonan')
                    ->searchable()
                    ->weight('semibold'),

                // Nomor induk (PP-...) bila permohonan diajukan bersama barang lain; kosong untuk permohonan satu barang dan data lama.
                Tables\Columns\TextColumn::make('group.group_number')
                    ->label('Permohonan Induk')
                    ->placeholder('—')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('item_name')
                    ->label('Barang')
                    ->searchable()
                    ->description(fn (PurchaseRequest $record) => match ($record->item_type) {
                        'raw_material'    => 'Bahan Baku',
                        'consumable_item' => 'Barang Habis Pakai',
                        'asset'           => 'Aset Baru',
                        'other'           => 'Lainnya',
                        default           => null,
                    }),

                Tables\Columns\TextColumn::make('quantity')->alignEnd()
                    ->label('Jumlah')
                    ->formatStateUsing(fn (PurchaseRequest $record) => rtrim(rtrim(number_format((float) $record->quantity, 2, ',', '.'), '0'), ',') . ($record->unit ? " {$record->unit}" : ''))
                    ->description(fn (PurchaseRequest $record) => $record->quantity_approved !== null
                        ? 'Disetujui ' . rtrim(rtrim(number_format((float) $record->quantity_approved, 2, ',', '.'), '0'), ',') . ($record->unit ? " {$record->unit}" : '')
                        : null),

                Tables\Columns\IconColumn::make('stock_recorded_at')
                    ->label('Tercatat (Stok/Aset)')
                    ->boolean()
                    ->getStateUsing(fn (PurchaseRequest $record) => $record->stock_recorded_at !== null)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('quantity_received')->alignEnd()
                    ->label('Diterima')
                    ->formatStateUsing(fn (PurchaseRequest $record) => $record->quantity_received === null
                        ? null
                        : rtrim(rtrim(number_format((float) $record->quantity_received, 2, ',', '.'), '0'), ',') . ' ' . $record->unit)
                    ->placeholder('—')
                    ->color(fn (PurchaseRequest $record) => $record->shortfall() !== null ? 'warning' : null)
                    ->description(fn (PurchaseRequest $record) => $record->shortfall() !== null
                        ? 'Kurang ' . rtrim(rtrim(number_format($record->shortfall(), 2, ',', '.'), '0'), ',') . ' ' . $record->unit
                        : null),

                Tables\Columns\TextColumn::make('store.name')
                    ->label('Toko')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'pending' => 'warning',
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => static::statusLabel($state)),

                Tables\Columns\TextColumn::make('actual_cost')->alignEnd()
                    ->label('Biaya Aktual')
                    ->visible(fn () => static::canSeeCost())
                    ->money('IDR', locale: 'id')
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('requester.name')
                    ->label('Diajukan Oleh')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Tanggal')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'pending'   => 'Menunggu Persetujuan',
                        'approved'  => 'Disetujui',
                        'rejected'  => 'Ditolak',
                        'fulfilled' => 'Terpenuhi',
                        'cancelled' => 'Dibatalkan',
                    ]),

                Tables\Filters\Filter::make('mine')
                    ->label('Permohonan Saya')
                    ->query(fn (Builder $query) => $query->where('requested_by', auth()->id())),

                Tables\Filters\Filter::make('created_between')
                    ->label('Tanggal Diajukan')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari Tanggal'),
                        Forms\Components\DatePicker::make('until')->label('Sampai Tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date))),

                // Dibandingkan dengan jumlah yang berlaku (yang disetujui bila diturunkan, selain itu yang diminta).
                Tables\Filters\Filter::make('short_received')
                    ->label('Diterima kurang dari diminta')
                    ->query(fn (Builder $query) => $query->whereNotNull('quantity_received')->whereRaw('quantity_received < COALESCE(quantity_approved, quantity)')),

                Tables\Filters\SelectFilter::make('item_type')
                    ->label('Jenis Barang')
                    ->options(\App\Support\HiddenInventoryTypes::filter([
                        'raw_material'    => 'Bahan Baku',
                        'consumable_item' => 'Barang Habis Pakai',
                        'asset'           => 'Aset Baru',
                        'other'           => 'Lainnya',
                    ])),

                Tables\Filters\SelectFilter::make('store_id')
                    ->label('Toko')
                    ->searchable()
                    ->preload()
                    ->relationship('store', 'name')
                    ->visible(fn () => auth()->user()?->isFullAccess()),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),

                Tables\Actions\Action::make('cancel')
                    ->label('Batalkan')
                    ->icon('heroicon-o-x-mark')
                    ->iconButton()
                    ->tooltip('Batalkan')
                    ->color('gray')
                    ->visible(fn (PurchaseRequest $record) => $record->status === 'pending'
                        && (auth()->user()?->isFullAccess() || auth()->id() === $record->requested_by))
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan permohonan ini?')
                    ->modalDescription('Permohonan yang dibatalkan tidak diproses lagi. Ajukan permohonan baru kalau barangnya masih diperlukan.')
                    ->action(function (PurchaseRequest $record) {
                        $processed = DB::transaction(function () use ($record) {
                            $locked = PurchaseRequest::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

                            if ($locked->status !== 'pending') {
                                return true;
                            }

                            $locked->update(['status' => 'cancelled']);

                            return false;
                        });

                        if ($processed) {
                            Notification::make()->title('Permohonan sudah diproses')->warning()->send();

                            return;
                        }

                        Notification::make()->title('Permohonan dibatalkan')->success()->send();
                    }),

                Tables\Actions\Action::make('approve')
                    ->label('Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->iconButton()
                    ->tooltip('Setujui')
                    ->color('success')
                    ->visible(fn (PurchaseRequest $record) => auth()->user()?->isFullAccess()
                        && $record->status === 'pending')
                    ->modalHeading(fn (PurchaseRequest $record) => "Setujui {$record->request_number}?")
                    ->modalDescription('Jumlah yang disetujui boleh lebih kecil dari yang diminta; jumlah awal tetap tercatat.')
                    ->form(fn (PurchaseRequest $record) => [
                        Forms\Components\TextInput::make('quantity_approved')
                            ->label('Jumlah yang Disetujui')
                            ->numeric()
                            ->required()
                            ->minValue(0.01)
                            ->maxValue((float) $record->quantity)
                            ->default((float) $record->quantity)
                            ->suffix($record->unit)
                            ->helperText('Diminta: ' . rtrim(rtrim(number_format((float) $record->quantity, 2, ',', '.'), '0'), ',') . ($record->unit ? " {$record->unit}" : '') . '.'),
                    ])
                    ->action(function (PurchaseRequest $record, array $data) {
                        // Logikanya satu pintu di PurchaseRequestDecisionService (dipakai juga oleh Pusat Persetujuan): status dicek ulang pada
                        // baris yang dikunci, jadi klik ganda atau dua pemutus bersamaan aman.
                        try {
                            app(\App\Services\PurchaseRequestDecisionService::class)->approve($record->id, auth()->user(), (float) $data['quantity_approved']);
                        } catch (\RuntimeException $e) {
                            Notification::make()
                                ->title(str_contains($e->getMessage(), 'sudah diproses') ? 'Permohonan sudah diproses' : 'Gagal menyetujui')
                                ->body(str_contains($e->getMessage(), 'sudah diproses') ? null : $e->getMessage())
                                ->warning()->send();

                            return;
                        }

                        Notification::make()->title('Permohonan disetujui')->success()->send();
                    }),

                Tables\Actions\Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->iconButton()
                    ->tooltip('Tolak')
                    ->color('danger')
                    ->visible(fn (PurchaseRequest $record) => auth()->user()?->isFullAccess()
                        && $record->status === 'pending')
                    ->form([
                        Forms\Components\Textarea::make('review_note')
                            ->label('Alasan Ditolak')
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (PurchaseRequest $record, array $data) {
                        try {
                            app(\App\Services\PurchaseRequestDecisionService::class)->reject($record->id, auth()->user(), (string) $data['review_note']);
                        } catch (\RuntimeException $e) {
                            Notification::make()
                                ->title(str_contains($e->getMessage(), 'sudah diproses') ? 'Permohonan sudah diproses' : 'Gagal menolak')
                                ->body(str_contains($e->getMessage(), 'sudah diproses') ? null : $e->getMessage())
                                ->warning()->send();

                            return;
                        }

                        Notification::make()->title('Permohonan ditolak')->warning()->send();
                    }),

                // Sengaja TIDAK bikin movement stok otomatis di sini — staff
                // tetap catat stok masuk lewat "Catat Stok" yang sudah ada
                // begitu barang benar-benar sampai, baru tandai Terpenuhi
                // (lihat catatan migration create_purchase_requests_table).
                Tables\Actions\Action::make('fulfill')
                    ->label('Tandai Terpenuhi')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->color('gray')
                    ->visible(fn (PurchaseRequest $record) => static::canReceive($record, auth()->user()))
                    ->form([
                        // Jumlah yang benar-benar sampai (audit ACCURATE 5): terlihat di daftar sebagai Diterima dan Kurang.
                        Forms\Components\TextInput::make('quantity_received')
                            ->label('Jumlah Diterima')
                            ->numeric()
                            ->required()
                            ->minValue(0.01)
                            ->default(fn (PurchaseRequest $record) => $record->effectiveQuantity())
                            ->suffix(fn (PurchaseRequest $record) => $record->unit)
                            ->helperText('Isi sesuai barang yang benar-benar sampai. Kalau kurang dari yang diminta, ajukan permohonan baru untuk sisanya.'),

                        // Penerimaan sekaligus jadi stok masuk (batch baru), supaya "terpenuhi" tidak berbeda dengan stok di gudang.
                        // Hanya bagi yang memang boleh mengubah stok barang itu; matikan bila barangnya sudah dicatat lewat Catat Stok.
                        Forms\Components\Toggle::make('record_stock')
                            ->label('Catat sebagai stok masuk sekarang')
                            ->default(fn (PurchaseRequest $record) => static::canRecordStock($record))
                            ->visible(fn (PurchaseRequest $record) => static::canRecordStock($record))
                            ->live()
                            ->helperText('Stok bertambah sebesar Jumlah Diterima sebagai batch baru. Matikan kalau barang sudah dicatat masuk lewat Catat Stok, supaya tidak tercatat dua kali.'),

                        Forms\Components\DatePicker::make('expiry_date')
                            ->label('Tanggal Kedaluwarsa Batch Ini (opsional)')
                            ->native(false)
                            ->displayFormat('d M Y')
                            ->visible(fn (PurchaseRequest $record, Forms\Get $get) => $record->item_type === 'raw_material'
                                && static::canRecordStock($record)
                                && (bool) $get('record_stock')),

                        // actual_cost BARU diisi di sini (bukan saat
                        // permohonan diajukan) — harga aktual baru pasti
                        // setelah barang benar-benar dibeli, dipakai
                        // PurchaseRequestPostingService untuk jurnal
                        // Persediaan/Aset otomatis.
                        // Permohonan Aset Baru: terima barangnya sekaligus daftarkan ke Aset Tetap (satu aset per unit, kode QR masing-masing).
                        Forms\Components\Toggle::make('register_asset')
                            ->label('Daftarkan sebagai Aset Tetap sekarang')
                            ->default(fn (PurchaseRequest $record) => static::canRegisterAsset($record))
                            ->visible(fn (PurchaseRequest $record) => static::canRegisterAsset($record))
                            ->helperText('Satu aset per unit yang diterima, harganya dari Total Biaya Aktual dibagi rata. Matikan kalau aset sudah didaftarkan manual.'),

                        Forms\Components\TextInput::make('actual_cost')
                            ->label('Total Biaya Aktual')
                            ->numeric()
                            ->required(fn () => (bool) config('features.finance'))
                            ->minValue(0.01)
                            ->prefix('Rp')
                            ->helperText(fn () => config('features.finance')
                                ? 'Dipakai untuk mencatat jurnal Persediaan/Aset otomatis (Kredit Hutang Usaha).'
                                : 'Opsional. Hanya catatan; pembukuan dilakukan di Accurate.'),

                        Forms\Components\Select::make('supplier_id')
                            ->label('Supplier')
                            ->options(fn () => \App\Models\Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->default(function (PurchaseRequest $record) {
                                $preferred = $record->resolveItem()?->preferredSupplier;

                                return $preferred?->is_active ? $preferred->id : null;
                            })
                            ->searchable()
                            ->required(fn () => (bool) config('features.finance'))
                            // Membuat supplier baru butuh izin Tambah di menu Supplier, bukan sekadar bisa membuka form ini.
                            ->createOptionAction(fn (\Filament\Forms\Components\Actions\Action $action) => $action->visible(\App\Filament\Resources\SupplierResource::canCreate()))
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')->label('Nama Supplier')->required()->maxLength(255),
                            ])
                            ->createOptionUsing(fn (array $data) => \App\Models\Supplier::findOrCreateByName($data['name'], $data)->getKey())
                            ->helperText('Dipakai untuk mencatat tagihan ini di menu Hutang Usaha. Supplier baru bisa langsung dibuat di sini.'),

                        Forms\Components\DatePicker::make('due_date')
                            ->label('Jatuh Tempo (opsional)')
                            ->visible(fn () => (bool) config('features.finance'))
                            ->native(false),

                        Forms\Components\Select::make('chart_of_account_id')
                            ->label('Akun Aset Tetap Tujuan')
                            ->visible(fn (PurchaseRequest $record) => config('features.finance') && $record->item_type === 'asset')
                            ->required(fn (PurchaseRequest $record) => config('features.finance') && $record->item_type === 'asset')
                            ->options(fn () => ChartOfAccount::whereHas('parent', fn ($q) => $q->where('code', '1200'))
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(fn (ChartOfAccount $a) => [$a->id => $a->display_name]))
                            ->searchable()
                            ->helperText('Permohonan jenis "Aset Baru" belum punya baris Aset tersendiri — pilih akun Aset Tetap yang sesuai secara manual.'),
                    ])
                    ->requiresConfirmation()
                    ->modalDescription('Pastikan barang sudah dicatat masuk lewat "Catat Stok" sebelum menandai ini terpenuhi.')
                    ->action(function (PurchaseRequest $record, array $data) {
                        try {
                            app(PurchaseRequestReceiveService::class)->receive(
                                $record,
                                $data,
                                auth()->user(),
                                static::canRecordStockBy($record),
                                \App\Filament\Resources\AssetResource::canCreate()
                            );
                        } catch (RuntimeException $e) {
                            Notification::make()
                                ->title('Gagal menandai terpenuhi')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        $record->refresh();

                        Notification::make()
                            ->title('Permohonan ditandai terpenuhi')
                            ->body($record->stock_recorded_at ? ($record->item_type === 'asset' ? 'Aset sudah didaftarkan ke menu Aset Tetap.' : 'Stok bertambah sesuai jumlah yang diterima.') : null)
                            ->success()
                            ->send();
                    }),

                Tables\Actions\EditAction::make()
                    ->iconButton()
                    ->tooltip('Ubah')
                    ->visible(fn (PurchaseRequest $record) => $record->status === 'pending'),

                Tables\Actions\DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Hapus')
                    ->visible(fn (PurchaseRequest $record) => auth()->user()?->isFullAccess()
                        && $record->status === 'pending'),
            ])
            // Keputusan sekaligus (2026-11-23): untuk permohonan banyak barang, pilih barisnya lalu setujui atau tolak bersama. Tiap baris tetap
            // diputuskan lewat PurchaseRequestDecisionService (status dicek ulang pada baris yang dikunci); yang sudah diproses dilewati.
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('approve_selected')
                        ->label('Setujui yang Dipilih')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                        ->requiresConfirmation()
                        ->modalDescription('Setiap baris disetujui sebesar jumlah yang diminta. Untuk menyetujui jumlah lebih kecil, setujui barisnya satu per satu.')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (\Illuminate\Support\Collection $records) {
                            $done = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if ($record->status !== 'pending') {
                                    $skipped++;

                                    continue;
                                }

                                try {
                                    app(\App\Services\PurchaseRequestDecisionService::class)->approve($record->id, auth()->user(), (float) $record->quantity);
                                    $done++;
                                } catch (\RuntimeException $e) {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title("{$done} permohonan disetujui")
                                ->body($skipped > 0 ? "{$skipped} dilewati karena sudah diproses." : null)
                                ->success()->send();
                        }),

                    Tables\Actions\BulkAction::make('reject_selected')
                        ->label('Tolak yang Dipilih')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn () => auth()->user()?->isFullAccess() ?? false)
                        ->form([
                            Forms\Components\Textarea::make('review_note')->label('Alasan Ditolak')->required()->rows(2),
                        ])
                        ->deselectRecordsAfterCompletion()
                        ->action(function (\Illuminate\Support\Collection $records, array $data) {
                            $done = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if ($record->status !== 'pending') {
                                    $skipped++;

                                    continue;
                                }

                                try {
                                    app(\App\Services\PurchaseRequestDecisionService::class)->reject($record->id, auth()->user(), (string) $data['review_note']);
                                    $done++;
                                } catch (\RuntimeException $e) {
                                    $skipped++;
                                }
                            }

                            Notification::make()
                                ->title("{$done} permohonan ditolak")
                                ->body($skipped > 0 ? "{$skipped} dilewati karena sudah diproses." : null)
                                ->warning()->send();
                        }),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * "Tandai Terpenuhi" boleh sekaligus mencatat stok masuk bila barangnya masih ada, belum pernah dicatat dari permohonan ini, dan
     * akun ini memang boleh mengubah stok barang itu (Bahan Baku / Barang Habis Pakai), sebab pemohon belum tentu punya izin itu.
     */
    public static function canRecordStock(PurchaseRequest $record): bool
    {
        if ($record->stock_recorded_at !== null || ! in_array($record->item_type, ['raw_material', 'consumable_item'], true)) {
            return false;
        }

        $item = $record->resolveItem();

        if ($item === null) {
            return false;
        }

        return static::canRecordStockBy($record);
    }

    /**
     * Siapa yang boleh menerima barang (Tandai Terpenuhi / Terima Barang di mobile): pemohon, akses penuh, dan staf gudang yang
     * dicentang izin Ubah pada menu ini di toko yang sama (pemohon sering bukan orang yang memegang barang saat datang).
     */
    public static function canReceive(PurchaseRequest $record, ?\App\Models\User $user): bool
    {
        if ($user === null || $record->status !== 'approved') {
            return false;
        }

        return $user->isFullAccess()
            || (int) $user->id === (int) $record->requested_by
            || ($user->hasModuleAction(static::class, 'update', false) && (int) $user->store_id === (int) $record->store_id);
    }

    /** Izin akun ini mengubah stok barang itu (tanpa memeriksa apakah permohonan masih bisa mencatat stok). */
    public static function canRecordStockBy(PurchaseRequest $record): bool
    {
        $item = $record->resolveItem();

        return match (true) {
            $item instanceof \App\Models\RawMaterial => \App\Filament\Resources\RawMaterialResource::canEdit($item),
            $item instanceof \App\Models\ConsumableItem => \App\Filament\Resources\ConsumableItemResource::canEdit($item),
            default => false,
        };
    }

    /** Permohonan Aset Baru yang terpenuhi boleh sekaligus didaftarkan ke Aset Tetap, bila belum dan akun ini boleh menambah aset. */
    public static function canRegisterAsset(PurchaseRequest $record): bool
    {
        return $record->item_type === 'asset'
            && $record->stock_recorded_at === null
            && \App\Filament\Resources\AssetResource::canCreate();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', 'pending')->count();

        return $count > 0 ? (string) $count : null;
    }

    protected static ?string $navigationBadgeColor = 'warning';

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\RelationManagers\ActivityHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListPurchaseRequests::route('/'),
            'create' => Pages\CreatePurchaseRequest::route('/create'),
            'view'   => Pages\ViewPurchaseRequest::route('/{record}'),
            'edit'   => Pages\EditPurchaseRequest::route('/{record}/edit'),
        ];
    }
}
