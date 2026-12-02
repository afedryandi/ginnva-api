# Sinkronisasi invoice ke penjualan booking (Fase 3, sisa)

Tanggal: 2026-11-29. Status: **disetujui pemilik 29 Nov dan DIBANGUN (belum dirilis)**. Enam panggilan di bagian 7 disetujui. Saklar `FEATURE_INVOICE_SALE_SYNC` DIHAPUS 2026-12-01: sinkronisasi selalu aktif (jalur Catat Penjualan lama sudah dibuang).
Dasar: `docs/RANCANGAN_ULANG_ALUR_BOOKING_SPK_MEMO.md` (Fase 3a sudah dibangun) dan `docs/RANCANGAN_BOOKING_INVOICE_DP.md`.

## 1. Maksud dan alasan

Nilai penjualan sebuah booking harus berasal dari **invoice** (dikelola di panel admin oleh spv finance dan akses penuh), bukan dari aksi terpisah "Catat Penjualan". Harga dihitung di Accurate 5 oleh staf lain dan diisi manual di invoice; **voucher dihitung di invoice di sistem kita**. Booking dianggap terjual saat **selesai**.

Alasan pemilik: Catat Penjualan terasa aneh dan memisahkan data yang seharusnya satu; invoice sudah menjadi dokumen tagihan, jadi nilai penjualan, uang diterima, voucher, dan poin referral cukup mengikutinya.

## 2. Tujuan, bukan-tujuan, anti-tujuan

Tujuan
- Satu sumber nilai penjualan: invoice. Laporan penjualan, komisi, dan ekspor yang sudah ada tetap benar tanpa diubah.
- Voucher dan poin referral (kode referral partner dan bonus ajak teman) tetap berfungsi, dipicu dari invoice.
- Booking baru memakai alur ini; data lama dibiarkan.

Bukan-tujuan
- Promo Total Pembelian dipindahkan (jarang dipakai; ditunda, kolom dan data tetap).
- Menghapus Catat Penjualan dan DP lama (langkah terpisah sesudah ini).
- Syarat Selesai "invoice terbit" (Fase 4) dan laporan bulanan (Fase 5).
- Mengubah 53 berkas yang membaca `transaction_amount`.

Anti-tujuan (gagal walau tes lolos)
- Voucher habis terpakai oleh invoice yang masih bisa berubah atau dibatalkan.
- Booking yang belum selesai terhitung sebagai penjualan di laporan.
- Uang yang sama tercatat dua kali (pembayaran invoice dan pembayaran pelunasan lama).
- Angka laporan berubah untuk booking lama.

## 3. Batasan

- Kolom penjualan di `bookings` dibaca 53 berkas (`transaction_amount`) dan 33 berkas (`sale_date`); bentuk dan artinya tidak boleh berubah.
- `BookingPostingService::sync` adalah satu-satunya pintu yang menurunkan `sale_date`, DPP/PPN, dan jurnal (bila `FEATURE_FINANCE` menyala) dari `transaction_amount`; dipakai ulang, tidak ditiru.
- Modul Keuangan mati (Accurate 5), jadi tidak ada jurnal yang harus benar di jalur ini, tapi jalurnya tetap dipanggil.
- Aplikasi lama masih memanggil Catat Penjualan; sampai build baru beredar kedua jalur harus berdampingan tanpa saling menimpa.
- Aturan proyek: kunci baris di dalam transaksi (`lockForUpdate`) dan validasi dari data terkunci.

## 4. Pendekatan yang dipertimbangkan

- **A. Salin saat booking selesai (dipilih pemilik, 29 Nov).** Nilai invoice disalin ke kolom penjualan booking saat selesai; salin ulang bila invoice berubah sesudahnya. Laporan tidak disentuh.
- B. Salin setiap invoice berubah. Ditolak: booking belum selesai bisa terhitung terjual dan voucher terpakai oleh invoice yang akhirnya batal.
- C. Laporan membaca invoice langsung. Ditolak: 53 berkas berubah, risiko besar, tidak terlihat bagi pengguna.

## 5. Rancangan (pendekatan A)

### 5.1 Data
- `invoices`: tambah `voucher_claim_id` (nullable), `voucher_discount` (decimal, default 0), `referral_code` (nullable), `vehicle_size` (nullable).
- `invoice_items`: tambah `service_type` (nullable; kunci `BookingSaleLine::SERVICE_TYPES`: ppf, kaca_film, detailing, premium_wash).
- `invoices.total` menjadi `subtotal - diskon transaksi - voucher_discount + ongkir + biaya lain` (disesuaikan di `InvoiceService::recalculateTotals`).
- `bookings`: tambah `sale_invoice_id` (nullable): invoice yang menjadi sumber nilai penjualan. Penanda ini membedakan booking yang nilainya dari invoice dari booking yang nilainya dari Catat Penjualan lama.
- Saklar baru `FEATURE_INVOICE_SALE_SYNC` (mati bawaan).

### 5.2 Form invoice di panel
- Kolom **Voucher**: pilihan klaim voucher aktif milik pelanggan booking itu. Potongan dibaca dari klaim dan menjadi `voucher_discount`; invoice tidak menyimpan angka yang diketik bebas.
- Kolom **Kode Referral**: dicek ada dan partnernya aktif saat disimpan (peringatan, tidak menahan simpan).
- Kolom **Ukuran Kendaraan** dan **Jenis Layanan** per baris.
- Menerbitkan invoice sebuah booking yang punya lebih dari satu jenis layanan butuh setiap baris punya jenis layanan.

