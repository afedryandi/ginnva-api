# Rancangan Ulang Alur Booking, SPK, dan Memo Barang

Disusun 2026-11-27. Dasar: `docs/AUDIT_ALUR_BOOKING_SPK_MEMO.md` (temuan dan data) dan sembilan keputusan pemilik di bawah.
Status: semua keputusan terjawab, rencana disetujui sebagai arah, **belum ada kode yang dibangun**. Mulai dari Fase 0 setelah pemilik memberi aba-aba.

Tujuan: satu pekerjaan yang utuh dari booking sampai laporan bulanan, semua langkah di aplikasi staf, tanpa data yang diketik dua kali.

## 1. Keputusan pemilik (final)

| # | Keputusan |
|---|---|
| 1 | Booking induk wajib. SPK manual dan memo tanpa booking dihapus (kebutuhannya dijawab Buat Booking di aplikasi staf) |
| 2 | Satu catatan bahan. **FINAL (28 Nov):** roll PPF/WF tetap jalur terpisah dari memo (memo hanya untuk bahan baku dan barang habis pakai, roll lewat Catat Pemakaian per SPK, gagal pasang jalur ketiga). Yang disatukan hanya tampilan dan laporan: ketiganya terikat ke booking, muncul di satu sheet Bahan laporan (kunci No Booking, jumlah dan nilai) dan di satu bagian "Bahan terpakai" pada detail booking di aplikasi staf. Alasan: roll dilacak per nomor roll dan meter (garansi, sisa potongan), dipakai di meja kerja sehingga tidak boleh menunggu persetujuan; persetujuan hanya perlu pada gagal pasang |
| 3 | SPK dan memo membaca pelanggan dan kendaraan dari booking, tidak menyalin |
| 4 | Selesai wajib: SPK keluar, memo ditutup (bila ada bahan), penjualan tercatat (invoice terbit) |
| 5 | Penjualan di HP hanya spv finance dan akses penuh. Invoice terbit setelah pengerjaan selesai (QC lolos), sebelum serah terima |
| 5a | Pengecualian: serah terima dulu, bayar menyusul. Lihat bagian 3 |
| 10 | Gagal pasang PPF/WF: installer mengajukan sendiri bahan tambahan. Lihat bagian 3a |
| 6 | Data lama dibiarkan, hanya data baru memakai alur baru |
| 7 | Laporan bulanan: acuan tanggal selesai, dua tanggal di tiap baris, memuat jumlah dan nilai bahan |
| 8 | Panel tetap untuk koreksi darurat akses penuh, kalender kapasitas, master data, pengaturan dan hak akses, laporan dan ekspor, riwayat aktivitas. Buat dan ubah SPK dan memo hilang dari panel |
| 9 | Jenis tenaga kendaraan: bensin, listrik, hybrid. SPK menampilkan BBM, Battery, atau keduanya |

## 2. Alur target

1. **Booking dibuat** (pelanggan di aplikasi, atau staf di aplikasi staf). Pelanggan, kendaraan (termasuk jenis tenaga), layanan, produk per bagian, dan jadwal diisi **sekali**.
2. **Konfirmasi**: kapasitas, installer, lama perkiraan. Sistem membuat **invoice draf** otomatis (uang muka dicatat di sini).
3. **Mobil diterima**: Foto Penerimaan dan **Lembar Penerimaan (SPK)** terbuka dari booking, satu per booking, tanpa memilih. Berisi hanya pemeriksaan fisik: jenis bodi, km, VIN, BBM atau Battery sesuai jenis tenaga, titik kerusakan, perlengkapan, catatan. Jam masuk terisi otomatis.
4. **Pengerjaan**: tahap per produk. Bahan diambil lewat **Lembar Bahan (Memo)** yang dibuat dari booking; kendaraan dibaca dari booking.
5. **QC lolos**: spv finance diberi tahu.
6. **Invoice diterbitkan** (spv finance atau akses penuh), harga akhir, diskon, voucher, kode referral.
7. **Serah terima dan pelunasan** di hari yang sama. Pembayaran boleh menyusul (tercatat sebagai piutang di invoice).
8. **Checklist Selesai**: SPK sudah keluar, memo ditutup (bila ada bahan), invoice terbit. Lalu **Selesai**.
9. **Laporan bulanan** satu file.

