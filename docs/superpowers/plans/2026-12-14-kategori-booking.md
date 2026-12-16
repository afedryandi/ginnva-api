# Kategori Booking (Penjualan, Giveaway, Tester) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Setiap booking punya kategori Penjualan/Giveaway/Tester; Giveaway dan Tester tetap lewat alur booking-SPK-memo-invoice (invoice berlabel Free, Rp 0) tetapi tidak masuk laporan penjualan, komisi, poin, promo, referral; ada laporan nilai bahan non-penjualan.

**Architecture:** Satu kolom `bookings.booking_category` (bawaan `penjualan`). Pengecualian dipusatkan di scope `sold()/soldBetween()/soldBefore()` dan guard di service poin/komisi/promo, bukan disebar per laporan. Otorisasi di satu tempat (`User::canSetBookingCategory`, `BookingCategoryService`). Nilai bahan memakai ulang `BookingCogsService`.

**Tech Stack:** Laravel 12 (PHP 8.4), Filament 3.3, MySQL; aplikasi staf Expo/React Native (ginnva-mobile).

**Spec:** `docs/RANCANGAN_KATEGORI_BOOKING.md` (disetujui pemilik 2026-12-14).

## Global Constraints

- **Jangan commit atau push tanpa izin pemilik.** Setiap task berakhir di "berhenti dan minta izin commit". Jangan kirim perintah server sebelum commit+push selesai.
- Repo mobile: boleh diedit, sebut berkas yang diubah; commit hanya bila pemilik meminta.
- Tes: hanya tes terarah (`php artisan test --filter=...`), suite penuh hanya di Task 8. Di laptop ini pakai jalur penuh `php.exe` (PHP belum di PATH terminal lama); DB tes `ginnva_testing`. Jangan menjalankan `config:cache` sebelum tes.
- Teks UI bahasa Indonesia, locale `id`, tanpa kata "Anda", istilah baku `GlossaryTest`; status Inggris tidak diterjemahkan. Label kategori persis: `Penjualan`, `Giveaway`, `Tester`; label invoice persis: `FREE`.
- Peran yang boleh memilih Giveaway/Tester: `store_manager`, `spv_finance`, `admin`, `super_admin`, `direksi`.
- Migrasi additif dan reversibel; booking lama = `penjualan`. Tidak menyentuh modul Keuangan.
- Blade kustom: jangan andalkan Tailwind (panel memakai CSS Filament terkompilasi).
- Garansi dibuat manual dan terpisah dari booking: tidak ada perubahan garansi. Booking maintenance (`MaintenanceBookingService`, `MyWarrantyController`) tetap `penjualan`.

## Review Focus

- Klien non-berwenang mengirim `booking_category=giveaway` langsung ke API: ditolak server, kategori tidak tersimpan (Task 3).
- Nilai kategori asing (`"gratis"`) ditolak validasi, bukan disimpan (Task 3).
- Booking Giveaway selesai dengan `sale_date` terisi tidak muncul di `sold()`, ringkasan penjualan, KPI, dan komisi (Task 6).
- Mengubah Penjualan ke Giveaway setelah invoice punya pembayaran ditolak; setelah booking selesai hanya akses penuh yang boleh mengubah (Task 2).
- Invoice Free Rp 0 bisa diterbitkan, status `paid`, tidak membuat tagihan; invoice Penjualan Rp 0 tetap ditolak seperti sekarang (Task 5).

## File Structure

| Berkas | Tanggung jawab |
|---|---|
| `database/migrations/2027_01_03_000001_add_booking_category_to_bookings_table.php` | kolom + indeks |
| `app/Models/Booking.php` | konstanta, scope, helper, scope sold* |
| `app/Models/User.php` | `canSetBookingCategory()` |
| `app/Services/BookingCategoryService.php` | satu pintu mengubah kategori + aturan |
| `app/Http/Controllers/Api/Staff/BookingController.php`, `AuthController.php` | terima/validasi kategori, flag izin |
| `app/Filament/Resources/BookingResource.php` | Select, kolom, filter |
| `app/Services/InvoiceService.php`, `InvoiceSaleSync.php`, `resources/views/pdf/booking_invoice.blade.php`, `invoice.blade.php` | invoice Free |
| `app/Services/ReferralPointService.php`, `MaintenanceVisitPointService.php`, `app/Models/Technician.php` | guard poin/komisi |
| `app/Filament/Pages/NonSalesMaterialUsageReport.php` + view | laporan baru |
| `../ginnva-mobile/app/staff/bookings/create.tsx`, `lib/staff-auth-context.tsx`, daftar/detail booking | pilihan dan label |

---

### Task 1: Kolom, konstanta, izin peran

