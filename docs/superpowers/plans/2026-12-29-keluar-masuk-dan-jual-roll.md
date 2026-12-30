# Keluar/Masuk Gudang dan Jual Roll Utuh: Rencana Implementasi

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:executing-plans. Langkah memakai checkbox.

**Goal:** Staff gudang mengeluarkan dan memasukkan roll lewat aplikasi tanpa memilih toko, dan roll utuh bisa dijual lewat invoice.

**Architecture:** Gerak roll tetap lewat `InventoryItem::recordMovement()`. Penjualan roll adalah baris `invoice_items.scroll_code_id`; `App\Services\RollSaleService` mengubah status roll saat invoice terbit dan void.

**Tech Stack:** Laravel 12, Filament 3, Expo SDK 54.

**Spec:** `docs/superpowers/specs/2026-12-29-keluar-masuk-dan-jual-roll-design.md`

## Global Constraints

- Toko tujuan keluar selalu `Store::forQuotations()`; kalau null, tolak dengan pesan.
- Yang boleh: `hasPpfWfAccess()` atau akses penuh, ditambah hak `update` InventoryItemResource.
- Teks tampilan mengikuti GlossaryTest.
- Tes: `php artisan test --filter=...`; TDD. Tidak commit, push, atau rilis tanpa izin pemilik.
- Mobile: baca dokumentasi Expo v54 dulu; jangan commit.

## Review Focus

1. Dua invoice draf berisi roll yang sama diterbitkan: yang kedua ditolak.
2. Roll di draf dipakai dulu sebelum invoice terbit: penerbitan ditolak.
3. Void invoice roll yang tadinya sudah keluar: kembali berstatus keluar, bukan ke gudang.
4. Roll Terjual tidak bisa dicatat keluar/masuk, dipakai, digaransi, atau ditandai habis.
5. Edit invoice terbit (mis. catatan atau diskon) tanpa menyentuh roll tetap bisa dan roll tetap Terjual.

---

### Task 1: Keluar/masuk tanpa pilih toko (API dan panel)

**Files:** `app/Http/Controllers/Api/Staff/InventoryController.php`, `app/Filament/Resources/InventoryItemResource.php`, `app/Filament/Resources/ScrollCodeResource.php`, `tests/Feature/RollMovementTest.php` (baru), `tests/Feature/StaffInventoryApiTest.php`

**Interfaces:**
- Produces: `POST /api/staff/inventory/{code}/movement {type: in|out, note?}`; `GET /api/staff/inventory/{code}` menambah `can_move: 'out'|'in'|null`.

- [ ] Tes gagal dulu: `test_warehouse_staff_takes_a_roll_out_to_ginnva_house` (roll `allocated`, `store_id` = Ginnva House, store kiriman klien diabaikan); `test_returning_a_partly_used_roll_keeps_its_remaining_length`; `test_account_without_the_menu_or_edit_right_is_refused` (403); `test_a_used_up_roll_cannot_move` (422, `can_move` null).
- [ ] Jalankan `--filter=RollMovement`; harus gagal (403 "hanya lewat panel admin").
- [ ] Implementasi `storeMovement()` memakai `denyUnlessWrite` dan `recordMovement()`.
- [ ] Panel: aksi "Catat Keluar" tanpa pilihan toko; bulk `allocate` jadi "Keluarkan dari Gudang" tanpa form toko; tambah bulk "Masukkan ke Gudang"; sembunyikan aksi `transfer`. Tes Livewire untuk keduanya, gagal dulu.
- [ ] `--filter="RollMovement|StaffInventory|InventoryItemResource|ScrollCode|GlossaryTest"` hijau (sesuaikan tes lama yang masih mengharapkan pilihan toko).

### Task 2: Aturan jual roll

**Files:** migrasi `2027_01_11_000001_add_roll_sales.php`, `app/Services/RollSaleService.php` (baru), `app/Services/InvoiceService.php`, `app/Models/{InvoiceItem,ScrollCode,InventoryItem}.php`, `tests/Feature/RollSaleTest.php` (baru)

**Interfaces:**
- Produces: `scroll_codes.status` menambah `sold`; `scroll_codes.sold_from_status`; `invoice_items.scroll_code_id` (nullable, nullOnDelete).
- `ScrollCode::scopeSellable(Builder)`; `ScrollCode::sellProblem(): ?string`.
- `RollSaleService::sell(Invoice): void` dan `release(Invoice): void`, dipanggil di dalam transaksi; `sell` mengunci baris roll (`lockForUpdate`).

- [ ] Tes gagal dulu: draf tidak mengubah stok; `issue()` menjadikan `sold` dan barang `out` dengan mutasi; `create()` langsung `unpaid` sama; `void()` mengembalikan `unallocated` atau `allocated` sesuai asal; roll terpakai ditolak; dua invoice; invoice ber-booking dengan baris roll ditolak; edit invoice terbit yang mengubah baris roll ditolak; edit tanpa mengubah roll diterima; roll `sold` menolak pemakaian, mutasi, dan Tandai Habis.
- [ ] Implementasi migrasi (enum `change()`, `down()` mengembalikan `sold` ke `unallocated` dulu) dan layanan; sambungkan di `create`, `issue`, `update`, `void`.
- [ ] `--filter="RollSale|Invoice|ScrollCode"` hijau.

### Task 3: Panel, PDF, label

**Files:** `app/Filament/Resources/InvoiceResource.php`, `resources/views/pdf/invoice.blade.php`, label status di `ScrollCodeResource.php`, `InventoryItemResource.php`, `app/Exports/{ScrollCodeExport,SerialNumberReportExport}.php`, `app/Filament/Pages/SerialNumberReport.php`

- [ ] Tes gagal dulu: pilihan "Kode Roll" hanya roll `sellable` dan hanya tampil tanpa booking; memilihnya mengisi `film_product_id`, `name`, `unit` = "Roll", `quantity` = 1 (terkunci); PDF memuat kode roll; filter dan export menampilkan "Terjual".
- [ ] Implementasi.
- [ ] `--filter="RollSale|Invoice|ScrollCode|SerialNumber|GlossaryTest"` hijau.

### Task 4: Aplikasi staf

**Files:** `ginnva-mobile/app/staff/inventory/[code].tsx`

- [ ] Tombol "Keluarkan dari Gudang" (`can_move === 'out'`) atau "Masukkan ke Gudang" (`'in'`) dengan konfirmasi, lalu muat ulang; status `sold` berlabel "Terjual"; hapus kode pilih toko yang tidak terpakai.
- [ ] `npx tsc --noEmit` bersih.

## Penutup

- [ ] `php artisan migrate` di `ginnva_local`; tes penuh hanya saat persiapan rilis.
