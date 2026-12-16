# Rancangan Surat Izin Keluar Kendaraan

Status: disetujui pemilik 2026-12-15 ("lanjut"). Belum dibangun.

## Latar belakang
Setelah pengerjaan selesai, mobil dijemput pelanggan, supir, atau perwakilan. Yang berjaga di toko teknisi atau leader. Pernah ada orang mengaku suruhan pemilik, buru-buru, lalu dilepas tanpa bukti izin pemilik. Serah Terima Unit yang sudah ada (petunjuk perawatan, tanda tangan basah, foto akhir) tidak mencatat siapa yang mengambil dan tidak membuktikan pemilik menyetujuinya.

## Tujuan
Mobil tidak boleh keluar toko tanpa surat izin keluar yang kodenya hanya diketahui pemilik mobil.

Bukan tujuan: mewajibkan pelunasan, memblokir fisik kendaraan, atau mengubah Serah Terima Unit.

## Keputusan pemilik
1. Izin dari pemilik lewat **kode** yang dikirim ke pemilik. Pengambil menyebut kode itu ke penjaga.
2. Penerbit surat: kasir atau admin Tab kantor, yaitu role `admin` dan `spv_finance` (juga akses penuh).
3. Pelunasan **bukan** syarat terbit.
4. Penjaga cukup memeriksa surat berupa PDF di layar HP, tanpa foto KTP.
5. Jalur kirim kode:
   - Pelanggan yang punya akun aplikasi: push ke aplikasi, dan email.
   - Pelanggan tanpa akun aplikasi: kasir mengirim manual lewat WhatsApp.

## Alur
1. Booking sudah **Siap Diambil** (Quality Check lulus, `ready_at` terisi) atau berstatus `completed`; booking batal tidak pernah. Revisi 2026-12-15: sebelumnya hanya `completed`, padahal booking baru Selesai setelah invoice terbit dan memo ditutup, sedangkan mobil sering sudah dijemput sebelum itu. Kasir/admin menekan **Terbitkan Surat Izin Keluar** di booking itu dan mengisi nama pengambil dan hubungannya: **Pemilik** atau **Perwakilan** (revisi 2026-12-15: pilihan Supir dihapus atas permintaan pemilik).
2. Sistem membuat nomor surat, kode 6 digit (disimpan sebagai hash, bukan teks), dan mengirim kode ke pemilik lewat jalur di bawah.
3. Pengambil datang, menunjukkan surat (PDF di layar HP) dan menyebut kode yang diterima dari pemilik.
4. Penjaga membuka booking di aplikasi staf, memasukkan kode. Cocok, maka surat ditandai terpakai (waktu, nama penjaga) dan mobil boleh keluar.
5. Tanpa surat atau kode cocok, tidak ada pencatatan keluar, dan penjaga menahan mobil.

## Aturan
- Satu surat aktif per booking. Menerbitkan ulang membatalkan surat lama dan membuat kode baru.
- Kode berlaku 48 jam (diubah dari 24 jam pada 2026-12-16), maksimal 5 kali salah (setelah itu surat terkunci, kasir menerbitkan ulang), dan hanya bisa dipakai sekali.
- Penerbit tidak boleh sama dengan penjaga yang memverifikasi. Kasir yang menerbitkan tidak diwajibkan hadir saat mobil keluar.
- **Penjaga** (keputusan 2026-12-15, hak per akun): menu baru **Verifikasi Surat Izin Keluar** (grup Booking di Akses Menu User). Akun yang dicentang boleh memverifikasi kode untuk semua booking di tokonya, apa pun role-nya (termasuk installer yang tidak di-assign ke booking itu). Akses penuh dan leader installer otomatis boleh tanpa centang. Admin dan spv finance penerbit tidak otomatis jadi penjaga. Hak tidak per role (role di sistem ini hanya nama), jadi akun baru harus dicentang lagi.
- Surat dan penggunaannya tercatat di riwayat aktivitas (siapa menerbitkan, kapan, siapa memverifikasi).
- Surat hanya bisa diterbitkan untuk booking tokonya sendiri (akses penuh semua toko).

## Jalur kirim kode
| Pelanggan | Jalur |
| --- | --- |
| Punya akun aplikasi | Push ke aplikasi, plus email bila ada |
| Hanya punya email | Email |
| Tanpa akun dan email | Kasir menekan tombol WhatsApp: membuka chat ke nomor pemilik dengan pesan dan kode sudah terisi |
| Tidak ada satu pun | Surat tidak bisa diterbitkan sampai data dilengkapi |

Catatan risiko jalur WhatsApp manual: kasir melihat kode di layar. Itu dapat diterima karena ancamannya orang asing dan penjaga di lapangan yang melepas mobil, bukan kasir. Penerbit tercatat di riwayat. WhatsApp resmi (Meta) bisa ditambahkan nanti sebagai jalur otomatis tanpa mengubah alur lain (kredensial `WHATSAPP_*` masih kosong dan template butuh persetujuan Meta).

## Pendekatan yang dipertimbangkan
- **Kode ke pemilik (dipilih):** satu-satunya yang menutup celah orang mengaku suruhan, karena orang itu tidak punya kode.
- Konfirmasi telepon oleh staf: bergantung kedisiplinan, tidak ada bukti di sistem.
- Perwakilan ditunjuk sejak booking: kurang fleksibel (pemilik sering mengutus orang mendadak).

## Bagian teknis (usulan)
- Tabel baru `vehicle_exit_permits`: `booking_id`, `permit_number`, `pickup_name`, `pickup_relation`, `code_hash`, `expires_at`, `failed_attempts`, `issued_by_user_id`, `used_at`, `used_by_user_id`, `voided_at`.
- `App\Services\VehicleExitPermitService`: `issue`, `verify`, `void`.
- PDF surat (pola `resources/views/pdf/invoice.blade.php`), halaman di panel (aksi di Booking) dan endpoint API staf: terbitkan, lihat, verifikasi kode.
- Layar verifikasi dan penerbitan di aplikasi staf (perlu build mobile baru; mobile tidak di-commit).
- Kunci menu izin: `VehicleExitPermit` untuk `admin`/`spv_finance` (terbit) dan semua penjaga (verifikasi). Masuk Panduan (`GuideCatalog`).
- Tes: terbit, kode benar/salah, kedaluwarsa, batas 5 percobaan, sekali pakai, penerbit bukan penjaga, booking yang belum Siap Diambil atau Selesai ditolak, hubungan selain Pemilik/Perwakilan ditolak, pelanggan tanpa kontak ditolak.

## Di luar cakupan
- Foto KTP pengambil, pelunasan sebagai syarat, WhatsApp otomatis (ditunda), blokir fisik.

## Revisi 2026-12-16: urutan verifikasi dan serah terima

Serah Terima Unit baru bisa dicatat setelah surat izin keluar booking itu terverifikasi penjaga (`used_at` terisi). Alurnya: pengerjaan, QC lulus (Siap Diambil) dan surat diterbitkan, pengambil datang, penjaga memverifikasi kode, serah terima dicatat, booking selesai. Invoice boleh terbit di tahap mana pun sebelum Selesai dan boleh dilunasi kapan saja, termasuk sesudah Selesai (tidak terkait surat ini).
