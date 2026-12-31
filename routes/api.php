<?php

use App\Http\Controllers\Api\AppConfigController;
use App\Http\Controllers\Api\BookingCatalogController;
use App\Http\Controllers\Api\VehicleCatalogController;
use App\Http\Controllers\Api\CarouselController;
use App\Http\Controllers\Api\FeaturedProductController;
use App\Http\Controllers\Api\MaterialController;
use App\Http\Controllers\Api\CaseStudyController;
use App\Http\Controllers\Api\JobOpeningController;
use App\Http\Controllers\Api\NewsController;
use App\Http\Controllers\Api\GiiasPartnerSignupController;
use App\Http\Controllers\Api\PartnerSignupController;
use App\Http\Controllers\Api\PartnershipInquiryController;
use App\Http\Controllers\Api\ProductInquiryController;
use App\Http\Controllers\Api\QuotationController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\WarrantyController;
use App\Http\Controllers\Api\Customer\AuthController as CustomerAuthController;
use App\Http\Controllers\Api\Customer\BookingController;
use App\Http\Controllers\Api\Customer\BookingMessageController;
use App\Http\Controllers\Api\Customer\InvoiceController;
use App\Http\Controllers\Api\Customer\MyWarrantyController;
use App\Http\Controllers\Api\Customer\MaintenanceScheduleController;
use App\Http\Controllers\Api\Customer\StoreReviewController;
use App\Http\Controllers\Api\Customer\VehicleController as CustomerVehicleController;
use App\Http\Controllers\Api\Staff\AuthController as StaffAuthController;
use App\Http\Controllers\Api\Staff\BookingController as StaffBookingController;
use App\Http\Controllers\Api\Staff\BookingHandoverController as StaffBookingHandoverController;
use App\Http\Controllers\Api\Staff\BookingSaleController as StaffBookingSaleController;
use App\Http\Controllers\Api\Staff\BookingIntakeController as StaffBookingIntakeController;
use App\Http\Controllers\Api\Staff\BookingQcController as StaffBookingQcController;
use App\Http\Controllers\Api\Staff\LeadController as StaffLeadController;
use App\Http\Controllers\Api\Staff\SpkController as StaffSpkController;
use App\Http\Controllers\Api\Staff\QuotationController as StaffQuotationController;
use App\Http\Controllers\Api\Staff\BookingMessageController as StaffBookingMessageController;
use App\Http\Controllers\Api\Staff\InventoryController as StaffInventoryController;
use App\Http\Controllers\Api\Staff\AssetController as StaffAssetController;
use App\Http\Controllers\Api\Staff\RawMaterialController as StaffRawMaterialController;
use App\Http\Controllers\Api\Staff\ConsumableItemController as StaffConsumableItemController;
use App\Http\Controllers\Api\Staff\MaterialMemoController as StaffMaterialMemoController;
use App\Http\Controllers\Api\Staff\AttendanceController as StaffAttendanceController;
use App\Http\Controllers\Api\Staff\ScheduleController as StaffScheduleController;
use App\Http\Controllers\Api\Staff\PayrollController as StaffPayrollController;
use App\Http\Controllers\Api\Staff\OvertimeRequestController as StaffOvertimeRequestController;
use App\Http\Controllers\Api\Staff\FieldDutyRequestController as StaffFieldDutyRequestController;
use App\Http\Controllers\Api\Staff\WarningLetterController as StaffWarningLetterController;
use App\Http\Controllers\Api\Staff\PurchaseRequestController as StaffPurchaseRequestController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PointController;
use App\Http\Controllers\Api\RewardController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\Partner\PartnerController;
use App\Http\Controllers\Api\PricelistController;

// Konfigurasi versi aplikasi mobile (versi minimum/terbaru, tautan toko) -- publik, lihat config/app_version.php.
Route::get('/app/config', [AppConfigController::class, 'show'])->middleware('throttle:60,1');

// Katalog untuk booking v2 (Fase 1 pengerjaan ulang booking, 2026-10-15): layanan + estimasi harga/durasi, dan merek/model
// kendaraan dengan ukuran. Publik, hanya baca.
Route::get('/booking/services', [BookingCatalogController::class, 'services'])->middleware('throttle:30,1');
Route::get('/vehicles/catalog', [VehicleCatalogController::class, 'index'])->middleware('throttle:30,1');

Route::get('/carousels', [CarouselController::class, 'index']);
Route::post('/carousels/{id}/click', [CarouselController::class, 'click'])->middleware('throttle:30,1');
Route::get('/featured-products', [FeaturedProductController::class, 'index']);
Route::get('/featured-products/all', [FeaturedProductController::class, 'all']);
Route::get('/materials', [MaterialController::class, 'index']);

// Layar login terpadu mobile app — deteksi email ini staff atau customer
// SEBELUM proses login sesungguhnya dimulai.
Route::post('/auth/detect-role', [StaffAuthController::class, 'detectRole'])->middleware('throttle:20,1');

Route::prefix('warranty')->group(function () {
    // SEBELUMNYA endpoint ini publik total (tanpa auth apa pun) --
    // siapa saja (termasuk bukan staff) bisa daftar garansi lewat form
    // publik di ginnva-web ATAU langsung panggil API ini. Per keputusan
    // bisnis: daftar garansi HANYA boleh dilakukan staff (Store Manager
    // atau super_admin/direksi) lewat Filament -- customer/guest cuma
    // boleh CEK garansi publik (tetap terbuka di bawah), tidak boleh
    // bikin garansi sendiri. Sekarang wajib login staff (guard 'api',
    // sama dengan Filament) + permission 'warranty.manage' -- persis
    // policy WarrantyPolicy::create() yang sudah dipakai Filament, jadi
    // aturan "siapa boleh daftar garansi" cuma 1 sumber kebenaran.
    // Ditemukan lewat testing manual 2026-08-31.
    Route::middleware(['auth:api', 'throttle:10,1'])->post('/submit', [WarrantyController::class, 'submit']);
    Route::get('/check', [WarrantyController::class, 'check'])->middleware('throttle:30,1');
    Route::get('/download/{code}', [WarrantyController::class, 'download'])->middleware('throttle:20,1');
    Route::middleware(['auth:customer', 'throttle:10,1'])->post('/claim', [WarrantyController::class, 'claim']);
});

Route::prefix('quotation')->group(function () {
    Route::get('/options', [QuotationController::class, 'options'])->middleware('throttle:30,1');
    Route::post('/submit', [QuotationController::class, 'submit'])->middleware('throttle:5,1');
});

Route::prefix('inquiry')->group(function () {
    Route::post('/submit', [ProductInquiryController::class, 'submit'])->middleware('throttle:5,1');
});

