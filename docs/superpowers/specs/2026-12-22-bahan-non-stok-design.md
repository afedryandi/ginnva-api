# Rancangan: Bahan Non Stok di Memo Pengambilan

Tanggal: 22 Desember 2026. Status: menunggu persetujuan pemilik.

## Maksud

Permintaan atasan: barang tertentu dicatat jumlah pengambilannya hanya untuk diketahui. Stoknya tidak dipantau.

**Berhasil kalau:** admin memasukkan barang non stok di memo yang sama dengan bahan lain, dan jumlah yang diambil bisa dilihat per barang dan per periode.

**Bukan tujuan:** stok, HPP, nilai barang, peringatan stok menipis, opname, permohonan pembelian, dan kemasan bernomor untuk barang ini.

## Pendekatan yang dipertimbangkan

1. **Saklar "Non Stok" di Bahan Baku (dipilih).** Memakai memo, persetujuan, dan rekap yang sudah ada. Harus menjaga semua titik yang mengandaikan ada stok.
2. Isian teks bebas di memo. Cepat dibuat, tapi nama ketikan berbeda-beda sehingga rekap kacau.
3. Daftar barang terpisah. Menggandakan menu dan alur.

Pemilik menyetujui pengisian lewat memo, sama seperti bahan lain (22 Des 2026).

## Perilaku

- Data Bahan Baku mendapat saklar **Non Stok**.
- Bahan Non Stok dipilih di memo (aplikasi staff dan panel) lewat jalur pengajuan dan persetujuan yang sama.
- Stok tidak dicek, tidak dipotong, dan tidak ada baris Riwayat Keluar/Masuk.
- Tidak ada pengembalian, dan memo tidak dianggap "belum dikembalikan" karena baris ini.
- Di daftar pilihan memo, tulisan stok diganti **Non Stok**.
- Jumlah diisi dalam satuan barang. Kelipatan Pengambilan tetap berlaku kalau diisi.
- Koreksi jumlah dan hapus baris hanya mengubah catatan memo.
- Tidak muncul di Stok Opname, Catat Stok, Stok Terbuang, permohonan pembelian, peringatan stok menipis atau dead stock, dan nilai stok.
- Muncul di Export baris memo yang sudah ada, sebagai jumlah diambil.
- Saklar hanya bisa dinyalakan pada bahan yang belum punya riwayat stok dan bukan Bahan Pakai Bersama.

## Daftar barang awal

| Satuan | Barang |
|---|---|
| ml | Alkohol, HW 02-04, Plastic Protectant Exterior, Anti Jamur Kaca Cair |
| pcs | Refill cutter, Sarung tangan, Kuas detailing, Kuas brushing, Suntikan, Pad 143, Lap Microfiber, Sponge kotak, Pad kaca, Polishing Sponge red DA, Polishing Sponge yellow DA |
| roll | Masking Tape/Lakban Kertas, Double Tape 3M |
| pak | Tisu/Wypall |

Barang yang sudah terdaftar di panel tidak dibuat dobel. Kalau barang itu sudah punya riwayat stok, keputusannya ditanyakan dulu ke pemilik.

## Diserahkan ke pembuat

Nama kolom, cara menyaring di tiap layar, dan cara memasukkan daftar awal (manual di panel atau sekali jalan lewat server).

## Dampak rilis

Perlu migrasi, rilis API, dan build aplikasi baru. Aplikasi lama masih menampilkan stok 0 untuk barang ini, dan di sebagian layar jumlahnya bisa tidak bisa ditambah.
