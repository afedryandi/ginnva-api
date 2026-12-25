# Bahan Non Stok Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Barang non stok bisa diambil lewat memo dan tercatat jumlahnya, tanpa stok yang dipantau.

**Architecture:** Kolom `is_non_stock` di `raw_materials`, dan salinannya di `material_memo_items` saat barang diambil (supaya baris lama tetap benar kalau saklar diubah). `RawMaterial::recordMovement()` dan `adjustStock()` menolak bahan non stok, sehingga jalur yang terlewat gagal dengan jelas, bukan diam-diam membuat stok.

**Tech Stack:** Laravel 12, Filament 3, PHPUnit (MySQL `ginnva_testing`), Expo SDK 54.

**Spec:** `docs/superpowers/specs/2026-12-22-bahan-non-stok-design.md`

## Global Constraints

- Teks tampilan: label saklar "Non Stok"; tidak memakai "Anda", "bila", "jika"; "staff", bukan "staf" (`GlossaryTest`).
- Jangan `git commit` atau `git push` tanpa izin pemilik (kedua repo). Tanpa langkah commit di rencana ini.
- Jangan ikutkan `.claude/`, `.mcp.json`, `boost.json`, `docs/RINGKASAN_SISTEM_GINNVA.docx`.
- `ginnva-mobile`: baca `AGENTS.md` dan dokumentasi Expo berversi sebelum menulis kode.
- Satu kali tes butuh sekitar 4-5 menit (migrasi): jalankan di latar belakang, satu per satu.
- Migrasi baru: `database/migrations/2027_01_08_000001_add_is_non_stock.php`.

## Review Focus

1. Memo campuran (bahan stok + non stok): stok bahan stok tetap terpotong benar, dan memo selesai begitu bahan stok dikembalikan.
2. Saklar diubah sesudah ada baris memo: baris lama tidak boleh memunculkan stok.
3. Aplikasi lama menekan "Kembalikan" pada baris non stok: ditolak dengan pesan yang bisa dibaca.
4. Bahan non stok yang punya harga atau ambang stok: tidak masuk HPP, nilai stok, atau peringatan.
5. Pengajuan memo lewat persetujuan lalu Serahkan: bahan non stok berstok 0 tidak boleh ditolak "Stok tidak cukup".

---

### Task 1: Kolom, model, dan saklar di panel

**Files:**
- Create: migrasi di atas; `tests/Feature/NonStockMaterialTest.php`
- Modify: `app/Models/RawMaterial.php`, `app/Models/MaterialMemoItem.php`, `app/Filament/Resources/RawMaterialResource.php` (form dekat `is_shared_pack` baris ~243, kolom tabel stok, aksi Catat Stok), `.../RelationManagers/MovementsRelationManager.php`

**Interfaces (Produces):**
- Kolom boolean `is_non_stock` default false di `raw_materials` dan `material_memo_items`.
- `RawMaterial::scopeStocked($query)`: `raw_materials.is_non_stock = false`.
- `RawMaterial::recordMovement()` / `adjustStock()` melempar `InvalidArgumentException("{nama} adalah bahan Non Stok, stoknya tidak dicatat.")`.
- `RawMaterial::isLowStock()`, `isDeadStock()` false untuk non stok.
- Menyimpan `is_non_stock=true` pada bahan yang punya movement, stok selain 0, atau `is_shared_pack` melempar `InvalidArgumentException` (hook `saving`); form menonaktifkan saklar pada keadaan yang sama.

- [ ] **Step 1: Tes gagal** di `NonStockMaterialTest`:
  - `test_movement_and_opname_are_refused`: `recordMovement('in', 5, …)` dan `adjustStock(5, …)` melempar; `current_stock` tetap 0; `movements()->count()` 0.
  - `test_flag_cannot_be_enabled_with_history_or_shared_pack`: dua kasus melempar.
  - `test_never_low_stock`: `reorder_point=10` → `isLowStock()` false.
- [ ] **Step 2:** `php artisan test --filter=NonStockMaterialTest` → FAIL (kolom belum ada).
- [ ] **Step 3:** Implementasi sesuai Interfaces. Panel: Toggle `is_non_stock`, helper "Hanya dicatat jumlah pengambilannya lewat memo. Stok tidak dipantau."; kolom stok menampilkan "Non Stok"; Catat Stok disembunyikan. Tambahkan `is_non_stock` ke `logOnly`.
- [ ] **Step 4:** Jalankan ulang → PASS.

### Task 2: Alur memo dan biaya

