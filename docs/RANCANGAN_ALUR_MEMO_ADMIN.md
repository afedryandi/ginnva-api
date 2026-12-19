# Rancangan Alur Memo Pengambilan: Admin Mengajukan, Gudang Menyerahkan

Tanggal: 2026-12-17. Status: rancangan, menunggu persetujuan pemilik. Belum dibangun.

## Kejadian nyata dan alur di aplikasi

Teknisi menghampiri admin dan menyebutkan barang yang diminta. Di aplikasi:

1. **Admin** mengajukan memo dan langsung mengisi barang dan jumlahnya, serta memilih teknisi yang mengambil.
2. **Store manager** menyetujui atau menolak.
3. **Staf gudang** mengambil barang (di dunia nyata) lalu menekan **Serahkan** di aplikasi.

## Keputusan pemilik (2026-12-17)

| Topik | Keputusan |
|---|---|
| Pengaju | Hanya admin. Installer dan installer leader tidak lagi mengajukan memo. |
| Stok berkurang | Saat gudang menekan Serahkan. Mengisi, menyetujui, dan menolak tidak mengubah stok. |
| Beda barang/jumlah | Gudang tidak boleh mengubah isi memo. Kalau beda dari kenyataan, gudang menolak (dengan alasan) dan admin mengajukan ulang. |
| Gulungan PPF/WF | Tidak ikut memo (saklar `features.memo_ppf_wf` sudah mati sejak awal). Memo hanya bahan baku dan barang habis pakai. |
| Installer pengambil | Dipilih dari daftar karyawan. |

Keputusan saya (bisa dikoreksi): teknisi pengambil **wajib** diisi pada pengajuan baru.

## Yang tidak berubah

- Alur langsung akses penuh (`flow = direct`) dan memo lama yang sudah selesai.
- Pengembalian bahan, kunci memo setelah diserahkan, dan pemberitahuan ke direksi.
- Memo yang sudah berjalan tanpa daftar barang (pengajuan installer lama): tetap memakai pencatatan oleh gudang seperti sekarang, supaya tidak ada memo yang macet saat peralihan.

## Rancangan data

- Tabel baru `material_memo_request_lines`: `material_memo_id`, `round` (putaran pengambilan, 0 untuk pertama), `item_type` (`raw_material` atau `consumable_item`), `item_id`, `item_name`, `unit`, `qty`, `note`, `handed_over_at` (kosong sampai diserahkan). Baris ini hanya rencana: belum menyentuh stok, laporan, atau pengembalian.
- Kolom baru `material_memos.taken_by_user_id` (nullable, menunjuk karyawan pengambil).
- Saat Serahkan, tiap baris rencana diubah menjadi `MaterialMemoItem` lewat `MaterialMemoStockService::addMaterial()` yang sudah ada (stok berkurang di sini), semuanya dalam satu transaksi. Kalau stok satu barang tidak cukup, seluruh Serahkan dibatalkan dan pesannya menyebut barang itu; stok dan memo tidak berubah.

## Perubahan perilaku

1. **Siapa boleh mengajukan** (`User::canRequestMemo`): role admin saja (installer dicabut). Memo baru wajib berisi minimal satu baris dan teknisi pengambil.
2. **Setujui/Tolak** (store manager tokonya, atau akses penuh, bukan pengajunya) tetap, tanpa mengubah stok.
3. **Serahkan** (`MaterialMemoRequestService`): hanya untuk memo berstatus disetujui yang punya baris rencana. Pemegang menu stok (gudang) atau akses penuh, bukan pengaju. Mengubah baris menjadi item, memotong stok, mengunci memo, memberi tahu direksi.
4. **Tolak oleh gudang**: aksi baru dari status disetujui, alasan wajib; memo kembali ke status ditolak dan admin mengajukan ulang.
5. **Ajukan ulang** dan **Minta tambahan** oleh admin: boleh mengganti seluruh baris rencana (tambahan membuat putaran baru dengan baris baru).
6. Memo lama tanpa baris rencana memakai jalur lama (gudang mencatat barang satu per satu).

## Cakupan pengerjaan (urutan)

1. **API dan tes**: migrasi, tabel dan model baris, service (ajukan dengan baris, Serahkan, tolak oleh gudang, ajukan ulang dengan baris), izin pengaju, endpoint, dan tes dari gagal ke lulus.
2. **Panel admin**: form pengajuan dengan baris barang dan pilihan teknisi, tombol Serahkan dan Tolak untuk gudang, tampilan daftar rencana, teks panduan.
3. **Aplikasi mobile**: layar pengajuan memo untuk admin (pilih barang dan jumlah, pilih teknisi), tombol Serahkan di layar gudang, installer tidak lagi melihat tombol ajukan. Mobile dikerjakan tanpa commit.

## Gulungan PPF/WF (keputusan pemilik 2026-12-18)

- **Mencatat pemakaian roll tetap lewat menu Produk PPF/WF** (Kode Gulungan, Catat Pemakaian) dan dikaitkan ke SPK, seperti sekarang. Tidak ada aksi catat pemakaian dari layar SPK, dan tidak ada perubahan pada alur itu.
- **Yang diminta hanya tampilan:** pemakaian roll yang sudah tertaut ke sebuah SPK (`scroll_code_usages.spk_id`) bisa **dilihat di SPK**: kode gulungan, meter, tanggal, pencatat. Hanya baca. Pekerjaan kecil terpisah dari alur memo; urutannya setelah memo atau sebelum, sesuai pilihan pemilik.
