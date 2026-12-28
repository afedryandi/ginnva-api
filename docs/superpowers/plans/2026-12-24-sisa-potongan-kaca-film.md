# Sisa Potongan Kaca Film Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Pemakaian roll kaca film dicatat sebagai ukuran potongan; sisanya dihitung, diberi kode, digambar, dan bisa dipotong lagi.

**Architecture:** Satu fungsi geometri murni (`WindowFilmCut`) menjadi satu-satunya sumber hitungan dan posisi gambar. Model memakainya saat menyimpan; panel (SVG di Blade) dan aplikasi (View) hanya menggambar persegi yang dikirim server.

**Tech Stack:** Laravel 12, Filament 3, PHP 8.4, MySQL; Expo SDK 54.

**Spec:** `docs/superpowers/specs/2026-12-24-sisa-potongan-kaca-film-design.md`

## Global Constraints

- Lebar roll 152 cm; ukuran potongan bilangan bulat cm; meter roll berkurang = panjang terpanjang / 100.
- Hanya `filmProduct->product_type === 'window_film'`. PPF, dan roll tanpa produk film, tetap seperti sekarang.
- Jangan commit atau push (aturan pemilik); tidak ada langkah commit di rencana ini.
- Teks tampilan: skill `ginnva-istilah`; jalankan `php artisan test --filter=GlossaryTest`.
- Blade tanpa kelas Tailwind (gaya inline/SVG). Mobile tanpa dependensi baru; baca https://docs.expo.dev/versions/v54.0.0/ dulu.
- Saklar `features.wf_cut_required` (`FEATURE_WF_CUT_REQUIRED`, default false): aplikasi lama yang hanya mengirim meter tetap diterima sampai build baru beredar. Panel selalu mewajibkan ukuran.

## Review Focus

1. Panjang dan lebar tertukar atau total lebar > 152: ditolak dengan pesan yang menyebut batasnya (Task 1).
2. Potongan lebih panjang dari sisa roll: ditolak, tidak ada sisa yang terbentuk (Task 2).
3. Pemakaian dibatalkan padahal sisanya sudah dipakai: ditolak dengan pesan, bukan error 500 (Task 2, 4).
4. Dua orang memakai sisa yang sama: yang kedua ditolak (Task 2).
5. Aplikasi lama mengirim meter saja untuk kaca film: diterima saat saklar mati, ditolak jelas saat nyala (Task 3).

---

### Task 1: Geometri potongan

**Files:** Create `app/Support/WindowFilmCut.php`; Test `tests/Unit/WindowFilmCutTest.php`

**Interfaces:**
- `WindowFilmCut::ROLL_WIDTH_CM = 152`
- `plan(array $pieces, ?int $sourceLengthCm, int $sourceWidthCm): array` — `$pieces` = `list<array{length_cm:int,width_cm:int}>`. `$sourceLengthCm` null berarti dari roll (panjang = potongan terpanjang). Hasil: `['length_cm'=>int,'width_cm'=>int,'used'=>list<rect>,'leftovers'=>list<rect>]`, rect = `['x','y','length_cm','width_cm']` (x sepanjang roll, y selebar roll). Melempar `\InvalidArgumentException`.

Aturan: potongan diurutkan panjang menurun lalu disusun dari y=0. Sisa = strip `(lebar sumber − total lebar) x panjang sumber`, ditambah satu sisa `(panjang sumber − p) x total lebar kelompok` untuk tiap kelompok panjang p yang sama.

- [ ] **Step 1: Tes gagal** — kasus (dari roll kecuali disebut), `leftovers` dibandingkan sebagai `[length_cm,width_cm]`:
  - `[150x50]` → length 150, `[[150,102]]`
  - `[150x50,150x50]` → `[[150,52]]`
  - `[150x50,100x50]` → `[[150,52],[50,50]]`
  - `[150x50,100x50,100x50]` → `[[150,2],[50,100]]`
  - `[150x152]` → `[]`
  - dari sisa 200x102, `[150x50]` → `[[200,52],[50,50]]`
  - ditolak: `[]`; ukuran 0; `[150x100,150x53]` (pesan memuat "152"); dari sisa 100x50, `[120x40]`.
- [ ] **Step 2:** `php artisan test --filter=WindowFilmCutTest` — Expected: FAIL (class not found).
- [ ] **Step 3:** Implementasikan `plan()`.
- [ ] **Step 4:** Jalankan lagi — Expected: PASS.

