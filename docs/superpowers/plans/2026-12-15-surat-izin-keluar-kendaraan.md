# Surat Izin Keluar Kendaraan Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Mobil hanya boleh keluar toko setelah penjaga memasukkan kode yang hanya diterima pemilik mobil, lewat surat izin keluar kendaraan.

**Architecture:** Tabel `vehicle_exit_permits` + `VehicleExitPermitService` (terbit, batalkan, verifikasi) dengan kode 6 digit yang disimpan sebagai hash. Pengiriman kode lewat `VehicleExitCodeDelivery` (push, email, tautan WhatsApp manual). PDF surat lewat tautan bertanda tangan. Aksi terbit di panel (BookingResource) dan API staf untuk terbit/verifikasi; layar di aplikasi staf.

**Tech Stack:** Laravel 12, Filament 3.3, PHPUnit (DB `ginnva_testing`), barryvdh/dompdf, Expo/React Native (mobile, tidak di-commit).

**Spec:** `docs/RANCANGAN_SURAT_IZIN_KELUAR_KENDARAAN.md` (disetujui pemilik 2026-12-15).

## Global Constraints

- Teks tampilan: bahasa Indonesia santai, tanpa kata "Anda", istilah baku (Pelanggan, Installer, Toko, Riwayat, Checklist); status Inggris tidak diterjemahkan.
- Kode: 6 digit, hash (`Hash::make`), berlaku 24 jam (`expires_at`), maksimal 5 kali salah, sekali pakai. Satu surat aktif per booking.
- Terbit: hanya akses penuh (`isFullAccess()`), role `admin`, role `spv_finance`. Booking harus `completed`, pelunasan bukan syarat. Pelanggan harus punya email atau No. HP.
- Verifikasi: akses penuh, role `installer_leader`, atau akun dengan menu `VehicleExitPermitVerify` dicentang eksplisit (`hasExplicitMenuAccess`), untuk booking di `store_id` yang sama (akses penuh semua toko). Penerbit tidak boleh memverifikasi suratnya sendiri.
- Aksi hapus tidak ada; surat dibatalkan (void), tidak dihapus.
- Perubahan mobile: boleh diedit, JANGAN di-commit. Tanpa commit per tugas di API; izin commit ditanyakan sekali di akhir (pesan itu tanpa perintah apa pun).
- Perubahan skema aditif (migrasi baru `2027_01_04_000001_...`), reversible.

## Review Focus

- Pemverifikasi yang sama dengan penerbit ditolak, walau punya akses penuh? (aturan: ditolak untuk semua.)
- Kode benar tetapi surat kedaluwarsa, terpakai, dibatalkan, atau terkunci (5 salah): ditolak, tanpa membocorkan kode.
- Terbit ulang membatalkan surat lama; kode lama tidak lagi berlaku.
- Percobaan salah paralel tidak melewati batas 5 (kunci baris dalam transaksi).
- Booking toko lain: penjaga toko A ditolak untuk booking toko B.
- Tautan PDF tidak memuat kode dan tidak bisa dibuka tanpa tanda tangan yang sah.
- Pelanggan tanpa email, tanpa akun, tanpa No. HP: terbit ditolak dengan pesan jelas.
- Booking belum `completed` atau dibatalkan: terbit ditolak.

---

### Task 1: Tabel, model, dan service inti

**Files:**
- Create: `database/migrations/2027_01_04_000001_create_vehicle_exit_permits_table.php`
- Create: `app/Models/VehicleExitPermit.php`
- Create: `app/Services/VehicleExitPermitService.php`
- Modify: `app/Models/Booking.php` (relasi `exitPermits()`, `activeExitPermit()`), `app/Models/User.php`
- Test: `tests/Feature/VehicleExitPermitTest.php`

**Interfaces:**
- Produces:
  - `VehicleExitPermit` fillable: `booking_id, permit_number, pickup_name, pickup_relation, code_hash, expires_at, failed_attempts, issued_by_user_id, used_at, used_by_user_id, voided_at, voided_by_user_id`; casts datetime; `status(): string` → `active|used|expired|locked|void`; scope `active()`.
  - `User::canIssueExitPermit(): bool`, `User::canVerifyExitPermit(Booking $booking): bool` (menu key `VehicleExitPermitVerify`).
  - `VehicleExitPermitService::issue(Booking $booking, User $issuer, string $pickupName, string $pickupRelation): array{permit: VehicleExitPermit, code: string}` — melempar `RuntimeException` dengan pesan Indonesia bila tidak boleh.
  - `VehicleExitPermitService::void(VehicleExitPermit $permit, User $actor): VehicleExitPermit`
  - `VehicleExitPermitService::verify(Booking $booking, User $guard, string $code): VehicleExitPermit` — melempar `RuntimeException`.
  - Nomor surat format `SIK-YYYYMMDD-NNNN` (urut per hari).