Route::prefix('stores')->group(function () {
    Route::get('/', [StoreController::class, 'index']);
    Route::get('/{id}', [StoreController::class, 'show']);
    Route::get('/{id}/blocked-dates', [StoreController::class, 'blockedDates']);
    Route::get('/{id}/full-dates', [StoreController::class, 'fullDates'])->middleware('throttle:30,1');
    Route::get('/{id}/limited-dates', [StoreController::class, 'limitedDates'])->middleware('throttle:30,1');
    // Layanan ringan (Fase 2 pengerjaan ulang booking): slot jam dan tanggal yang semua slotnya penuh.
    Route::get('/{id}/light-slots', [StoreController::class, 'lightSlots'])->middleware('throttle:60,1');
    Route::get('/{id}/light-full-dates', [StoreController::class, 'lightFullDates'])->middleware('throttle:30,1');
    Route::get('/{id}/unavailable-dates', [StoreController::class, 'unavailableDates'])->middleware('throttle:30,1');
});

Route::prefix('news')->group(function () {
    Route::get('/', [NewsController::class, 'index']);
    Route::get('/{slug}', [NewsController::class, 'show']);
});

Route::get('/case-studies', [CaseStudyController::class, 'index']);

Route::get('/job-openings', [JobOpeningController::class, 'index']);

// Baru: pengajuan kemitraan/franchise (我要加盟) — publik, tidak wajib
// login (lihat catatan di PartnershipInquiryController).
Route::post('/partnership/submit', [PartnershipInquiryController::class, 'submit'])->middleware('throttle:5,1');

// "Become a Partner" di halaman /giias — beda dari /partnership/submit di
// atas: akun Partner + kode referral dibuat LANGSUNG real-time, tidak
// lewat review admin (lihat catatan di GiiasPartnerSignupController).
Route::post('/giias/partner-signup', [GiiasPartnerSignupController::class, 'submit'])->middleware('throttle:5,1');

// Dipanggil server-to-server oleh Google Apps Script (lihat catatan di
// GiiasPartnerSignupController::lookup) — throttle lebih longgar karena
// tiap submit form klaim customer di /giias yang bawa referral code
// bakal manggil ini sekali.
Route::get('/giias/partner-lookup/{code}', [GiiasPartnerSignupController::class, 'lookup'])->middleware('throttle:60,1');

// Landing page umum /partner — kembaran /giias di atas tapi TIDAK
// terikat 1 event, link referral yang dihasilkan mengarah ke /partner
// (bukan /giias). Lihat catatan lengkap di PartnerSignupController.
Route::post('/partner-signup', [PartnerSignupController::class, 'submit'])->middleware('throttle:5,1');
Route::get('/partner-lookup/{code}', [PartnerSignupController::class, 'lookup'])->middleware('throttle:60,1');

// Chatbot — publik, tidak wajib login
Route::post('/chat', [ChatController::class, 'send'])->middleware('throttle:20,1');

// Katalog reward Partnership Referral — sama untuk partner maupun customer.
Route::get('/rewards', [RewardController::class, 'index']);

/*
|--------------------------------------------------------------------------
| Customer (mobile app) — akun end-customer, TERPISAH dari admin Filament
|--------------------------------------------------------------------------
| Guard 'customer' (lihat config/auth.php). Endpoint di luar grup
| middleware ini publik (request-otp, verify-otp); semua yang butuh tahu
| "siapa yang login" ada DI DALAM grup middleware auth:customer.
*/
Route::prefix('customer')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('/request-otp', [CustomerAuthController::class, 'requestOtp'])->middleware('throttle:5,1');
        Route::post('/verify-otp', [CustomerAuthController::class, 'verifyOtp'])->middleware('throttle:10,1');

        Route::middleware('auth:customer')->group(function () {
            Route::get('/me', [CustomerAuthController::class, 'me']);
            // throttle ditambahkan (audit framework 2026-09-14, item
            // "Autentikasi & sesi API mobile") -- sebelumnya endpoint
            // mutasi ini tidak dibatasi sama sekali, beda dari pola
            // throttle konsisten di modul lain.
            Route::put('/profile', [CustomerAuthController::class, 'updateProfile'])
                ->middleware('throttle:10,1');
            Route::post('/logout', [CustomerAuthController::class, 'logout']);
            // Wajib per kebijakan Google Play — lihat catatan di
            // CustomerAuthController::deleteAccount().
            Route::delete('/account', [CustomerAuthController::class, 'deleteAccount'])
                ->middleware('throttle:10,1');
        });
    });

    Route::middleware('auth:customer')->group(function () {
        // 我的质保 — Garansi Saya
        Route::get('/warranties', [MyWarrantyController::class, 'index']);
    Route::get('/warranties/{id}', [MyWarrantyController::class, 'show']);
        // Bagian B rancangan "Klaim Garansi & Maintenance PPF" (2026-10-01).
        Route::post('/warranties/{id}/claims', [MyWarrantyController::class, 'storeClaim'])
            ->middleware('throttle:10,1');

        // Bagian C rancangan "Klaim Garansi & Maintenance PPF" (2026-10-01).
        Route::get('/maintenance-schedules/pending', [MaintenanceScheduleController::class, 'pending']);
        Route::post('/maintenance-schedules/{id}/confirm', [MaintenanceScheduleController::class, 'confirm'])
            ->middleware('throttle:10,1');
        Route::post('/maintenance-schedules/{id}/decline', [MaintenanceScheduleController::class, 'decline'])
            ->middleware('throttle:10,1');

        // Kendaraan Saya (Fase 1 pengerjaan ulang booking, 2026-10-15).
        Route::get('/vehicles', [CustomerVehicleController::class, 'index']);
        Route::post('/vehicles', [CustomerVehicleController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/vehicles/{id}', [CustomerVehicleController::class, 'update'])->middleware('throttle:30,1');
        Route::delete('/vehicles/{id}', [CustomerVehicleController::class, 'destroy'])->middleware('throttle:30,1');

        // 我的预约 — Booking Saya
        Route::get('/bookings', [BookingController::class, 'index']);
        // SPK booking milik sendiri, hanya baca (2026-11-27).
        Route::get('/bookings/{id}/spk', [BookingController::class, 'spk']);
        // Pakai limiter custom 'customer-booking-submit' (didaftarkan di
        // AppServiceProvider::boot()), BUKAN throttle:10,1 bawaan --
        // throttle:10,1 key berdasarkan guard DEFAULT ('api'/staff), yang
        // selalu null untuk request customer, jadi diam-diam jadi
        // per-IP bukan per-akun. Lihat komentar di AppServiceProvider.
        // 'idempotent' (Fase 0 pengerjaan ulang booking, 2026-10-14): kiriman ulang dengan header Idempotency-Key yang sama
        // mengembalikan booking pertama, bukan error "booking sudah ada".
        Route::post('/bookings', [BookingController::class, 'store'])
            ->middleware(['throttle:customer-booking-submit', 'idempotent']);
        // Batalkan booking milik sendiri — sebelumnya cuma staff yang bisa
        // cancel, customer terpaksa hubungi toko manual. Lihat audit modul
        // Booking 2026-08-27.
        Route::post('/bookings/{id}/cancel', [BookingController::class, 'cancel'])
            ->middleware('throttle:customer-booking-action');
        // Ajukan ganti tanggal (disetujui staff) -- 2026-10-02.
        Route::post('/bookings/{id}/reschedule-request', [BookingController::class, 'requestReschedule'])
            ->middleware('throttle:customer-booking-action');
        // Ajukan pembatalan booking confirmed (disetujui staff) -- 2026-10-05.
        Route::post('/bookings/{id}/cancellation-request', [BookingController::class, 'requestCancellation'])
            ->middleware('throttle:customer-booking-action');

        // Chat + progress tracking per booking (polling, bukan real-time)
        Route::get('/bookings/{id}/messages', [BookingMessageController::class, 'index']);
        // Throttle ditambahkan — sebelumnya endpoint mutasi publik ini
        // (dan yang staff di bawah) tidak dibatasi sama sekali, beda dari
        // pola throttle konsisten di modul lain. Lihat audit modul
        // Booking 2026-08-27.
        Route::post('/bookings/{id}/messages', [BookingMessageController::class, 'store'])
            ->middleware('throttle:customer-booking-chat');

        // Review internal (hybrid: sentimen + tag + komentar opsional) —
        // terpisah dari review Google Maps, lihat StoreReviewController.
        Route::post('/bookings/{id}/review', [StoreReviewController::class, 'store'])
            ->middleware('throttle:10,1');

        // Galeri pemasangan personal — foto dari booking milik customer sendiri
        Route::get('/my-gallery', [BookingMessageController::class, 'gallery']);

        // Portal Invoice (gap "standar enterprise" diperbaiki 2026-09-25,
        // audit Invoice) — sebelumnya customer sama sekali tidak bisa
        // lihat/unduh invoice sendiri, sepenuhnya bergantung staff kirim
        // PDF manual. Lihat App\Http\Controllers\Api\Customer\InvoiceController.
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        Route::get('/invoices/{id}/download', [InvoiceController::class, 'download']);

        // Partnership Referral — redeem reward pakai poin loyalty
        Route::post('/rewards/{id}/redeem', [RewardController::class, 'redeemAsCustomer'])
            ->middleware('throttle:10,1');
        Route::get('/redemptions', [PointController::class, 'redemptions']);

        // Voucher fisik yang sudah di-assign staff ke akun ini — read-only,
        // tidak ada lagi klaim self-service dari app.
        Route::get('/vouchers', [VoucherController::class, 'myVouchers']);
    });

    // Daftar kampanye voucher yang sedang berjalan (section "Promo") — DI
    // LUAR auth:customer dengan sengaja: customer yang BELUM login pun
    // boleh lihat promo ini, supaya terdorong datang ke toko.
    Route::get('/vouchers/available', [VoucherController::class, 'availableVouchers']);
});

