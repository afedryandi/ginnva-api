<?php

namespace App\Filament\Resources;

use App\Exports\CustomerExport;
use App\Filament\Resources\CustomerResource\Pages;
use App\Models\Customer;
use App\Models\Partner;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;
use Maatwebsite\Excel\Facades\Excel;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Pelanggan';

    // 2026-09-10: dipindah dari Marketing/Konten ke Penjualan > Pelanggan
    // (cluster PelangganCluster), = "Daftar Pelanggan" menu Pelanggan Majoo.
    protected static ?string $cluster = \App\Filament\Clusters\MasterDataCluster::class;

    protected static ?int $navigationSort = 200;

    protected static ?string $navigationLabel = 'Daftar Pelanggan';

    protected static ?string $modelLabel = 'Pelanggan';

    protected static ?string $pluralModelLabel = 'Daftar Pelanggan';

    /**
     * Read-only untuk semua admin — akun customer dibuat sendiri oleh
     * pengguna lewat OTP di mobile app, admin tidak perlu (dan tidak
     * boleh) membuat/edit akun customer secara manual. Resource ini
     * murni untuk MELIHAT siapa saja yang sudah daftar, plus riwayat
     * warranty & booking mereka.
     */
    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * SEBELUMNYA tidak ada override di sini dan tidak ada CustomerPolicy
     * terdaftar — canView() bawaan Resource selalu FALSE untuk siapa pun
     * tanpa Policy (default-deny Laravel). Sama bug class yang sudah
     * ditemukan & diperbaiki di banyak resource lain (ActivityResource,
     * BookingResource, ScrollCodeResource, dst) — di sini akibatnya
     * tombol "Lihat" (Tables\Actions\ViewAction) tidak pernah muncul
     * sama sekali, padahal halaman ViewCustomer (riwayat warranty/
     * booking + aksi "Set Referral") sudah dibangun lengkap. Dibiarkan
     * seluas canViewAny() — tidak ada ->visible() tambahan di kode
     * aslinya untuk ViewAction.
     */
    public static function canView($record): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'view', true);
    }

    /**
     * hasModuleAction(..., false) (audit Majoo f64, 2026-09-23) —
     * default FALSE karena SEBELUMNYA hardcode isFullAccess()-only,
     * admin sekarang bisa memberi izin Hapus ke staff tertentu lewat
     * "Hak Akses Detail" tanpa harus jadi full-access.
     */
    public static function canDelete($record): bool
    {
        $user = auth()->user();

        return $user?->isFullAccess()
            || ($user?->hasMenuAccess(static::class) && $user->hasModuleAction(static::class, 'delete', false));
    }

    /**
     * Gap diperbaiki 2026-09-26 (audit Daftar Pelanggan) -- SEBELUMNYA
     * tidak ada override eksplisit di sini. Dampaknya kecil (tidak ada
     * EditRecord/EditAction terdaftar sama sekali di resource ini --
     * satu-satunya field yang benar-benar bisa diubah, customer_group_id,
     * lewat bulk action "Ubah Grup Pelanggan" di table() yang sudah punya
     * guard ->visible() sendiri, bukan lewat Gate canEdit()), tapi
     * ditambahkan untuk konsisten dengan pola eksplisit di resource lain
     * (jaga-jaga kalau nanti ada EditAction/inline-edit ditambahkan).
     */
    public static function canEdit($record): bool
    {
        $user = auth()->user();

        return $user?->canAccessStaffArea()
            && $user->hasMenuAccess(static::class)
            && $user->hasModuleAction(static::class, 'update', true);
    }

    /**
     * Aksi khusus untuk set referral MANUAL — dipakai sebelum app rilis
     * (belum ada jalur mobile buat customer isi kode referral sendiri),
     * atau untuk koreksi data. SENGAJA dipisah dari form() resource ini
     * (yang sisanya tetap read-only, lihat komentar canViewAny()) supaya
     * cuma dua field referral ini yang bisa admin ubah, bukan buka akses
     * edit nama/email/dll.
     *
     * ADA DUA VARIAN kelas (setReferralTableAction/setReferralHeaderAction)
     * karena di Filament v3.3, action untuk ROW TABEL wajib
     * Filament\Tables\Actions\Action (butuh method ->table() yang dipanggil
     * internal saat dipasang di table()->actions()), sedangkan action untuk
     * HEADER HALAMAN wajib Filament\Actions\Action (Tables\Actions\Action
     * tidak diterima di sana, lihat error "Header actions must be an
     * instance of Filament\Actions\Action"). Konfigurasinya sama persis,
     * cuma dibagi lewat referralFormSchema()/referralFillForm() supaya
     * tidak duplikat logic.
     */
    private static function referralFormSchema(Customer $record): array
    {
        return [
            // Cuma boleh salah satu — customer ini direferensikan customer
            // LAIN atau Partner, tidak dua-duanya sekaligus (supaya jelas
            // siapa sumber referralnya). Diamankan 2 lapis: UI saling
            // mengunci lewat ->live()+->disabled() di bawah, DAN action()
            // di bawah membersihkan yang satu lagi kalau somehow dua-duanya
            // kekirim (mis. race condition/bypass UI).
            Forms\Components\Select::make('referred_by_customer_id')
                ->label('Direferensikan Pelanggan (Ajak Teman)')
                ->relationship(
                    name: 'referredBy',
                    titleAttribute: 'name',
                    modifyQueryUsing: fn (Builder $query) => $query->where('id', '!=', $record->id),
                )
                ->getOptionLabelFromRecordUsing(fn (Customer $c) => "{$c->name} ({$c->referral_code})")
                ->searchable(['name', 'phone_number', 'referral_code'])
                ->preload()
                ->nullable()
                ->live()
                ->disabled(fn (Forms\Get $get) => filled($get('referred_by_partner_id')))
                // WAJIB — field disabled() secara default TIDAK dehydrated
                // (tidak ikut terkirim ke $data saat submit). Tanpa ini,
                // begitu admin clear field ini lalu isi field satunya
                // (yang bikin field ini ke-disable lagi sebelum sempat
                // tersimpan), nilai "sudah dikosongkan" itu tidak pernah
                // sampai ke server — DB tetap menyimpan nilai lama, bukan
                // null. Efeknya dua field bisa kembali terisi berbarengan
                // di database walau UI-nya sudah saling mengunci.
                ->dehydrated(true)
                ->helperText('Kosongkan dulu "Direferensikan Partner" di bawah kalau mau isi ini.'),

            Forms\Components\Select::make('referred_by_partner_id')
                ->label('Direferensikan Partner (Mitra Bisnis)')
                ->relationship(name: 'referredByPartner', titleAttribute: 'business_name')
                ->getOptionLabelFromRecordUsing(fn (Partner $record) => "{$record->business_name} ({$record->referral_code})")
                ->searchable(['business_name', 'referral_code'])
                ->preload()
                ->nullable()
                ->live()
                ->disabled(fn (Forms\Get $get) => filled($get('referred_by_customer_id')))
                ->dehydrated(true)
                ->helperText('Hanya penanda. Poin baru diberikan saat booking pelanggan ini selesai dan invoice-nya sudah terbit. Kosongkan Direferensikan Pelanggan di atas kalau mau isi ini.'),
        ];
    }

    private static function referralFillForm(Customer $record): array
    {
        return [
            'referred_by_customer_id' => $record->referred_by_customer_id,
            'referred_by_partner_id' => $record->referred_by_partner_id,
        ];
    }

    /**
     * Lapis pengaman kedua (server-side) untuk aturan "cuma boleh salah
     * satu" — UI sudah saling mengunci lewat ->disabled(), tapi kalau
     * somehow dua-duanya kekirim, prioritaskan yang baru diisi (bukan
     * gagal diam-diam menyimpan kombinasi yang tidak seharusnya mungkin).
     */
    private static function saveReferral(Customer $record, array $data): void
    {
        // Daftar pilihan sudah mengecualikan pelanggan itu sendiri, tapi nilai kiriman tidak divalidasi di server.
        if ((int) ($data['referred_by_customer_id'] ?? 0) === (int) $record->id) {
            Notification::make()->title('Pelanggan tidak bisa mereferensikan dirinya sendiri.')->danger()->send();

            return;
        }

        if (filled($data['referred_by_customer_id'] ?? null) && filled($data['referred_by_partner_id'] ?? null)) {
            // Yang berubah dari nilai lama dianggap input yang dimaksud.
            if ((int) $data['referred_by_customer_id'] !== (int) $record->referred_by_customer_id) {
                $data['referred_by_partner_id'] = null;
            } else {
                $data['referred_by_customer_id'] = null;
            }
        }

        $record->update($data);
    }

    /**
     * "Data Pribadi" — satu-satunya jalur admin isi jenis kelamin &
     * alamat pelanggan (form resource lain read-only, lihat komentar
     * canViewAny()). Pola sama dengan setReferralTableAction().
     */
    public static function personalDataTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('personalData')
            ->label('Data Pribadi')
            ->icon('heroicon-o-identification')
            ->color('gray')
            // Mengubah data pelanggan: butuh hak "ubah", bukan sekadar bisa melihat daftar.
            ->visible(fn (Customer $record) => ! $record->deleted_at && static::canEdit($record))
            ->form([
                Forms\Components\Select::make('gender')
                    ->label('Jenis Kelamin')
                    ->options(Customer::GENDER_LABELS)
                    ->in(array_keys(Customer::GENDER_LABELS))
                    ->native(false)
                    ->nullable(),

                Forms\Components\Textarea::make('address')
                    ->label('Alamat')
                    ->rows(3)
                    ->maxLength(500),
            ])
            ->fillForm(fn (Customer $record): array => [
                'gender' => $record->gender,
                'address' => $record->address,
            ])
            ->action(fn (Customer $record, array $data) => $record->update([
                'gender' => $data['gender'] ?? null,
                'address' => $data['address'] ?? null,
            ]));
    }

    /** Atur Grup untuk satu pelanggan, tanpa harus memilih lewat aksi massal. */
    public static function setGroupTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('setGroup')
            ->label('Atur Grup')
            ->icon('heroicon-o-user-group')
            ->color('gray')
            ->visible(fn (Customer $record) => ! $record->deleted_at && static::canEdit($record))
            ->form([
                Forms\Components\Select::make('customer_group_id')
                    ->label('Grup Pelanggan')
                    ->options(fn () => \App\Models\CustomerGroup::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id'))
                    ->in(fn () => \App\Models\CustomerGroup::where('is_active', true)->pluck('id')->all())
                    ->placeholder('Tidak ada grup')
                    ->native(false),
            ])
            ->fillForm(fn (Customer $record): array => ['customer_group_id' => $record->customer_group_id])
            ->action(function (Customer $record, array $data) {
                $record->update(['customer_group_id' => $data['customer_group_id'] ?: null]);

                Notification::make()->title('Grup pelanggan diperbarui')->success()->send();
            });
    }

    /**
     * Koreksi No. WhatsApp yang salah ketik. Hanya nomor, bukan email: email dipakai pelanggan untuk login dan
     * diverifikasi lewat OTP, jadi diubahnya harus oleh pemilik akun sendiri. Format sama dengan di app (angka saja, tanpa 0 atau +
     * di depan) dan nomor harus belum dipakai pelanggan lain.
     */
    public static function changePhoneTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('changePhone')
            ->label('Ubah No. WhatsApp')
            ->icon('heroicon-o-phone')
            ->color('gray')
            ->visible(fn (Customer $record) => ! $record->deleted_at && static::canEdit($record))
            ->form(fn (Customer $record): array => [
                Forms\Components\TextInput::make('phone_number')
                    ->label('No. WhatsApp')
                    ->required()
                    ->regex('/^[1-9][0-9]{7,14}$/')
                    ->unique(table: 'customers', column: 'phone_number', ignorable: $record)
                    ->validationMessages([
                        'regex' => 'Isi angka saja (8-15 digit) tanpa 0 atau + di depan, mis. 81234567890.',
                        'unique' => 'Nomor ini sudah dipakai pelanggan lain.',
                    ]),
            ])
            ->fillForm(fn (Customer $record): array => ['phone_number' => $record->phone_number])
            ->action(function (Customer $record, array $data) {
                $record->update(['phone_number' => $data['phone_number']]);

                Notification::make()->title('No. WhatsApp diperbarui')->success()->send();
            });
    }

    public static function setReferralTableAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('setReferral')
            ->label('Set Referral')
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            // Akun yang sudah dihapus/dianonimkan tidak relevan lagi
            // diberi/diubah referral. Butuh hak "ubah".
            ->visible(fn (Customer $record) => ! $record->deleted_at && static::canEdit($record))
            ->form(fn (Customer $record): array => static::referralFormSchema($record))
            ->fillForm(fn (Customer $record): array => static::referralFillForm($record))
            ->action(fn (Customer $record, array $data) => static::saveReferral($record, $data));
    }

    public static function setReferralHeaderAction(): Action
    {
        return Action::make('setReferral')
            ->label('Set Referral')
            ->icon('heroicon-o-user-plus')
            ->color('gray')
            ->visible(fn (Customer $record) => ! $record->deleted_at && static::canEdit($record))
            ->form(fn (Customer $record): array => static::referralFormSchema($record))
            ->fillForm(fn (Customer $record): array => static::referralFillForm($record))
            ->action(fn (Customer $record, array $data) => static::saveReferral($record, $data));
    }

    public static function form(Form $form): Form
    {
        return $form->schema(\App\Support\FormLayout::twoOne([
            Forms\Components\Section::make('Data Akun')
                ->columns(2)
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nama')
                        ->disabled(),

                    Forms\Components\TextInput::make('email')
                        ->label('Email')
                        ->disabled(),

                    Forms\Components\TextInput::make('phone_number')
                        ->label('No. WhatsApp')
                        ->disabled(),

                    Forms\Components\Placeholder::make('email_verified_at')
                        ->label('Email Terverifikasi')
                        ->content(fn (?Customer $record) => $record?->email_verified_at?->format('d M Y H:i') ?? 'Belum'),

                    // Grup Pelanggan (audit Majoo f40) — satu-satunya
                    // field yang benar-benar editable di form ini selain
                    // via aksi tabel terpisah, karena field lain berasal
                    // dari registrasi mobile app.
                    Forms\Components\Select::make('customer_group_id')
                        ->label('Grup Pelanggan')
                        ->relationship('customerGroup', 'name', fn ($query) => $query->where('is_active', true)->orderBy('sort_order'))
                        ->placeholder('Tidak ada grup')
                        ->helperText('Menentukan harga khusus produk untuk pelanggan ini kalau grupnya punya harga di menu Grup Pelanggan.')
                        ->native(false),
                ]),

            Forms\Components\Section::make('Data Pribadi')
                ->description('Diisi admin lewat aksi "Data Pribadi" di daftar pelanggan.')
                ->columns(2)
                ->schema([
                    Forms\Components\Placeholder::make('gender')
                        ->label('Jenis Kelamin')
                        ->content(fn (?Customer $record) => $record?->gender ? (Customer::GENDER_LABELS[$record->gender] ?? $record->gender) : '—'),

                    Forms\Components\Placeholder::make('address')
                        ->label('Alamat')
                        ->content(fn (?Customer $record) => $record?->address ?: '—'),
                ]),

        ], [
            Forms\Components\Section::make('Referral')
                ->columns(1)
                ->schema([
                    Forms\Components\Placeholder::make('referral_code')
                        ->label('Kode Referral Miliknya')
                        ->content(fn (?Customer $record) => $record?->referral_code ?? '—'),

                    Forms\Components\Placeholder::make('referredBy.name')
                        ->label('Diajak Pelanggan')
                        ->content(fn (?Customer $record) => $record?->referredBy?->name
                            ? "{$record->referredBy->name} (kode: {$record->referredBy->referral_code})"
                            : '—'),

                    Forms\Components\Placeholder::make('referredByPartner.business_name')
                        ->label('Direferensikan Partner')
                        ->content(fn (?Customer $record) => $record?->referredByPartner?->business_name
                            ? "{$record->referredByPartner->business_name} (kode: {$record->referredByPartner->referral_code})"
                            : '—'),

                    Forms\Components\Placeholder::make('referrals_list')
                        ->label('Pelanggan yang Direferensikan (Ajak Teman)')
                        ->columnSpanFull()
                        ->content(function (?Customer $record) {
                            if (! $record) return '—';
                            $names = $record->referrals()->pluck('name')->filter()->values();
                            if ($names->isEmpty()) return 'Belum ada yang memakai kode referral ini.';
                            return new HtmlString($names->map(fn ($n) => e($n))->implode('<br>'));
                        }),
                ]),
        ]));
    }

    /**
     * Eager-load — kolom "referredBy.name" & "referredByPartner.business_name"
     * di table() di bawah sebelumnya N+1 per baris (audit framework
     * 2026-09-14, "N+1 query & eager loading").
     */
    public static function getEloquentQuery(): Builder
    {
        // Akun yang dihapus (soft delete, PII sudah dianonimkan) HARUS ikut masuk: tanpa ini Global Scope SoftDeletes
        // menyembunyikannya, sehingga label "(Akun Dihapus)", opsi filter "Akun Dihapus" dan seluruh pengecekan
        // deleted_at di resource ini tidak pernah terpakai. Daftar default-nya tetap hanya akun aktif (lihat filter).
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class])
            ->with(['referredBy', 'referredByPartner', 'customerGroup:id,name']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // SEBELUMNYA akun yang dihapus sendiri oleh customer (lihat
                // Api\Customer\AuthController::deleteAccount() — PII
                // dianonimkan, baris TIDAK dihapus, deleted_at diisi
                // sebagai penanda) tidak dibedakan sama sekali di tabel
                // ini — cuma tampil "—" polos di semua kolom, tidak ada
                // cara admin tahu itu akun yang sengaja dihapus vs data
                // yang memang belum lengkap. Ditemukan saat audit modul
                // Marketing > Akun Customer.
                Tables\Columns\TextColumn::make('name')
                    ->label('Nama')
                    ->formatStateUsing(fn (?string $state, Customer $record) => $record->deleted_at
                        ? '(Akun Dihapus)'
                        : ($state ?? '—'))
                    ->color(fn (Customer $record) => $record->deleted_at ? 'gray' : null)
                    ->searchable(),

                Tables\Columns\TextColumn::make('email')
                    ->label('Email')
                    ->placeholder('—')
                    ->searchable(),

                Tables\Columns\TextColumn::make('phone_number')
                    ->label('No. WhatsApp')
                    ->placeholder('—')
                    // Nomor tersimpan tanpa angka 0/62 di depan; admin biasa mengetik 0812… atau +62 812….
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = preg_replace('/\D/', '', $search);
                        $local = preg_replace('/^(0|62)/', '', $digits);
                        // Hanya isian yang berbentuk nomor telepon (angka, spasi, +, -, kurung) yang dicocokkan sebagai nomor. Kata yang
                        // memuat angka (kode referral, nama) tidak boleh ikut mencocokkan nomor lewat angka-angkanya saja.
                        $looksLikePhone = (bool) preg_match('/^[\d\s+()\-]+$/', $search);

                        // Filament memecah isian menjadi kata-kata (dipisah spasi) dan setiap kata harus cocok. "+62 812 3456" menjadi "+62", "812", "3456":
                        // kata "+62" (atau "0") hanyalah awalan nomor, bukan bagian nomor yang tersimpan, jadi dianggap cocok untuk semua dan tidak
                        // menggugurkan pencarian.
                        $prefixOnly = $looksLikePhone && $digits !== '' && $local === '';

                        return $query->where(fn (Builder $q) => $q
                            ->where('phone_number', 'like', "%{$search}%")
                            ->when($looksLikePhone && $local !== '', fn (Builder $q2) => $q2->orWhere('phone_number', 'like', "%{$local}%"))
                            ->when($prefixOnly, fn (Builder $q2) => $q2->orWhereRaw('1 = 1')));
                    }),

                Tables\Columns\TextColumn::make('customerGroup.name')
                    ->label('Grup')
                    ->placeholder('—')
                    ->badge()
                    ->color('gray'),

                Tables\Columns\TextColumn::make('gender')
                    ->label('Jenis Kelamin')
                    ->formatStateUsing(fn (?string $state) => $state ? (Customer::GENDER_LABELS[$state] ?? $state) : '—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('address')
                    ->label('Alamat')
                    ->placeholder('—')
                    ->limit(40)
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('warranties_count')
                    ->label('Jumlah Garansi')
                    ->counts('warranties'),

                Tables\Columns\TextColumn::make('bookings_count')
                    ->label('Jumlah Booking')
                    ->counts('bookings'),

                Tables\Columns\TextColumn::make('referral_code')
                    ->label('Kode Referral')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('referredBy.name')
                    ->label('Diajak Pelanggan')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('referredByPartner.business_name')
                    ->label('Direferensikan Partner')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('referrals_count')
                    ->label('Jml. Mengajak')
                    ->counts('referrals')
                    ->toggleable(),

                Tables\Columns\IconColumn::make('promo_opt_in')
                    ->label('Setuju Promo')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Daftar Pada')
                    ->dateTime('d M Y')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('promo_opt_in')
                    ->label('Setuju Promo')
                    ->placeholder('Semua')
                    ->trueLabel('Setuju')
                    ->falseLabel('Belum setuju'),
                Tables\Filters\SelectFilter::make('customer_group_id')
                    ->label('Grup Pelanggan')
                    ->options(fn () => \App\Models\CustomerGroup::orderBy('sort_order')->pluck('name', 'id'))
                    ->placeholder('Semua'),
                Tables\Filters\TernaryFilter::make('deleted_at')
                    ->label('Status Akun')
                    ->placeholder('Semua')
                    ->default(false)
                    ->trueLabel('Akun Dihapus')
                    ->falseLabel('Aktif')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('deleted_at'),
                        false: fn (Builder $query) => $query->whereNull('deleted_at'),
                    ),
            ])
            ->headerActions([
                Tables\Actions\Action::make('export')
                    ->label('Export Excel')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->visible(fn () => auth()->user()?->isFullAccess())
                    ->action(function () {
                        // Ekspor berisi data pribadi (nama, email, WhatsApp, alamat): dicatat, konsisten dengan laporan lain.
                        try {
                            activity('report_export')
                                ->causedBy(auth()->user())
                                ->withProperties(['report' => 'customer', 'format' => 'xlsx'])
                                ->log('Export Daftar Pelanggan (xlsx)');
                        } catch (\Throwable $e) {
                            report($e);
                        }

                        return Excel::download(
                            new CustomerExport(),
                            'customers-' . now()->format('Ymd') . '.xlsx'
                        );
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->iconButton()->tooltip('Lihat detail'),
                static::personalDataTableAction(),
                static::setGroupTableAction(),
                static::changePhoneTableAction(),
                static::setReferralTableAction(),
                // Hapus = jalur yang SAMA dengan "Hapus Akun" di app (CustomerAccountDeletionService): data pribadi
                // dianonimkan, bukan sekadar disembunyikan. Booking & garansi tetap utuh.
                Tables\Actions\DeleteAction::make()->iconButton()->tooltip('Hapus')
                    ->visible(fn (Customer $record) => ! $record->deleted_at)
                    ->modalHeading('Hapus Akun Pelanggan?')
                    ->modalDescription('Nama, email, dan nomor WhatsApp pelanggan ini dihapus permanen (dianonimkan). Riwayat booking dan garansi tetap ada tanpa identitas.')
                    ->using(function (Customer $record) {
                        app(\App\Services\CustomerAccountDeletionService::class)->delete($record);

                        return true;
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // "Atur Pelanggan via checklist" (audit Majoo f40) --
                    // dibangun sebagai bulk action (cari/filter pelanggan
                    // dulu, lalu assign sekaligus), bukan checklist raksasa
                    // di halaman Grup Pelanggan yang tidak scalable kalau
                    // jumlah pelanggan besar.
                    Tables\Actions\BulkAction::make('setCustomerGroup')
                        ->label('Atur Grup Pelanggan')
                        ->icon('heroicon-o-user-group')
                        ->color('gray')
                        // Grup menentukan harga khusus pelanggan: butuh hak "ubah".
                        ->visible(fn () => static::canEdit(new Customer()))
                        ->form([
                            Forms\Components\Select::make('customer_group_id')
                                ->label('Grup Pelanggan')
                                ->options(fn () => \App\Models\CustomerGroup::where('is_active', true)->orderBy('sort_order')->pluck('name', 'id'))
                                ->in(fn () => \App\Models\CustomerGroup::where('is_active', true)->pluck('id')->all())
                                ->placeholder('Tidak ada grup (hapus dari grup)')
                                ->native(false),
                        ])
                        ->action(function (\Illuminate\Support\Collection $records, array $data) {
                            $records->each->update(['customer_group_id' => $data['customer_group_id'] ?: null]);

                            Notification::make()
                                ->title(count($records) . ' pelanggan diperbarui grupnya')
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    // Sama dengan hapus satuan: anonimisasi lewat CustomerAccountDeletionService (DeleteBulkAction bawaan
                    // hanya soft delete dan meninggalkan data pribadi).
                    Tables\Actions\BulkAction::make('delete')
                        ->label('Hapus')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn () => static::canDelete(new Customer()))
                        ->requiresConfirmation()
                        ->modalHeading('Hapus Akun Pelanggan Terpilih?')
                        ->modalDescription('Nama, email, dan nomor WhatsApp semua pelanggan terpilih dihapus permanen (dianonimkan). Riwayat booking dan garansi tetap ada tanpa identitas.')
                        ->action(function (\Illuminate\Support\Collection $records) {
                            $service = app(\App\Services\CustomerAccountDeletionService::class);
                            $deleted = 0;

                            foreach ($records as $record) {
                                if ($record->deleted_at) {
                                    continue;
                                }

                                $service->delete($record);
                                $deleted++;
                            }

                            Notification::make()->title("{$deleted} akun pelanggan dihapus")->success()->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            \App\Filament\Resources\CustomerResource\RelationManagers\BookingsRelationManager::class,
            \App\Filament\Resources\CustomerResource\RelationManagers\VehiclesRelationManager::class,
            \App\Filament\Resources\CustomerResource\RelationManagers\WarrantiesRelationManager::class,
            \App\Filament\Resources\RelationManagers\ActivityHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'view' => Pages\ViewCustomer::route('/{record}'),
        ];
    }
}
