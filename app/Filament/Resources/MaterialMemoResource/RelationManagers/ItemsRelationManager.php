<?php

namespace App\Filament\Resources\MaterialMemoResource\RelationManagers;

use App\Models\ConsumableItem;
use App\Models\InventoryItem;
use App\Models\MaterialMemoItem;
use App\Models\FilmProduct;
use App\Models\RawMaterial;
use App\Models\ScrollCode;
use App\Models\ScrollCodeOffcut;
use App\Services\MaterialMemoStockService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Barang di Memo Ini';

    /**
     * Baris di sini TIDAK boleh diedit/dihapus lewat form biasa —
     * insert/update-nya SELALU lewat action custom di bawah (add_item /
     * return_item / edit_qty / delete_item) supaya selalu dibarengi
     * pencatatan pergerakan stok yang benar, lewat MaterialMemoStockService
     * yang SAMA PERSIS dipakai app mobile — bukan salinan logika sendiri.
     * isReadOnly() cuma matikan Create/Edit/Delete bawaan, action custom
     * tetap jalan.
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Produk Film yang resepnya bisa dipakai auto-isi memo ini:
     * varian film yang dipasang (film_product_id) + produk "Detailing"
     * kalau booking-nya ber-product_detailing + produk "Premium Wash"
     * kalau ber-product_premium_wash. Di-unique per id supaya kalau
     * kebetulan film_product_id itu SVC-DETAILING/SVC-PREMIUM-WASH
     * sendiri tidak dobel.
     */
    protected function recipeSourceProducts(): Collection
    {
        $booking = $this->getOwnerRecord()->booking;

        if ($booking === null) {
            return collect();
        }

        return collect([
            $booking->filmProduct,
            $booking->product_detailing ? FilmProduct::detailing() : null,
            $booking->product_premium_wash ? FilmProduct::premiumWash() : null,
        ])->filter()->unique('id')->values();
    }

    protected function scrollCodeFor(MaterialMemoItem $record): ?ScrollCode
    {
        $scrollCodeId = InventoryItem::find($record->item_id)?->scroll_code_id;

        return $scrollCodeId ? ScrollCode::find($scrollCodeId) : null;
    }

    private function usesOpened(Forms\Get $get): bool
    {
        return $get('item_type') === 'raw_material' && $get('use_opened')
            && \App\Filament\Support\OpenPackHint::available($get('raw_material_id'), $this->getOwnerRecord()->store_id);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('item_name')
            ->columns([
                Tables\Columns\BadgeColumn::make('item_type')
                    ->label('Jenis')
                    ->colors([
                        'primary' => 'raw_material',
                        'warning' => 'consumable_item',
                        'success' => 'inventory_item',
                        'gray' => 'offcut',
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'raw_material' => 'Bahan Baku',
                        'consumable_item' => 'Habis Pakai',
                        'inventory_item' => 'PPF/WF',
                        'offcut' => 'Potongan Sisa',
                        default => $state,
                    }),
                Tables\Columns\TextColumn::make('item_name')
                    ->label('Nama Barang')
                    ->wrap(),
                Tables\Columns\TextColumn::make('car_part')
                    ->label('Bagian Mobil')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('qty_taken')->alignEnd()
                    ->label('Diambil')
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—' : number_format((float) $state, 2) . ' ' . $record->unit)
                    ->description(fn (MaterialMemoItem $record) => self::mixedLabel($record, $record->qty_taken)),
                Tables\Columns\TextColumn::make('qty_returned')->alignEnd()
                    ->label('Dikembalikan')
                    ->placeholder('Belum diisi')
                    ->formatStateUsing(fn ($state, $record) => $state === null ? null : number_format((float) $state, 2) . ' ' . $record->unit)
                    ->description(fn (MaterialMemoItem $record) => self::mixedLabel($record, $record->qty_returned)),
                Tables\Columns\TextColumn::make('qty_used')->alignEnd()
                    ->label('Terpakai')
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—' : number_format((float) $state, 2) . ' ' . $record->unit),
                Tables\Columns\TextColumn::make('meters_used')->alignEnd()
                    ->label('Meter Dipakai')
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2) . ' meter'),
                Tables\Columns\TextColumn::make('condition_notes')
                    ->label('Keterangan/Kondisi')
                    ->placeholder('—')
                    ->limit(30),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Waktu Diambil')
                    ->dateTime('d M Y H:i'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('add_item')
                    // Mengubah stok lewat memo butuh izin Ubah pada menu Memo (akun yang hanya boleh melihat tidak mendapat tombolnya).
                    ->hidden(fn () => ! \App\Filament\Resources\MaterialMemoResource::canHandoverEdit($this->getOwnerRecord()))
                    ->label('Tambah Barang')
                    ->icon('heroicon-o-plus')
                    ->form([
                        Forms\Components\Select::make('item_type')
                            ->label('Jenis Barang')
                            ->options(\App\Support\HiddenInventoryTypes::filter([
                                'raw_material' => 'Bahan Baku',
                                'consumable_item' => 'Barang Habis Pakai',
                                'inventory_item' => 'PPF/WF (Gulungan)',
                                'offcut' => 'Potongan Sisa PPF (wasted)',
                            ]))
                            ->required()
                            ->live(),

                        Forms\Components\Select::make('raw_material_id')
                            ->label('Bahan Baku')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'raw_material')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'raw_material')
                            ->searchable()
                            // Daftar langsung tampil saat diklik (50 pertama menurut nama); ketik untuk mencari yang lain.
                            ->options(fn () => RawMaterial::active()->orderBy('name')->limit(50)->pluck('name', 'id'))
                            ->getSearchResultsUsing(fn (string $search) => RawMaterial::active()->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%")
                                ->limit(20)
                                ->pluck('name', 'id'))
                            ->getOptionLabelUsing(fn ($value) => RawMaterial::find($value)?->name)
                            ->live(),

                        \App\Filament\Support\OpenPackHint::choice('raw_material_id', fn (Forms\Get $get, $livewire) => $livewire->getOwnerRecord()->store_id),

                        Forms\Components\Select::make('consumable_item_id')
                            ->label('Barang Habis Pakai')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'consumable_item')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'consumable_item')
                            ->searchable()
                            ->options(fn () => ConsumableItem::active()->orderBy('name')->limit(50)->pluck('name', 'id'))
                            ->getSearchResultsUsing(fn (string $search) => ConsumableItem::active()->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%")
                                ->limit(20)
                                ->pluck('name', 'id'))
                            ->getOptionLabelUsing(fn ($value) => ConsumableItem::find($value)?->name),

                        Forms\Components\Select::make('inventory_item_id')
                            ->label('Barang PPF/WF')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'inventory_item')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'inventory_item')
                            ->helperText('Cuma barang yang punya kode gulungan terkait yang muncul.')
                            ->searchable()
                            ->options(fn () => InventoryItem::whereNotNull('scroll_code_id')
                                ->with('scrollCode:id,code')
                                ->orderBy('name')
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn ($item) => [$item->id => $item->name . ' (' . $item->scrollCode?->code . ')']))
                            ->getSearchResultsUsing(fn (string $search) => InventoryItem::whereNotNull('scroll_code_id')
                                ->with('scrollCode:id,code')
                                ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                                    ->orWhere('code', 'like', "%{$search}%"))
                                ->limit(20)
                                ->get()
                                ->mapWithKeys(fn ($item) => [$item->id => $item->name . ' (' . $item->scrollCode?->code . ')']))
                            ->getOptionLabelUsing(function ($value) {
                                $item = InventoryItem::with('scrollCode:id,code')->find($value);

                                return $item ? $item->name . ' (' . $item->scrollCode?->code . ')' : null;
                            }),

                        Forms\Components\Select::make('offcut_id')
                            ->label('Potongan Sisa')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'offcut')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'offcut')
                            ->helperText('Potongan yang masih tersimpan di toko memo ini. Tertera kode roll asalnya; garansi memakai kode roll itu.')
                            ->options(fn () => ScrollCodeOffcut::stored()
                                // Sisa berukuran (kaca film) dicatat lewat barang rollnya, bukan lewat memo.
                                ->whereNull('length_cm')
                                ->with('scrollCode:id,code')
                                ->when($this->getOwnerRecord()->store_id, fn ($q, $storeId) => $q->where(fn ($w) => $w->where('store_id', $storeId)->orWhereNull('store_id')))
                                ->orderBy('scroll_code_id')
                                ->orderBy('id')
                                ->limit(200)
                                ->get()
                                ->mapWithKeys(fn (ScrollCodeOffcut $o) => [$o->id => $o->label()])),

                        Forms\Components\TextInput::make('car_part')
                            ->label('Dipakai untuk Bagian Mobil')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'offcut')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'offcut')
                            ->maxLength(100)
                            ->placeholder('mis. Dasbor, Panel pintu, Kaca film interior'),

                        Forms\Components\TextInput::make('qty_taken')
                            ->label('Jumlah Diambil')
                            ->visible(fn (Forms\Get $get) => in_array($get('item_type'), ['raw_material', 'consumable_item'], true) && ! $this->usesOpened($get))
                            ->required(fn (Forms\Get $get) => in_array($get('item_type'), ['raw_material', 'consumable_item'], true) && ! $this->usesOpened($get))
                            ->numeric()
                            ->minValue(0.01),

                        Forms\Components\TextInput::make('meters_used')
                            ->label('Meter Dipakai')
                            ->visible(fn (Forms\Get $get) => $get('item_type') === 'inventory_item')
                            ->required(fn (Forms\Get $get) => $get('item_type') === 'inventory_item' && ! $this->getOwnerRecord()->isRequestFlow())
                            ->helperText(fn () => $this->getOwnerRecord()->isRequestFlow() ? 'Kosongkan: gulungan dicatat tanpa meter, meternya diisi setelah pekerjaan.' : null)
                            ->numeric()
                            ->minValue(0.01)
                            ->suffix('meter'),

                        Forms\Components\Textarea::make('condition_notes')
                            ->label('Keterangan/Kondisi (opsional)')
                            ->rows(2),
                    ])
                    ->action(function (array $data) {
                        $memo = $this->getOwnerRecord();
                        $userId = auth()->id();
                        $conditionNotes = $data['condition_notes'] ?? null;
                        $useOpened = $data['item_type'] === 'raw_material' && ! empty($data['use_opened']);

                        // Memo pengajuan: dicatat lewat layanan yang sama dengan aplikasi (hanya gudang, setelah disetujui, belum terkunci).
                        if ($memo->isRequestFlow()) {
                            try {
                                $type = $data['item_type'];
                                $itemId = (int) ($data['raw_material_id'] ?? $data['consumable_item_id'] ?? $data['inventory_item_id'] ?? 0);

                                if ($type === 'offcut') {
                                    throw new \InvalidArgumentException('Potongan sisa dicatat lewat memo langsung, bukan memo pengajuan.');
                                }

                                app(\App\Services\MaterialMemoRequestService::class)->addItem(
                                    $memo, auth()->user(), $type, $itemId, isset($data['qty_taken']) ? (float) $data['qty_taken'] : ($useOpened ? 1.0 : null), $conditionNotes, $useOpened
                                );
                            } catch (\InvalidArgumentException $e) {
                                Notification::make()->title('Tidak bisa menambah barang')->body($e->getMessage())->danger()->send();
                            }

                            return;
                        }

                        try {
                            match ($data['item_type']) {
                                'raw_material' => MaterialMemoStockService::addMaterial(
                                    RawMaterial::findOrFail($data['raw_material_id']),
                                    'raw_material',
                                    $memo,
                                    (float) ($data['qty_taken'] ?? 1),
                                    $userId,
                                    $conditionNotes,
                                    $useOpened,
                                ),
                                'consumable_item' => MaterialMemoStockService::addMaterial(
                                    ConsumableItem::findOrFail($data['consumable_item_id']),
                                    'consumable_item',
                                    $memo,
                                    (float) $data['qty_taken'],
                                    $userId,
                                    $conditionNotes,
                                ),
                                'offcut' => MaterialMemoStockService::addOffcut(
                                    ScrollCodeOffcut::findOrFail($data['offcut_id']),
                                    $memo,
                                    (string) $data['car_part'],
                                    $userId,
                                    $conditionNotes,
                                ),
                                'inventory_item' => MaterialMemoStockService::addInventory(
                                    InventoryItem::findOrFail($data['inventory_item_id']),
                                    $memo,
                                    (float) $data['meters_used'],
                                    $userId,
                                    $conditionNotes,
                                ),
                            };
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()
                                ->title('Tidak bisa menambah barang')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // "Isi dari Master Resep" — diminta 2026-09-10. Kalau memo
                // tertaut ke booking, tombol ini menambahkan bahan dari
                // Master Resep (BOM) sekaligus ke memo lewat
                // MaterialMemoStockService yang SAMA (stok ikut berkurang,
                // bukan insert baris mentah).
                //
                // Sumber resep = varian film yang dipasang (film_product_id)
                // + produk "Detailing" kalau booking ber-product_detailing
                // (lihat recipeSourceProducts()).
                //
                // Baris resep 'film_roll' DILEWATI — auto-fill tidak tahu
                // gulungan spesifik mana yang dipakai (itu dipilih saat
                // pemakaian nyata), jadi roll tetap ditambah manual lewat
                // "Tambah Barang". Bahan yang SUDAH ada di memo juga
                // dilewati supaya aman diklik berulang (memo boleh diedit
                // di tengah pekerjaan).
                Tables\Actions\Action::make('isi_dari_resep')
                    // Mengubah stok lewat memo butuh izin Ubah pada menu Memo (akun yang hanya boleh melihat tidak mendapat tombolnya).
                    ->hidden(fn () => ! \App\Filament\Resources\MaterialMemoResource::canHandoverEdit($this->getOwnerRecord()))
                    ->label('Isi dari Master Resep')
                    ->icon('heroicon-o-beaker')
                    ->color('info')
                    ->visible(fn () => config('features.master_resep') && $this->recipeSourceProducts()
                        ->contains(fn (FilmProduct $p) => $p->recipeItems()
                            ->whereIn('item_type', ['raw_material', 'consumable_item'])
                            ->where('standard_qty', '>', 0)
                            ->exists()))
                    ->requiresConfirmation()
                    ->modalHeading('Isi Barang dari Master Resep')
                    ->modalDescription(function () {
                        $blocks = $this->recipeSourceProducts()
                            ->map(function (FilmProduct $product) {
                                $lines = $product->recipeItems
                                    ->map(fn ($r) => '• ' . e($r->item_name) . ': ' . rtrim(rtrim(number_format((float) $r->standard_qty, 2), '0'), '.') . ' ' . e($r->unit ?? '')
                                        . ($r->item_type === 'film_roll' ? ' <em>(roll — dilewati, tambah manual)</em>' : ''))
                                    ->implode('<br>');

                                return '<strong>' . e($product->name) . '</strong><br>' . ($lines ?: '<em>(resep kosong)</em>');
                            })
                            ->implode('<br><br>');

                        return new HtmlString(
                            'Bahan berikut akan ditambahkan ke memo. Stok ikut berkurang. Bahan yang sudah ada di memo dilewati.<br><br>' . $blocks
                        );
                    })
                    ->modalSubmitActionLabel('Tambahkan')
                    ->action(function () {
                        $memo = $this->getOwnerRecord();
                        $sources = $this->recipeSourceProducts();

                        if ($sources->isEmpty()) {
                            return;
                        }

                        $userId = auth()->id();
                        $added = 0;
                        $skippedExisting = 0;
                        $skippedRoll = 0;
                        $failed = [];

                        foreach ($sources as $product) {
                            foreach ($product->recipeItems as $recipe) {
                                if ($recipe->item_type === 'film_roll') {
                                    $skippedRoll++;

                                    continue;
                                }

                                if ((float) $recipe->standard_qty <= 0) {
                                    continue;
                                }

                                $model = match ($recipe->item_type) {
                                    'raw_material' => RawMaterial::find($recipe->item_id),
                                    'consumable_item' => ConsumableItem::find($recipe->item_id),
                                    default => null,
                                };

                                if ($model === null) {
                                    continue;
                                }

                                $alreadyInMemo = $memo->items()
                                    ->where('item_type', $recipe->item_type)
                                    ->where('item_id', $model->id)
                                    ->exists();

                                if ($alreadyInMemo) {
                                    $skippedExisting++;

                                    continue;
                                }

                                try {
                                    MaterialMemoStockService::addMaterial(
                                        $model,
                                        $recipe->item_type,
                                        $memo,
                                        (float) $recipe->standard_qty,
                                        $userId,
                                        'Auto dari Master Resep (' . $product->sku . ')',
                                    );
                                    $added++;
                                } catch (\InvalidArgumentException $e) {
                                    $failed[] = $model->name . ' — ' . $e->getMessage();
                                }
                            }
                        }

                        $body = "{$added} bahan ditambahkan ke memo.";
                        if ($skippedExisting > 0) {
                            $body .= " {$skippedExisting} sudah ada, dilewati.";
                        }
                        if ($skippedRoll > 0) {
                            $body .= " {$skippedRoll} baris Roll Film dilewati — tambahkan manual lewat \"Tambah Barang\" (pilih gulungan).";
                        }
                        if (! empty($failed)) {
                            $body .= ' Gagal: ' . implode('; ', $failed);
                        }

                        Notification::make()
                            ->title($added > 0 ? 'Barang ditambahkan dari resep' : 'Tidak ada barang baru ditambahkan')
                            ->body($body)
                            ->{! empty($failed) ? 'warning' : 'success'}()
                            ->send();
                    }),
            ])
            ->actions([
                // Roll yang selesai dikerjakan kadang menyisakan potongan besar yang disimpan gudang. Dicatat dari baris roll di memo ini
                // supaya potongannya tertaut ke kode roll dan memo asalnya. Hanya yang berwenang mengelola Kode Gulungan.
                Tables\Actions\Action::make('store_offcuts')
                    ->hidden(fn () => ! \App\Filament\Resources\MaterialMemoResource::canHandoverEdit($this->getOwnerRecord()))
                    ->label('Simpan Potongan Sisa')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->color('gray')
                    ->visible(fn (MaterialMemoItem $record) => $record->item_type === 'inventory_item'
                        && ScrollCodeOffcut::canManage(auth()->user())
                        && $this->scrollCodeFor($record) !== null)
                    ->form([
                        Forms\Components\TextInput::make('count')
                            ->label('Jumlah Potongan yang Disimpan')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->default(1)
                            ->minValue(1)
                            ->maxValue(50),
                        Forms\Components\TextInput::make('location')
                            ->label('Lokasi Simpan (opsional)')
                            ->maxLength(100)
                            ->placeholder('mis. Rak B2'),
                        Forms\Components\Textarea::make('notes')
                            ->label('Catatan (opsional)')
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (MaterialMemoItem $record, array $data) {
                        $roll = $this->scrollCodeFor($record);

                        try {
                            $created = $roll->storeOffcuts((int) $data['count'], $data['location'] ?? null, $data['notes'] ?? null, auth()->id(), $this->getOwnerRecord()->id);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa menyimpan potongan')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title($created->count() . ' potongan sisa disimpan dari roll ' . $roll->code)->success()->send();
                    }),

                Tables\Actions\Action::make('return_item')
                    // Mengubah stok lewat memo butuh izin Ubah pada menu Memo (akun yang hanya boleh melihat tidak mendapat tombolnya).
                    ->hidden(fn () => ! \App\Filament\Resources\MaterialMemoResource::canRecordReturn($this->getOwnerRecord()))
                    ->label('Catat Pengembalian')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('success')
                    ->visible(fn (MaterialMemoItem $record) => in_array($record->item_type, ['raw_material', 'consumable_item'], true)
                        && ! $record->is_non_stock
                        && $record->qty_returned === null)
                    ->form(fn (MaterialMemoItem $record) => [
                        Forms\Components\Radio::make('condition')
                            ->label('Kondisi Kemasan')
                            ->options(['used' => 'Masih ada isinya', 'spent' => 'Sudah habis'])
                            ->helperText('Stok tidak bertambah. Kalau salah ambil, hapus barisnya.')
                            ->visible($record->is_shared_pack)
                            ->required($record->is_shared_pack)
                            ->live(),

                        Forms\Components\TextInput::make('returned_packs')
                            ->label('Berapa Kemasan yang Kembali')
                            ->helperText("Diambil {$record->pack_count} kemasan. Yang tidak kembali dianggap habis.")
                            ->numeric()->integer()->minValue(1)->maxValue($record->pack_count)->default($record->pack_count)
                            ->visible(fn (Forms\Get $get) => $record->pack_count > 1 && $get('condition') === 'used'),

                        Forms\Components\TextInput::make('qty_returned')
                            ->visible(! $record->is_shared_pack)
                            ->label($record->mix_ratio === 1.0 ? 'Jumlah Dikembalikan' : "Jumlah Dikembalikan ({$record->unit} campur air)")
                            ->helperText($record->mix_ratio === 1.0
                                ? "Diambil: {$record->qty_taken} {$record->unit}. Isi 0 kalau semua terpakai habis."
                                : "Diambil: {$record->qty_taken} {$record->unit} murni = " . $record->toMixed($record->qty_taken) . " {$record->unit} campur air. Isi sisa yang sudah tercampur air; 0 kalau habis.")
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue($record->toMixed($record->qty_taken)),

                        // Opsional — sistem TIDAK PERNAH tahu harga batch
                        // asli yang dulu dikonsumsi (movement 'out' tidak
                        // menyimpan unit_cost), jadi tanpa ini otomatis
                        // pakai "harga terakhir tersimpan" sebagai
                        // perkiraan. Isi kalau admin kebetulan tahu harga
                        // sebenarnya, supaya valuasi stok tidak makin kabur.
                        Forms\Components\TextInput::make('unit_cost')
                            ->label('Harga per Satuan (opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rp')
                            ->visible(! $record->is_shared_pack)
                            ->helperText('Kosongkan untuk pakai harga terakhir tersimpan.'),
                    ])
                    ->action(function (MaterialMemoItem $record, array $data) {
                        try {
                            MaterialMemoStockService::returnMaterial(
                                $record,
                                ! empty($data['returned_packs'])
                                    ? (int) $data['returned_packs'] * (float) $record->qty_taken / max(1, $record->pack_count)
                                    : $record->returnedFromInput((float) ($data['qty_returned'] ?? 0), 'mixed'),
                                auth()->id(),
                                $this->getOwnerRecord(),
                                isset($data['unit_cost']) && $data['unit_cost'] !== '' ? (float) $data['unit_cost'] : null,
                                null,
                                $data['condition'] ?? null,
                            );
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa mencatat pengembalian')->body($e->getMessage())->danger()->send();
                        }
                    }),

                Tables\Actions\Action::make('correct_return')
                    // Koreksi hanya oleh akses penuh (2026-11-23).
                    ->hidden(fn () => ! (auth()->user()?->isFullAccess() ?? false) || ! \App\Filament\Resources\MaterialMemoResource::canEdit($this->getOwnerRecord()))
                    ->label('Koreksi Pengembalian')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (MaterialMemoItem $record) => in_array($record->item_type, ['raw_material', 'consumable_item'], true)
                        && $record->qty_returned !== null
                        && ! in_array($record->return_condition, ['used', 'spent'], true))
                    ->form(fn (MaterialMemoItem $record) => [
                        Forms\Components\TextInput::make('qty_returned')
                            ->label($record->mix_ratio === 1.0 ? 'Jumlah Dikembalikan yang Benar' : "Jumlah Dikembalikan yang Benar ({$record->unit} campur air)")
                            ->default($record->toMixed($record->qty_returned))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue($record->toMixed($record->qty_taken))
                            ->helperText("Diambil: " . $record->toMixed($record->qty_taken) . " {$record->unit}. Tercatat sekarang: " . $record->toMixed($record->qty_returned) . " {$record->unit}" . ($record->mix_ratio === 1.0 ? '' : ' campur air') . '. Selisihnya menambah atau mengurangi stok.'),

                        Forms\Components\Textarea::make('note')
                            ->label('Alasan Koreksi')
                            ->required()
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (MaterialMemoItem $record, array $data) {
                        try {
                            MaterialMemoStockService::correctReturn(
                                $record,
                                $record->returnedFromInput((float) $data['qty_returned'], 'mixed'),
                                auth()->id(),
                                $this->getOwnerRecord(),
                                (string) $data['note'],
                                null,
                            );
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa mengoreksi pengembalian')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Pengembalian dikoreksi')->success()->send();
                    }),

                Tables\Actions\Action::make('edit_qty')
                    // Mengubah stok lewat memo butuh izin Ubah pada menu Memo (akun yang hanya boleh melihat tidak mendapat tombolnya).
                    ->hidden(fn () => ! (auth()->user()?->isFullAccess() ?? false) || ! \App\Filament\Resources\MaterialMemoResource::canHandoverEdit($this->getOwnerRecord()))
                    ->label('Koreksi Jumlah')
                    ->icon('heroicon-o-pencil')
                    ->color('warning')
                    ->visible(fn (MaterialMemoItem $record) => $record->item_type !== 'offcut' && ($record->item_type === 'inventory_item' || $record->qty_returned === null))
                    ->form(fn (MaterialMemoItem $record) => [
                        Forms\Components\TextInput::make('qty')
                            ->label($record->item_type === 'inventory_item' ? 'Meter Dipakai (koreksi)' : 'Jumlah Diambil (koreksi)')
                            ->default($record->item_type === 'inventory_item' ? $record->meters_used : $record->qty_taken)
                            ->numeric()
                            ->required()
                            ->minValue(0.01),

                        // Cuma relevan kalau koreksi ini TURUN (sebagian
                        // dikembalikan ke stok) — lihat catatan yang sama
                        // di aksi "Catat Pengembalian" di atas.
                        Forms\Components\TextInput::make('unit_cost')
                            ->label('Harga per Satuan (opsional)')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('Rp')
                            ->helperText('Kosongkan untuk pakai harga terakhir tersimpan. Cuma relevan kalau koreksi ini menurunkan jumlah (sebagian balik ke stok).')
                            ->visible(fn () => $record->item_type !== 'inventory_item'),
                    ])
                    ->action(function (MaterialMemoItem $record, array $data) {
                        try {
                            if ($record->item_type === 'inventory_item') {
                                MaterialMemoStockService::updateInventoryQty($record, (float) $data['qty'], $this->getOwnerRecord());
                            } else {
                                MaterialMemoStockService::updateMaterialQty(
                                    $record,
                                    (float) $data['qty'],
                                    auth()->id(),
                                    $this->getOwnerRecord(),
                                    isset($data['unit_cost']) && $data['unit_cost'] !== '' ? (float) $data['unit_cost'] : null,
                                );
                            }
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa mengoreksi jumlah')->body($e->getMessage())->danger()->send();
                        }
                    }),

                // Meter gulungan yang diserahkan tanpa meter (memo pengajuan): diisi staff gudang setelah pekerjaan, sekali saja; tetap bisa saat memo terkunci.
                Tables\Actions\Action::make('set_meters')
                    ->label('Isi Meter')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(function (MaterialMemoItem $record) {
                        $memo = $this->getOwnerRecord();
                        $user = auth()->user();

                        return $memo->isRequestFlow() && $record->item_type === 'inventory_item' && $record->meters_used === null
                            && in_array($memo->request_status, [\App\Models\MaterialMemo::REQ_APPROVED, \App\Models\MaterialMemo::REQ_FULFILLED], true)
                            && $user !== null
                            && ($user->isFullAccess() || ((int) $memo->created_by !== (int) $user->id && ($user->isMemoHandoverOffice() || app(\App\Services\MaterialMemoRequestService::class)->hasStockAccess($user, 'inventory_item'))));
                    })
                    ->form([
                        Forms\Components\TextInput::make('meters')->label('Meter Dipakai')->numeric()->minValue(0.01)->required()->suffix('meter'),
                    ])
                    ->modalDescription('Meter hanya bisa diisi sekali. Sisa gulungan berkurang setelah diisi.')
                    ->action(function (MaterialMemoItem $record, array $data) {
                        try {
                            app(\App\Services\MaterialMemoRequestService::class)->setMeters($this->getOwnerRecord(), $record, auth()->user(), (float) $data['meters']);
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa mengisi meter')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Meter dicatat.')->success()->send();
                    }),

                Tables\Actions\Action::make('delete_item')
                    // Mengubah stok lewat memo butuh izin Ubah pada menu Memo (akun yang hanya boleh melihat tidak mendapat tombolnya).
                    ->hidden(fn () => ! \App\Filament\Resources\MaterialMemoResource::canHandoverEdit($this->getOwnerRecord()))
                    ->label('Hapus')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Hapus Barang Ini?')
                    ->modalDescription('Stok/sisa meter yang masih tercatat keluar akan dikembalikan, baru barisnya dihapus.')
                    ->action(function (MaterialMemoItem $record) {
                        // Satu transaksi: kalau penghapusan baris gagal, stok yang sudah dibalik ikut dibatalkan.
                        \Illuminate\Support\Facades\DB::transaction(function () use ($record) {
                            MaterialMemoStockService::reverseItem($record, auth()->id(), $this->getOwnerRecord());
                            $record->delete();
                        });
                    }),
            ]);
    }

    /** Padanan "campur air" di bawah angka murni, hanya untuk bahan yang dicampur air. */
    private static function mixedLabel(MaterialMemoItem $record, float|string|null $pure): ?string
    {
        return $pure === null || $record->mix_ratio === 1.0 ? null : $record->toMixed($pure) . " {$record->unit} campur air";
    }
}