## 3. Pengecualian: serah terima dulu, bayar menyusul

Dua tingkat, dari yang paling sering ke yang jarang:

- **Bayar menyusul (invoice sudah terbit).** Serah terima dicatat, pelunasan belum. Booking boleh Selesai karena penjualan sudah tercatat. Sisa tagihan muncul di daftar piutang invoice sampai lunas.
- **Invoice belum terbit saat pelanggan harus pulang** (spv finance tidak ada). Store Manager boleh mencatat serah terima dengan **alasan wajib**. Booking **belum bisa Selesai**: statusnya "Menunggu invoice", spv finance diberi tahu, dan Selesai terbuka setelah invoice terbit. Dicatat di Riwayat Aktivitas.

Ini tafsiran saya atas "serah terima dulu, bayar menyusul"; bila yang dimaksud lain, bagian ini disesuaikan sebelum Fase 4.

## 3b. Keputusan tambahan 28 Nov (Fase 1)

- **Nomor SPK selalu otomatis.** Nomor manual dihapus (panel dan API).
- **Uraian Pekerjaan SPK mengikuti booking** (baca-saja, ikut berubah bila produk booking berubah). Extra Service dan Perlengkapan tetap isian staf.
- **Full Body atau Part tetap dipilih di booking** (menentukan Detailing dan Premium Wash otomatis serta lama pengerjaan). Pelanggan tidak punya pilihan ini; staf mengisinya saat Buat Booking atau di panel sebelum konfirmasi.
- **Daftar panel Part (Produk per Bagian)**: usulan dipindah pengisiannya ke SPK (Lembar Penerimaan) karena panel baru jelas setelah mobil diperiksa; data tetap disimpan di booking (`booking_film_products`) supaya roll, invoice, dan laporan tidak berubah. **DIBANGUN 28 Nov (pemilik: "diisi di SPK saja")**: endpoint `GET /api/staff/spks/{id}/film-parts` dan `PUT /api/staff/spks/{id}/film-products`, kartu "Produk per Bagian" di detail SPK aplikasi staf; di Buat Booking tetap opsional. Syarat Selesai (booking Part tanpa daftar panel) menunggu Fase 4.
- **Harga** dihitung staf lain di Accurate 5 (harga Full Body, dan per Part sebagai persentase menurut kategori ukuran mobil dan seri PPF), jadi harga diisi manual di sistem. Menu Invoice tetap dibutuhkan (dokumen dan piutang), tanpa hitung harga otomatis.
- **Ubah Booking tetap di panel** (tidak dipindah ke aplikasi staf). Panel lain yang dipertahankan: tetap sesuai keputusan 8.

## 3c. Perpanjangan pengerjaan yang melewati hari penuh (fase terpisah, keputusan 28 Nov)

Lama pengerjaan PPF/Kaca Film yang sebenarnya baru diketahui di SPK. Bila perpanjangan menabrak hari yang kapasitasnya sudah penuh, sekarang ditolak. Keputusan pemilik: **hari penuh dilewati dengan persetujuan** (pilihan 3).

- Installer (pemegang SPK) **mengusulkan** lama baru; sistem menghitung tanggal selesai baru dengan melewati hari penuh (pekerjaan menunggu, lanjut di hari berikutnya yang masih ada kapasitas).
- **Store manager menyetujui** (atau menolak); setelah disetujui, pelanggan diberi tahu tanggal selesai baru. Tanpa persetujuan, booking tetap seperti semula.
- **Tanpa batas** jumlah hari yang dilewati atau pergeseran tanggal selesai.
- **Mobil tetap di toko** selama hari dilewati; hari itu tidak memakai kapasitas pengerjaan booking ini. Tempat parkir tidak dihitung (parkir toko luas).
- Perlu: penyimpanan hari kerja yang benar-benar dipakai per booking (boleh berlubang), dan semua perhitungan kapasitas, tanggal penuh untuk pelanggan, Kalender Kapasitas, serta perkiraan tanggal selesai membacanya. Belum dibangun; ukuran B, tes teliti.
- Sampai dibangun, perpanjangan yang menabrak hari penuh tetap ditolak dengan pesan lama (pesan yang lebih membantu sempat dicoba lalu dibatalkan pemilik).