/*
|--------------------------------------------------------------------------
| Staff (mobile app) — akun admin toko / super_admin, akun SAMA dengan
| yang dipakai login Filament (App\Models\User), guard 'api' (JWT).
|--------------------------------------------------------------------------
*/
Route::prefix('staff')->group(function () {
    Route::post('/auth/login', [StaffAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/forgot-password', [StaffAuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('/auth/reset-password', [StaffAuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    Route::middleware(['auth:api', 'account.active', 'installer.readonly'])->group(function () {
        Route::get('/auth/me', [StaffAuthController::class, 'me']);
        Route::post('/auth/logout', [StaffAuthController::class, 'logout']);
        // Gap ditutup 2026-09-26 (audit fitur User) -- staff SEBELUMNYA
        // tidak punya cara ganti password selain forgot-password sebelum
        // login.
        Route::post('/auth/change-password', [StaffAuthController::class, 'changePassword']);

        // Lead Quotation — SEBELUMNYA tidak ada visibilitas mobile sama
        // sekali, lihat audit modul Quotation 2026-08-27.
        // Catat lead manual (WhatsApp/telepon/DM/datang langsung) -- Marketing/Konten Fase 0.
        Route::post('/leads', [StaffLeadController::class, 'store'])
            ->middleware('throttle:30,1');
        Route::get('/quotations', [StaffQuotationController::class, 'index']);
        Route::get('/quotations/{id}', [StaffQuotationController::class, 'show']);
        Route::patch('/quotations/{id}/status', [StaffQuotationController::class, 'updateStatus'])
            ->middleware('throttle:20,1');
        Route::patch('/quotations/{id}/lead', [StaffQuotationController::class, 'updateLead'])
            ->middleware('throttle:20,1');
        Route::get('/lead-hub', [\App\Http\Controllers\Api\Staff\LeadHubController::class, 'index']);
        Route::get('/lead-inbox/{type}', [\App\Http\Controllers\Api\Staff\LeadInboxController::class, 'index']);
        Route::patch('/lead-inbox/{type}/{id}', [\App\Http\Controllers\Api\Staff\LeadInboxController::class, 'update'])
            ->middleware('throttle:20,1');

        Route::get('/bookings', [StaffBookingController::class, 'index']);
        // Ringkasan kapasitas N hari ke depan (bukan per-booking) — WAJIB
        // didaftarkan SEBELUM '/bookings/{id}' di bawah, atau
        // 'capacity-overview' akan tertangkap sebagai {id} dan salah
        // route ke show(). Lihat catatan lengkap di
        // StaffBookingController::capacityOverview().
        Route::get('/bookings/capacity-overview', [StaffBookingController::class, 'capacityOverview']);
        // Staf membuat booking untuk pelanggan walk-in atau WhatsApp (2026-11-27).
        // Bagian kendaraan dan produk yang bisa dipilih di form Buat Booking. Sebelum /bookings/{id}.
        Route::get('/bookings/film-product-options', [StaffBookingController::class, 'filmProductOptions']);
        Route::post('/bookings', [StaffBookingController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/bookings/returning-customers', [StaffBookingController::class, 'returningCustomers'])->middleware('throttle:60,1');
        Route::get('/bookings/{id}', [StaffBookingController::class, 'show']);
        // Approve booking pending -> confirmed langsung dari app (Store
        // Manager/Direksi/Super Admin) — dicek kapasitas slot instalasi
        // toko, lihat Booking::fullDatesInRange().
        // Preview tanggal kerja + slot terpakai per tanggal, dasar buat
        // form input kapasitas per tanggal di app sebelum approve.
        // Bahan terpakai satu booking: memo barang dan pemakaian roll dalam satu tampilan (2026-11-28).
        Route::get('/bookings/{id}/materials', [StaffBookingController::class, 'materials']);
        Route::get('/bookings/{id}/capacity-preview', [StaffBookingController::class, 'capacityPreview']);
        Route::post('/bookings/{id}/confirm', [StaffBookingController::class, 'confirm'])
            ->middleware('throttle:20,1');
        // Batalkan booking (pending/confirmed) langsung dari app.
        Route::post('/bookings/{id}/cancel', [StaffBookingController::class, 'cancel'])
            ->middleware('throttle:20,1');
        // Tandai booking selesai + input kode referral & nominal transaksi
        // (kalau customer datang lewat kode partner) — lihat ReferralPointService.
        Route::post('/bookings/{id}/complete', [StaffBookingController::class, 'complete'])
            ->middleware('throttle:20,1');
        // Quality Check dengan daftar periksa per layanan (Fase 3A): Leader/Store Manager, bukan pengerja unit.
        Route::get('/bookings/{id}/qc', [StaffBookingQcController::class, 'show']);
        Route::post('/bookings/{id}/qc', [StaffBookingQcController::class, 'store'])
            ->middleware('throttle:20,1');
        // Serah terima unit (Fase 3B): petunjuk perawatan, tanda tangan basah diterima, foto akhir.
        // Pelanggan tidak datang (Fase 3C): batal + penanda no_show_at.
        Route::post('/bookings/{id}/no-show', [StaffBookingController::class, 'noShow'])
            ->middleware('throttle:20,1');
        // Foto penerimaan kendaraan (Fase 3C): 4 sudut baku + foto kerusakan.
        Route::get('/bookings/{id}/intake-photos', [StaffBookingIntakeController::class, 'index']);
        Route::post('/bookings/{id}/intake-photos', [StaffBookingIntakeController::class, 'store'])
            ->middleware('throttle:30,1');
        Route::delete('/bookings/{id}/intake-photos/{photoId}', [StaffBookingIntakeController::class, 'destroy'])
            ->middleware('throttle:30,1');
        // Surat izin keluar kendaraan (2026-12-15): kode izin hanya diketahui pemilik mobil.
        Route::get('/exit-permits', [\App\Http\Controllers\Api\Staff\VehicleExitPermitController::class, 'index']);
        Route::get('/bookings/{id}/exit-permit', [\App\Http\Controllers\Api\Staff\VehicleExitPermitController::class, 'show']);
        Route::post('/bookings/{id}/exit-permit', [\App\Http\Controllers\Api\Staff\VehicleExitPermitController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/bookings/{id}/exit-permit/void', [\App\Http\Controllers\Api\Staff\VehicleExitPermitController::class, 'void'])->middleware('throttle:20,1');
        Route::post('/bookings/{id}/exit-permit/verify', [\App\Http\Controllers\Api\Staff\VehicleExitPermitController::class, 'verify'])->middleware('throttle:10,1');
        Route::get('/bookings/{id}/handover', [StaffBookingHandoverController::class, 'show']);
        Route::post('/bookings/{id}/handover', [StaffBookingHandoverController::class, 'store'])
            ->middleware('throttle:20,1');
        // Catat Penjualan dari HP sudah dihentikan (penjualan mengikuti invoice); rute tinggal menjawab 410 untuk aplikasi lama.
        Route::get('/bookings/{id}/sale', [StaffBookingSaleController::class, 'show']);
        Route::post('/bookings/{id}/sale', [StaffBookingSaleController::class, 'store'])
            ->middleware('throttle:20,1');
        // Ganti tanggal booking + keputusan atas pengajuan jadwal ulang
        // customer (2026-10-02).
        Route::put('/bookings/{id}/reschedule', [StaffBookingController::class, 'reschedule'])
            ->middleware('throttle:20,1');
        Route::post('/bookings/{id}/reschedule-request/{requestId}/approve', [StaffBookingController::class, 'approveReschedule'])
            ->middleware('throttle:20,1');
        Route::post('/bookings/{id}/reschedule-request/{requestId}/reject', [StaffBookingController::class, 'rejectReschedule'])
            ->middleware('throttle:20,1');
        Route::post('/bookings/{id}/stage-correction', [StaffBookingController::class, 'correctStage']);
        Route::post('/bookings/{id}/cancellation-request/{requestId}/approve', [StaffBookingController::class, 'approveCancellation'])
            ->middleware('throttle:20,1');
        Route::post('/bookings/{id}/cancellation-request/{requestId}/reject', [StaffBookingController::class, 'rejectCancellation'])
            ->middleware('throttle:20,1');

        // Kirim pengingat maintenance/servis berkala manual (WA+Push+Email) —
        // lihat ServiceReminderService. Throttle lebih ketat dari aksi lain
        // karena tiap panggilan langsung mengirim pesan WhatsApp nyata.
        // Jadwal maintenance PPF tokonya yang belum diproses, dan membuatkan booking-nya untuk pelanggan (2026-12-18).
        Route::get('/maintenance-schedules', [\App\Http\Controllers\Api\Staff\MaintenanceScheduleController::class, 'index']);
        Route::post('/maintenance-schedules/{id}/book', [\App\Http\Controllers\Api\Staff\MaintenanceScheduleController::class, 'book'])->middleware('throttle:20,1');
        Route::post('/bookings/{id}/maintenance-reminder', [StaffBookingController::class, 'sendMaintenanceReminder'])
            ->middleware('throttle:10,1');

        // Assign teknisi & direksi pemantau chat (Store Manager/Direksi
        // saja — installer tidak boleh mengatur assignment).
        Route::get('/bookings/{id}/assignable-staff', [StaffBookingController::class, 'assignableStaff']);
        Route::put('/bookings/{id}/installers', [StaffBookingController::class, 'assignInstallers'])
            ->middleware('throttle:20,1');
        Route::put('/bookings/{id}/watchers', [StaffBookingController::class, 'assignWatchers'])
            ->middleware('throttle:20,1');

        Route::get('/bookings/{id}/messages', [StaffBookingMessageController::class, 'index']);
        Route::post('/bookings/{id}/messages', [StaffBookingMessageController::class, 'store'])
            ->middleware('throttle:20,1');

        // SPK (Surat Perintah Kerja) -- diminta user 2026-09-16, staff
        // isi form inspeksi kendaraan langsung dari HP di lapangan.
        // Semua tulis-menulis lewat SpkService yang sama dengan
        // Filament (lihat SpkController), 1 booking = 1 SPK.
        Route::get('/spks', [StaffSpkController::class, 'index']);
        Route::get('/spks/checklist-template', [StaffSpkController::class, 'checklistTemplate']);
        Route::get('/spks/assignable-installers', [StaffSpkController::class, 'assignableInstallers']);
        // Isian awal form SPK dari booking (sama dengan panel), 2026-11-27. Didaftarkan sebelum /spks/{id}.
        Route::get('/spks/prefill-from-booking', [StaffSpkController::class, 'prefillFromBooking']);
        Route::get('/spks/{id}', [StaffSpkController::class, 'show']);
        Route::post('/spks', [StaffSpkController::class, 'store'])
            ->middleware('throttle:20,1');
        Route::put('/spks/{id}', [StaffSpkController::class, 'update'])
            ->middleware('throttle:20,1');
        // Halaman "Kondisi Kendaraan" tersendiri (diminta user 2026-09-16) --
        // cuma simpan damage_marks, tidak butuh field SPK lain.
        Route::put('/spks/{id}/damage-marks', [StaffSpkController::class, 'updateDamageMarks'])
            ->middleware('throttle:20,1');
        // Status invoice booking (baca saja, Fase 3): invoice dikelola di panel admin.
        Route::get('/bookings/{id}/invoice', [\App\Http\Controllers\Api\Staff\InvoiceController::class, 'forBooking']);
        // Usulan perpanjangan pengerjaan yang melewati hari penuh: installer mengusulkan (PUT /spks/{id}/duration), store manager memutuskan.
        Route::get('/duration-extensions', [\App\Http\Controllers\Api\Staff\BookingDurationExtensionController::class, 'index']);
        Route::post('/duration-extensions/{id}/approve', [\App\Http\Controllers\Api\Staff\BookingDurationExtensionController::class, 'approve'])->middleware('throttle:30,1');
        Route::post('/duration-extensions/{id}/reject', [\App\Http\Controllers\Api\Staff\BookingDurationExtensionController::class, 'reject'])->middleware('throttle:30,1');
        Route::post('/duration-extensions/{id}/cancel', [\App\Http\Controllers\Api\Staff\BookingDurationExtensionController::class, 'cancel'])->middleware('throttle:30,1');
        // Checklist Selesai (Fase 4, 2026-11-29). "Serah terima dulu, invoice menyusul" dihapus 2026-12-22: serah terima wajib setelah invoice lunas.
        Route::get('/bookings/{id}/completion-checklist', [\App\Http\Controllers\Api\Staff\BookingCompletionController::class, 'show']);
        // Gagal pasang PPF/WF (Fase 2c, 2026-11-28): installer mengajukan, leader verifikasi, store manager setujui, direksi diberi tahu.
        Route::get('/failures', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'index']);
        Route::get('/failures/{id}', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'show']);
        Route::post('/failures/{id}/approve', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'approve'])->middleware('throttle:30,1');
        Route::post('/failures/{id}/reject', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'reject'])->middleware('throttle:30,1');
        Route::post('/failures/{id}/cancel', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'cancel'])->middleware('throttle:30,1');
        Route::get('/spks/{id}/failure-options', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'options']);
        Route::post('/spks/{id}/failures', [\App\Http\Controllers\Api\Staff\InstallFailureController::class, 'store'])->middleware('throttle:20,1');
        // Bahan pakai bersama (kemasan tidak dibagi) yang dipakai sebuah pekerjaan, dicentang di SPK (2026-11-30).
        // Produk per Bagian (daftar panel Part) diisi dari SPK (2026-11-28).
        Route::get('/spks/{id}/film-parts', [StaffSpkController::class, 'filmParts']);
        Route::put('/spks/{id}/film-products', [StaffSpkController::class, 'updateFilmProducts']);
        Route::put('/spks/{id}/ppf-scope', [StaffSpkController::class, 'updatePpfScope']);
        Route::post('/spks/{id}/services', [StaffSpkController::class, 'addServices'])->middleware('throttle:20,1');
        // Atur lama pengerjaan booking setelah SPK (2026-11-27): installer, staf toko, dan akses penuh yang memegang SPK-nya.
        Route::put('/spks/{id}/duration', [StaffSpkController::class, 'updateDuration'])
            ->middleware('throttle:20,1');

        // Link anonymous token (didaftarkan saat app pertama kali dibuka)
        // ke akun staff yang baru login — supaya push notif booking/chat
        // sampai ke HP admin toko, bukan cuma customer.
        Route::post('/notifications/link-token', [NotificationController::class, 'linkTokenStaff'])
            ->middleware('throttle:20,1');

        // Kotak masuk notifikasi staf (Notifikasi Fase 2): membaca tabel notifications yang sama dengan lonceng panel.
        Route::get('/inbox', [\App\Http\Controllers\Api\Staff\InboxController::class, 'index']);
        Route::get('/inbox/unread-count', [\App\Http\Controllers\Api\Staff\InboxController::class, 'unreadCount']);
        Route::post('/inbox/read-all', [\App\Http\Controllers\Api\Staff\InboxController::class, 'markAllRead'])
            ->middleware('throttle:30,1');
        Route::post('/inbox/{id}/read', [\App\Http\Controllers\Api\Staff\InboxController::class, 'markRead'])
            ->middleware('throttle:60,1');

        // Absensi mandiri — SENGAJA tidak dibatasi hasMenuAccess() seperti
        // fitur lain, absen kewajiban dasar semua staff (lihat catatan di
        // AttendanceController). Entri manual/dinas luar untuk staff LAIN
        // tetap lewat Filament (AttendanceResource), bukan di sini.
        Route::get('/attendance/today', [StaffAttendanceController::class, 'today']);
        Route::post('/attendance/clock-in', [StaffAttendanceController::class, 'clockIn'])
            ->middleware('throttle:10,1');
        Route::post('/attendance/client-failure', [StaffAttendanceController::class, 'clientFailure'])
            ->middleware('throttle:30,1');
        // Pengajuan Lembur: wajib diajukan sebelum dimulai dan disetujui dulu (2026-11-12).
        // Mati bersama saklar FEATURE_OVERTIME_REQUESTS (perusahaan belum memberlakukan lembur): 404 bila mati.
        Route::middleware('feature:overtime_requests')->group(function () {
            Route::get('/overtime-requests', [StaffOvertimeRequestController::class, 'index']);
            Route::get('/overtime-requests/bookings', [StaffOvertimeRequestController::class, 'bookings']);
            Route::post('/overtime-requests', [StaffOvertimeRequestController::class, 'store'])->middleware('throttle:20,1');
            Route::post('/overtime-requests/{id}/cancel', [StaffOvertimeRequestController::class, 'cancel'])->middleware('throttle:20,1');
        });
        // Pengajuan Dinas Luar: satu hari penuh di luar toko, boleh susulan, disetujui lalu absen hari itu tercatat Dinas Luar (2026-11-12).
        Route::get('/field-duty-requests', [StaffFieldDutyRequestController::class, 'index']);
        Route::post('/field-duty-requests', [StaffFieldDutyRequestController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/field-duty-requests/{id}/cancel', [StaffFieldDutyRequestController::class, 'cancel'])->middleware('throttle:20,1');
        Route::post('/field-duty-requests/{id}/location-photo', [StaffFieldDutyRequestController::class, 'locationPhoto'])->middleware('throttle:20,1');
        Route::post('/field-duty-requests/{id}/end-photo', [StaffFieldDutyRequestController::class, 'endPhoto'])->middleware('throttle:20,1');

        // Izin Sebagian Hari (2026-11-18): terlambat masuk, keluar lingkungan kantor, pulang cepat; tidak memotong apa pun.
        Route::get('/partial-leave-requests', [\App\Http\Controllers\Api\Staff\PartialLeaveRequestController::class, 'index']);
        Route::post('/partial-leave-requests', [\App\Http\Controllers\Api\Staff\PartialLeaveRequestController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/partial-leave-requests/{id}/cancel', [\App\Http\Controllers\Api\Staff\PartialLeaveRequestController::class, 'cancel'])->middleware('throttle:20,1');
        Route::post('/attendance/clock-out', [StaffAttendanceController::class, 'clockOut'])
            ->middleware('throttle:10,1');
        Route::get('/attendance/history', [StaffAttendanceController::class, 'history']);

        // Gap ditutup 2026-09-26 (audit Absensi Karyawan, "tidak ada
        // jalur pengajuan koreksi dari mobile app") -- lihat
        // AttendanceCorrectionService (approval berjenjang, tidak berubah).
        Route::get('/attendance/corrections', [StaffAttendanceController::class, 'correctionsIndex']);
        Route::post('/attendance/corrections', [StaffAttendanceController::class, 'correctionsStore'])
            ->middleware('throttle:10,1');
        Route::post('/attendance/corrections/{id}/cancel', [StaffAttendanceController::class, 'correctionsCancel'])
            ->middleware('throttle:20,1');

        // Jadwal kerja mandiri (audit fitur relevan Majoo Teams, 2026-09-30) --
        // sama pola dengan Absensi/Slip Gaji di atas, tidak dibatasi hasMenuAccess().
        Route::get('/schedule', [StaffScheduleController::class, 'index']);

        Route::get('/leave-types', [StaffAttendanceController::class, 'leaveTypes']);
        // Keuangan di aplikasi (Keuangan Fase 5)
        // Mati bersama modul Keuangan (FEATURE_FINANCE): 404 bila saklar mati.
        Route::middleware('feature:finance')->group(function () {
            Route::get('/finance/overview', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'overview']);
            Route::get('/finance/expense-options', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'expenseOptions']);
            Route::post('/finance/expenses', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'storeExpense'])->middleware('throttle:20,1');
            Route::get('/finance/my-expenses', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'myExpenses']);
            Route::get('/finance/approvals', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'approvals']);
            Route::post('/finance/approvals/{id}/approve', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'approve'])->middleware('throttle:30,1');
            Route::post('/finance/approvals/{id}/reject', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'reject'])->middleware('throttle:30,1');
            Route::get('/finance/cash-counts', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'cashCounts']);
            Route::post('/finance/cash-counts', [\App\Http\Controllers\Api\Staff\FinanceController::class, 'storeCashCount'])->middleware('throttle:20,1');
        });
        Route::get('/safety', [\App\Http\Controllers\Api\Staff\SafetyController::class, 'show']);
        Route::post('/performance-reviews/{id}/acknowledge', [\App\Http\Controllers\Api\Staff\SafetyController::class, 'acknowledgeReview'])
            ->middleware('throttle:20,1');
        // Panduan Penggunaan di aplikasi staf (Panduan Fase 3)
        Route::get('/guides', [\App\Http\Controllers\Api\Staff\GuideController::class, 'index']);
        Route::get('/policies', [\App\Http\Controllers\Api\Staff\PolicyController::class, 'index']);
        Route::post('/policies/{id}/acknowledge', [\App\Http\Controllers\Api\Staff\PolicyController::class, 'acknowledge'])
            ->middleware('throttle:20,1');
        Route::get('/profile', [\App\Http\Controllers\Api\Staff\ProfileController::class, 'show']);
        Route::get('/leave-requests', [StaffAttendanceController::class, 'leaveRequestsIndex']);
        Route::post('/leave-requests', [StaffAttendanceController::class, 'leaveRequestsStore'])
            ->middleware('throttle:10,1');
        Route::post('/leave-requests/{id}/cancel', [StaffAttendanceController::class, 'leaveRequestsCancel'])
            ->middleware('throttle:20,1');

        // Slip gaji mandiri — sama pola dengan Absensi/Izin, tidak
        // dibatasi hasMenuAccess() (lihat catatan PayrollController).
        // Mati bersama payroll (FEATURE_PAYROLL): 404 bila saklar mati.
        Route::middleware('feature:payroll')->group(function () {
            Route::get('/payroll', [StaffPayrollController::class, 'index']);
            Route::get('/payroll/{id}/slip', [StaffPayrollController::class, 'slip']);
        });

        // Riwayat Surat Peringatan mandiri — sama pola, read-only (lihat
        // catatan WarningLetterController).
        Route::get('/warning-letters', [StaffWarningLetterController::class, 'index']);
        Route::post('/warning-letters/{id}/acknowledge', [StaffWarningLetterController::class, 'acknowledge']);

        // Sistem inventaris — scan QR kardus/barang fisik untuk lihat
        // detail + catat keluar/masuk. Dibatasi ke staff yang akun
        // Filament-nya dicentang akses menu "Barang" (lihat
        // InventoryController::authorizeScan()) — diatur dari checklist
        // "Akses Menu" di form User, bukan role hardcode.
        // Pencarian manual (nama/kode) — buat staff yang belum bisa scan
        // QR langsung di tempat (mis. mencatat dari jarak jauh).
        Route::get('/inventory', [StaffInventoryController::class, 'index']);
        Route::get('/inventory/{code}', [StaffInventoryController::class, 'show']);
        Route::get('/inventory-movements', [StaffInventoryController::class, 'history']);
        Route::get('/inventory/{code}/movements', [StaffInventoryController::class, 'movements']);
        Route::get('/inventory/{code}/spks', [StaffInventoryController::class, 'spks']);
        Route::get('/inventory/{code}/offcuts', [StaffInventoryController::class, 'offcuts']);
        Route::post('/inventory/{code}/offcuts/{id}/use', [StaffInventoryController::class, 'useOffcut'])->middleware('throttle:30,1');
        Route::post('/inventory/{code}/offcuts/{id}/discard', [StaffInventoryController::class, 'discardOffcut'])->middleware('throttle:30,1');
        Route::post('/inventory/{code}/cut-preview', [StaffInventoryController::class, 'cutPreview'])->middleware('throttle:120,1');
        Route::post('/inventory/{code}/movement', [StaffInventoryController::class, 'storeMovement'])
            ->middleware('throttle:30,1');
        Route::post('/inventory/{code}/mark-scroll-code-used', [StaffInventoryController::class, 'markScrollCodeUsed'])
            ->middleware('throttle:30,1');
        Route::post('/inventory/{code}/record-usage', [StaffInventoryController::class, 'recordUsage'])
            ->middleware('throttle:30,1');

        // Fitur "Sisa Roll" (RollScrapPool) & endpoint collect-scrap
        // DIHAPUS TOTAL 2026-09-15 (diminta user, dibatalkan -- gap
        // arsitektur traceability roll_number vs Garansi belum
        // terselesaikan, tim memutuskan tidak jadi dilanjutkan).

        // Aset — scan QR sama seperti Barang, dibatasi ke staff yang
        // akun Filament-nya dicentang akses menu "Aset".
        Route::get('/assets', [StaffAssetController::class, 'index']);
        Route::get('/assets/{code}', [StaffAssetController::class, 'show']);
        Route::post('/assets/{code}/update', [StaffAssetController::class, 'update'])
            ->middleware('throttle:30,1');
        Route::post('/assets/{code}/transfer', [StaffAssetController::class, 'transfer'])
            ->middleware('throttle:30,1');
        Route::post('/assets/{code}/maintenance', [StaffAssetController::class, 'maintenance'])
            ->middleware('throttle:30,1');

        // Bahan Baku & Barang Habis Pakai — label QR dicetak dari panel (StockScanCode), scan lewat /stock-scan; ringkasan Beranda
        // (/stock-overview) merangkum stok menipis, kedaluwarsa, dan permohonan yang menunggu diterima. Dibatasi ke staff yang akun
        // Filament-nya dicentang akses menu masing-masing.
        Route::get('/stock-write-offs', [\App\Http\Controllers\Api\Staff\StockWriteOffController::class, 'index']);
        Route::get('/stock-card', [\App\Http\Controllers\Api\Staff\StockCardController::class, 'index']);
        Route::get('/stock-opnames', [\App\Http\Controllers\Api\Staff\StockOpnameController::class, 'index']);
        Route::post('/stock-opnames', [\App\Http\Controllers\Api\Staff\StockOpnameController::class, 'store'])
            ->middleware('throttle:20,1');
        Route::get('/stock-count-draft', [\App\Http\Controllers\Api\Staff\StockCountDraftController::class, 'show']);
        Route::put('/stock-count-draft', [\App\Http\Controllers\Api\Staff\StockCountDraftController::class, 'save'])
            ->middleware('throttle:60,1');
        Route::delete('/stock-count-draft', [\App\Http\Controllers\Api\Staff\StockCountDraftController::class, 'destroy']);
        Route::get('/stock-opnames/rolls', [\App\Http\Controllers\Api\Staff\StockOpnameController::class, 'rolls']);
        Route::get('/stock-opnames/{id}', [\App\Http\Controllers\Api\Staff\StockOpnameController::class, 'show']);
        Route::get('/stock-scan', [\App\Http\Controllers\Api\Staff\StockScanController::class, 'lookup'])
            ->middleware('throttle:60,1');
        // Kemasan bernomor Bahan Pakai Bersama (label QR PK-xxxxxx): lihat, ambil, kembalikan, tandai habis.
        Route::get('/stock-packs', [\App\Http\Controllers\Api\Staff\RawMaterialPackController::class, 'index']);
        Route::get('/stock-packs/{code}', [\App\Http\Controllers\Api\Staff\RawMaterialPackController::class, 'show'])->middleware('throttle:60,1');
        Route::post('/stock-packs/{code}/take', [\App\Http\Controllers\Api\Staff\RawMaterialPackController::class, 'take'])->middleware('throttle:30,1');
        Route::post('/stock-packs/{code}/return', [\App\Http\Controllers\Api\Staff\RawMaterialPackController::class, 'returnPack'])->middleware('throttle:30,1');
        Route::post('/stock-packs/{code}/finish', [\App\Http\Controllers\Api\Staff\RawMaterialPackController::class, 'finish'])->middleware('throttle:30,1');
        Route::get('/materials', [StaffRawMaterialController::class, 'index']);
        Route::get('/material-movements', [StaffRawMaterialController::class, 'history']);
        Route::get('/materials/{id}', [StaffRawMaterialController::class, 'show']);
        Route::get('/materials/{id}/movements', [StaffRawMaterialController::class, 'movements']);
        Route::post('/materials/{id}/movement', [StaffRawMaterialController::class, 'storeMovement'])
            ->middleware('throttle:30,1');
        Route::post('/materials/{id}/adjust', [StaffRawMaterialController::class, 'adjustStock'])
            ->middleware('throttle:30,1');
        Route::post('/materials/{id}/write-off', [StaffRawMaterialController::class, 'writeOff'])
            ->middleware('throttle:30,1');
        Route::post('/materials/{id}/restock-request', [StaffRawMaterialController::class, 'requestRestock'])
            ->middleware('throttle:30,1');

        // Barang Habis Pakai — sama pola dengan Bahan Baku (tidak ada
        // kode fisik per unit, dicari lewat nama/kode, bukan scan QR).
        // Ringkasan stok untuk Beranda (menipis, kedaluwarsa); hanya jumlah.
        Route::get('/stock-overview', [\App\Http\Controllers\Api\Staff\StockOverviewController::class, 'show']);

        Route::get('/consumables', [StaffConsumableItemController::class, 'index']);
        Route::get('/consumable-movements', [StaffConsumableItemController::class, 'history']);
        Route::get('/consumables/{id}', [StaffConsumableItemController::class, 'show']);
        Route::get('/consumables/{id}/movements', [StaffConsumableItemController::class, 'movements']);
        Route::post('/consumables/{id}/movement', [StaffConsumableItemController::class, 'storeMovement'])
            ->middleware('throttle:30,1');
        Route::post('/consumables/{id}/adjust', [StaffConsumableItemController::class, 'adjustStock'])
            ->middleware('throttle:30,1');
        Route::post('/consumables/{id}/write-off', [StaffConsumableItemController::class, 'writeOff'])
            ->middleware('throttle:30,1');
        Route::post('/consumables/{id}/restock-request', [StaffConsumableItemController::class, 'requestRestock'])
            ->middleware('throttle:30,1');

        // Memo Pengambilan/Pengembalian Barang — 1 memo per instalasi,
        // gabungkan pencatatan keluar-masuk Bahan Baku, Barang Habis
        // Pakai, dan pemakaian meter PPF/WF jadi satu form (bukan buka
        // menu satu-satu). Dibatasi ke staff yang akun Filament-nya
        // dicentang akses menu "Memo Pengambilan/Pengembalian".
        Route::get('/memos', [StaffMaterialMemoController::class, 'index']);
        // Harus sebelum /memos/{id}, kalau tidak "bookings" terbaca sebagai id.
        Route::get('/memos/bookings', [StaffMaterialMemoController::class, 'bookings']);
        Route::get('/memos/spks', [StaffMaterialMemoController::class, 'spks']);
        // Memo barang berpersetujuan (2026-11-17): kotak masuk penyetuju/gudang dan langkah-langkah alurnya. Sebelum /memos/{id}.
        Route::get('/memos/pickup-staff', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'pickupStaff']);
        Route::get('/memos/inbox', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'inbox']);
        // Booking yang dilayani kemasan bahan pakai bersama diatur dari memo (bukan dicentang di SPK).
        Route::get('/shared-materials/{materialId}/open-pack', [\App\Http\Controllers\Api\Staff\MemoSharedCycleController::class, 'openPack']);
        Route::get('/memos/{id}/shared-cycles', [\App\Http\Controllers\Api\Staff\MemoSharedCycleController::class, 'show']);
        Route::get('/memos/{id}/shared-cycles/booking-options', [\App\Http\Controllers\Api\Staff\MemoSharedCycleController::class, 'options']);
        Route::put('/memos/{id}/shared-cycles/{cycleId}/bookings', [\App\Http\Controllers\Api\Staff\MemoSharedCycleController::class, 'update'])->middleware('throttle:30,1');
        Route::get('/memos/{id}/request', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'showRequest']);
        foreach (['resubmit', 'approve', 'reject', 'complete', 'close', 'serahkan'] as $step) {
            Route::post("/memos/{id}/{$step}", [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, $step])->middleware('throttle:30,1');
        }
        Route::post('/memos/{id}/return-to-requester', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'returnToRequester'])->middleware('throttle:30,1');
        // Gudang mencatat barang yang diserahkan; gulungan dicatat tanpa meter, meternya diisi belakangan.
        Route::post('/memos/{id}/handover', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'addHandoverItem'])->middleware('throttle:60,1');
        Route::patch('/memos/{id}/handover/{itemId}', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'updateHandoverItem'])->middleware('throttle:60,1');
        Route::delete('/memos/{id}/handover/{itemId}', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'destroyHandoverItem'])->middleware('throttle:60,1');
        Route::post('/memos/{id}/handover/{itemId}/return', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'returnHandoverItem'])->middleware('throttle:60,1');
        Route::post('/memos/{id}/items/{itemId}/meters', [\App\Http\Controllers\Api\Staff\MaterialMemoRequestController::class, 'setMeters'])->middleware('throttle:30,1');
        Route::post('/memos', [StaffMaterialMemoController::class, 'store'])
            ->middleware('throttle:30,1');
        Route::get('/memos/{id}', [StaffMaterialMemoController::class, 'show']);
        Route::patch('/memos/{id}', [StaffMaterialMemoController::class, 'update'])
            ->middleware('throttle:30,1');
        Route::delete('/memos/{id}', [StaffMaterialMemoController::class, 'destroy'])
            ->middleware('throttle:30,1');
        Route::post('/memos/{id}/items', [StaffMaterialMemoController::class, 'addItem'])
            ->middleware('throttle:30,1');
        Route::post('/memos/{id}/items/{itemId}/return', [StaffMaterialMemoController::class, 'returnItem'])
            ->middleware('throttle:30,1');
        Route::post('/memos/{id}/items/{itemId}/correct-return', [StaffMaterialMemoController::class, 'correctReturn'])
            ->middleware('throttle:30,1');
        Route::patch('/memos/{id}/items/{itemId}', [StaffMaterialMemoController::class, 'updateItem'])
            ->middleware('throttle:30,1');
        Route::delete('/memos/{id}/items/{itemId}', [StaffMaterialMemoController::class, 'destroyItem'])
            ->middleware('throttle:30,1');

        // Permohonan Pembelian mandiri — ajukan & lihat status sendiri,
        // dibatasi hasMenuAccess() (grup Inventaris, lihat catatan
        // PurchaseRequestController). Approve/Reject/Fulfill TETAP cuma
        // lewat Filament, tidak ada jalur mobile untuk itu.
        Route::get('/purchase-requests', [StaffPurchaseRequestController::class, 'index']);
        Route::post('/purchase-requests/{id}/cancel', [StaffPurchaseRequestController::class, 'cancel'])
            ->middleware('throttle:30,1');
        Route::get('/suppliers', [\App\Http\Controllers\Api\Staff\SupplierController::class, 'index'])
            ->middleware('throttle:60,1');
        Route::post('/purchase-requests/{id}/receive', [StaffPurchaseRequestController::class, 'receive'])
            ->middleware('throttle:30,1');
        Route::post('/purchase-requests', [StaffPurchaseRequestController::class, 'store'])
            ->middleware('throttle:20,1');
    });
});

