# Keluar/masuk gudang dan jual roll utuh

Tanggal: 2026-12-29. Disetujui pemilik di percakapan.

## Tujuan

Sistem hanya dipakai Ginnva House, jadi "alokasi ke toko" tidak perlu. Staff gudang mengeluarkan roll untuk dipotong lalu memasukkan sisanya lewat scan QR di
aplikasi. Roll utuh juga bisa dijual lewat invoice.

## Keputusan

1. Pilihan toko dibuang. Roll yang keluar otomatis tercatat di toko `Store::forQuotations()` (Ginnva House).
2. Tombol **Keluarkan dari Gudang** dan **Masukkan ke Gudang** ada di aplikasi dan panel (panel juga bisa banyak roll sekaligus).
3. Yang boleh: akun dengan menu PPF/WF dan hak ubah (staff gudang) serta akses penuh. Tidak ada role "gudang"; aturannya menu di Hak Akses.
4. Sisa meter tidak diketik; dihitung dari catatan pemakaian. Roll berstatus Habis atau Terjual tidak punya tombol.
5. Yang dijual hanya **roll utuh**: belum pernah dipakai (tanpa catatan pemakaian, sisa potongan, atau garansi; sisa meter sama dengan panjang total). Boleh masih di
   gudang atau sudah keluar.
6. Tanpa garansi. Hanya invoice **tanpa booking**. Harga diketik manual.
7. Draf tidak mengubah stok. Terbit: roll **Terjual**, barang berstatus keluar. Void: kembali ke keadaan semula.
8. Satu roll tidak bisa ada di dua invoice terbit. Pada invoice yang sudah terbit, baris roll tidak bisa ditambah, diganti, atau dihapus (Void lalu buat ulang).
9. Kode roll tercetak di PDF invoice.

## Di luar cakupan

Jual per meter, garansi roll terjual, harga bawaan per roll, menghapus data toko dari roll lama.

## Pendekatan

Baris roll di invoice yang sudah ada (dipilih) dibanding menu penjualan roll terpisah: pembayaran, PDF, void, dan Laporan Penjualan sudah ada di invoice.
