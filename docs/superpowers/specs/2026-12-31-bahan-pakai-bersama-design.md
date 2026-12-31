# Bahan Pakai Bersama: hitungan kemasan dan pengingat kemasan terbuka

Tanggal: 2026-12-31. Status: disetujui dan dibangun.

## Masalah

1. Staff selalu mengambil kemasan baru. Saat barang dipilih di memo, tidak ada keterangan bahwa masih ada kemasan terbuka. Cara menambah booking ke kemasan lama hanya ada di memo pertama di aplikasi, dan tertutup kalau booking memo itu sudah Selesai.
2. Sistem menganggap 1 satuan stok = 1 kemasan. Lima barang yang bertanda pakai bersama bersatuan ml atau gram, jadi penerimaan 7500 ml akan membuat 7500 label kemasan, dan mengambil 400 ml dibaca 400 kemasan.

## Tujuan

- Satuan, stok, dan riwayat yang sudah ada tidak diubah.
- Mobil berikutnya yang memakai kemasan yang sama tercatat tanpa mengurangi stok.

## Pendekatan

1. **Hitung kemasan dari isi per kemasan (dipakai).** Isi per kemasan = isian **Kelipatan Pengambilan** yang sudah ada di Bahan Baku. Tidak perlu migrasi.
2. Ganti satuan lima barang ke tabung/pcs. Harus mengonversi stok, batch, dan riwayat lewat perintah server. Tidak dipakai.

## Perbaikan 1: hitungan kemasan

- Jumlah kemasan = jumlah dalam satuan dasar ÷ isi per kemasan, dibulatkan ke bawah. Berlaku untuk penerimaan stok, penyamaan dengan stok, penyerahan memo, dan pengembalian.
- Toggle **Bahan Pakai Bersama** mewajibkan Kelipatan Pengambilan untuk satuan takaran (ml, gram, dst). Satuan hitungan (pcs, tabung) tanpa kelipatan tetap 1 per kemasan.
- Barang bertanda pakai bersama yang belum punya isi per kemasan: tidak dibuatkan label (bukan menebak 1), dan diberi peringatan di halaman barangnya.
- Stok yang tidak genap (mis. 600 ml untuk tabung 400 ml) menghasilkan 1 label, dan sisanya ditampilkan sebagai "tidak genap, koreksi lewat opname".
- Biaya siklus tetap jumlah × harga per satuan dasar, tidak berubah.

## Perbaikan 2: kemasan yang sudah dipakai (revisi, disetujui 2026-12-31)

Menggantikan rancangan pertama (tombol "Pakai yang terbuka" tanpa baris memo).

**Saat memilih barang di memo** (aplikasi staff dan panel), kalau toko memo masih punya siklus terbuka untuk barang itu, ada pilihan:
- **Barang baru** (bawaan): stok berkurang seperti biasa. Kemasan lama tetap terbuka.
- **Yang sudah dipakai:** baris tetap masuk memo (`use_opened`), stok tidak berkurang, booking memo ikut menanggung biaya kemasan itu.

**Catat Pengembalian** memakai kondisi kemasan:
Hanya dua pilihan (pemilik menghapus "Belum dipakai": salah ambil cukup hapus barisnya).

- **Masih ada isinya:** stok tetap, label menjadi Dibuka, siklus tetap terbuka.
- **Sudah habis:** stok tetap, label Habis, siklus ditutup.
- Baris berisi beberapa kemasan: jumlah yang kembali bisa diisi, sisanya habis.

**Kemasan dianggap habis** hanya lewat Tandai Habis (siklus atau scan label) atau pengembalian "Sudah habis". Mengambil barang baru tidak lagi menutup siklus lama.

**Stok** hanya menghitung kemasan yang belum keluar. Kemasan bekas pakai memo ditandai `outside_stock` dan tidak dihitung saat penyamaan stok maupun opname.

**Aplikasi versi lama** tidak mengirim kondisi: ada jumlah kembali dianggap "sudah dipakai", nol dianggap "habis".

## Data dan API

- Migrasi `2027_01_15_000001`: `material_memo_items` (`use_opened`, `return_condition`, `shared_cycle_id`), `material_memo_request_lines.use_opened`, `raw_material_packs.outside_stock`.
- `GET /api/staff/shared-materials/{id}/open-pack` (booking_id, spk_id, atau store_id): ada tidaknya kemasan terbuka.
- Isian memo menerima `use_opened`; pengembalian menerima `condition` (used, spent).

## Sesudah rilis (dikerjakan pemilik)

1. Isi Kelipatan Pengambilan tiap barang pakai bersama (mis. 400 untuk SX 90 Plus, 200 untuk clay) dan Nama Kemasan.
2. Matikan tanda pakai bersama pada barang yang cairannya dituang per mobil.
3. Stok opname kelima barang (hitung yang masih segel saja), lalu cetak label.

Sebelum rilis: jangan catat stok masuk atau opname untuk kelima barang itu.

## Yang harus diperiksa saat dibangun

- Label yang terlanjur dibuat dengan hitungan lama di production (cek tab Kemasan).
- Kelipatan yang sudah terisi untuk kemasan kecil (botol bahan campur) tidak terpengaruh, karena bukan pakai bersama.