/*
|--------------------------------------------------------------------------
| Partner (mobile app) — akun mitra referral. Login LEWAT ENDPOINT STAFF
| di atas (/api/auth/detect-role + /api/staff/auth/login) — akun sama-sama
| dari tabel users, guard 'api', bedanya cuma role 'partner'. Endpoint di
| bawah ini spesifik untuk data profil/poin/reward milik partner tsb.
|--------------------------------------------------------------------------
*/
Route::prefix('partner')->middleware(['auth:api', 'account.active'])->group(function () {
    Route::get('/me', [PartnerController::class, 'me']);
    Route::get('/points', [PartnerController::class, 'points']);
    Route::get('/redemptions', [PartnerController::class, 'redemptions']);
    Route::get('/referrals', [PartnerController::class, 'referrals']);
    // throttle ditambahkan ke 4 route mutasi di bawah (audit framework
    // 2026-09-14, item "Autentikasi & sesi API mobile") -- sebelumnya
    // sama sekali tidak dibatasi, terutama change-password yang paling
    // berisiko (rawan brute-force validasi password lama / spam hash
    // bcrypt berulang tanpa rate limit).
    Route::put('/profile', [PartnerController::class, 'updateProfile'])
        ->middleware('throttle:10,1');
    Route::post('/change-password', [PartnerController::class, 'changePassword'])
        ->middleware('throttle:10,1');
    Route::get('/promos', [CarouselController::class, 'partnerPromos']);
    Route::get('/notifications', [NotificationController::class, 'partnerHistory']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'partnerMarkRead'])
        ->middleware('throttle:20,1');
    Route::post('/notifications/read-all', [NotificationController::class, 'partnerMarkAllRead'])
        ->middleware('throttle:20,1');
    Route::post('/rewards/{id}/redeem', [RewardController::class, 'redeemAsPartner'])
        ->middleware('throttle:10,1');
});