### 3c. Dibangun (30 Nov, belum dirilis; migrasi `2026_12_31_000003`)
- `bookings.paused_dates` (hari penuh yang dilewati) dan tabel `booking_duration_extensions` (usulan: dari/ke hari, hari dilewati, tanggal selesai usulan, alasan, status menunggu, disetujui, ditolak, dibatalkan, kedaluwarsa).
- Perhitungan kapasitas (`confirmedOverlapCount`, `confirmedOverlapCountsForRange`, `nthWorkingDay`, `end_date`) melewati hari yang dilewati, jadi Kalender Kapasitas, tanggal penuh, dan penanda ketersediaan ikut benar. Jadwal mulai diganti = hari yang dilewati dibuang; memperpendek memangkas hari yang tidak berlaku lagi.
- `BookingDurationExtensionService`: perpanjangan yang menabrak hari penuh tidak lagi ditolak. Installer: menjadi usulan (202). Store manager dan akses penuh: langsung berlaku dan tercatat. Disetujui store manager toko itu (bukan pengusul); saat disetujui hitungan diulang di bawah kunci toko dan booking, bila kapasitas atau booking berubah usulan kedaluwarsa. Satu usulan menunggu per booking; tanpa batas hari yang dilewati. Pelanggan diberi tahu lewat push "Estimasi Pengerjaan Berubah" yang sudah ada.
- API: `PUT /api/staff/spks/{id}/duration` (202 bila menjadi usulan), `GET /api/staff/duration-extensions`, `POST .../{id}/approve|reject|cancel`. Aplikasi staf: kartu Usulan Perpanjangan di detail booking (setujui, tolak dengan alasan, batalkan) dan pesan server saat usulan terkirim. Panel: aksi lama pengerjaan di SPK ikut.
- Tes `BookingDurationExtensionTest` (9); tes lama "ditolak saat penuh" diganti menjadi "dilewati".
- Aturan gagal pasang kini punya layar panel (Operasional, Aturan Gagal Pasang), tes `FailurePartRuleResourceTest` (4), dan kotak hak akses untuk menu itu serta Laporan Bulanan.

### 3d. Bahan pakai bersama: siklus kemasan (30 Nov, dibangun, belum dirilis; migrasi `2026_12_31_000004`)
Permintaan pemilik: bahan yang tidak bisa diambil sedikit-sedikit (tabung semprot 400 ml, clay 200 g) dan pemakaiannya per mobil tidak pasti (tergantung kotornya), satu tabung dipakai bergantian. Resep standar per mobil TIDAK dipakai. Inti: tahu satu kemasan melayani berapa booking sampai habis.
- Bahan baku punya pilihan **Bahan Pakai Bersama** (`raw_materials.is_shared_pack`, di Daftar Bahan Baku). Stok tetap per kemasan (kelipatan pengambilan yang sudah ada).
- **Siklus** (`shared_material_cycles`) = satu pengambilan di memo. Hanya satu siklus terbuka per bahan per toko; siklus lama ditutup saat kemasan baru diambil. Jumlah dan biaya siklus mengikuti barang memo (pengembalian mengurangi, hapus membuang dan membuka siklus sebelumnya).
- **Installer mencentang** bahan bersama yang dipakai di SPK tiap pekerjaan (hanya sebagian booking memakainya): `GET/PUT /api/staff/spks/{id}/shared-materials`; booking tertaut ke siklus yang terbuka (`shared_material_cycle_bookings`). Hanya selama booking dikerjakan.
- **Biaya per booking** = biaya siklus dibagi jumlah booking yang dilayani, baru setelah siklus ditutup. Barang memo bahan ini tidak dinilai per booking; bagiannya masuk HPP booking (`BookingCogsService`) dan Laporan Bulanan (kolom Alokasi Bahan Bersama, ikut Nilai Bahan; sheet baru Bahan Bersama berisi satu baris per kemasan; keterangan "kemasan belum habis" bila siklusnya terbuka).
- Panel: menu **Siklus Kemasan** (baca saja, Inventaris, Master Data Stok) menampilkan booking dilayani, biaya kemasan, dan biaya per booking. Aplikasi staf: kartu Bahan Bersama Dipakai di detail SPK.
- Tes `SharedMaterialCycleTest` (9). Belum: tombol "kemasan habis" manual (sekarang habis = kemasan berikutnya diambil) dan siklus yang melayani nol booking dilaporkan di sheet saja.

