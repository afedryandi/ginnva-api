<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AttendanceResource\Pages;
use App\Models\Attendance;
use App\Models\Store;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class AttendanceResource extends Resource
{
    protected static ?string $model = Attendance::class;

    protected static ?string $navigationIcon = 'heroicon-o-finger-print';

    protected static ?string $cluster = \App\Filament\Clusters\KaryawanCluster::class;

    // Grup sidebar (audit navigasi 2026-09-29) -- band 100-199 "Absensi".
    protected static ?string $navigationGroup = 'Absensi & Cuti';

    protected static ?string $navigationLabel = 'Absensi Karyawan';

    protected static ?string $modelLabel = 'Absensi';

    protected static ?string $pluralModelLabel = 'Absensi Karyawan';

    protected static ?int $navigationSort = 101;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class);
    }

    /**
     * Audit Majoo f24 ("Alur approval utk absensi anomali"), diubah
     * 2026-09-22 atas keputusan user: entri/edit LANGSUNG sekarang
     * TERBATAS store_manager/full-access saja -- staff biasa (non-
     * manager) lewat "Ajukan Koreksi" (AttendanceCorrectionService),
     * BUKAN lagi canCreate()/canEdit() terbuka seluas hasMenuAccess()
     * seperti sebelumnya (siapa pun dengan akses menu bisa langsung
     * ubah data absensi tanpa jejak approval).
     */
    private static function canEditDirectly(string $action): bool
    {
        $user = auth()->user();

        if (! ($user?->canAccessStaffArea() && $user->hasMenuAccess(static::class))) {
            return false;
        }

        // hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
        // default FALSE (tetap ketat spt sebelumnya) supaya staff biasa
        // tetap wajib lewat "Ajukan Koreksi"; admin bisa memberi izin
        // entri/edit LANGSUNG ke staff tertentu lewat "Hak Akses Detail"
        // tanpa harus menaikkan mereka jadi store_manager/full-access.
        // Izin eksplisit mengalahkan peran (2026-11-28): Store Manager dengan centang "Lihat saja" tidak bisa entri/ubah langsung.
        return $user->moduleActionOrRoleDefault(static::class, $action, $user->isStoreManager());
    }

    public static function canCreate(): bool
    {
        return static::canEditDirectly('create');
    }

    public static function canEdit($record): bool
    {
        return static::canEditDirectly('update');
    }

    /**
     * hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
     * default FALSE, guard entry_type !== 'clock' TETAP DIPERTAHANKAN
     * (baris clock-in/out tidak boleh dihapus siapa pun, termasuk yang
     * diberi izin granular).
     */
    public static function canDelete($record): bool
    {
        $user = auth()->user();

        $allowed = $user?->isFullAccess()
            || ($user?->hasMenuAccess(static::class) && $user->hasModuleAction(static::class, 'delete', false));

        return $allowed && $record->entry_type !== 'clock';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user  = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);

            // Staf biasa hanya melihat absensinya sendiri (audit Absensi Karyawan 2026-10-29); store manager dan yang diberi izin entri langsung melihat satu toko.
            if (! $user->canSeeStoreAttendance()) {
                $query->where('user_id', $user->id);
            }
        }

        return $query;
    }

    /**
     * Form ini HANYA dipakai untuk entri MANUAL oleh admin/atasan (device
     * absen mati, atau catat dinas luar/field duty) — absen normal harian
     * ('clock') selalu datang dari endpoint mobile (Attendance::clockIn/
     * clockOut), tidak lewat form Filament ini sama sekali.
     */
    /** Menggabungkan field Tanggal dengan jam dari kolom jam (JJ:MM atau JJ:MM:DD); kosong bila salah satunya kosong. */
    public static function withDate(?string $date, ?string $time): ?string
    {
        if (blank($date) || blank($time)) {
            return null;
        }

        return Carbon::parse(substr($date, 0, 10) . ' ' . $time)->format('Y-m-d H:i:s');
    }

    public static function form(Form $form): Form
    {
        $isSuperAdmin = auth()->user()?->isFullAccess();

        return $form->schema(\App\Support\FormLayout::twoOne([
            Forms\Components\Section::make('Entri Manual Absensi')
                ->description('Dipakai kalau perangkat atau wifi absen toko mati, atau karyawan langsung dinas luar.')
                ->columns(2)
                ->schema([
                    // Karyawan dipilih DULUAN, Toko ikut otomatis dari
                    // store_id karyawan itu — BUKAN sebaliknya. Kalau Toko
                    // yang duluan & Karyawan difilter olehnya, akun
                    // super_admin/direksi (store_id NULL, mis. pemilik yang
                    // ikut turun ke lapangan) tidak akan PERNAH muncul di
                    // manapun toko dipilih, karena tidak ada toko yang
                    // store_id-nya cocok dengan NULL.
                    Forms\Components\Select::make('user_id')
                        ->label('Karyawan')
                        ->options(fn () => User::when(
                                ! $isSuperAdmin,
                                fn ($q) => $q->where('store_id', auth()->user()?->store_id)
                            )
                            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'partner'))
                            ->pluck('name', 'id')
                        )
                        ->searchable()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Forms\Set $set, ?string $state) => $set('store_id', $state ? User::find($state)?->store_id : null)),

                    Forms\Components\Select::make('store_id')
                        ->label('Toko')
                        ->helperText('Otomatis terisi dari toko karyawan yang dipilih — bisa diubah manual kalau entrinya untuk toko lain (mis. dinas luar ke toko lain).')
                        ->options(fn () => Store::where('is_active', true)->pluck('name', 'id'))
                        ->searchable()
                        ->required()
                        ->disabled(! $isSuperAdmin)
                        ->dehydrated(),

                    Forms\Components\DatePicker::make('date')
                        ->label('Tanggal')
                        ->required()
                        ->default(today())
                        ->maxDate(today()),

                    // Jenis 'clock'/'alpha'/'leave' TIDAK BISA dipilih di
                    // sini SAMA SEKALI (options-nya sengaja cuma 2) untuk
                    // baris BARU — cuma dipakai staff MELIHAT jenis asli
                    // (opsi lengkap muncul & field-nya terkunci) saat
                    // MENGEDIT baris yang sudah ada jenis sistem tersebut,
                    // supaya tidak ada yang bisa menyamarkan absen mangkir
                    // jadi seolah-olah "Manual".
                    Forms\Components\Select::make('entry_type')
                        ->label('Jenis Entri')
                        ->options(fn (?Attendance $record) => $record && in_array($record->entry_type, ['clock', 'alpha', 'leave'])
                            ? [
                                'clock' => 'Normal (App)',
                                'alpha' => 'Alpha (Tidak Ada Keterangan)',
                                'leave' => 'Izin/Cuti',
                            ]
                            : [
                                'manual'     => 'Manual (device/wifi absen mati)',
                                'field_duty' => 'Dinas Luar / Ambil Kendaraan Client',
                            ])
                        ->required()
                        ->default('manual')
                        ->disabled(fn (?Attendance $record) => $record && in_array($record->entry_type, ['clock', 'alpha', 'leave']))
                        ->dehydrated(),

                    // Kolom jam hanya berisi JAM (JJ:MM); tanggalnya selalu field Tanggal di atas, digabung saat disimpan
                    // (self::withDate). Dulu pengguna harus mengetik tanggal lagi dan form menolak kalau beda dari Tanggal.
                    Forms\Components\TimePicker::make('clock_in_at')
                        ->label('Jam Masuk')
                        ->seconds(false)
                        ->dehydrateStateUsing(fn ($state, Forms\Get $get) => static::withDate($get('date'), $state))
                        // Super_admin/direksi TETAP bisa koreksi jam pada
                        // baris 'clock' asli (mis. GPS meleset), tapi
                        // staff/store_manager biasa tidak boleh — cegah
                        // "koreksi" jadi celah manipulasi jam absen sendiri.
                        ->disabled(fn (?Attendance $record) => $record && in_array($record->entry_type, ['clock', 'alpha', 'leave']) && ! auth()->user()?->isFullAccess()),

                    Forms\Components\TimePicker::make('clock_out_at')
                        ->label('Jam Keluar')
                        ->seconds(false)
                        ->dehydrateStateUsing(fn ($state, Forms\Get $get) => static::withDate($get('date'), $state))
                        ->disabled(fn (?Attendance $record) => $record && in_array($record->entry_type, ['clock', 'alpha', 'leave']) && ! auth()->user()?->isFullAccess())
                        ->rule(fn (Forms\Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                            if (! $value) return;
                            if ($get('clock_in_at') && Carbon::parse($value)->lessThanOrEqualTo(Carbon::parse($get('clock_in_at')))) {
                                $fail('Jam Keluar harus setelah Jam Masuk.');
                            }
                        }),

                ]),
        ], [
            Forms\Components\Section::make('Bukti dan Catatan')
                ->columns(1)
                ->schema([
                    // Fitur "Foto Selfie Absensi" (2026-09-27) -- read-only
                    // (staff isi lewat app saat clock-in/out, tidak pernah
                    // via Filament), cuma tampil kalau memang ada (entri
                    // manual/dinas luar buatan admin tidak punya foto sama
                    // sekali, itu wajar). ->disabled() TETAP menampilkan
                    // thumbnail preview file yang sudah ada, cukup untuk
                    // verifikasi manual tanpa perlu infolist terpisah.
                    Forms\Components\FileUpload::make('clock_in_photo')
                        ->openable()
                        ->downloadable()
                        ->label('Foto Absen Masuk')
                        ->image()
                        ->directory('attendance-photos')
                        // ->disk('public') eksplisit ditambahkan 2026-09-27
                        // (audit ulang, fitur foto) -- SEBELUMNYA mengandalkan
                        // disk default implisit FileUpload, disamakan tegas
                        // dengan disk yang dipakai controller upload
                        // (Storage::disk('public')->store()) supaya preview
                        // dijamin tidak broken.
                        ->disk('local')
                        ->visibility('private')
                        ->disabled()
                        ->dehydrated(false)
                        ->visible(fn (?Attendance $record) => (bool) $record?->clock_in_photo),

                    Forms\Components\FileUpload::make('clock_out_photo')
                        ->openable()
                        ->downloadable()
                        ->label('Foto Absen Keluar')
                        ->image()
                        ->directory('attendance-photos')
                        ->disk('local')
                        ->visibility('private')
                        ->disabled()
                        ->dehydrated(false)
                        ->visible(fn (?Attendance $record) => (bool) $record?->clock_out_photo),

                    Forms\Components\Textarea::make('note')
                        ->label(fn (?Attendance $record) => $record && in_array($record->entry_type, ['clock', 'alpha', 'leave']) ? 'Alasan Koreksi (wajib)' : 'Alasan / Catatan')
                        ->required()
                        ->rows(2)
                        ->columnSpanFull(),
                ]),
        ]));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),

                Tables\Columns\TextColumn::make('user.name')
                    ->label('Karyawan')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('store.name')
                    ->label('Toko')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('entry_type')
                    ->label('Jenis')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'clock' => 'success',
                        'manual' => 'warning',
                        'field_duty' => 'info',
                        'alpha' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'clock'      => 'Normal (App)',
                        'manual'     => 'Manual',
                        'field_duty' => 'Dinas Luar',
                        'alpha'      => 'Alpha',
                        'leave'      => 'Izin/Cuti',
                        default      => $state,
                    }),

                Tables\Columns\TextColumn::make('clock_in_at')
                    ->label('Jam Masuk')
                    ->dateTime('H:i')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('clock_out_at')
                    ->label('Jam Keluar')
                    ->dateTime('H:i')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('late_minutes')
                    ->label('Telat')
                    ->formatStateUsing(fn (int $state) => $state > 0 ? "{$state} mnt" : '—')
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'gray'),

                Tables\Columns\TextColumn::make('early_leave_minutes')
                    ->label('Pulang Cepat')
                    ->formatStateUsing(fn (int $state) => $state > 0 ? "{$state} mnt" : '—')
                    ->color(fn (int $state) => $state > 0 ? 'warning' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('clock_in_distance_meters')
                    ->label('Jarak Absen')
                    ->formatStateUsing(fn (?int $state) => $state !== null ? "{$state} m" : '—')
                    ->color(fn (Attendance $record) => $record->isOutsideRadius() ? 'danger' : 'gray')
                    ->weight(fn (Attendance $record) => $record->isOutsideRadius() ? 'bold' : 'normal')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('check_flags')
                    ->label('Perlu Dicek')
                    ->badge()
                    ->color('warning')
                    ->getStateUsing(fn (Attendance $record) => $record->hasCheckFlags() ? 'Cek foto' : null)
                    ->tooltip(fn (Attendance $record) => $record->hasCheckFlags()
                        ? collect($record->check_flags)->map(fn ($code) => Attendance::FLAG_LABELS[$code] ?? $code)->implode('; ')
                        : null)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\IconColumn::make('reviewed_at')
                    ->label('Ditinjau')
                    ->boolean()
                    ->getStateUsing(fn (Attendance $record) => $record->isAcknowledged())
                    ->toggleable(),

                Tables\Columns\TextColumn::make('note')
                    ->label('Catatan')
                    ->limit(30)
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                // Periode bawaan 30 hari terakhir supaya daftar tidak memuat seluruh riwayat; kosongkan filter ini untuk melihat semuanya.
                Tables\Filters\SelectFilter::make('period')
                    ->label('Periode')
                    ->options([
                        'last_30' => '30 hari terakhir',
                        'this_month' => 'Bulan ini',
                        'last_month' => 'Bulan lalu',
                    ])
                    ->default('last_30')
                    ->query(fn (Builder $query, array $data, $livewire) => $livewire->tableFilters['date_range']['from'] ?? $livewire->tableFilters['date_range']['until'] ?? null
                        ? $query
                        : match ($data['value'] ?? null) {
                        'last_30' => $query->whereDate('date', '>=', today()->subDays(30)),
                        'this_month' => $query->whereBetween('date', [today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString()]),
                        'last_month' => $query->whereBetween('date', [today()->subMonthNoOverflow()->startOfMonth()->toDateString(), today()->subMonthNoOverflow()->endOfMonth()->toDateString()]),
                        default => $query,
                    }),

                // Rentang tanggal bebas (Dari dan Sampai, salah satu boleh kosong; satu hari: isi keduanya dengan tanggal yang sama). Kalau diisi,
                // filter Periode di atas tidak berlaku, jadi tanggal lebih lama dari 30 hari tetap terlihat.
                Tables\Filters\Filter::make('date_range')
                    ->label('Rentang Tanggal')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari Tanggal')->native(false)->displayFormat('d M Y'),
                        Forms\Components\DatePicker::make('until')->label('Sampai Tanggal')->native(false)->displayFormat('d M Y'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('date', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('date', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['from'] ?? null) {
                            $indicators[] = 'Dari ' . Carbon::parse($data['from'])->translatedFormat('d M Y');
                        }

                        if ($data['until'] ?? null) {
                            $indicators[] = 'Sampai ' . Carbon::parse($data['until'])->translatedFormat('d M Y');
                        }

                        return $indicators;
                    }),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Karyawan')
                    ->searchable()
                    ->options(fn () => User::query()
                        ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'partner'))
                        ->when(! (auth()->user()?->isFullAccess() ?? false), fn ($q) => $q->where('store_id', auth()->user()?->store_id))
                        ->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn () => auth()->user()?->canSeeStoreAttendance() ?? false),

                Tables\Filters\SelectFilter::make('entry_type')
                    ->label('Jenis Entri')
                    ->options([
                        'clock'      => 'Normal (App)',
                        'manual'     => 'Manual',
                        'field_duty' => 'Dinas Luar',
                        'alpha'      => 'Alpha',
                        'leave'      => 'Izin/Cuti',
                    ]),

                // Kondisi "perlu ditinjau" di sini HARUS persis sama dengan
                // kondisi ->visible() tombol aksi "Tandai Ditinjau" di bawah
                // (telat/pulang-cepat/alpha/di-luar-radius) — sebelumnya
                // outside_radius TIDAK ikut di filter ini (cuma ada di
                // tombol aksi), jadi baris yang CUMA di luar radius (tidak
                // telat/pulang-cepat/alpha) tombolnya tetap muncul tapi
                // tidak pernah ikut ter-filter di sini, bisa terlewat dari
                // radar admin yang menyisir pakai filter ini. Ditemukan
                // dari testing live checklist Absensi Karyawan.
                Tables\Filters\Filter::make('needs_review')
                    ->label('Perlu Ditinjau')
                    ->query(fn (Builder $query) => $query
                        ->where(fn ($q) => $q->where('late_minutes', '>', 0)
                            ->orWhere('early_leave_minutes', '>', 0)
                            ->orWhere('entry_type', 'alpha')
                            ->orWhereNotNull('check_flags')
                            ->orWhere(fn ($q2) => $q2
                                ->whereNotNull('clock_in_distance_meters')
                                ->whereHas('store', fn (Builder $q3) => $q3->whereRaw(
                                    'attendances.clock_in_distance_meters > COALESCE(stores.attendance_radius_meters, ?)',
                                    [Attendance::DEFAULT_RADIUS_METERS]
                                ))))
                        ->where(fn ($q) => $q->whereNull('reviewed_at')->orWhereColumn('reviewed_at', '<', 'updated_at'))
                    ),

                Tables\Filters\Filter::make('has_check_flags')
                    ->label('Perlu Dicek (Foto & Lokasi)')
                    ->query(fn (Builder $query) => $query->whereNotNull('check_flags')),

                Tables\Filters\Filter::make('is_late')
                    ->label('Telat')
                    ->query(fn (Builder $query) => $query->where('late_minutes', '>', 0)),

                // Bandingkan ke radius TOKO masing-masing (fallback
                // DEFAULT_RADIUS_METERS kalau toko belum diatur) — bukan
                // angka tetap, karena tiap toko bisa beda radiusnya (lihat
                // StoreResource "Radius Absen").
                Tables\Filters\Filter::make('outside_radius')
                    ->label('Di Luar Radius Toko')
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('clock_in_distance_meters')
                        ->whereHas('store', fn (Builder $q) => $q->whereRaw(
                            'attendances.clock_in_distance_meters > COALESCE(stores.attendance_radius_meters, ?)',
                            [Attendance::DEFAULT_RADIUS_METERS]
                        ))
                    ),

                Tables\Filters\SelectFilter::make('store_id')
                    ->label('Toko')
                    ->searchable()
                    ->preload()
                    ->relationship('store', 'name')
                    ->visible(fn () => auth()->user()?->isFullAccess()),
            ])
            ->actions([
                // Tampilan baca-saja untuk meninjau bukti absen (foto selfie, jarak, lokasi) tanpa membuka form yang bisa mengubah jam.
                Tables\Actions\ViewAction::make()
                    ->label('Lihat')
                    ->iconButton()
                    ->tooltip('Lihat bukti absen')
                    ->modalHeading(fn (Attendance $record) => "Absensi {$record->user?->name} · {$record->date->translatedFormat('d M Y')}")
                    ->infolist(fn (Attendance $record) => [
                        \Filament\Infolists\Components\Section::make('Waktu')->columns(4)->schema([
                            \Filament\Infolists\Components\TextEntry::make('clock_in_at')->label('Jam Masuk')->dateTime('H:i')->placeholder('—'),
                            \Filament\Infolists\Components\TextEntry::make('clock_out_at')->label('Jam Keluar')->dateTime('H:i')->placeholder('—'),
                            \Filament\Infolists\Components\TextEntry::make('late_minutes')->label('Telat')->formatStateUsing(fn ($state) => $state > 0 ? "{$state} mnt" : '—'),
                            \Filament\Infolists\Components\TextEntry::make('early_leave_minutes')->label('Pulang Cepat')->formatStateUsing(fn ($state) => $state > 0 ? "{$state} mnt" : '—'),
                        ]),
                        \Filament\Infolists\Components\Section::make('Perlu Dicek')->schema([
                            \Filament\Infolists\Components\TextEntry::make('check_flags')->label('Alasan')->color('warning')
                                ->getStateUsing(fn () => collect($record->check_flags)->map(fn ($code) => Attendance::FLAG_LABELS[$code] ?? $code)->all())
                                ->listWithLineBreaks()->bulleted(),
                        ])->visible($record->hasCheckFlags()),
                        \Filament\Infolists\Components\Section::make('Absen Masuk')->columns(3)->schema([
                            \Filament\Infolists\Components\ImageEntry::make('clock_in_photo')->label('Foto')->height(220)
                                ->getStateUsing(fn () => \App\Support\SensitiveFiles::url($record->clock_in_photo))->placeholder('Tanpa foto'),
                            \Filament\Infolists\Components\TextEntry::make('clock_in_distance_meters')->label('Jarak dari toko')
                                ->formatStateUsing(fn ($state) => $state !== null ? "{$state} m" . ($record->isOutsideRadius() ? ' (di luar radius)' : '') : '—')
                                ->color($record->isOutsideRadius() ? 'danger' : null),
                            \Filament\Infolists\Components\TextEntry::make('clock_in_latitude')->label('Lokasi')
                                ->getStateUsing(fn () => $record->clock_in_latitude !== null ? 'Buka di peta' : '—')
                                ->url($record->clock_in_latitude !== null ? "https://www.google.com/maps?q={$record->clock_in_latitude},{$record->clock_in_longitude}" : null, shouldOpenInNewTab: true),
                        ])->visible($record->entry_type === 'clock'),
                        \Filament\Infolists\Components\Section::make('Absen Keluar')->columns(3)->schema([
                            \Filament\Infolists\Components\ImageEntry::make('clock_out_photo')->label('Foto')->height(220)
                                ->getStateUsing(fn () => \App\Support\SensitiveFiles::url($record->clock_out_photo))->placeholder('Tanpa foto'),
                            \Filament\Infolists\Components\TextEntry::make('clock_out_latitude')->label('Lokasi')
                                ->getStateUsing(fn () => $record->clock_out_latitude !== null ? 'Buka di peta' : '—')
                                ->url($record->clock_out_latitude !== null ? "https://www.google.com/maps?q={$record->clock_out_latitude},{$record->clock_out_longitude}" : null, shouldOpenInNewTab: true),
                        ])->visible($record->entry_type === 'clock' && $record->clock_out_at !== null),
                        \Filament\Infolists\Components\TextEntry::make('note')->label('Catatan')->placeholder('—'),
                    ]),

                Tables\Actions\Action::make('review')
                    ->label('Tandai Ditinjau')
                    ->icon('heroicon-o-eye')
                    ->iconButton()
                    ->tooltip('Tandai Ditinjau')
                    ->color('gray')
                    ->visible(fn (Attendance $record) => ! $record->isAcknowledged()
                        && ($record->late_minutes > 0 || $record->early_leave_minutes > 0 || $record->entry_type === 'alpha' || $record->isOutsideRadius() || $record->hasCheckFlags()))
                    ->action(function (Attendance $record) {
                        $record->acknowledge(auth()->id());
                        Notification::make()->title('Ditandai sudah ditinjau')->success()->send();
                    }),

                // Edit LANGSUNG cuma untuk store_manager/full-access
                // (canEdit(), diubah 2026-09-22 audit Majoo f24) — form-nya
                // sendiri masih mengunci field-field sensitif utk non-
                // full-access (lihat disabled() di masing-masing field
                // form()).
                Tables\Actions\EditAction::make()->iconButton()->tooltip('Ubah'),

                // "Ajukan Koreksi" (audit Majoo f24) — pengganti EditAction
                // untuk staff non-manager (EditAction di atas sudah
                // otomatis sembunyi buat mereka lewat canEdit()). Koreksi
                // baris yang SUDAH ADA (attendance_id diisi), beda dari
                // aksi header "Ajukan Koreksi" yang untuk ENTRI BARU.
                Tables\Actions\Action::make('requestCorrectionExisting')
                    ->label('Ajukan Koreksi')
                    ->icon('heroicon-o-paper-airplane')
                    ->iconButton()
                    ->tooltip('Ajukan Koreksi')
                    ->color('gray')
                    ->visible(fn () => ! static::canEdit(null))
                    ->form([
                        Forms\Components\TimePicker::make('clock_in_at')
                            ->label('Jam Masuk')
                            ->seconds(false),

                        Forms\Components\TimePicker::make('clock_out_at')
                            ->label('Jam Keluar')
                            ->seconds(false),

                        Forms\Components\Textarea::make('reason')
                            ->label('Alasan Koreksi')
                            ->required()
                            ->rows(2)
                            ->columnSpanFull(),
                    ])
                    ->fillForm(fn (Attendance $record) => [
                        'clock_in_at' => $record->clock_in_at?->format('H:i'),
                        'clock_out_at' => $record->clock_out_at?->format('H:i'),
                    ])
                    ->action(function (Attendance $record, array $data) {
                        try {
                            app(\App\Services\AttendanceCorrectionService::class)->submit([
                                'attendance_id' => $record->id,
                                'user_id' => $record->user_id,
                                'store_id' => $record->store_id,
                                'date' => $record->date->toDateString(),
                                // Baris Alpha/Izin yang dikoreksi jadi entri manual, bukan tetap Alpha dengan jam.
                                'entry_type' => in_array($record->entry_type, ['alpha', 'leave'], true) ? 'manual' : $record->entry_type,
                                'clock_in_at' => static::withDate($record->date->toDateString(), $data['clock_in_at'] ?? null),
                                'clock_out_at' => static::withDate($record->date->toDateString(), $data['clock_out_at'] ?? null),
                                'reason' => $data['reason'],
                            ], auth()->id());
                        } catch (\RuntimeException $e) {
                            Notification::make()->title('Pengajuan tidak dikirim')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title('Permintaan koreksi dikirim')
                            ->body('Menunggu persetujuan store manager/admin sebelum data absensi resmi berubah.')
                            ->success()
                            ->send();
                    }),

                // Baris 'clock' (absen asli via GPS) TIDAK BISA dihapus
                // sama sekali, oleh siapa pun — kesalahan pada baris ini
                // harus dikoreksi lewat Edit (meninggalkan jejak Activity
                // Log), bukan dihapus tanpa bekas. Baris lain (manual/
                // dinas luar/alpha/izin) tetap bisa dihapus super_admin.
                Tables\Actions\DeleteAction::make()->iconButton()->tooltip('Hapus')
                    ->visible(fn (Attendance $record) => auth()->user()?->isFullAccess()
                        && $record->entry_type !== 'clock'),
            ])
            ->defaultSort('date', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListAttendances::route('/'),
            'create' => Pages\CreateAttendance::route('/create'),
            'edit'   => Pages\EditAttendance::route('/{record}/edit'),
        ];
    }
}