- [ ] **Step 1: Tulis tes gagal** di `VehicleExitPermitTest`: `test_issue_requires_completed_booking`, `test_issue_requires_issuer_role`, `test_issue_requires_customer_contact`, `test_issue_returns_six_digit_code_and_stores_only_hash`, `test_reissue_voids_previous_permit`, `test_verify_marks_permit_used_and_records_guard`, `test_wrong_code_counts_and_locks_after_five`, `test_expired_used_and_void_permits_are_rejected`, `test_issuer_cannot_verify_own_permit`, `test_guard_of_other_store_is_rejected`, `test_menu_ticked_installer_can_verify_unassigned_booking`.
- [ ] **Step 2: Jalankan** `php artisan test --filter=VehicleExitPermitTest`. Expected: FAIL (kelas belum ada).
- [ ] **Step 3: Implementasi** migrasi (indeks unik `permit_number`, indeks `booking_id`), model, dan service. `issue` dan `verify` berjalan di `DB::transaction` dengan `lockForUpdate()` pada baris booking/surat; `verify` menaikkan `failed_attempts` di transaksi yang tetap tersimpan walau gagal (gunakan `DB::afterCommit`-aman: hitung percobaan lalu `throw` setelah commit, mis. transaksi hanya membungkus update, exception dilempar di luar).
- [ ] **Step 4: Jalankan tes**. Expected: PASS.

### Task 2: Pengiriman kode ke pemilik

**Files:**
- Create: `app/Services/VehicleExitCodeDelivery.php`, `app/Mail/VehicleExitCodeMail.php`, `resources/views/emails/vehicle_exit_code.blade.php`
- Test: `tests/Feature/VehicleExitCodeDeliveryTest.php`

**Interfaces:**
- Consumes: `VehicleExitPermit`, `PushNotificationService::sendToCustomer(int $customerId, string $title, string $body, array $data = []): void`, `WhatsAppService::normalizePhoneNumber(string): string`.
- Produces: `VehicleExitCodeDelivery::send(VehicleExitPermit $permit, string $code): array{channels: string[], whatsapp_url: ?string}`. `channels` berisi `push` (bila pelanggan punya `DeviceToken`), `email` (bila ada email). `whatsapp_url` (`https://wa.me/62...?text=...`) hanya bila `channels` kosong dan ada No. HP. Isi pesan: nomor surat, plat, nama pengambil, kode, masa berlaku, tautan PDF bertanda tangan (Task 3). Kode TIDAK pernah masuk log atau riwayat aktivitas.

- [ ] **Step 1: Tulis tes gagal**: `test_sends_push_and_email_when_customer_has_app_and_email`, `test_email_only`, `test_whatsapp_link_only_when_no_app_and_no_email`, `test_whatsapp_link_contains_code_and_normalized_phone`, `test_code_is_not_written_to_activity_log`.
- [ ] **Step 2: Jalankan**. Expected: FAIL.
- [ ] **Step 3: Implementasi** dengan `Mail::fake()`/`Http::fake()` di tes; kegagalan satu jalur dilaporkan lewat `report($e)` dan tidak membatalkan jalur lain.
- [ ] **Step 4: Jalankan tes**. Expected: PASS.

### Task 3: PDF surat dan tautan bertanda tangan

**Files:**
- Create: `app/Http/Controllers/VehicleExitPermitPdfController.php`, `resources/views/pdf/vehicle_exit_permit.blade.php`
- Modify: `routes/web.php` (rute `exit-permits.pdf`, `signed`)
- Test: `tests/Feature/VehicleExitPermitPdfTest.php`

**Interfaces:**
- Produces: `VehicleExitPermit::pdfUrl(): string` (`URL::temporarySignedRoute('exit-permits.pdf', expires_at, ['permit' => $number])`). PDF memuat nomor, plat, merek/model, nama pelanggan, nama dan hubungan pengambil, toko, tanggal terbit, masa berlaku, status; TIDAK memuat kode.

- [ ] **Step 1: Tes gagal**: `test_signed_url_returns_pdf`, `test_unsigned_url_is_forbidden`, `test_expired_signature_is_forbidden`, `test_pdf_does_not_contain_code`.
- [ ] **Step 2: Jalankan**. Expected: FAIL.
- [ ] **Step 3: Implementasi** (pola `Pdf::loadView`, A5/A4 portrait).
- [ ] **Step 4: Jalankan tes**. Expected: PASS.

### Task 4: API staf