## 3a. Gagal pasang PPF/WF (bahan tambahan roll)

Dibahas 2026-11-27 sebagai jalur ketiga di samping Catat Pemakaian (roll normal, tanpa approval) dan memo (bahan baku dan barang habis pakai).

Keputusan pemilik:
- **Installer mengajukan sendiri dari aplikasi.** Penanggung jawab otomatis si pengaju. Leader installer atau admin boleh mengajukan atas nama installer dengan memilih penanggung jawab.
- **Rantai:** installer mengajukan, **leader installer memverifikasi**, **store manager menyetujui**, **direksi mengetahui** (diberi tahu, tidak menyetujui). Store manager boleh mengganti penanggung jawab sebelum menyetujui.
- **Yang menentukan perlu persetujuan adalah BAGIAN kendaraan**, bukan jumlah meter. Daftar bagiannya akan dikirim pemilik dan disimpan di master data ("perlu persetujuan" per bagian), jadi bisa diubah tanpa mengubah kode.
- **Pengajuan tidak memuat jumlah meter.** Meter dicatat saat **pengambilan** bahan, bukan saat mengajukan.
- Pengajuan wajib memuat: booking dan SPK (otomatis dari pekerjaan), bagian kendaraan yang gagal, penyebab (salah potong, gelembung atau debu, robek, cacat bahan, lainnya), dan foto potongan yang gagal.
- Meter yang terbuang dicatat terpisah dari pemakaian normal, sehingga laporan bulanan bisa menampilkan **bahan terbuang per installer dan per booking** (jumlah dan nilai) di sheet Bahan.

Daftar bagian (final, 2026-11-27), seluruhnya bahasa Indonesia:
- **Butuh persetujuan (PPF, 15 bagian):** Kap Mesin, Bumper Depan, Bumper Belakang, Fender Depan Kiri, Fender Depan Kanan, Fender Belakang Kiri, Fender Belakang Kanan, Side Skirt Kiri, Side Skirt Kanan, Atap, Pintu Bagasi, Pintu Depan Kiri, Pintu Depan Kanan, Pintu Belakang Kiri, Pintu Belakang Kanan.
- **Butuh persetujuan (Window Film):** semua bagian kaca (Kaca Depan, Kaca Samping, Kaca Belakang, Sun Roof).
- **Tidak ada pengajuan gagal pasang:** Spion Kiri dan Spion Kanan (bagian kecil).

Nama bagian di seluruh sistem sudah diganti ke bahasa Indonesia (`Booking::PPF_PARTS` dan migrasi `2026_12_28_000001` yang mengganti nama lama yang tersimpan di booking, rincian penjualan, baris memo, dan sisa potongan roll).

Karena semua bagian yang bisa diajukan sudah butuh persetujuan, tidak ada jalur "langsung tercatat"; seluruh pengajuan gagal pasang melewati rantai verifikasi dan persetujuan di atas. Aturan per bagian tetap disimpan di master data bila nanti ada bagian yang dikecualikan.

