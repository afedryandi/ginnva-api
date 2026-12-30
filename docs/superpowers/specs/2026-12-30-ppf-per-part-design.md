# PPF per part di ginnva.id/price

Tanggal: 2026-12-30. Sumber angka: `PPF per part.xlsx` dari pemilik.

## Tujuan

Sales bisa menghitung harga PPF untuk sebagian bodi mobil (bukan hanya Full Body) di tab PPF halaman `/price`, lalu mengirimnya ke invoice draf seperti sekarang.

Di luar cakupan: aplikasi mobile, halaman publik lain, harga part yang berbeda per produk atau per ukuran.

## Keputusan pemilik

- Harga part = harga Full Body (produk dan ukuran mobil) × 1,3 × persentase part.
- Total semua part 130% dari Full Body. Harga per part **tidak dibatasi** di harga Full Body.
- EV7 mengikuti Excel: L Rp 19.500.000 dan XXL Rp 26.500.000.

## Pendekatan

1. **Hitung dari persentase (dipakai).** Persentase 18 part dan pengali 1,3 disimpan di `config/ppf.php`. Perubahan harga di menu Produk otomatis ikut. Mengubah persentase perlu rilis.
2. Simpan tabel harga 340 angka. Bebas diubah satu per satu, tapi harus diisi ulang setiap harga Full Body berubah. Tidak dipakai.
3. Halaman pengaturan persentase di panel. Belum perlu selama persentasenya jarang berubah.

## Daftar part

| Kunci | Nama di layar | Persentase |
|---|---|---|
| hood | Kap Mesin | 12 |
| front_bumper | Bumper Depan | 10 |
| rear_bumper | Bumper Belakang | 10 |
| front_fender_left | Fender Depan Kiri | 4 |
| front_fender_right | Fender Depan Kanan | 4 |
| front_door_left | Pintu Depan Kiri | 4,5 |
| front_door_right | Pintu Depan Kanan | 4,5 |
| rear_door_left | Pintu Belakang Kiri | 4,5 |
| rear_door_right | Pintu Belakang Kanan | 4,5 |
| rear_fender_left | Fender Belakang Kiri | 13 |
| rear_fender_right | Fender Belakang Kanan | 13 |
| side_skirt_left | Side Skirt Kiri | 2 |
| side_skirt_right | Side Skirt Kanan | 2 |
| roof | Atap | 7 |
| liftgate | Pintu Bagasi | 4,4 |
| mirror_left | Spion Kiri | 0,3 |
| mirror_right | Spion Kanan | 0,3 |

Jumlahnya 17 part (kolom D sampai T di Excel), total 100%.

## Tampilan

Di tab PPF, setelah Produk PPF: pilihan **Full Body** (bawaan) atau **Per Part**. Per Part menampilkan daftar centang, tiap baris dengan harganya. Harga muncul setelah mobil dan produk dipilih. Diskon, Sub total, Total, nomor booking, dan tombol kirim tidak berubah. Ganti mobil, ganti ke Full Body, atau Reset mengosongkan centang.

## API

- `GET /api/pricelist/ppf`: tambahan `parts` (kunci, nama, persentase) dan `part_multiplier`.
- `POST /api/pricelist/invoice-ppf`: tambahan `parts` (daftar kunci, unik). Kosong atau tidak dikirim = Full Body, sama seperti sekarang.
- Server menghitung sendiri harganya: dibulatkan ke rupiah, per part.
- Invoice: satu baris per part, `PPF — {produk} — {part}`, catatan ukuran mobil. Kirim ulang ke booking yang sama mengganti semua baris PPF.

## Yang harus diperiksa saat dibangun

- Beberapa baris PPF dengan produk yang sama di satu invoice tidak mengganggu perhitungan garansi, stok, atau laporan penjualan.
- Kunci part yang tidak dikenal ditolak (422).

## Sesudah rilis

Ubah harga EV7 di menu Produk production (L dan XXL) sesuai Excel.