**Files:**
- Modify: `app/Services/MaterialMemoStockService.php`, `app/Models/MaterialMemo.php` (`scopeHasUnreturned`), `app/Filament/Resources/MaterialMemoResource.php` (`unreturned_count`, filter `unreturned`), `.../MaterialMemoResource/RelationManagers/ItemsRelationManager.php`, `app/Http/Controllers/Api/Staff/MaterialMemoController.php` (baris ~314 dan `show`), `app/Services/BookingCogsService.php`, `app/Services/MonthlyJobReportService.php`, `app/Exports/MaterialMemoItemExport.php`
- Test: `tests/Feature/NonStockMaterialTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `addMaterial()` menyimpan `is_non_stock` pada item dan tidak memanggil `recordMovement`/`takeForMemo`; `returnMaterial()` dan `correctReturn()` melempar "Barang Non Stok tidak perlu dikembalikan."; `updateMaterialQty()` hanya mengubah `qty_taken`; `reverseMaterialItem()` tidak membuat movement. Payload item di API memuat `is_non_stock` (bool).

- [ ] **Step 1: Tes gagal:**
  - `test_memo_takes_non_stock_without_stock`: stok 0, ambil 2 → item `qty_taken=2`, `is_non_stock=true`, movement 0.
  - `test_mixed_memo_is_done_after_stock_item_returned`: `MaterialMemo::hasUnreturned()->count()` 1 → 0.
  - `test_return_refused_and_edit_delete_keep_stock_zero`.
  - `test_old_line_stays_non_stock_after_flag_off`: saklar dimatikan, hapus baris → stok tetap 0.
  - `test_request_handover_accepts_non_stock`: lewat `MaterialMemoRequestService` sampai `addItem`, tanpa exception.
  - `test_not_counted_in_job_cost`: `unit_cost=1000` → HPP memo 0.
- [ ] **Step 2:** Jalankan → FAIL.
- [ ] **Step 3:** Implementasi. Semua hitungan "belum dikembalikan" menambah `where('is_non_stock', false)`. Aksi kembalikan dan koreksi pengembalian disembunyikan. Export menulis "Non Stok" di kolom dikembalikan.
- [ ] **Step 4:** Jalankan → PASS.

### Task 3: Keluarkan dari layar dan laporan stok

**Files:**
- Modify (tambahkan `->stocked()`): `NotifyExpiringMaterials.php`; widget `InventoryStatsOverview`, `InventoryValueOverview`, `MaterialsNeedingAttentionWidget`; halaman `PersediaanRingkasanReport`, `StockTurnoverReport`; `StockCardService`; `LedgerReconciliationService`; `StockOpnameResource` (~576), `StockOpnameService` (~117), `StockOpnameSheetExport`; `PurchaseRequestResource` dan `ListPurchaseRequests`; pilihan bahan di `StockWriteOffResource`; hitungan `low`/`expiry` di `RawMaterialController` dan `StockOverviewController`
- Test: `tests/Feature/NonStockMaterialTest.php`

**Interfaces:** Consumes: `RawMaterial::scopeStocked()`.

- [ ] **Step 1: Tes gagal** `test_absent_from_stock_surfaces`: dengan `reorder_point=10`, tidak masuk hitungan `low` API, lembar opname (`StockOpnameSheetExport`), dan baris `StockCardService`; tetap muncul di `GET` daftar bahan.
- [ ] **Step 2:** Jalankan → FAIL.
- [ ] **Step 3:** Implementasi, lalu periksa ulang dengan `grep -rn "RawMaterial::" app` bahwa setiap query daftar sudah diputuskan.
- [ ] **Step 4:** Jalankan `NonStockMaterialTest` → PASS.

### Task 4: API daftar bahan dan aplikasi staff

**Files:**
- Modify (api): `app/Http/Controllers/Api/Staff/RawMaterialController.php` (`is_non_stock` di `select` dan `setVisible`)
- Modify (mobile): `components/staff/MemoLinesEditor.tsx`, `components/staff/MemoDetailScreen.tsx`, `app/staff/materials/index.tsx`, `app/staff/materials/[id].tsx`

**Interfaces:** Consumes: `is_non_stock` pada bahan dan item memo.

- [ ] **Step 1: Tes API** `test_list_and_memo_payload_expose_flag` → FAIL, lalu tambahkan field → PASS.
- [ ] **Step 2:** Mobile: tulisan stok diganti "Non Stok"; batas "tidak boleh melebihi stok" dilewati; baris non stok tidak dihitung "masih digunakan" dan tanpa tombol Kembalikan; detail bahan tanpa Catat Stok dan opname.
- [ ] **Step 3:** `npx tsc --noEmit` → tanpa error. Uji tampilan di perangkat belum bisa dari laptop: laporkan apa adanya.

### Task 5: Panduan, data awal, dan pemeriksaan akhir

**Files:**
- Modify: `app/Support/GuideCatalog.php` (bagian memo dan Bahan Baku)
- Create: `app/Console/Commands/AddNonStockMaterials.php`

**Interfaces:** Produces: `php artisan bahan:tambah-non-stok` (pratinjau) dan `--apply`; 18 barang dan satuan sesuai spec, kategori "Non Stok"; nama yang sudah ada (tanpa beda huruf besar) dilewati dan dilaporkan.

- [ ] **Step 1: Tes gagal** `test_seed_command_is_idempotent`: tanpa `--apply` 0 baris baru; `--apply` dua kali → tepat 18 baris non stok.
- [ ] **Step 2:** Jalankan → FAIL. **Step 3:** Implementasi dan teks panduan. **Step 4:** PASS.
- [ ] **Step 5:** `php artisan test --filter="NonStock|Memo|RawMaterial|Opname|Glossary|Guide"` → tanpa gagal. Suite penuh hanya saat persiapan rilis.

## Urutan rilis

Migrasi dan API dulu, lalu `bahan:tambah-non-stok`, lalu build aplikasi. Sebelum build baru terpasang, barang non stok sebaiknya diambil lewat panel.