### 2c. Gagal pasang: yang dibangun (28 Nov)
- Tabel `failure_part_rules` (15 bagian PPF + semua bagian kaca, semuanya perlu persetujuan; Spion tidak ada) dan `install_failure_requests` (booking, SPK, bagian, penyebab, foto, penanggung jawab, status diajukan, diverifikasi, disetujui, diambil, ditolak, dibatalkan). Tanpa kolom meter.
- Rantai: installer (atau leader/store manager/akses penuh atas nama installer) mengajukan; leader installer memverifikasi; store manager menyetujui (boleh mengganti penanggung jawab); direksi diberi tahu lewat push. Tidak ada yang boleh memverifikasi atau menyetujui pengajuannya sendiri.
- Pengambilan: Catat Pemakaian roll menerima `install_failure_request_id` (kolom baru di `scroll_code_usages`, sekaligus penanda bahan terbuang). Roll harus sejenis (PPF/Kaca), pengajuan harus disetujui dan hanya sekali diambil; booking dan SPK pemakaian mengikuti pengajuan.
- Aplikasi staf: kartu Gagal Pasang di detail SPK, layar Ajukan, daftar tindakan (menu beranda "Gagal Pasang"), dan pilihan pengajuan di Catat Pemakaian.
- Belum: layar panel untuk mengubah aturan bagian, sheet laporan bahan terbuang per installer dan booking (Fase 5). Tombol store manager untuk mengganti penanggung jawab sudah ada di layar persetujuan aplikasi (28 Nov). Layar panel aturan bagian ditunda ke Fase 6 (aturan jarang berubah, diubah lewat basis data bila perlu).

### Fase 3a: yang dibangun (28 Nov); invoice dikelola di PANEL ADMIN
Keputusan pemilik 28 Nov: **invoice tetap di panel admin** (harga dihitung di Accurate 5, diisi manual di layar lebar), bukan di aplikasi staf. Aplikasi staf hanya membaca status invoice.
- Tabel `invoice_payments` (Uang Muka dan Pelunasan: metode, nominal, tanggal, catatan); `invoices.amount_paid` jadi jumlah barisnya; Lunas otomatis bila sisa nol. Pembayaran dikunci (lockForUpdate) dan tidak boleh melebihi sisa.
- `InvoiceService::addPayment`, `issue` (Draf menjadi Belum Lunas; total harus lebih dari nol), `createDraftForBooking` (isi awal dari InvoiceBookingPrefill, harga Rp 0 untuk diisi manual).
- Draf otomatis saat booking dikonfirmasi, di belakang saklar `FEATURE_INVOICE_AUTO_DRAFT` (mati bawaan). Satu invoice aktif per booking.
- Panel: aksi Terbitkan, Catat Pembayaran (jenis, metode, nominal, tanggal) di daftar, lihat, dan ubah; daftar pembayaran di halaman lihat dan cetakan PDF; tab Piutang. "Tandai Lunas" dihapus (tidak membuat baris pembayaran).
- Aplikasi staf: kartu Invoice baca-saja di detail booking (`GET /api/staff/bookings/{id}/invoice`; nominal hanya untuk spv finance dan akses penuh). Spv finance diberi tahu (push) saat QC lolos.
- Sinkron invoice ke penjualan booking saat selesai, voucher, dan kode referral dibangun 29 Nov (lihat `docs/RANCANGAN_SINKRON_INVOICE_PENJUALAN.md`). Promo Total Pembelian ditunda.
- Belum (lama, sebagian sudah dikerjakan): voucher/promo/kode referral di form invoice, `InvoiceSaleSync` saat booking selesai (transaction_amount, sale_date, rincian per layanan, poin; risiko tinggi: 49 berkas membaca transaction_amount), penghapusan Catat Penjualan dan DP, serta syarat Selesai "invoice terbit" (Fase 4).

### Fase 4: yang dibangun (29 Nov)
- `Booking::completionChecklist()` dan `completionBlocker()` diperluas: SPK sudah keluar (jam keluar terisi), memo bahan ditutup (memo ber-barang yang belum "selesai diserahkan" dan tidak ditolak menahan; booking tanpa bahan tidak butuh memo), invoice terbit (Belum Lunas atau Lunas). Berlaku untuk booking yang dibuat pada atau sesudah `FEATURE_COMPLETION_CHECKLIST_FROM` (tanggal Y-m-d; kosong = mati). Booking lama dibiarkan. Berlaku di API, aplikasi, dan form panel karena semuanya memakai `completionBlocker()`.
- Pengecualian "serah terima dulu, bayar menyusul" (tafsiran dua tingkat dikonfirmasi pemilik 29 Nov): invoice sudah terbit tapi belum lunas = boleh Selesai (piutang). Invoice belum terbit = store manager (atau akses penuh) mencatat serah terima dengan alasan wajib (`POST /api/staff/bookings/{id}/handover-without-invoice`); booking berstatus "Menunggu invoice" (kolom `awaiting_invoice_at/reason/by`), Selesai tertahan sampai invoice terbit; spv finance diberi tahu saat dicatat, store manager diberi tahu saat invoice terbit; tercatat di Riwayat Aktivitas. Hanya bila invoice satu-satunya yang menahan.
- `GET /api/staff/bookings/{id}/completion-checklist`; kartu Checklist Selesai di detail booking aplikasi staf.
- Tes `BookingCompletionChecklistTest` (7). Migrasi baru `2026_12_31_000002`.