### Task 2: Data dan model

**Files:** Create migrasi `2027_01_10_000001_add_cut_sizes_to_scroll_code_offcuts.php`; Modify `app/Models/ScrollCode.php`, `app/Models/ScrollCodeOffcut.php`, `app/Models/ScrollCodeUsage.php`, `app/Services/MaterialMemoStockService.php`; Test `tests/Feature/WindowFilmCutRecordTest.php`

**Interfaces:**
- Kolom offcut (nullable): `length_cm`, `width_cm`, `piece_no` (unsigned), `scroll_code_usage_id` (FK, nullOnDelete), `parent_offcut_id` (FK self, nullOnDelete), `cut_layout` (json). Kolom usage: `cut_layout` (json, nullable). `cut_layout` = hasil `plan()`, tiap rect sisa ditambah `offcut_id` dan `code`.
- `ScrollCode::isWindowFilm(): bool`
- `recordUsage(...)` (parameter tetap) kini mengembalikan `ScrollCodeUsage`.
- `ScrollCode::recordCut(array $pieces, ?int $userId, ?string $note=null, ?int $bookingId=null, ?int $spkId=null, ?string $spkNumber=null, ?int $failureRequestId=null): ScrollCodeUsage`
- `ScrollCode::storeOffcuts(..., ?int $originMemoId=null, ?int $lengthCm=null, ?int $widthCm=null)`
- `ScrollCodeOffcut::cut(array $pieces, ?int $spkId, ?string $spkNumber, string $carPart, int $userId): \Illuminate\Support\Collection` (sisa baru)
- `ScrollCodeOffcut::reverseUse(): void`; `hasSize(): bool`; `code(): string` (`"{kode roll} #{piece_no ?? id}"`); `label()` memakai `code()` plus ukuran.

`piece_no` = nomor berikutnya per roll, dihitung di dalam kunci baris roll; lewati nomor yang sama dengan `id` sisa lama tanpa ukuran di roll itu.

- [ ] **Step 1: Tes gagal** (roll 30 m, `store_id` toko A, produk `window_film`):
  - `recordCut([150x50])` → sisa meter 28.50; 1 offcut 150x102 `piece_no` 1, `code()` `WF-001 #1`, terikat ke usage; `cut_layout` memuat `offcut_id`.
  - potongan 3100 cm → exception, meter tetap, 0 offcut.
  - `cut([100x50])` pada sisa itu → induk `used` dengan `car_part`, anak `[150,52]`,`[50,50]`, `parent_offcut_id` benar, meter roll tidak berubah.
  - `cut()` kedua pada induk yang sama → exception.
  - `reverseUsage` setelah salah satu sisa terpakai → `InvalidArgumentException` berpesan "sisa", tidak ada yang berubah.
  - `reverseUsage` saat semua sisa masih tersimpan → meter 30.00, offcut hasil usage terhapus.
  - `reverseUse()` pada induk → induk `stored`, anak terhapus; ditolak bila ada anak terpakai.
  - `addOffcut` memo untuk offcut berukuran → exception.
- [ ] **Step 2:** `php artisan test --filter=WindowFilmCutRecordTest` — Expected: FAIL.
- [ ] **Step 3:** Implementasikan. `recordCut` = satu transaksi: `plan()` → `recordUsage(length_cm/100, ...)` → buat offcut → simpan `cut_layout`. `deleteBlockers` tidak berubah.
- [ ] **Step 4:** `php artisan test --filter="WindowFilmCutRecordTest|ScrollCodeOffcutTest|InstallFailureTest"` — Expected: PASS.

### Task 3: API aplikasi staff

**Files:** Modify `app/Http/Controllers/Api/Staff/InventoryController.php`, `routes/api.php`, `config/features.php`; Test `tests/Feature/WindowFilmCutApiTest.php`