// Push Notification token management
// Register/update token — bisa dipanggil guest maupun logged-in customer
Route::post('/notifications/register-token', [NotificationController::class, 'registerToken'])
    ->middleware('throttle:20,1');

// Link anonymous token ke customer setelah login
Route::middleware('auth:customer')->group(function () {
    Route::post('/notifications/link-token', [NotificationController::class, 'linkToken'])
        ->middleware('throttle:20,1');
    Route::get('/customer/notifications', [NotificationController::class, 'history']);
    // throttle ditambahkan (audit framework 2026-09-14, item
    // "Autentikasi & sesi API mobile") -- sebelumnya tidak dibatasi.
    Route::post('/customer/notifications/{id}/read', [NotificationController::class, 'markRead'])
        ->middleware('throttle:20,1');
    Route::post('/customer/notifications/read-all', [NotificationController::class, 'markAllRead'])
        ->middleware('throttle:20,1');
    Route::get('/customer/points', [PointController::class, 'index']);
    Route::get('/customer/promo-preference', [\App\Http\Controllers\Api\Customer\PromoPreferenceController::class, 'show']);
    Route::put('/customer/promo-preference', [\App\Http\Controllers\Api\Customer\PromoPreferenceController::class, 'update'])
        ->middleware('throttle:20,1');
});