### Fase 5: yang dibangun (29 Nov)
- Halaman panel **Laporan Bulanan** (grup Laporan Jasa, menu Penjualan): pilih Bulan, Acuan bulan (tanggal selesai atau tanggal masuk SPK), dan Toko (akses penuh); ringkasan di layar dan tombol Export ke Excel.
- `MonthlyJobReportService` + `MonthlyJobReportExport`: tiga sheet berkunci No Booking. **Pekerjaan** (satu baris per booking selesai: data booking, kendaraan, installer, tanggal booking/masuk/selesai, durasi rencana dan aktual, SPK, memo, nilai bahan, invoice, diskon, uang muka, pelunasan, sisa, metode, keterangan), **Bahan** (satu baris per barang memo atau pemakaian roll; bahan terbuang gagal pasang ditandai "Roll (Gagal Pasang)" dengan bagian dan penanggung jawab), **Pembayaran**.
- Nilai bahan sama dengan HPP booking (`BookingCogsService`); barang tanpa harga kosong dan ditandai. Booking selesai tanpa invoice terbit tetap tampil dengan kolom penjualan kosong dan keterangan "Menunggu invoice" atau "Invoice belum terbit".
- Tes `MonthlyJobReportTest` (7); entri di Panduan (grup laporan operasional). Empat ekspor lama dipertahankan (keputusan pemilik 30 Nov): Laporan Bulanan hanya per bulan dan hanya booking Selesai, jadi belum menggantikan rentang tanggal bebas dan filter layar.

### Fase 6: yang dibangun (30 Nov)
Semua perubahan di belakang saklar yang sudah ada, jadi tidak ada yang berubah sebelum aplikasi baru beredar.
- **SPK dan memo lihat saja di panel** saat `FEATURE_BOOKING_REQUIRED_FOR_SPK_MEMO` menyala: tidak ada Buat SPK atau Buat Memo di panel (untuk semua, termasuk akses penuh), Ubah hanya untuk akses penuh (koreksi darurat, keputusan 8). Tombol Buat Memo Barang di SPK ikut hilang.
- **Catat Penjualan, Catat Uang Muka (DP), dan Kembalikan Sisa DP hilang dari daftar Booking** saat `FEATURE_INVOICE_SALE_SYNC` menyala; endpoint `GET/POST /api/staff/bookings/{id}/sale` di aplikasi menjawab 410 dengan pesan jelas.
- **Panduan Penggunaan** ikut berubah menurut saklar penjualan: panduan Penjualan diganti versi invoice (harga manual, voucher, kode referral, terbitkan, catat pembayaran, salin saat selesai, pengecualian menunggu invoice) dan sepuluh kalimat lain yang menyebut Catat Penjualan atau DP disesuaikan.
- Tes `PanelCleanupPhaseSixTest` (4). Dua hal sengaja TIDAK dikerjakan: empat ekspor lama (Booking, Durasi, Barang Memo, Penjualan) tidak dihapus (menunggu keputusan pemilik), dan kode Catat Penjualan lama (BookingSaleProcessor, tabel DP) tidak dihapus dari basis kode sampai sesudah aplikasi baru beredar dan data lama aman.

## 4. Perubahan model data

