<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements FilamentUser, JWTSubject
{
    use HasRoles;
    use LogsActivity;
    use Notifiable;

    /**
     * Alasan perpindahan toko (audit Majoo f57, "Riwayat Karir") --
     * property TRANSIEN (bukan kolom DB, tidak di $fillable), diisi
     * UserResource sesaat sebelum save() supaya booted()::updated() di
     * bawah bisa menyertakannya ke baris EmployeeCareerHistory. Null
     * berarti tidak ada alasan yang diisi (opsional).
     */
    public ?string $pendingTransferReason = null;

    /**
     * "Riwayat Karir" (audit Majoo f57) -- SETIAP kali store_id berubah
     * (lewat jalur mana pun: form edit biasa, bulk action, dll), catat
     * otomatis sebagai baris riwayat yang mudah dibaca HR, BEDA dari
     * LogsActivity generik (baris mentah kolom-per-kolom). Dibatasi
     * SENGAJA ke perpindahan toko/outlet saja -- Ginnva belum punya
     * entitas "Jabatan"/"Departemen" formal (lihat temuan terpisah
     * f79/f80, belum diputuskan).
     */
    protected static function booted(): void
    {
        // No. HP dalam bentuk baku (628…) untuk login dengan No. HP dan pemeriksaan nomor kembar; selalu mengikuti kolom phone.
        static::saving(function (User $user) {
            if ($user->isDirty('phone') || ! array_key_exists('phone_digits', $user->getAttributes())) {
                $user->phone_digits = \App\Support\PhoneNumber::digits($user->phone);
            }
        });

        static::updated(function (User $user) {
            if ($user->wasChanged('store_id')) {
                EmployeeCareerHistory::create([
                    'user_id' => $user->id,
                    'previous_store_id' => $user->getOriginal('store_id'),
                    'new_store_id' => $user->store_id,
                    'reason' => $user->pendingTransferReason,
                    'changed_by' => auth()->id(),
                ]);
            }
        });
    }

    /** Email kosong disimpan NULL (bukan ''), supaya banyak karyawan tanpa email tidak bentrok di indeks unik. */
    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = filled($value) ? trim($value) : null;
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = filled($value) ? trim($value) : null;
    }

    /**
     * Cari akun staf dari isian kolom login: email bila mengandung "@", selain itu No. HP (cocok walau ditulis 0812…, 62812…, atau +62…).
     */
    public static function findByLogin(string $identifier): ?self
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        if (\App\Support\PhoneNumber::looksLikeEmail($identifier)) {
            return static::where('email', $identifier)->first();
        }

        $digits = \App\Support\PhoneNumber::digits($identifier);

        return $digits ? static::where('phone_digits', $digits)->first() : null;
    }

    /** Penanda akun untuk teks log: email, atau No. HP bila tanpa email. */
    public function loginLabel(): string
    {
        return $this->email ?: ($this->phone ?: ('#' . $this->getKey()));
    }

    protected $fillable = [
        'name',
        'email',
        'employee_number',
        'phone',
        'join_date',
        'last_work_date',
        'attendance_start_date',
        'base_salary',
        'contract_end_date',
        'probation_end_date',
        'salary_grade_id',
        'employee_type_id',
        // Profil HRIS (audit Majoo f54) — data personalia formal,
        // semua opsional/nullable. Lihat migrasi
        // 2026_09_22_000020_add_hris_fields_to_users_table.
        'nik',
        'npwp',
        'bpjs_kesehatan_number',
        'bpjs_ketenagakerjaan_number',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relationship',
        'bank_name',
        'bank_account_number',
        'bank_account_holder_name',
        'password',
        'store_id',
        'menu_access',
        'menu_permissions',
        'approval_center_access',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'menu_access' => 'array',
        'menu_permissions' => 'array',
        'join_date' => 'date',
        'last_work_date' => 'date',
        'attendance_start_date' => 'date',
        'base_salary' => 'decimal:2',
        'contract_end_date' => 'date',
        'probation_end_date' => 'date',
        'is_active' => 'boolean',
        'sessions_revoked_at' => 'datetime',
        // Data identitas terenkripsi di database (Karyawan Fase 0, UU PDP); terbaca normal lewat model.
        'nik' => 'encrypted',
        'npwp' => 'encrypted',
        'bpjs_kesehatan_number' => 'encrypted',
        'bpjs_ketenagakerjaan_number' => 'encrypted',
        'bank_account_number' => 'encrypted',
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /** Cabut semua token aplikasi yang sudah terbit (dipakai saat password direset oleh orang lain). */
    public function revokeSessions(): void
    {
        $this->forceFill(['sessions_revoked_at' => now()])->saveQuietly();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * Role yang TIDAK PERNAH boleh masuk Filament panel — login mobile app
     * saja (guard 'api'). Kebalikan dari pendekatan "daftar role yang
     * boleh": role staff/divisi baru yang dibuat admin sendiri lewat
     * RoleResource otomatis kebagian akses panel TANPA perlu ada yang
     * update array PHP ini setiap kali ada divisi baru — cuma installer &
     * partner yang memang secara desain tidak pernah pakai Filament sama
     * sekali, dua-duanya sudah final & tidak akan nambah.
     */
    public const NO_PANEL_ROLES = ['installer', 'partner'];

    /**
     * super_admin & direksi = akses penuh, tidak pernah dibatasi menu_access.
     */
    public function isFullAccess(): bool
    {
        return $this->hasAnyRole(['super_admin', 'direksi']);
    }

    /** Menerbitkan dan membatalkan surat izin keluar kendaraan: kasir/admin Tab kantor, spv finance, akses penuh. */
    public function canIssueExitPermit(?\App\Models\Booking $booking = null): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        if (! $this->hasAnyRole(['admin', 'spv_finance'])) {
            return false;
        }

        return $booking === null || ($this->store_id !== null && (int) $this->store_id === (int) $booking->store_id);
    }

    /** Memeriksa kode surat izin keluar: akses penuh (semua toko) atau akun yang menunya dicentang, di toko booking itu. */
    public function canVerifyExitPermit(\App\Models\Booking $booking): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        return $this->canVerifyAnyExitPermit() && (int) $this->store_id === (int) $booking->store_id;
    }

    /** Punya hak penjaga di tokonya sendiri (akses penuh: semua toko). Dipakai menu Izin Keluar di beranda aplikasi staf. */
    public function canVerifyAnyExitPermit(): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        if ($this->store_id === null) {
            return false;
        }

        // Dicek langsung pada menu_access (bukan hasExplicitMenuAccess) supaya tidak bergantung pada role panel.
        return is_array($this->menu_access) && in_array('VehicleExitPermitVerify', $this->menu_access, true);
    }

    /** Admin Tab kantor: input data harian, tanpa menu sensitif (lihat App\Support\DeskAdminPolicy). */
    public function isDeskAdmin(): bool
    {
        return ! $this->isFullAccess() && $this->hasRole(\App\Support\DeskAdminPolicy::ROLE);
    }

    /** Void invoice: semua akun dengan menu Invoice seperti sebelumnya, kecuali admin Tab kantor. */
    public function canVoidInvoices(): bool
    {
        return ! $this->isDeskAdmin();
    }

    /**
     * Dipakai untuk tahap pertama approval berjenjang Transaksi Keuangan
     * (Fase 4 — Kontrol & Kepatuhan, 2026-09-15) — lihat
     * FinanceTransactionApprovalService. Sengaja terpisah dari
     * isFullAccess() karena store_manager BUKAN full-access (masih
     * dikunci ke store_id sendiri untuk hal lain), tapi punya wewenang
     * approval tahap 1 untuk pengeluaran toko sendiri.
     */
    public function isStoreManager(): bool
    {
        return $this->hasRole('store_manager');
    }

    /**
     * Boleh masuk ke Filament panel sama sekali — TIDAK berarti boleh lihat
     * semua menu (itu diatur per-resource lewat hasMenuAccess()). Berlaku
     * untuk role APA PUN selain yang ada di NO_PANEL_ROLES, termasuk role
     * baru yang dibuat admin sendiri lewat RoleResource — supaya tidak
     * perlu edit kode tiap kali ada divisi baru.
     */
    public function canAccessStaffArea(): bool
    {
        return $this->roles->pluck('name')->diff(self::NO_PANEL_ROLES)->isNotEmpty();
    }

    /**
     * Role staff "biasa" (bukan full-access, bukan installer/partner) —
     * dipakai untuk hal-hal yang relevan buat staff toko/kantor: label
     * chat, fan-out notifikasi ke staff toko, dsb. Termasuk role baru yang
     * dibuat lewat RoleResource secara otomatis.
     */
    public function isRestrictedStaff(): bool
    {
        return $this->canAccessStaffArea() && ! $this->isFullAccess();
    }

    /**
     * Gate masuk ke Filament admin panel. Akun yang dinonaktifkan
     * (is_active = false, lihat UserResource "Nonaktifkan") tidak boleh
     * login ke panel maupun mobile app — lihat juga pengecekan yang sama
     * di Staff\AuthController::login() untuk sisi mobile (guard 'api'
     * tidak lewat canAccessPanel() sama sekali, jadi gate ini SENGAJA
     * diduplikasi di kedua tempat, bukan bug).
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active && $this->canUsePanelAttendance();
    }

    /**
     * Installer yang absen lewat panel karena belum ada aplikasinya (iPhone): peran installer saja dan hak aksesnya persis "Absen Saya"
     * (keputusan pemilik 2026-12-23). Akses kosong TIDAK dihitung, dan dia tetap bukan staf panel (canAccessStaffArea() false).
     */
    public function isAttendanceOnlyInstaller(): bool
    {
        return $this->roles->pluck('name')->values()->all() === ['installer']
            && array_values((array) $this->menu_access) === [\App\Filament\Resources\UserResource::APP_ONLY_MODULE]
            && empty($this->menu_permissions);
    }

    /** Boleh membuka halaman Absen Saya di panel: staf panel, atau installer yang khusus absen. */
    public function canUsePanelAttendance(): bool
    {
        return $this->canAccessStaffArea() || $this->isAttendanceOnlyInstaller();
    }

    /**
     * Punya riwayat HR (absensi/cuti/gaji/SP/perpanjangan kontrak) yang
     * akan MUSNAH PERMANEN kalau akun ini di-hard-delete (semua tabel
     * itu cascadeOnDelete ke users.id). Dipakai UserResource untuk
     * menutup jalur hapus permanen & mengarahkan ke "Nonaktifkan" saja
     * begitu riwayatnya sudah ada — supaya data payroll/absensi untuk
     * kebutuhan pajak/BPJS/audit tidak pernah hilang tanpa sengaja.
     */
    public function hasHrHistory(): bool
    {
        return $this->attendances()->exists()
            || $this->leaveRequests()->exists()
            || $this->payrolls()->exists()
            || $this->warningLetters()->exists()
            || $this->contractExtensions()->exists();
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function partner()
    {
        return $this->hasOne(Partner::class);
    }

    /**
     * Data roster teknisi (level sertifikasi) yang ditautkan ke akun ini —
     * lihat TechnicianResource "Akun Installer". Opsional; banyak
     * installer belum punya baris Technician yang tertaut.
     */
    public function technician()
    {
        return $this->hasOne(Technician::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function leaveRequests()
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function payrolls()
    {
        return $this->hasMany(Payroll::class);
    }

    public function warningLetters()
    {
        return $this->hasMany(WarningLetter::class);
    }

    public function contractExtensions()
    {
        return $this->hasMany(ContractExtension::class)->latest();
    }

    public function employeeType()
    {
        return $this->belongsTo(EmployeeType::class);
    }

    public function salaryGrade()
    {
        return $this->belongsTo(SalaryGrade::class);
    }

    public function checklistItems()
    {
        return $this->hasMany(EmployeeChecklistItem::class);
    }

    public function policyAcknowledgments()
    {
        return $this->hasMany(PolicyAcknowledgment::class);
    }

    public function ppeIssuances()
    {
        return $this->hasMany(PpeIssuance::class);
    }

    public function employeeTrainings()
    {
        return $this->hasMany(EmployeeTraining::class);
    }

    public function performanceReviews()
    {
        return $this->hasMany(PerformanceReview::class);
    }

    public function financeDashboardWidgets()
    {
        return $this->hasMany(FinanceDashboardWidget::class);
    }

    public function documents()
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function careerHistories()
    {
        return $this->hasMany(EmployeeCareerHistory::class)->latest();
    }

    /**
     * Label yang ditampilkan di chat booking — SENGAJA bukan nama asli
     * staff (privasi/profesionalitas), tapi berdasarkan jabatan. Supaya
     * tidak N+1, panggil method ini setelah eager-load 'store:id,name'
     * pada query yang memuat user ini (lihat BookingMessageController).
     */
    public function chatDisplayLabel(): string
    {
        if ($this->isFullAccess()) {
            return 'Ginnva Management';
        }

        if ($this->hasRole('installer')) {
            return 'Tim Instalasi';
        }

        // Leader installer mewakili tim instalasi di chat booking (installer sendiri tidak ikut chat, 2026-10-10).
        if ($this->hasRole('installer_leader')) {
            return 'Leader Installer';
        }

        // Store Manager tampil sebagai jabatannya; staf toko lain (admin/kasir) tetap "Admin Toko".
        if ($this->isStoreManager()) {
            return $this->store ? "Store Manager {$this->store->name}" : 'Store Manager';
        }

        if ($this->isRestrictedStaff()) {
            return $this->store ? "Admin Toko {$this->store->name}" : 'Admin Toko';
        }

        return 'Tim Ginnva';
    }

    public function getDefaultGuardName(): string
    {
        return 'web';
    }

    /**
     * Dipanggil dari canViewAny() tiap Filament Resource untuk cek "apakah
     * user ini boleh lihat menu X" — di atas pengecekan role yang sudah ada.
     *
     * - super_admin/direksi (isFullAccess()): SELALU true, tidak pernah
     *   dibatasi field menu_access.
     * - menu_access NULL (belum pernah diatur admin): SELALU true — supaya
     *   akun staff yang sudah ada sebelum fitur ini tidak mendadak
     *   kehilangan akses ke menu yang biasa mereka pakai.
     * - menu_access array (sudah diatur eksplisit, termasuk array kosong):
     *   true HANYA kalau nama resource ini ($resourceClass, boleh nama
     *   class penuh atau basename-nya) ada di daftar.
     */
    public function hasMenuAccess(string $resourceClass): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        if ($this->isDeskAdmin() && \App\Support\DeskAdminPolicy::hidesMenu($resourceClass)) {
            return false;
        }

        if ($this->menu_access === null) {
            return true;
        }

        $basename = class_basename($resourceClass);

        return in_array($resourceClass, $this->menu_access, true)
            || in_array($basename, $this->menu_access, true);
    }

    /**
     * Boleh memutuskan (setujui/tolak) pengajuan izin/cuti: akses penuh untuk semua toko; store manager dan Spv Finance hanya untuk tokonya
     * sendiri dan tidak untuk pengajuannya sendiri (keputusan 2026-10-30).
     */
    public function canDecideLeaveFor(\App\Models\LeaveRequest $request): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        return ($this->isStoreManager() || $this->hasRole('spv_finance'))
            && $this->store_id !== null
            && $this->store_id === $request->store_id
            && $this->id !== $request->user_id;
    }

    /** Urutan prioritas role untuk label dan pengecekan di aplikasi bila satu akun memegang lebih dari satu role. */
    public const ROLE_PRIORITY = ['super_admin', 'direksi', 'store_manager', 'installer_leader', 'spv_finance', 'installer', 'partner'];

    /**
     * Role utama akun: role dengan wewenang tertinggi menurut ROLE_PRIORITY, selain itu role pertama menurut abjad. Dipakai API supaya akun
     * dengan beberapa role (mis. direksi dan spv_finance) tidak bergantung pada urutan acak role pertama.
     */
    public function primaryRoleName(): ?string
    {
        $names = $this->getRoleNames();

        foreach (self::ROLE_PRIORITY as $name) {
            if ($names->contains($name)) {
                return $name;
            }
        }

        return $names->sort()->first();
    }

    /** Role yang tidak wajib absen: direksi (2026-11-02) dan admin Tab kantor, perangkat bersama banyak orang (2026-12-17). */
    public const ATTENDANCE_EXEMPT_ROLES = ['direksi', 'admin'];

    public function isAttendanceExempt(): bool
    {
        return $this->hasAnyRole(self::ATTENDANCE_EXEMPT_ROLES);
    }

    /** Karyawan yang wajib absen: semua kecuali role yang dibebaskan. Dipakai penanda Alpha otomatis dan pengingat belum absen. */
    public function scopeRequiresAttendance($query)
    {
        return $query->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', self::ATTENDANCE_EXEMPT_ROLES));
    }

    /**
     * Karyawan yang absensinya sudah berlaku pada $date (default hari ini). Kolom Mulai Wajib Absen kosong berarti berlaku sejak awal.
     * Dipakai bersama requiresAttendance() oleh Alpha otomatis, pengingat belum absen, daftar Belum Absen, dan potongan Alpha di Payroll.
     */
    public function scopeAttendanceStarted($query, $date = null)
    {
        $day = \Illuminate\Support\Carbon::parse($date ?? today())->toDateString();

        return $query->where(fn ($q) => $q->whereNull('attendance_start_date')->orWhereDate('attendance_start_date', '<=', $day));
    }

    /**
     * Boleh melihat absensi SEMUA karyawan tokonya: akses penuh, store manager, atau staf yang diberi izin Buat/Ubah langsung di Hak Akses Detail.
     * Staf lain hanya melihat dan mengajukan koreksi untuk absensinya sendiri.
     */
    public function canSeeStoreAttendance(): bool
    {
        $resource = \App\Filament\Resources\AttendanceResource::class;

        return $this->isFullAccess()
            || $this->isStoreManager()
            || $this->hasModuleAction($resource, 'update', false)
            || $this->hasModuleAction($resource, 'create', false);
    }

    /**
     * Untuk menu sensitif (data personalia semua karyawan): akses penuh, atau staf yang menunya DICENTANG eksplisit.
     * Beda dari hasMenuAccess(), akun dengan menu_access kosong (bawaan akun baru) TIDAK lolos.
     */
    public function hasExplicitMenuAccess(string $resourceClass): bool
    {
        // Menu yang dimatikan lewat saklar fitur tertutup untuk semua orang, akses penuh sekalipun. Satu titik ini juga menutup aplikasi
        // staf (has_*_access), widget Dashboard Inventaris, dan endpoint API yang memakai hasAssetAccess()/hasConsumableAccess().
        if (self::isMenuSwitchedOff($resourceClass)) {
            return false;
        }

        // Admin Tab kantor (keputusan pemilik 2026-12-17, opsi 1): menu eksplisit seperti Memo, Permohonan Pembelian, dan stok terbuka tanpa
        // dicentang satu per satu; yang ditutup DeskAdminPolicy (omzet, karyawan, keuangan, sistem) tetap tertutup.
        if ($this->isDeskAdmin() && ! \App\Support\DeskAdminPolicy::hidesMenu($resourceClass)) {
            return true;
        }

        return $this->isFullAccess()
            || ($this->canAccessStaffArea() && is_array($this->menu_access) && $this->hasMenuAccess($resourceClass));
    }

    /** Menu yang dimatikan saklar fitur (config/features.php): Barang Habis Pakai (+ riwayatnya) dan Aset Tetap. */
    public static function isMenuSwitchedOff(string $resourceClass): bool
    {
        return match ($resourceClass) {
            \App\Filament\Resources\ConsumableItemResource::class,
            \App\Filament\Resources\ConsumableItemMovementResource::class => ! config('features.consumables'),
            \App\Filament\Resources\AssetResource::class => ! config('features.assets'),
            default => false,
        };
    }

    /**
     * Matriks Hak Akses granular per-aksi (audit Majoo f64, 2026-09-23)
     * — lapisan LEBIH HALUS di ATAS hasMenuAccess(), bukan pengganti.
     * hasMenuAccess() cuma jawab "boleh lihat resource ini sama sekali
     * atau tidak"; method ini jawab "kalau boleh lihat, boleh $action
     * ('view'/'create'/'update'/'delete'/'void') juga atau tidak".
     *
     * SETIAP aksi berdiri SENDIRI-SENDIRI (diubah 2026-09-23 dari model
     * allowlist-per-modul yang lama) — centang di "Hak Akses Detail"
     * cuma MENAMBAH izin untuk aksi itu spesifik, TIDAK PERNAH
     * mempengaruhi aksi lain di modul yang sama. Model lama (begitu 1
     * aksi dicentang, seluruh modul jadi allowlist & aksi lain yang
     * tidak dicentang otomatis terkunci) ternyata jadi jebakan: admin
     * yang niatnya cuma menambah izin Hapus tanpa sadar mencabut Lihat/
     * Buat/Ubah karena lupa ikut mencentangnya. Konsekuensinya:
     * checklist ini SEKARANG cuma bisa dipakai utk MENAMBAH izin di atas
     * default, bukan MEMBATASI aksi yang defaultnya sudah boleh — kalau
     * suatu saat perlu pembatasan per-user itu perlu mekanisme terpisah.
     *
     * $defaultWhenUnset menentukan sikap kalau aksi ini TIDAK dicentang
     * di checklist (menu_permissions NULL total, resource tidak ada di
     * map, atau ada di map tapi $action-nya tidak dicentang) — WAJIB
     * diisi eksplisit oleh pemanggil per-aksi, BUKAN 1 default global,
     * supaya migrasi fitur ini tidak diam-diam mengubah hak akses siapa
     * pun:
     * - Aksi yang SEBELUMNYA sudah otomatis mengikuti hasMenuAccess()
     *   (view/create/update di kebanyakan Resource) -> panggil dengan
     *   default TRUE, supaya akun lama tidak kehilangan kemampuan yang
     *   sudah biasa mereka pakai sebelum fitur ini ada.
     * - Aksi yang SEBELUMNYA lebih ketat dari sekadar hasMenuAccess()
     *   (mis. Booking::canDelete() yang cuma isFullAccess()-only, atau
     *   Void yang memang belum ada sama sekali) -> panggil dengan
     *   default FALSE, supaya staff biasa TIDAK diam-diam mendapat
     *   kemampuan baru (hapus/void) cuma karena belum pernah dicentang
     *   — harus dicentang eksplisit oleh admin dulu di form User.
     */
    public function hasModuleAction(string $resourceClass, string $action, bool $defaultWhenUnset): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        if (! $this->hasMenuAccess($resourceClass)) {
            return false;
        }

        if ($this->isDeskAdmin() && \App\Support\DeskAdminPolicy::blocksAction($resourceClass, $action)) {
            return false;
        }

        $basename = class_basename($resourceClass);
        $menuPermissions = $this->menu_permissions ?? [];
        $allowed = $menuPermissions[$resourceClass] ?? $menuPermissions[$basename] ?? [];

        if (in_array($action, $allowed, true)) {
            return true;
        }

        return $defaultWhenUnset;
    }

    /**
     * Izin eksplisit mengalahkan peran (keputusan pemilik 2026-11-28): bila admin sudah menyimpan
     * centang "Hak Akses Detail" untuk menu ini (entri ada di menu_permissions, walau hanya
     * "Lihat"), HANYA centang itu yang berlaku -- peran (mis. Store Manager) tidak lagi
     * memberi kemampuan tambahan. Bila tidak ada entri sama sekali, dipakai bawaan peran
     * ($roleDefault) supaya akun lama tidak berubah. Akses penuh selalu boleh.
     */
    public function moduleActionOrRoleDefault(string $resourceClass, string $action, bool $roleDefault): bool
    {
        if ($this->isFullAccess()) {
            return true;
        }

        if (! $this->hasMenuAccess($resourceClass)) {
            return false;
        }

        if ($this->isDeskAdmin() && \App\Support\DeskAdminPolicy::blocksAction($resourceClass, $action)) {
            return false;
        }

        $menuPermissions = $this->menu_permissions ?? [];
        $entry = $menuPermissions[$resourceClass] ?? $menuPermissions[class_basename($resourceClass)] ?? null;

        if (is_array($entry)) {
            return in_array($action, $entry, true);
        }

        return $roleDefault;
    }

    /**
     * Boleh menyetujui/menolak koreksi absensi: akses penuh, atau Store Manager (bawaan peran)
     * -- kecuali admin sudah menyimpan centang eksplisit menu Absensi Karyawan; maka hanya
     * centang "Ubah" yang menentukan (keputusan pemilik 2026-11-28).
     */
    public function canDecideAttendanceCorrections(): bool
    {
        // Persetujuan bukan wewenang admin Tab kantor (keputusan pemilik 2026-12-14).
        if ($this->isDeskAdmin()) {
            return false;
        }

        return $this->moduleActionOrRoleDefault(\App\Filament\Resources\AttendanceResource::class, 'update', $this->isStoreManager());
    }

    /**
     * Dipakai app mobile staff untuk memutuskan halaman awal setelah
     * login (lihat AuthController::transform()) — installer SELALU true
     * di sini walau canAccessStaffArea()-nya false (installer tidak
     * punya akses panel Filament sama sekali), karena mereka tetap perlu
     * lihat booking yang di-assign ke diri sendiri lewat mobile app.
     */
    public function hasBookingAccess(): bool
    {
        // Leader installer memegang semua akses installer (keputusan pemilik 2026-12-07), tanpa perlu menu Booking dicentang.
        if ($this->hasAnyRole(['installer', 'installer_leader'])) {
            return true;
        }

        return $this->hasBookingMenu();
    }

    /**
     * Boleh memilih/mengubah kategori booking ke Giveaway atau Maintenance (rancangan 2026-12-14). Peran lain selalu Penjualan.
     */
    public function canSetBookingCategory(): bool
    {
        return $this->hasAnyRole(['store_manager', 'spv_finance', 'admin', 'super_admin', 'direksi']);
    }

    /**
     * Menu Booking benar-benar tercentang (tanpa pengecualian peran). Dipakai untuk MEMBUAT booking: leader installer mendapat akses lihat
     * booking dari perannya, tetapi hak membuat booking tetap mengikuti menu Booking di Hak Akses seperti sebelumnya.
     */
    public function hasBookingMenu(): bool
    {
        return $this->canAccessStaffArea()
            && $this->hasMenuAccess(\App\Filament\Resources\BookingResource::class);
    }

    /**
     * Dipakai app mobile staff buat putuskan apakah ikon "Lead Quotation"
     * ditampilkan — SEBELUMNYA fitur ini tidak ada visibilitas mobile sama
     * sekali (cuma bisa dikelola lewat Filament), lihat audit modul
     * Quotation 2026-08-27. Installer TIDAK diikutkan (beda dari
     * hasBookingAccess()) — installer memang tidak pernah menangani lead
     * penjualan, cuma booking yang sudah di-assign ke dirinya.
     */
    public function hasQuotationAccess(): bool
    {
        return $this->canAccessStaffArea()
            && $this->hasMenuAccess(\App\Filament\Resources\QuotationResource::class);
    }

    /**
     * Sama tujuannya dengan hasBookingAccess() — true kalau akun ini
     * dicentang akses ke SALAH SATU menu inventaris (Barang/Bahan
     * Baku/Aset) di Filament. Dipakai buat putuskan apakah staff diarahkan
     * ke hub Inventaris sama sekali; untuk filter menu MANA yang
     * ditampilkan di dalam hub itu, pakai 3 method granular di bawah.
     */
    public function hasInventoryAccess(): bool
    {
        // SEBELUMNYA hasMaterialMemoAccess() tidak disertakan — staff yang
        // CUMA diberi akses menu Memo (tanpa PPF/WF, Bahan Baku, Aset,
        // atau Barang Habis Pakai) tidak akan lihat tombol kubus ke hub
        // Inventaris sama sekali, walau backend sebenarnya mengizinkan
        // mereka membuka menu Memo begitu sampai di sana.
        return $this->hasPpfWfAccess() || $this->hasMaterialAccess() || $this->hasAssetAccess()
            || $this->hasConsumableAccess() || $this->hasMaterialMemoAccess() || $this->hasPurchaseRequestAccess();
    }

    /**
     * Akses SPK (mobile & API): installer selalu (mengisi SPK bagian dari
     * pekerjaannya, scoping ke booking miliknya ditegakkan di controller);
     * staf lain wajib punya menu SPK (keputusan 2026-10-06).
     */
    /**
     * Membuat SPK baru: installer mana pun (tidak harus leader, keputusan 2026-11-17; hanya untuk booking yang
     * ditugaskan padanya, ditegakkan di SpkController::store()), leader installer, store manager, direksi, super admin.
     * Staf lain melihat / melengkapi SPK sesuai akses menunya.
     */
    /** Invoice di aplikasi staf: hanya spv finance dan akses penuh (keputusan pemilik 2026-11-27). */
    public function canManageInvoices(): bool
    {
        return $this->isFullAccess() || $this->hasRole('spv_finance');
    }

    /**
     * Installer dan leader installer hanya melihat booking dan SPK (keputusan pemilik 2026-12-21). Yang boleh mengisi: store manager, akses
     * penuh, admin, dan siapa pun yang menu Booking atau SPK-nya dicentang eksplisit di Hak Akses (installer/leader yang diberi akses tetap
     * boleh).
     */
    public function isBookingSpkReadOnly(): bool
    {
        return $this->hasAnyRole(['installer', 'installer_leader'])
            && ! $this->isFullAccess()
            && ! $this->isStoreManager()
            && ! $this->hasExplicitMenuAccess(\App\Filament\Resources\BookingResource::class)
            && ! $this->hasExplicitMenuAccess(\App\Filament\Resources\SpkResource::class);
    }

    /** Menginput pengajuan gagal pasang atas nama installer (2026-12-22): admin, store manager, akses penuh. */
    public function canSubmitInstallFailure(): bool
    {
        return $this->isFullAccess() || $this->hasAnyRole(['store_manager', 'admin']);
    }

    public function canCreateSpk(): bool
    {
        return $this->isFullAccess()
            || $this->hasAnyRole(['store_manager', 'admin'])
            || ($this->hasAnyRole(['installer', 'installer_leader']) && ! $this->isBookingSpkReadOnly());
    }

    /** Admin Tab kantor yang menu Memo-nya dicentang otomatis boleh membuat dan mengubah memo, tanpa centang Hak Akses Detail. */
    public function canWriteMemo(): bool
    {
        return $this->isDeskAdmin() && $this->hasExplicitMenuAccess(\App\Filament\Resources\MaterialMemoResource::class);
    }

    public function hasSpkAccess(): bool
    {
        // Leader installer memegang semua akses installer (keputusan pemilik 2026-12-07); cakupannya seluruh SPK tokonya (controller).
        if ($this->hasAnyRole(['installer', 'installer_leader'])) {
            return true;
        }

        return $this->canAccessStaffArea()
            && $this->hasMenuAccess(\App\Filament\Resources\SpkResource::class);
    }

    public function hasPpfWfAccess(): bool
    {
        // Eksplisit (bukan akses bawaan): lihat InventoryItemResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\InventoryItemResource::class);
    }

    /** Keluarkan dari Gudang / Masukkan ke Gudang: staff gudang (menu PPF/WF dengan hak ubah) dan akses penuh. */
    public function canMoveRolls(): bool
    {
        return $this->isFullAccess()
            || ($this->hasPpfWfAccess() && $this->hasModuleAction(\App\Filament\Resources\InventoryItemResource::class, 'update', false));
    }

    /** Roll milik Ginnva House (tempat semua roll yang dikeluarkan) boleh digerakkan petugas gudang dari toko mana pun; selain itu aturan toko biasa. */
    public function canMoveRollAt(?int $rollStoreId): bool
    {
        return $rollStoreId === null || $this->isFullAccess() || $rollStoreId === $this->store_id || $rollStoreId === Store::forQuotations()?->id;
    }

    public function hasMaterialAccess(): bool
    {
        // Eksplisit (bukan akses bawaan): lihat RawMaterialResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\RawMaterialResource::class);
    }

    public function hasAssetAccess(): bool
    {
        // Eksplisit (bukan akses bawaan): lihat AssetResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\AssetResource::class);
    }

    public function hasConsumableAccess(): bool
    {
        // Barang Habis Pakai dimatikan saklar fitur (FEATURE_CONSUMABLES): tidak ada akses sama sekali, apa pun isi Hak Akses akunnya.
        if (! config('features.consumables')) {
            return false;
        }

        // Eksplisit (bukan akses bawaan): lihat ConsumableItemResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\ConsumableItemResource::class);
    }

    /**
     * Petugas gudang: akun dengan menu gudang (PPF/WF atau Barang) di Hak Akses, akses penuh ikut. Mereka yang mencatat pengambilan bahan
     * (Catat Pemakaian roll), termasuk untuk pengajuan gagal pasang yang sudah disetujui (keputusan pemilik 2026-12-07).
     */
    public function isWarehouseStaff(): bool
    {
        return $this->hasPpfWfAccess() || $this->hasConsumableAccess();
    }

    /**
     * Installer dan Installer Leader selalu boleh mengajukan memo barang untuk tokonya dan melihat memonya sendiri, tanpa menu Memo di Hak
     * Akses (2026-11-17). Peran lain tetap memerlukan menu Memo.
     */
    public function canRequestMemo(): bool
    {
        // Alur memo admin (2026-12-17): teknisi menyebutkan kebutuhannya ke admin, admin yang mengajukan lengkap dengan barang dan jumlah.
        // Installer dan installer leader tidak lagi mengajukan sendiri.
        return $this->isDeskAdmin();
    }

    /**
     * Jabatan kantor yang boleh mencatat barang dan penyerahan memo seperti staf gudang, walau tidak punya menu barangnya (2026-12-01): jabatan di
     * config('memo.handover_roles'), bawaan admin. Berlaku untuk pengambilan pertama maupun tambahan. Persetujuan tetap di store manager.
     */
    public function isMemoHandoverOffice(): bool
    {
        return $this->hasAnyRole((array) config('memo.handover_roles', ['admin']));
    }

    public function hasMaterialMemoAccess(): bool
    {
        // Eksplisit (bukan akses bawaan): lihat MaterialMemoResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\MaterialMemoResource::class);
    }

    public function hasPurchaseRequestAccess(): bool
    {
        // Eksplisit (bukan akses bawaan): lihat PurchaseRequestResource::canViewAny().
        return $this->hasExplicitMenuAccess(\App\Filament\Resources\PurchaseRequestResource::class);
    }

    /**
     * Riwayat lengkap penugasan Jadwal Kerja (WorkSchedule) karyawan ini
     * -- audit Majoo vs Ginnva, modul "Jadwal Kerja", dibangun 2026-09-22.
     */
    public function scheduleAssignments()
    {
        return $this->hasMany(\App\Models\EmployeeScheduleAssignment::class);
    }

    /**
     * Penugasan Jadwal Kerja yang AKTIF SEKARANG (atau null kalau belum
     * pernah di-assign apa pun) -- lihat EmployeeScheduleAssignment::activeFor().
     */
    public function currentScheduleAssignment(): ?\App\Models\EmployeeScheduleAssignment
    {
        return \App\Models\EmployeeScheduleAssignment::activeFor($this->id);
    }

    public function getActivitylogOptions(): LogOptions
    {
        // SENGAJA tidak masukkan 'password' walau di-hash — jangan pernah
        // simpan representasi password di log manapun. 'menu_access' SENGAJA
        // dimasukkan — ini perubahan hak akses, salah satu hal paling
        // sensitif yang perlu diaudit (siapa mengubah akses menu siapa).
        // 'base_salary' ditambahkan 2026-09-23 (audit Majoo f60) — gaji
        // pokok adalah data HR paling sensitif, sebelumnya perubahannya
        // (siapa/kapan/dari-berapa-ke-berapa) sama sekali tidak tercatat,
        // sama pola gap-nya dgn Technician::commission_amount sebelum
        // diperbaiki (lihat App\Models\Technician).
        // 'is_active' ditambahkan 2026-09-26 (audit fitur User) --
        // menonaktifkan akun (mencabut akses login sepenuhnya, lihat
        // toggleActive() di UserResource) SEBELUMNYA tidak tercatat sama
        // sekali di sini, padahal sama sensitifnya dengan perubahan
        // role/menu_access -- siapa-menonaktifkan-siapa-kapan wajib
        // terlacak untuk akun yang jadi fondasi otorisasi sistem.
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'store_id', 'menu_access', 'menu_permissions', 'approval_center_access', 'base_salary', 'is_active', 'last_work_date'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('user')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "User \"{$this->name}\" ({$this->loginLabel()}) dibuat",
                'updated' => "User \"{$this->name}\" ({$this->loginLabel()}) diubah",
                'deleted' => "User \"{$this->name}\" ({$this->loginLabel()}) dihapus",
                default   => "User \"{$this->name}\" — {$eventName}",
            });
    }
}