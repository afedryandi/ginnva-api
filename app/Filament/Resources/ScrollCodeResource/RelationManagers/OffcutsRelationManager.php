<?php

namespace App\Filament\Resources\ScrollCodeResource\RelationManagers;

use App\Models\ScrollCodeOffcut;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * "Potongan Sisa" (wasted) dari gulungan ini. Satu baris = satu potongan; sisa kaca film berukuran (bisa dipotong lagi), sisa PPF tanpa ukuran. Bukan stok inventori dan tanpa nilai uang.
 * Potongan disimpan di sini atau saat Catat Pemakaian, lalu dipakai langsung untuk sebuah SPK (aksi Pakai Potongan: SPK dan bagian mobilnya), tanpa memo.
 * Hanya akses penuh yang boleh membuang.
 */
class OffcutsRelationManager extends RelationManager
{
    protected static string $relationship = 'offcuts';

    protected static ?string $title = 'Potongan Sisa';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('kode')->label('Kode')->state(fn (ScrollCodeOffcut $record) => $record->setRelation('scrollCode', $this->getOwnerRecord())->code()),
                Tables\Columns\TextColumn::make('ukuran')->label('Ukuran')->placeholder('—')
                    ->state(fn (ScrollCodeOffcut $record) => $record->hasSize() ? "{$record->length_cm} x {$record->width_cm} cm" : null),
                Tables\Columns\BadgeColumn::make('status')
                    ->label('Status')
                    ->colors(['warning' => 'stored', 'success' => 'used', 'gray' => 'discarded'])
                    ->formatStateUsing(fn (string $state) => ScrollCodeOffcut::statusLabels()[$state] ?? $state),
                Tables\Columns\TextColumn::make('location')->label('Lokasi')->placeholder('—'),
                Tables\Columns\TextColumn::make('car_part')->label('Dipakai untuk Bagian')->placeholder('—'),
                Tables\Columns\TextColumn::make('spk_pemakaian')->label('SPK Pemakaian')->placeholder('—')
                    ->state(fn (ScrollCodeOffcut $record) => $record->usedInSpk?->spk_number ?? $record->used_spk_number),
                Tables\Columns\TextColumn::make('usedInMemoItem.memo.memo_number')->label('Memo Pemakaian')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('originMemo.memo_number')->label('Memo Asal')->placeholder('—')->toggleable(),
                Tables\Columns\TextColumn::make('notes')->label('Catatan')->placeholder('—')->wrap()->limit(50),
                Tables\Columns\TextColumn::make('discard_reason')->label('Alasan Dibuang')->placeholder('—')->wrap()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')->label('Disimpan')->dateTime('d M Y, H:i'),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['usedInMemoItem.memo:id,memo_number', 'originMemo:id,memo_number', 'usedInSpk:id,spk_number', 'usage:id,cut_layout', 'parent:id,cut_layout']))
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Status')->options(ScrollCodeOffcut::statusLabels()),
            ])
            ->headerActions([
                Tables\Actions\Action::make('store_offcuts')
                    ->label('Simpan Potongan Sisa')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->visible(fn () => ScrollCodeOffcut::canManage(auth()->user()))
                    ->form([
                        Forms\Components\TextInput::make('count')
                            ->label('Jumlah Potongan')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->default(1)
                            ->minValue(1)
                            ->maxValue(50),
                        Forms\Components\TextInput::make('length_cm')->label('Panjang (cm)')->numeric()->integer()->required()->minValue(1)->maxValue(3000)
                            ->visible(fn () => $this->getOwnerRecord()->isWindowFilm()),
                        Forms\Components\TextInput::make('width_cm')->label('Lebar (cm)')->numeric()->integer()->required()->minValue(1)->maxValue(\App\Support\WindowFilmCut::ROLL_WIDTH_CM)
                            ->visible(fn () => $this->getOwnerRecord()->isWindowFilm()),
                        Forms\Components\TextInput::make('location')->label('Lokasi Simpan (opsional)')->maxLength(100)->placeholder('mis. Rak B2'),
                        Forms\Components\Textarea::make('notes')->label('Catatan (opsional)')->rows(2)->maxLength(500),
                    ])
                    ->action(function (array $data) {
                        try {
                            $created = $this->getOwnerRecord()->storeOffcuts(
                                (int) $data['count'], $data['location'] ?? null, $data['notes'] ?? null, auth()->id(), null,
                                isset($data['length_cm']) ? (int) $data['length_cm'] : null,
                                isset($data['width_cm']) ? (int) $data['width_cm'] : null,
                            );
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa menyimpan potongan')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title($created->count() . ' potongan sisa disimpan')->success()->send();
                    }),
            ])
            ->actions([
                \App\Filament\Support\CutFields::viewAction(fn (ScrollCodeOffcut $record) => $record->status === ScrollCodeOffcut::USED && $record->cut_layout ? $record->cut_layout : $record->originLayout()),

                // Potongan dipakai langsung untuk SPK (tanpa memo): SPK wajib (pilih atau ketik nomornya) dan bagian mobil yang dikerjakan.
                Tables\Actions\Action::make('use_offcut')
                    ->label('Pakai Potongan')
                    ->icon('heroicon-o-scissors')
                    ->color('success')
                    ->visible(fn (ScrollCodeOffcut $record) => $record->status === ScrollCodeOffcut::STORED
                        && (ScrollCodeOffcut::canManage(auth()->user()) || (auth()->user()?->hasModuleAction(\App\Filament\Resources\InventoryItemResource::class, 'update', false) ?? false)))
                    ->form(fn (ScrollCodeOffcut $record) => [
                        ...($record->hasSize() ? \App\Filament\Support\CutFields::pieces($record->length_cm, $record->width_cm) : []),
                        Forms\Components\Select::make('spk_id')
                            ->label('SPK Terkait')
                            ->options(fn () => \App\Models\Spk::withoutGlobalScopes()
                                ->when($record->store_id, fn ($q, $storeId) => $q->where('store_id', $storeId))
                                ->orderByRaw('checked_out_at IS NULL DESC')
                                ->orderByDesc('created_at')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(fn ($s) => [$s->id => "{$s->spk_number} — {$s->customer_name}"]))
                            ->getSearchResultsUsing(fn (string $search) => \App\Models\Spk::withoutGlobalScopes()
                                ->when($record->store_id, fn ($q, $storeId) => $q->where('store_id', $storeId))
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
                            ->live(onBlur: true),
                        Forms\Components\TextInput::make('car_part')
                            ->label('Bagian Mobil yang Dikerjakan')
                            ->required()
                            ->maxLength(100)
                            ->placeholder('mis. Kaca belakang, Spion kiri'),
                    ])
                    ->action(function (ScrollCodeOffcut $record, array $data) {
                        $spkId = filled($data['spk_id'] ?? null) ? (int) $data['spk_id'] : null;
                        $spkNumber = filled($data['spk_number'] ?? null) ? trim((string) $data['spk_number']) : null;

                        try {
                            $record->hasSize()
                                ? $record->cut(array_values($data['pieces']), $spkId, $spkNumber, (string) $data['car_part'], (int) auth()->id())
                                : $record->markUsed($spkId, $spkNumber, (string) $data['car_part'], (int) auth()->id());
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa memakai potongan')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Potongan dipakai')->success()->send();
                    }),

                Tables\Actions\Action::make('reverse_use')
                    ->label('Batalkan Pemakaian')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn (ScrollCodeOffcut $record) => $record->status === ScrollCodeOffcut::USED && $record->hasSize() && (auth()->user()?->isFullAccess() ?? false))
                    ->requiresConfirmation()
                    ->modalDescription('Potongan ini kembali Tersimpan dan sisa turunannya dihapus. Untuk mengoreksi salah input.')
                    ->action(function (ScrollCodeOffcut $record) {
                        try {
                            $record->reverseUse();
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa membatalkan')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Pemakaian potongan dibatalkan')->success()->send();
                    }),

                Tables\Actions\Action::make('discard')
                    ->label('Buang')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (ScrollCodeOffcut $record) => $record->status === ScrollCodeOffcut::STORED
                        && ((auth()->user()?->isFullAccess() ?? false) || ($record->hasSize() && ScrollCodeOffcut::canManage(auth()->user()))))
                    ->modalHeading('Buang Potongan Ini?')
                    ->modalDescription('Potongan ditandai Dibuang dan tidak bisa diambil lagi. Barisnya tetap tersimpan sebagai riwayat.')
                    ->form([
                        Forms\Components\Textarea::make('reason')->label('Alasan')->required()->rows(2)->maxLength(500),
                    ])
                    ->action(function (ScrollCodeOffcut $record, array $data) {
                        try {
                            $record->discard((string) $data['reason'], (int) auth()->id());
                        } catch (\InvalidArgumentException $e) {
                            Notification::make()->title('Tidak bisa membuang potongan')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Potongan dibuang')->success()->send();
                    }),
            ]);
    }
}