| Tabel | Perubahan |
|---|---|
| `bookings` | + `vehicle_power` (bensin, listrik, hybrid). Sumber pelanggan dan kendaraan satu-satunya |
| `customer_vehicles` | + `vehicle_power`; Booking dari aplikasi menyalinnya saat dibuat |
| `spks` | `booking_id` wajib untuk SPK baru (SPK lama tetap, kolom tetap nullable). Kolom salinan (nama, telepon, alamat, plat, merek, model, varian, tahun) tidak diisi lagi untuk SPK baru dan dibaca dari booking lewat accessor. Kolom pemeriksaan fisik tetap |
| `material_memos` | `booking_id` wajib untuk memo baru; `spk_number` teks bebas dan kolom kendaraan tidak diisi lagi untuk memo baru. Memo lama tetap |
| `install_failure_requests` (baru, Fase 2) | Pengajuan gagal pasang: booking, SPK, bagian, penyebab, foto, penanggung jawab, status (diajukan, diverifikasi, disetujui, diambil, ditolak), pencatat meter saat pengambilan. Master `failure_part_rules`: bagian kendaraan dan penanda perlu persetujuan |
| `material_memo_items` dan `scroll_code_usages` | **Final 28 Nov:** tidak digabung. Item memo (bahan baku, barang habis pakai) dan pemakaian roll (per SPK) tetap dua jalur; Fase 2 memastikan keduanya terikat ke booking dan tampil di satu sheet Bahan |
| `invoices` dan `invoice_payments` | Sesuai `RANCANGAN_BOOKING_INVOICE_DP.md` (draf otomatis, pembayaran uang muka dan pelunasan) |
| `bookings` | + penanda "menunggu invoice" untuk pengecualian serah terima |

Kolom lama tidak dihapus di tahap awal (data lama dibiarkan). Penghapusan kolom salinan dipertimbangkan jauh sesudah data lama tidak dipakai lagi.

## 5. Rencana bertahap

Tiap fase punya hasil yang berdiri sendiri dan bisa dirilis sendiri. Ukuran: K kecil, S sedang, B besar (perkiraan kasar, belum termasuk uji di HP oleh pemilik).

| Fase | Isi | Ukuran |
|---|---|---|
| 0 | **Fondasi data.** Kolom `vehicle_power` di booking dan kendaraan pelanggan; pelanggan dan kendaraan di SPK dan memo dibaca dari booking lewat **cermin otomatis** (`BookingMirror`: nilai booking menimpa isian dan ikut berubah bila booking dikoreksi; kolom lama tetap ada supaya pencarian, PDF, ekspor, dan data lama tidak berubah); aturan server: SPK dan memo baru wajib terikat booking, diaktifkan lewat `FEATURE_BOOKING_REQUIRED_FOR_SPK_MEMO` setelah build aplikasi baru beredar. Aplikasi lama tidak rusak | S |
| 1 | **[DIKERJAKAN 28 Nov, belum dirilis]** **Lembar Penerimaan (SPK).** Dibuka dari "Mobil diterima" di detail booking (satu per booking, tanpa pilih booking). Hanya pemeriksaan fisik; BBM atau Battery sesuai jenis tenaga. Buat SPK manual dihapus dari aplikasi dan panel | S |
| 2 | **[2a, 2b, 2c DIKERJAKAN 28 Nov, belum dirilis; 2c: master data aturan bagian di panel dan laporan bahan terbuang menyusul]** **Lembar Bahan.** Memo dibuat dari SPK atau booking (tanpa ketik nomor SPK bebas), kendaraan dibaca. Tiga jalur bahan (memo, roll per SPK, gagal pasang) tetap terpisah tetapi sama-sama terikat booking, tampil di satu bagian "Bahan terpakai" pada detail booking, dan di satu sheet laporan | B |
| 3 | **[3a DIKERJAKAN 28 Nov, belum dirilis; invoice di PANEL, bukan HP. Voucher/promo/referral, sinkron saat selesai, dan penghapusan Catat Penjualan menyusul]** **Penjualan dan invoice di HP.** Draf otomatis saat konfirmasi; layar Invoice untuk spv finance dan akses penuh (baris, diskon, voucher, referral, uang muka, pelunasan, terbitkan); notifikasi saat QC lolos; daftar piutang. Aksi Catat Penjualan dan DP di panel dihapus | B |
| 4 | **[DIKERJAKAN 29 Nov, belum dirilis]** **Checklist Selesai dan pengecualian.** `completionBlocker` diperluas (SPK keluar, memo ditutup, invoice terbit); alur "Menunggu invoice"; serah terima dengan alasan | S |
| 5 | **[DIKERJAKAN 29 Nov, belum dirilis]** **Laporan bulanan satu file** (bagian 6) di panel (Laporan) | S |
| 6 | **[DIKERJAKAN 30 Nov, belum dirilis]** **Bersih-bersih panel.** Buat dan ubah SPK dan memo jadi lihat saja; Panduan Penggunaan, istilah baku, dan tes diperbarui | K |

