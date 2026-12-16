# Rancangan: Kategori Booking (Penjualan, Giveaway, Tester)

Status: DRAF, menunggu persetujuan pemilik. Belum ada yang dibangun. Tanggal: 2026-12-14.

## Maksud
Pemilik ingin instalasi dan pengambilan bahan dilacak dalam tiga kategori: **Penjualan**, **Giveaway**, **Tester** (belajar / coba-coba). Tujuannya agar biaya bahan yang keluar untuk Giveaway dan Tester terlihat jelas dan tidak mengotori angka penjualan, komisi, dan poin.

## Tujuan
- Tiap booking punya satu kategori; booking lama otomatis **Penjualan**.
- Giveaway dan Tester tetap lewat alur biasa (booking, SPK, memo, pemakaian roll, invoice) sehingga stok dan jejak bahan tetap tercatat.
- Satu laporan "Pemakaian bahan non-penjualan": per kategori, per toko, per bulan, dengan nilai bahan.

## Bukan tujuan
- Tidak mengubah alur Penjualan yang sudah berjalan.
- Tidak membuat kategori selain tiga itu (kategori baru = pekerjaan terpisah).
- Tidak menyentuh modul Keuangan (dimatikan, keuangan pakai Accurate 5).

## Anti-tujuan (dianggap gagal walau secara teknis jalan)
- Giveaway/Tester ikut terhitung di laporan penjualan, komisi installer, poin loyalty, promo, atau referral.
- Booking lama berubah angka laporannya.

## Keputusan pemilik (2026-12-14)
1. Rancangan awal disetujui ("cocok").
2. **Invoice tetap terbit** untuk Giveaway dan Tester, dengan **label Free**.
3. Yang boleh memilih Giveaway/Tester: **store manager, spv finance, admin**, plus akses penuh (super_admin, direksi).

## Temuan kode (dasar rancangan)
- `bookings` belum punya kolom kategori; yang ada hanya `source` (walk_in/whatsapp).
- Pengambilan bahan sudah tersambung ke booking/SPK: `scroll_code_usages` (booking_id, spk_id) dan `material_memos` (booking_id, spk_id). Kategori cukup disimpan di booking; bahan ikut terlacak lewat sambungan itu.
- Laporan penjualan, komisi teknisi, poin (`ReferralPointService`, `MaintenanceVisitPointService`), dan invoice (`InvoiceSaleSync`) bertumpu pada `transaction_amount` / `sale_date` booking selesai, dipicu `BookingObserver`.
- Peran yang ada di database: super_admin, direksi, admin, spv_finance, store_manager, sales, installer, installer_leader, staff, dll. `isFullAccess()` = super_admin + direksi.
- Nilai bahan tersedia: roll = `purchase_cost` / `total_length_meters` (`ScrollCode::costPerMeter()`); bahan baku = `unit_cost` batch.

## Pendekatan yang dipertimbangkan
1. **Kolom kategori di `bookings` + penyaringan di titik laporan (dipilih).** Perubahan kecil, booking lama otomatis Penjualan, bahan terlacak lewat sambungan yang sudah ada. Risiko: tiap laporan harus diingat disaring (diatasi dengan satu scope bersama, lihat Rancangan).
2. **Tabel/booking terpisah untuk Giveaway & Tester.** Bersih secara angka, tapi menggandakan alur booking-SPK-memo-invoice dan stok. Ditolak: terlalu besar dan rawan beda perilaku.
3. **Tandai lewat harga Rp 0 saja, tanpa kolom.** Tidak bisa membedakan Giveaway dari Tester, dan booking diskon 100% lain ikut tercampur. Ditolak.

## Rancangan
**Data.** `bookings.booking_category` string(20), bawaan `penjualan`, nilai: `penjualan | giveaway | tester`, indeks bersama `store_id`. Migrasi additif, `down` menghapus kolom.

**Siapa yang boleh.** Memilih/mengubah ke Giveaway atau Tester: store manager, spv finance, admin, super_admin, direksi. Peran lain selalu Penjualan (tidak melihat pilihannya). Pengecekan di server, bukan hanya di tampilan.

**Tempat memilih.** Form Buat Booking di aplikasi staf dan di panel (BookingResource). Tampil sebagai kategori yang jelas di daftar dan detail booking.

**Invoice.** Tetap terbit lewat alur yang ada, bertanda **Free** (label di PDF/layar). Total dibuat Rp 0 sehingga `transaction_amount` Rp 0 dan tidak ada tagihan/pembayaran. *(Pilihan saya, lihat bawah.)*

**Dikecualikan dari** (otomatis, untuk kategori bukan Penjualan): laporan penjualan (ringkasan, per periode, per outlet, dashboard), komisi teknisi, poin loyalty/maintenance, promo, referral. Cara: satu scope `Booking::penjualan()` dipakai bersama oleh semua laporan itu, plus penjagaan di service poin/promo/referral agar tidak memberi poin kalau kategori bukan Penjualan.

**Tetap berlaku untuk semua kategori:** kapasitas harian toko, SPK, memo barang, pemakaian roll, potong stok, jejak aktivitas.

**Laporan baru "Pemakaian bahan non-penjualan".** Filter kategori (Giveaway/Tester), toko, bulan. Isi: jumlah booking, bahan yang keluar (roll: meter x biaya per meter; bahan baku: jumlah x biaya batch), total nilai. Baca dari `scroll_code_usages` dan pemakaian memo yang tersambung ke booking kategori itu.

**Aplikasi mobile.** Pilihan kategori di Buat Booking (hanya peran yang boleh) dan label kategori di daftar/detail booking. Butuh build baru; API tidak merusak aplikasi lama (booking lama = Penjualan).

## Pilihan saya (tandai kalau salah)
- Total invoice Free = Rp 0 (bukan harga normal dengan potongan 100%). Lebih sederhana dan aman untuk laporan.
- Kategori bisa diubah oleh peran yang sama **sampai booking selesai**; setelah selesai hanya akses penuh.
- Giveaway/Tester tetap memakai kapasitas harian toko.
- Nilai bahan memakai harga beli, bukan harga jual.
- Komisi installer untuk Giveaway/Tester: tidak ada (sesuai rancangan awal).

## Garansi (diklarifikasi pemilik)
Garansi dibuat **manual** dari layar Garansi (`WarrantyController`), terpisah dari booking; tabel `warranties` tidak punya `booking_id` dan booking selesai tidak membuat garansi otomatis. Jadi kategori booking **tidak mengatur garansi**. Booking kunjungan maintenance (yang memakai `warranty_id`) tetap Penjualan secara bawaan; poin maintenance diblokir untuk kategori bukan Penjualan.

## Menunggu jawaban pemilik
Tidak ada. Rancangan siap disetujui.

## Rencana uji (setelah disetujui)
Booking lama tetap Penjualan; peran tak berwenang tidak bisa memilih (ditolak server); Giveaway/Tester tidak masuk laporan penjualan/komisi/poin; invoice Free Rp 0; laporan baru benar menjumlahkan nilai bahan; suite terarah untuk booking, invoice, dan laporan.