**Interfaces (dipakai Task 5):**
- `POST /api/staff/inventory/{code}/record-usage`: `pieces:[{length_cm,width_cm}]` (maks 10) menggantikan `meters` untuk kaca film; `offcut_count` diabaikan bila `pieces` ada.
- `POST /api/staff/inventory/{code}/cut-preview` `{pieces, offcut_id?}` → `{data: layout}`; tidak menulis apa pun.
- `GET .../offcuts` → tiap baris `{id, code, length_cm, width_cm, location, notes, created_at, layout}`; `layout` = gambar asal sisa itu (dari usage atau induk), null untuk sisa lama.
- `POST .../offcuts/{id}/use`: tambah `pieces`, wajib bila sisa berukuran.
- `POST .../offcuts/{id}/discard` `{reason}`: hanya sisa berukuran, izin tulis inventaris di toko itu.

- [ ] **Step 1: Tes gagal** — kirim potongan → 200, meter 28.50, offcut terbentuk; preview → layout tanpa baris baru; lebar 200 → 422 berpesan "152"; kaca film kirim `meters` saja: saklar mati 200, nyala 422 "Isi ukuran potongan."; PPF kirim `meters` → tidak berubah; pakai sisa berukuran tanpa `pieces` → 422; buang → status `discarded`; toko lain → 403.
- [ ] **Step 2:** `php artisan test --filter=WindowFilmCutApiTest` — Expected: FAIL.
- [ ] **Step 3:** Implementasikan memakai pemeriksaan izin dan SPK yang sudah ada di controller.
- [ ] **Step 4:** `php artisan test --filter="WindowFilmCutApiTest|StaffInventoryApiTest"` — Expected: PASS.

### Task 4: Panel admin dan gambar

**Files:** Create `resources/views/filament/window-film-cut.blade.php`; Modify `app/Filament/Resources/InventoryItemResource.php` (aksi `record_scroll_code_usage`), `ScrollCodeResource/RelationManagers/OffcutsRelationManager.php`, `ScrollCodeResource/RelationManagers/UsagesRelationManager.php`, `InventoryItemResource/RelationManagers/ScrollCodeUsagesRelationManager.php`; Test `tests/Feature/WindowFilmCutPanelTest.php`

**Interfaces:** view menerima `['layout' => ?array]`; SVG `viewBox` dalam cm, x = panjang, y = lebar (dari bawah); terpakai abu-abu, sisa hijau berlabel kode dan ukuran.

- [ ] **Step 1: Tes gagal** — aksi Catat Pemakaian dengan `pieces` untuk kaca film menyimpan offcut; untuk PPF tetap `meters`; Simpan Potongan Sisa pada roll kaca film wajib `length_cm`/`width_cm`; Pakai Potongan dengan `pieces` membuat anak; aksi Batalkan setelah sisa terpakai menampilkan notifikasi (tanpa exception); view dengan layout 150x50 memuat "150 x 102".
- [ ] **Step 2:** `php artisan test --filter=WindowFilmCutPanelTest` — Expected: FAIL.
- [ ] **Step 3:** Implementasikan: Repeater `pieces` ("Panjang (arah gulungan)", "Lebar (maks 152)") dengan Placeholder pratinjau `live`; aksi "Lihat Gambar" di riwayat dan daftar sisa; aksi "Batalkan Pemakaian" sisa (akses penuh); Buang untuk sisa berukuran juga bagi `canManage`.
- [ ] **Step 4:** `php artisan test --filter="WindowFilmCutPanelTest|InventoryItemResourceTest|GlossaryTest"` — Expected: PASS.

### Task 5: Aplikasi staff

**Files:** Create `ginnva-mobile/components/staff/CutDiagram.tsx`; Modify `ginnva-mobile/app/staff/inventory/[code].tsx`

**Interfaces:** `CutDiagram({ layout }: { layout: CutLayout })`, tipe `CutLayout` mengikuti Task 2; digambar dengan `View` absolut, tanpa dependensi.

- [ ] **Step 1:** Komponen `CutDiagram`.
- [ ] **Step 2:** Form pemakaian: bila `film_product.product_type === 'window_film'`, ganti isian meter dan jumlah potongan dengan daftar potongan (tambah/hapus) dan pratinjau dari `cut-preview`.
- [ ] **Step 3:** Daftar sisa: kode, ukuran, gambar saat diketuk, Pakai (isian potongan sama), Buang.
- [ ] **Step 4:** Di `ginnva-mobile`: `timeout 115 npx tsc --noEmit` — Expected: tanpa output.

## Rilis

Migrasi ikut `migrate --force`. `FEATURE_WF_CUT_REQUIRED=true` dinyalakan setelah build aplikasi baru beredar.