**Files:**
- Create: `database/migrations/2027_01_03_000001_add_booking_category_to_bookings_table.php`
- Modify: `app/Models/Booking.php`, `app/Models/User.php`
- Test: `tests/Feature/BookingCategoryTest.php`

**Interfaces:**
- Produces: `Booking::CATEGORY_PENJUALAN|CATEGORY_GIVEAWAY|CATEGORY_TESTER` (string `'penjualan'|'giveaway'|'tester'`); `Booking::CATEGORIES` (`array<string,string>` nilai => label); `Booking::scopePenjualan($q)`; `Booking::isPenjualan(): bool`; `Booking::categoryLabel(): string`; `User::canSetBookingCategory(): bool`.

- [ ] **Step 1: Tes gagal** di `BookingCategoryTest`: `test_new_booking_defaults_to_penjualan` (booking dibuat tanpa kategori -> `booking_category === 'penjualan'`, `isPenjualan()` true); `test_scope_penjualan_excludes_other_categories`; `test_can_set_booking_category_per_role` (true untuk `store_manager, spv_finance, admin, super_admin, direksi`; false untuk `sales, installer, installer_leader, staff, partner`).
- [ ] **Step 2: Jalankan** `php artisan test --filter=BookingCategoryTest`, harapkan FAIL (kolom/metode belum ada).
- [ ] **Step 3: Migrasi** `bookings.booking_category string(20) default 'penjualan'` + indeks `(store_id, booking_category)`; `down` menghapus indeks lalu kolom. Tambahkan ke `$fillable`, konstanta dan helper di model; `canSetBookingCategory()` memakai `hasAnyRole([...])`.
- [ ] **Step 4: Jalankan** tes yang sama, harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 2: Satu pintu mengubah kategori