### 5.3 Sinkronisasi (`InvoiceSaleSync`)
Dijalankan saat booking menjadi `completed` (lewat `BookingObserver`) dan, untuk booking yang sudah selesai, saat invoice-nya berubah (item, voucher, pembayaran) atau baru diterbitkan. Syarat: saklar menyala, ada invoice aktif (bukan void, bukan draf), dan booking belum punya nilai dari Catat Penjualan lama (`sale_invoice_id` kosong dan `transaction_amount` kosong, atau `sale_invoice_id` sama dengan invoice ini).

Di dalam satu transaksi, dengan booking dan invoice terkunci:
1. `transaction_amount` = Total Tagihan; `amount_received` = jumlah pembayaran; `payment_method` = metode dengan nominal terbesar; `referral_code`, `voucher_claim_id`, `voucher_discount`, `vehicle_size` dari invoice; `sale_invoice_id` = invoice ini.
2. Rincian per layanan (`booking_sale_lines`) diganti dari baris invoice: kuantitas, harga, potongan baris (persen diubah ke rupiah), produk, dan jenis layanan.
3. `BookingPostingService::sync` (menurunkan `sale_date`, DPP/PPN, jurnal bila Keuangan menyala).
4. Sesudah transaksi: voucher ditandai terpakai (`VoucherService::applyToBooking`), poin referral partner dan bonus ajak teman diberikan (`ReferralPointService`, sudah idempotent). Kegagalan di langkah ini dilaporkan sebagai pesan dan ke Sentry, tidak membatalkan penyelesaian booking.

Menyalin ulang aman diulang: baris diganti, voucher dan poin tidak diberikan dua kali.

### 5.4 Invoice dibatalkan sesudah tersinkron
Hanya akses penuh yang boleh. Nilai penjualan booking dikosongkan lewat jalur yang sama (`BookingPostingService::sync`), klaim voucher dilepas. **Poin yang sudah diberikan tidak dicabut otomatis**; kejadian dicatat di Riwayat Aktivitas supaya ditangani manual.

### 5.5 Pembayaran
Pembayaran invoice adalah satu-satunya catatan uang masuk untuk booking baru. Baris pembayaran pelunasan dan DP lama (`booking_settlement_payments`, `booking_down_payments`) tidak diisi dari invoice; hanya total `amount_received` dan metode dominan yang disalin.

### 5.6 Rilis
Saklar mati bawaan. Dinyalakan bersama `FEATURE_INVOICE_AUTO_DRAFT` setelah build aplikasi baru beredar. Catat Penjualan lama tetap tersedia sampai langkah penghapusan.

## 6. Pengujian
- Paritas: booking uji yang diproses lewat invoice dan lewat Catat Penjualan menghasilkan `transaction_amount`, `sale_date`, `amount_received`, rincian, DPP/PPN yang sama; laporan penjualan tidak berubah.
- Voucher tidak terpakai sebelum selesai; terpakai sekali saat selesai; salin ulang tidak memakainya lagi; klaim yang sudah dipakai booking lain menghasilkan pesan, bukan gagal selesai.
- Poin referral dan ajak teman diberikan sekali; kode referral tak valid menjadi pesan.
- Booking tanpa invoice, booking dengan nilai dari Catat Penjualan lama, dan booking lama tidak berubah.
- Invoice diubah sesudah selesai menyalin ulang; invoice dibatalkan mengosongkan nilai dan melepas klaim.
- Penyelesaian booking tidak pernah gagal karena kegagalan voucher atau poin.

## 7. Panggilan saya (bisa dikoreksi)
1. Voucher dipilih dari klaim aktif pelanggan; angka potongan tidak diketik bebas.
2. Penanda `bookings.sale_invoice_id` untuk membedakan sumber nilai penjualan.
3. Invoice dibatalkan sesudah tersinkron: nilai dikosongkan, voucher dilepas, poin tidak dicabut otomatis.
4. Baris pembayaran lama tidak diisi dari invoice; hanya total dan metode dominan.
5. Baris tanpa jenis layanan diwajibkan hanya untuk booking dengan lebih dari satu jenis layanan.
6. Saklar `FEATURE_INVOICE_SALE_SYNC` terpisah dari saklar draf otomatis.

## 8. Diserahkan ke pembangun
- Memeriksa siapa yang membaca `booking_settlement_payments` dan `booking_down_payments` untuk memastikan tidak ada laporan yang bergantung pada barisnya untuk booking baru.
- Urutan kunci (booking lalu invoice) di semua jalur untuk menghindari kebuntuan.
- Pesan galat dan teks panel mengikuti glosarium (skill `ginnva-istilah`).

## 9. Yang dibangun (29 Nov)
- Migrasi `2026_12_31_000001`: `invoices` (voucher_claim_id, voucher_discount, referral_code, vehicle_size), `invoice_items.service_type`, `bookings.sale_invoice_id`.
- `InvoiceSaleSync` (sync dan unsync), dipanggil dari `BookingObserver` saat booking selesai dan dari `InvoiceService` (ubah, bayar, terbitkan, void).
- `InvoiceService`: total mengurangi voucher; voucher dibaca dari klaim (aktif, belum kedaluwarsa, milik pelanggan); terbitkan mewajibkan jenis layanan per baris bila booking punya lebih dari satu layanan.
- Panel: kolom Voucher, Kode Referral, Ukuran Kendaraan, dan Jenis Layanan per baris di form invoice; ringkasan total memperhitungkan voucher. Draf dari booking membawa jenis layanan.
- Tes: `InvoiceSaleSyncTest` (13).
- Belum: penghapusan Catat Penjualan dan DP lama (langkah terpisah), Promo Total Pembelian (ditunda), serta pemeriksaan pembangun soal pembaca `booking_settlement_payments` dan `booking_down_payments` untuk booking baru.