/*
|--------------------------------------------------------------------------
| Price List Kaca Film — kalkulator internal untuk tim sales (halaman
| terpisah di ginnva-web). Login "Sign in with Google" + allow-list yang
| SEMUANYA hidup di Google Sheet (tab "Akses"), tidak ada tabel akun di
| database — sengaja 100% independen dari sistem auth staff (User/Sanctum).
|--------------------------------------------------------------------------
*/
Route::prefix('pricelist')->group(function () {
    Route::post('/login', [PricelistController::class, 'login'])
        ->middleware('throttle:20,1');

    Route::middleware('pricelist.auth')->group(function () {
        Route::get('/brands', [PricelistController::class, 'brands']);
        Route::get('/models', [PricelistController::class, 'models']);
        Route::get('/car', [PricelistController::class, 'car']);
        Route::get('/prices', [PricelistController::class, 'prices']);
        // Invoice draf di panel dari isian kalkulator; harga dihitung ulang di server.
        Route::post('/invoice', [PricelistController::class, 'createInvoice'])->middleware('throttle:20,1');
        // Tab PPF: harga per ukuran mobil dari Produk PPF di panel.
        Route::get('/ppf', [PricelistController::class, 'ppf']);
        Route::post('/invoice-ppf', [PricelistController::class, 'createPpfInvoice'])->middleware('throttle:20,1');
    });
});