**Files:**
- Create: `app/Services/BookingCategoryService.php`
- Test: `tests/Feature/BookingCategoryTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `BookingCategoryService::change(Booking $booking, string $category, User $actor): Booking`, melempar `RuntimeException` berpesan Indonesia bila ditolak.

- [ ] **Step 1: Tes gagal:** `test_unauthorized_role_cannot_change` (sales -> exception, kategori tak berubah); `test_invalid_category_rejected` (`'gratis'`); `test_change_blocked_when_invoice_has_payments` (booking Penjualan dengan pembayaran invoice -> ke `giveaway` ditolak); `test_non_full_access_cannot_change_after_completed` dan `test_full_access_can_change_after_completed`; `test_change_is_logged` (activity log mencatat perubahan).
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi** `change()`: cek `canSetBookingCategory()`, nilai di `Booking::CATEGORIES`, blokir bila ada `InvoicePayment` untuk invoice aktif booking itu, blokir non-akses-penuh bila `status === 'completed'`; tulis di dalam `DB::transaction` dengan `lockForUpdate()` pada booking, catat lewat `activity('booking')`. Tambahkan `booking_category` ke `logOnly` di `Booking::getActivitylogOptions`.
- [ ] **Step 4: Jalankan**, harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 3: API staf (buat booking, flag izin, tampilkan)

**Files:**
- Modify: `app/Http/Controllers/Api/Staff/BookingController.php`, `app/Http/Controllers/Api/Staff/AuthController.php`
- Test: `tests/Feature/BookingCategoryApiTest.php`

**Interfaces:**
- Consumes: Task 1-2.
- Produces: body `POST /api/staff/bookings` menerima `booking_category` (opsional, `in:penjualan,giveaway,tester`); respons profil memuat `can_set_booking_category: bool`; JSON booking (daftar dan detail) memuat `booking_category` dan `booking_category_label`.

- [ ] **Step 1: Tes gagal:** `test_store_manager_can_create_giveaway_booking`; `test_sales_cannot_create_giveaway_booking` (respons 403 dan tidak ada booking baru yang tersimpan); `test_unknown_category_rejected_422`; `test_profile_exposes_can_set_booking_category` (true/false per peran); `test_omitted_category_defaults_to_penjualan`.
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi** validasi `booking_category` nullable `in:` di `store()`; bila nilai bukan `penjualan` dan `! $user->canSetBookingCategory()` kembalikan 403 `Akun ini tidak bisa memilih kategori Giveaway atau Tester.`; isi `$attributes['booking_category']`. Tambah flag di `AuthController` dan field di resource JSON booking.
- [ ] **Step 4: Jalankan** tes baru + `BookingApiFlowTest`, harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 4: Panel admin (form, kolom, filter)

**Files:**
- Modify: `app/Filament/Resources/BookingResource.php` (dekat `Select::make('source')` ~baris 726, kolom `source` ~1157, filter `source` ~1280), halaman buat/ubah booking bila menyimpan lewat `mutateFormDataBeforeSave`
- Test: `tests/Feature/BookingCategoryPanelTest.php`

**Interfaces:**
- Consumes: Task 2 (`BookingCategoryService::change`) dan `User::canSetBookingCategory`.

- [ ] **Step 1: Tes gagal:** `test_select_visible_only_to_allowed_roles`; `test_unauthorized_role_cannot_save_category_via_form` (payload paksa tidak tersimpan); `test_category_filter_lists_only_selected_category`; `test_category_column_shows_label`.
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi** `Select::make('booking_category')` (opsi dari `Booking::CATEGORIES`, `visible()` memakai `canSetBookingCategory`, bawaan `penjualan`), kolom badge, filter. Saat buat: kategori lewat atribut; saat ubah: panggil `BookingCategoryService::change` agar aturan Task 2 berlaku (bukan menulis kolom langsung).
- [ ] **Step 4: Jalankan** tes baru, `ClusterAccessTest`, `BookingAdminLightFormTest`; harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 5: Invoice Free

**Files:**
- Modify: `app/Services/InvoiceService.php` (`issue()` ~baris 262, `createDraftForBooking()` ~314), `app/Services/InvoiceSaleSync.php`, `resources/views/pdf/booking_invoice.blade.php`, `resources/views/pdf/invoice.blade.php`
- Test: `tests/Feature/BookingCategoryInvoiceTest.php`

**Interfaces:**
- Consumes: `Booking::isPenjualan()`.
- Produces: untuk booking bukan Penjualan: draf invoice berharga 0, `issue()` boleh total 0 dan hasilnya status `paid`, PDF memuat teks `FREE`.

- [ ] **Step 1: Tes gagal:** `test_free_invoice_issues_with_zero_total` (giveaway: draf total 0 terbit, status `paid`, `issue_date` terisi); `test_penjualan_invoice_with_zero_total_still_rejected` (pesan lama `Isi harga dulu: total invoice masih Rp 0.`); `test_free_invoice_pdf_shows_free_label`; `test_sale_sync_skips_voucher_and_referral_points_for_giveaway` (tanpa poin partner/ajak teman, tanpa klaim voucher terpakai).
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi:** di `issue()` kecualikan pemeriksaan total <= 0 bila `! $booking->isPenjualan()`; di `createDraftForBooking()` harga tiap baris 0 untuk non-Penjualan; di `InvoiceSaleSync::sync` lewati blok voucher dan `ReferralPointService` bila bukan Penjualan; tampilkan label `FREE` (gaya polos, tanpa Tailwind) di kedua view PDF.
- [ ] **Step 4: Jalankan** tes baru + tes invoice yang ada (`ls tests/Feature | grep -i invoice`), harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 6: Pengecualian dari laporan, komisi, dan poin

**Files:**
- Modify: `app/Models/Booking.php` (`scopeSold`, `scopeSoldBetween`, `scopeSoldBefore`), `app/Models/Technician.php` (`commissionForBooking`), `app/Services/ReferralPointService.php`, `app/Services/MaintenanceVisitPointService.php`, dan kueri langsung berikut
- Test: `tests/Feature/BookingCategoryReportExclusionTest.php`

**Interfaces:**
- Consumes: `Booking::scopePenjualan`, `isPenjualan()`.

**Daftar pemeriksaan (jangan dilewati; tiap baris diputuskan "kecualikan" atau "biarkan" di kode, dengan tes untuk yang dikecualikan):**
- Kecualikan (laporan penjualan/komisi/poin): `SalesSnapshotService` (kueri ~baris 88 dan 128), `SalesKpiService` (~33, ~88), `ProductSalesAllocator`, `TechnicianCommissionReport` (~274-289), `FixedCommissionReport`, `EmployeeReport`, `SalesSummaryReport`, `SalesByPeriodReport`, `SalesByOutletReport`, `LayananReport`, `ProductSalesReport`, `SalesDashboard`, `PointReport`, `PromoLoyaltyReport`, `CustomerReport` (angka nilai belanja), `app/Exports/SalesExport.php`.
- Biarkan (bukan penjualan): `ReservationReport`/`ReservationReportExport` (jadwal dan kapasitas), `VoidReport`, `RefundReport`, kapasitas harian.

- [ ] **Step 1: Tes gagal:** buat booking Penjualan dan booking Giveaway, keduanya `completed` dengan `sale_date` terisi dan nominal sama; `test_sold_scopes_exclude_non_penjualan` (`sold()`, `soldBetween()`, `soldBefore()`); `test_sales_snapshot_and_kpi_ignore_giveaway`; `test_commission_for_giveaway_is_null`; `test_no_referral_or_maintenance_points_for_tester`; satu tes per laporan di daftar "Kecualikan" yang punya kelas query (angka Penjualan saja yang muncul).
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi:** tambah `where('booking_category', self::CATEGORY_PENJUALAN)` di tiga scope sold*; guard awal di `commissionForBooking`, `awardForBooking`, `awardForCustomerReferral`, `award`; tambahkan `->penjualan()` pada kueri langsung di daftar "Kecualikan". Tulis keputusan "biarkan" sebagai komentar satu baris di kelas terkait.
- [ ] **Step 4: Jalankan** tes baru + `SalesDashboard*`, `*Commission*`, `*Referral*`, `*Point*` yang ada (`ls tests/Feature | grep -iE "sales|commission|referral|point|report"`), harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 7: Laporan "Pemakaian bahan non-penjualan"

**Files:**
- Create: `app/Filament/Pages/NonSalesMaterialUsageReport.php`, `resources/views/filament/pages/non-sales-material-usage-report.blade.php`
- Modify: cluster dan izin menu mengikuti `ProductSalesReport` (pola navigationGroup/navigationSort dan kunci izin), `tests/Feature/ClusterAccessTest.php` bila daftar item dicek
- Test: `tests/Feature/NonSalesMaterialUsageReportTest.php`

**Interfaces:**
- Consumes: `BookingCogsService::forBookings(array $bookingIds): array<int, array{cost: float, hasMissingCost: bool}>`.
- Produces: halaman dengan filter kategori (`giveaway|tester|semua non-penjualan`), toko, bulan; baris: kategori, toko, jumlah booking, total nilai bahan; penanda `hasMissingCost` ("Harga beli belum lengkap").

- [ ] **Step 1: Tes gagal:** `test_report_sums_material_cost_per_category_and_store` (pemakaian roll 2 m x biaya per meter untuk giveaway dan tester di toko berbeda); `test_report_ignores_penjualan_bookings`; `test_report_flags_missing_cost`; `test_report_respects_month_filter`; `test_report_access_follows_menu_permission`.
- [ ] **Step 2: Jalankan**, harapkan FAIL.
- [ ] **Step 3: Implementasi:** query booking `booking_category != penjualan` pada rentang bulan (tanggal pekerjaan selesai/`sale_date`, ikuti kolom yang dipakai `SalesByPeriodReport`), kelompokkan per kategori dan toko, nilai dari `BookingCogsService::forBookings`. View memakai komponen Filament dan gaya polos.
- [ ] **Step 4: Jalankan** tes baru + `ClusterAccessTest`, harapkan PASS.
- [ ] **Step 5:** berhenti, minta izin commit.

### Task 8: Aplikasi staf (mobile) dan verifikasi akhir

**Files (ginnva-mobile):**
- Modify: `app/staff/bookings/create.tsx` (SOURCES ~baris 59, chip ~303), `lib/staff-auth-context.tsx` (~27), daftar dan detail booking staf (`app/staff/bookings/index.tsx`, `app/staff/bookings/[id].tsx`)

**Interfaces:**
- Consumes: `can_set_booking_category` (profil), `booking_category` dan `booking_category_label` (booking), body `booking_category` pada buat booking.

- [ ] **Step 1:** tambah `can_set_booking_category?: boolean` pada tipe profil; di Buat Booking tampilkan chip Penjualan/Giveaway/Tester hanya bila flag true (bawaan Penjualan, gaya hairline seperti chip `SOURCES`), kirim `booking_category` hanya bila bukan Penjualan.
- [ ] **Step 2:** tampilkan label kategori (teks berwarna, bukan pil) di daftar dan detail booking bila bukan Penjualan.
- [ ] **Step 3:** jalankan `node node_modules\typescript\bin\tsc --noEmit` di `ginnva-mobile`, harapkan keluaran kosong (exit 0).
- [ ] **Step 4 (satu kali, sebelum rilis):** jalankan suite penuh `php artisan test` di `ginnva-api`, harapkan semua hijau; bila ada merah, periksa apakah akibat scope sold* (Task 6) sebelum mengubah apa pun.
- [ ] **Step 5:** berhenti. Laporkan berkas yang diubah (API dan mobile) dan minta izin commit; rencana rilis (migrasi `2027_01_03_000001`, build EAS mobile) disusun terpisah setelah izin.

## Self-Review

- **Cakupan spec:** kolom+bawaan (T1), peran (T1, T2), pilih di aplikasi dan panel (T3, T4, T8), invoice Free Rp 0 (T5), pengecualian laporan/komisi/poin/promo/referral (T5 voucher+referral, T6), laporan baru (T7), garansi tidak berubah (Global Constraints), kapasitas tetap berlaku (tidak ada perubahan kapasitas), ubah kategori sampai selesai (T2).
- **Konsistensi nama:** `booking_category`, `Booking::CATEGORIES`, `canSetBookingCategory`, `BookingCategoryService::change`, `can_set_booking_category` dipakai sama di semua task.
- **Proporsi:** rencana berisi tanda tangan, nama tes, dan nilai tetap; badan kode sengaja tidak ditulis.