Urutan: 0, lalu 1 dan 2 (bisa berurutan), 3, 4, 5, 6. Fase 3 bisa jalan paralel dengan 1 dan 2 karena menyentuh tabel yang berbeda.

### Rilis
- Tanpa server dev (keputusan 21 Nov): tes penuh di laptop, rilis langsung ke VPS.
- Server dirilis dulu, aplikasi menyusul. Selama aplikasi lama masih beredar, endpoint lama tetap bekerja (kompatibel). Build aplikasi dikelompokkan: satu setelah Fase 1 dan 2, satu setelah Fase 3 dan 4.
- Tiap fase membawa migrasi; tinjau migrasi sebelum rilis (RUNBOOK §3).

## 6. Laporan bulanan

Satu file Excel, tiga sheet, kunci **No Booking**. Filter bulan memakai **tanggal selesai** (dua tanggal tetap tampil di tiap baris).

**Sheet Pekerjaan (satu baris per booking):** No Booking, toko, sumber, status; pelanggan, telepon; plat, merek, model, varian, tahun, warna, ukuran, jenis tenaga; layanan, produk; installer; tanggal booking, tanggal masuk (jam masuk SPK), tanggal selesai; durasi rencana (hari), durasi aktual (jam); No SPK, jenis bodi, km masuk, BBM atau Battery; No Memo, status memo, jumlah item, **nilai bahan**; No Invoice, harga akhir, diskon, uang muka, pelunasan, sisa tagihan, metode.
**Sheet Bahan (satu baris per item):** No Booking, No Memo, jenis barang, nama, diambil, dikembalikan, terpakai, meter, harga satuan, **nilai**.
**Sheet Pembayaran (satu baris per pembayaran):** No Booking, No Invoice, jenis (uang muka atau pelunasan), metode, nominal, tanggal.

Nilai bahan: bahan baku memakai harga beli per batch (FIFO), barang habis pakai memakai harga beli terakhir, roll PPF/WF memakai harga beli per meter dikali meter terpakai. Barang tanpa harga tampil kosong dan ditandai. Booking yang Pekerjaannya selesai tetapi invoice belum terbit tetap tampil di bulan tanggal selesainya, dengan kolom penjualan kosong dan keterangan "menunggu invoice".

## 7. Risiko

| Risiko | Mitigasi |
|---|---|
| spv finance tidak ada saat serah terima | Notifikasi saat QC lolos; pengecualian "Menunggu invoice" (bagian 3) |
| Staf terbiasa menyalin dan mengubah data di SPK | Data jadi baca-saja; koreksi di booking, satu tempat |
| Nilai bahan kosong karena harga beli belum diisi | Ditandai di laporan; master data dilengkapi sebelum Fase 5 |
| Aplikasi lama memanggil endpoint yang berubah | Kompatibilitas sampai build baru beredar; flag fitur bila perlu |
| Data lama bercampur dengan data baru di laporan | Data lama dibiarkan; kolom baru kosong untuk data lama dan ditandai |
| Rombakan besar mengganggu pekerjaan harian | Rilis bertahap per fase, bisa dihentikan di fase mana pun tanpa merusak |

## 8. Ukuran keberhasilan

- 100% booking baru yang Selesai memiliki SPK keluar, memo tertutup (bila ada bahan), dan invoice terbit.
- Tidak ada SPK atau memo baru tanpa booking.
- Laporan bulanan keluar dalam satu file tanpa menyambung manual.
- Pelanggan, telepon, dan kendaraan hanya satu tempat untuk dikoreksi.
