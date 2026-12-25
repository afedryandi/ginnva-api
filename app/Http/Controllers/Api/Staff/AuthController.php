<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Mail\OtpMail;
use App\Models\DeviceToken;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * Login untuk staff (admin toko / super_admin) di mobile app — akun yang
 * sama persis dengan yang dipakai login ke Filament (App\Models\User),
 * TIDAK ada sistem akun terpisah. Pakai guard 'api' (JWT) yang sudah ada
 * di config/auth.php tapi sebelumnya belum dipakai untuk mobile.
 */
class AuthController extends Controller
{
    /**
     * POST /api/auth/detect-role
     *
     * Dipanggil dari layar login terpadu di mobile app SEBELUM user tahu
     * apakah dirinya customer atau staff — supaya app bisa otomatis
     * tampilkan alur yang tepat (password untuk staff, OTP untuk
     * customer) tanpa user perlu pilih menu login yang berbeda.
     *
     * SENGAJA cuma cek "ada barisnya di tabel users atau tidak" — TIDAK
     * dibatasi ke daftar role tertentu. Tabel `users` ini memang khusus
     * akun staff/admin/partner (customer punya tabel & login OTP sendiri
     * yang terpisah total), jadi role apa pun yang ada di baris itu tetap
     * berarti "staff". Ini juga supaya role baru yang dibuat admin sendiri
     * lewat Filament (lihat RoleResource) otomatis bisa login tanpa perlu
     * ada yang update kode di sini setiap kali ada role baru.
     *
     * Publik & tidak throttle ketat (cuma exists-check, tidak membocorkan
     * info sensitif — hanya "staff" atau "customer").
     */
    public function detectRole(Request $request)
    {
        $identifier = $this->loginIdentifier($request);

        // Email: bukan staf berarti pelanggan (masuk dengan OTP email). No. HP: hanya karyawan yang bisa masuk dengan nomor; nomor yang
        // tidak dikenal dijawab "unknown" supaya aplikasi menyarankan pelanggan memakai email.
        if (\App\Support\PhoneNumber::looksLikeEmail($identifier)) {
            return response()->json(['role' => User::findByLogin($identifier) ? 'staff' : 'customer']);
        }

        // No. HP yang bukan karyawan: dikenali sebagai pelanggan bila cocok dengan akun pelanggan (kode dikirim ke emailnya); selain itu
        // "unknown" supaya aplikasi meminta email untuk mendaftar.
        if (User::findByLogin($identifier)) {
            return response()->json(['role' => 'staff']);
        }

        return response()->json(['role' => \App\Support\CustomerLogin::resolveEmail($identifier) !== null ? 'customer' : 'unknown']);
    }

    /** Isian login: "login" (email atau No. HP). Aplikasi lama masih mengirim "email". */
    private function loginIdentifier(Request $request): string
    {
        $request->validate([
            'login' => 'required_without:email|nullable|string|max:255',
            'email' => 'required_without:login|nullable|string|max:255',
        ]);

        return trim((string) ($request->input('login') ?: $request->input('email')));
    }