**Files:**
- Create: `app/Http/Controllers/Api/Staff/VehicleExitPermitController.php`
- Modify: `routes/api.php` (grup staf, `throttle`), `app/Http/Controllers/Api/Staff/AuthController.php` (flag `can_issue_exit_permit`, `can_verify_exit_permit`), `app/Filament/Resources/UserResource.php` (menu key `VehicleExitPermitVerify` => 'Verifikasi Surat Izin Keluar' di grup `Booking`)
- Test: `tests/Feature/VehicleExitPermitApiTest.php`

**Interfaces:**
- Produces: `GET /api/staff/bookings/{id}/exit-permit` (surat aktif atau null + `can_issue`, `can_verify`, `pdf_url`); `POST .../exit-permit` (body `pickup_name`, `pickup_relation` in `owner|driver|representative`; respons `channels`, `whatsapp_url`); `POST .../exit-permit/void`; `POST .../exit-permit/verify` (body `code`; throttle `10,1`). Pesan galat dari `RuntimeException` dikembalikan 422; tanpa hak 403.

- [ ] **Step 1: Tes gagal** untuk tiap endpoint (hak, toko lain, validasi, respons, throttle) plus `test_menu_key_exists_in_user_menu_options` dan flag di `/auth/me`.
- [ ] **Step 2: Jalankan**. Expected: FAIL.
- [ ] **Step 3: Implementasi**.
- [ ] **Step 4: Jalankan tes** + `GuideAccuracyTest|ClusterAccessTest`. Expected: PASS.

### Task 5: Panel (BookingResource), riwayat, dan panduan

**Files:**
- Modify: `app/Filament/Resources/BookingResource.php` (aksi baris/detail "Surat Izin Keluar": terbitkan, tombol WhatsApp pada notifikasi hasil, batalkan, lihat status), `app/Models/VehicleExitPermit.php` (LogsActivity: tanpa `code_hash`), `app/Support/GuideCatalog.php`
- Test: `tests/Feature/VehicleExitPermitPanelTest.php`

**Interfaces:**
- Consumes: service Task 1, delivery Task 2.
- Produces: aksi `exit_permit` di Booking; hanya terlihat bila `canIssueExitPermit()` dan booking `completed`.

- [ ] **Step 1: Tes gagal** (Livewire): `test_admin_issues_permit_from_booking`, `test_whatsapp_link_shown_when_no_app_and_no_email`, `test_action_hidden_for_other_roles`, `test_action_hidden_before_completion`, `test_activity_log_has_no_code`.
- [ ] **Step 2: Jalankan**. Expected: FAIL.
- [ ] **Step 3: Implementasi** + entri panduan.
- [ ] **Step 4: Jalankan tes** + `GuideAccuracyTest|GlossaryTest` (periksa kata baku). Expected: PASS (GlossaryTest punya 1 kegagalan lama di `EditProfile.php`/`KaryawanStatsWidget.php`, bukan dari tugas ini).

### Task 6: Aplikasi staf (mobile)

**Files (`ginnva-mobile`, tidak di-commit):**
- Create: layar `app/staff/bookings/exit-permit.tsx`
- Modify: `app/staff/bookings/[id].tsx` (tombol masuk), `lib/staff-auth-context.tsx` (`can_issue_exit_permit`, `can_verify_exit_permit`)

- [ ] **Step 1: Implementasi**: penerbit mengisi nama pengambil + hubungan, melihat hasil kirim dan tombol WhatsApp bila ada; penjaga memasukkan kode 6 digit dan melihat hasil; surat PDF dibuka lewat `pdf_url`. Komponen bersama tidak diubah.
- [ ] **Step 2: Verifikasi** `npx tsc --noEmit` di `ginnva-mobile`. Expected: exit 0.

### Task 7: Verifikasi akhir

- [ ] **Step 1:** Jalankan tes terarah: `--filter="VehicleExitPermit|VehicleExitCode|GuideAccuracy|RoleManagement|ClusterAccess|DeskAdminPolicy"`. Expected: PASS.
- [ ] **Step 2:** Jalankan suite penuh sekali. Expected: hanya 1 kegagalan lama (`GlossaryTest` di dua berkas yang tidak disentuh). Catat bila ada yang lain.
- [ ] **Step 3:** Self-review seluruh perubahan terhadap Review Focus; catat temuan dan perbaiki yang Critical/Important dengan tes dulu.
- [ ] **Step 4:** Laporkan: daftar rulings, minor yang ditunda, berkas mobile yang diubah, dan langkah rilis (migrasi `2027_01_04_000001`, build mobile baru) HANYA bila diminta. Tanyakan izin commit dalam pesan tanpa perintah.