    public function login(Request $request)
    {
        $request->validate(['password' => 'required|string']);
        $identifier = $this->loginIdentifier($request);

        $user = User::findByLogin($identifier);

        if (! $user || ! Hash::check($request->password, $user->password)) {
            \App\Support\AccountSecurityLog::loginFailed('staff', $identifier, $user ? 'sandi salah' : 'akun tidak ditemukan', $user);

            return response()->json(['success' => false, 'message' => 'Email/No. HP atau password salah.'], 401);
        }

        // Akun staff yang dinonaktifkan admin (User::is_active, lihat menu
        // "User" -> aksi "Nonaktifkan") tidak boleh login ke mobile app —
        // gate yang sama juga berlaku di canAccessPanel() untuk sisi
        // Filament, diduplikasi di sini karena guard 'api' tidak lewat
        // canAccessPanel() sama sekali.
        if (! $user->is_active) {
            \App\Support\AccountSecurityLog::loginFailed('staff', $identifier, 'akun nonaktif', $user);

            return response()->json([
                'success' => false,
                'message' => 'Akun ini sudah dinonaktifkan. Hubungi admin kalau ini keliru.',
            ], 403);
        }

        // Partner yang dinonaktifkan admin (Partner::status) sebelumnya
        // masih bisa login & dapat token baru — status cuma ditegakkan
        // saat earning poin referral (lihat ReferralPointService), bukan
        // di gerbang akses ini. Staff/role lain tidak punya relasi
        // partner sama sekali jadi tidak terdampak.
        if ($user->partner && $user->partner->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Akun partner ini sedang nonaktif. Hubungi tim Ginnva untuk info lebih lanjut.',
            ], 403);
        }

        $token = Auth::guard('api')->login($user);

        \App\Support\AccountSecurityLog::loggedIn($user, 'aplikasi');

        return response()->json([
            'success' => true,
            'token' => $token,
            'user'  => $this->transform($user),
        ]);
    }

    public function me(Request $request)
    {
        return response()->json(['success' => true, 'user' => $this->transform($request->user('api'))]);
    }

    /**
     * `push_token` OPSIONAL — sama pola dengan Customer\AuthController::
     * logout(), unlink device_tokens device ini dari akun staff/partner
     * yang logout, supaya di HP bersama/demo unit toko tidak ada
     * notifikasi bertarget yang nyasar ke akun yang sudah logout.
     */
    public function logout(Request $request)
    {
        $user = $request->user('api');

        if ($request->filled('push_token') && $user) {
            DeviceToken::where('token', $request->push_token)
                ->where('user_id', $user->id)
                ->update(['user_id' => null]);
        }

        if ($user) {
            \App\Support\AccountSecurityLog::loggedOut($user, 'aplikasi');
        }

        Auth::guard('api')->logout();

        return response()->json(['success' => true, 'message' => 'Logout berhasil.']);
    }

    /**
     * POST /api/staff/auth/forgot-password
     *
     * Kirim kode verifikasi 6 digit ke email staff — dipakai buat reset
     * password dari mobile app tanpa perlu link email/halaman web
     * terpisah (staff cuma pakai mobile app, bukan browser). Reuse
     * infrastruktur OtpCode yang sama dengan login OTP customer, tapi
     * pakai channel berbeda ('staff_reset_password') supaya tidak
     * tercampur dengan kode OTP login customer di email yang sama.
     */
    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $user = User::where('email', $request->email)->first();

        // Selalu balas sukses terlepas dari email terdaftar atau tidak —
        // supaya endpoint ini tidak bisa dipakai untuk enumerasi akun
        // staff mana saja yang valid.
        if ($user) {
            $otp = OtpCode::generateFor($request->email, 'staff_reset_password');

            // Tetap balas sukses generik di luar blok ini walau kirim
            // gagal (mis. domain email staff bermasalah) — konsisten
            // dengan desain anti-enumerasi di atas, cukup dicatat di log.
            try {
                Mail::to($request->email)->send(new OtpMail($otp->code));
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('[OtpMail/StaffReset] Gagal kirim: ' . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Kalau email terdaftar, kode verifikasi sudah dikirim. Masuk dengan No. HP tanpa email? Hubungi admin untuk mengatur ulang password.',
        ]);
    }

    /**
     * POST /api/staff/auth/reset-password
     * Verifikasi kode dari forgotPassword() lalu set password baru.
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'code'     => 'required|string|size:6',
            // Gap diperbaiki 2026-09-26 (audit fitur User) -- disamakan
            // dengan syarat password di UserResource (Filament): wajib
            // huruf besar, huruf kecil, dan angka, bukan cuma panjang.
            'password' => ['required', 'string', 'min:8', 'confirmed', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9]).+$/'],
        ], [
            'password.regex' => 'Password harus mengandung huruf besar, huruf kecil, dan angka.',
        ]);

        $isValid = OtpCode::verify($request->email, 'staff_reset_password', $request->code);

        if (! $isValid) {
            return response()->json([
                'success' => false,
                'message' => 'Kode verifikasi salah atau sudah kedaluwarsa.',
            ], 422);
        }

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Akun tidak ditemukan.'], 404);
        }

        $user->update(['password' => Hash::make($request->password)]);

        $user->revokeSessions();

        \App\Support\AccountSecurityLog::passwordChanged($user, 'direset lewat lupa password (aplikasi)');

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah. Masuk dengan password baru.',
        ]);
    }

    /**
     * POST /api/staff/auth/change-password
     * Requires: auth:api
     *
     * Gap ditutup 2026-09-26 (audit fitur User) -- SEBELUMNYA staff yang
     * SUDAH login sama sekali tidak punya cara ganti password dari app
     * (satu-satunya jalur adalah forgotPassword()/resetPassword() SEBELUM
     * login). Sama pola dengan Partner\PartnerController::changePassword()
     * -- wajib verifikasi password lama dulu supaya sesi yang ke-hijack
     * tidak bisa diam-diam ambil alih akun dengan ganti password tanpa
     * tahu password aslinya.
     */
    public function changePassword(Request $request)
    {
        $user = $request->user('api');

        $request->validate([
            'current_password' => 'required|string',
            'password'          => ['required', 'string', 'min:8', 'confirmed', 'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9]).+$/'],
        ], [
            'password.regex' => 'Password harus mengandung huruf besar, huruf kecil, dan angka.',
        ]);

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password lama salah.',
            ], 422);
        }

        $user->update(['password' => Hash::make($request->password)]);

        \App\Support\AccountSecurityLog::passwordChanged($user, 'diganti sendiri (aplikasi)');

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah.',
        ]);
    }

    private function transform(User $user): array
    {
        return [
            'id'       => $user->id,
            'name'     => $user->name,
            'email'    => $user->email,
            'phone'    => $user->phone,
            // Role utama (prioritas tertinggi) untuk pengecekan di aplikasi, dan semua role untuk label jabatan.
            'role'     => $user->primaryRoleName(),
            'roles'    => $user->getRoleNames()->sort()->values()->all(),
            'store_id' => $user->store_id,
            // Direksi tidak wajib absen: aplikasi menyembunyikan tab dan kartu absensi (sesi lama tanpa flag dianggap wajib).
            'attendance_required' => ! $user->isAttendanceExempt(),
            // Dipakai app buat putuskan halaman awal setelah login —
            // lihat User::hasBookingAccess()/hasInventoryAccess().
            'has_booking_access'   => $user->hasBookingAccess(),
            // Cuma Store Manager/akses penuh yang boleh memutuskan pengajuan
            // pembatalan customer (sama dengan gate server).
            'can_decide_booking_requests' => $user->isFullAccess() || $user->isStoreManager(),
            // Hapus memo utuh hanya akses penuh (sama dengan gate server di MaterialMemoController::destroy()).
            'can_delete_memo' => $user->isFullAccess(),
            // Installer dan leader installer hanya melihat booking dan SPK (2026-12-21); app menyembunyikan semua tombol ubah. Server menolak lewat EnsureInstallerReadOnly.
            'booking_spk_read_only' => $user->isBookingSpkReadOnly(),
            // Membuat SPK baru hanya store manager, admin Tab kantor, dan akses penuh (sama dengan gate server di SpkController::store()).
            'can_create_spk'       => $user->canCreateSpk(),
            // Tombol Buat Booking (walk-in atau WhatsApp): staf toko dengan menu Booking; installer dan partner tidak.
            'can_create_booking'   => $user->canAccessStaffArea() && $user->hasBookingMenu() && ! $user->hasRole('partner') && $user->primaryRoleName() !== 'installer',
            // Boleh memilih kategori Giveaway atau Maintenance di Buat Booking (sama dengan gate server di BookingController::store()).
            'can_set_booking_category' => $user->canSetBookingCategory(),
            // Surat izin keluar kendaraan: terbit (kasir/admin) dan verifikasi kode (penjaga). Hak per booking tetap dicek server.
            'can_issue_exit_permit' => $user->canIssueExitPermit(),
            'can_verify_exit_permit' => $user->canVerifyAnyExitPermit(),
            'has_spk_access'       => $user->hasSpkAccess(),
            'can_submit_install_failure' => $user->canSubmitInstallFailure(),
            'has_quotation_access' => $user->hasQuotationAccess(),
            // Layar Jadwal Kerja di aplikasi hanya untuk yang benar-benar punya jadwal, dan hanya bila fitur dinyalakan (config/features.php).
            'has_work_schedule' => (bool) config('features.work_schedules', false)
                && \App\Models\EmployeeScheduleAssignment::where('user_id', $user->id)->exists(),
            // Lead Masuk (Inquiry Produk & Kemitraan), Marketing/Konten Fase 1 -- cukup salah satu menunya.
            'has_lead_inbox_access' => $user->canAccessStaffArea()
                && ($user->hasMenuAccess(\App\Filament\Resources\ProductInquiryResource::class)
                    || $user->hasMenuAccess(\App\Filament\Resources\PartnershipInquiryResource::class)),
            'has_inventory_access' => $user->hasInventoryAccess(),
            // Granular per-submenu — dipakai buat filter menu MANA yang
            // ditampilkan di hub Inventaris/menu kubus, supaya staff yang
            // cuma dicentang akses sebagian tidak lihat menu yang bakal
            // ditolak (403) begitu dibuka.
            'has_ppf_wf_access'    => $user->hasPpfWfAccess(),
            // Boleh mencatat masuk/keluar, pemakaian meter, dan tandai habis (izin Ubah eksplisit); tanpa ini layar hanya membaca.
            'can_modify_ppf_wf'    => $user->hasModuleAction(\App\Filament\Resources\InventoryItemResource::class, 'update', false),
            'has_material_access'  => $user->hasMaterialAccess(),
            'has_asset_access'     => $user->hasAssetAccess(),
            'has_consumable_access' => $user->hasConsumableAccess(),
            'has_material_memo_access' => $user->hasMaterialMemoAccess(),
            // Installer/Installer Leader: tombol Memo Barang (ajukan pengambilan) muncul tanpa menu Memo di Hak Akses.
            'can_request_memo' => $user->canRequestMemo(),
            'has_purchase_request_access' => $user->hasPurchaseRequestAccess(),
            // Slip Gaji dan tab Gaji di aplikasi hanya bila payroll menyala (FEATURE_PAYROLL; mati sejak 2026-11-10).
            'has_payroll' => (bool) config('features.payroll'),
            // Tile Lembur di layar Absensi hanya bila lembur diberlakukan (FEATURE_OVERTIME_REQUESTS; mati sejak 2026-11-13).
            'has_overtime' => (bool) config('features.overtime_requests'),
            // Layar "K3 & Penilaian" di aplikasi: tampil hanya bila salah satu isinya (APD, pelatihan, penilaian) menyala.
            'has_safety_access' => (bool) (config('features.k3') || config('features.employee_training') || config('features.performance_reviews')),
            // Keuangan di aplikasi (Keuangan Fase 5): catat pengeluaran/hitung kas bila punya menunya, setujui bila Store Manager atau akses penuh.
            'has_finance_access' => config('features.finance') && $user->canAccessStaffArea() && (
                $user->hasMenuAccess(\App\Filament\Resources\FinanceTransactionResource::class)
                || $user->hasMenuAccess(\App\Filament\Resources\CashCountResource::class)
                || $user->isFullAccess()
                || $user->isStoreManager()
            ),
        ];
    }
}