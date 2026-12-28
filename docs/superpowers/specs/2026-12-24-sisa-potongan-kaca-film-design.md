# Sisa Potongan Roll Kaca Film

## Tujuan

Roll kaca film (30 m x 152 cm) dipotong dalam dua dimensi. Staff perlu tahu sisa mana yang masih ada, ukurannya, dan letaknya terhadap potongan yang sudah dipakai, supaya sisa itu dipakai lagi.

## Rancangan yang disetujui

- Staff hanya mengisi ukuran potongan yang dipakai (panjang x lebar, cm). Sistem menghitung sisanya.
- Satu tarikan bisa berisi satu potongan atau beberapa potongan bersebelahan selebar roll. Semua mulai dari ujung yang sama.
- Panjang roll berkurang sebesar potongan terpanjang di tarikan itu.
- Sisa bisa dipotong lagi dengan isian yang sama. Sisa lama jadi Terpakai, sisa baru dibuat.
- Kode sisa dari roll asal (`WF-001 #1`), ditulis di potongan fisiknya.
- Sisa terlalu kecil bisa dibuang.
- **Gambar** (permintaan 2026-12-24): potongan terpakai dan sisanya digambar, sebagai pratinjau sebelum simpan dan sebagai riwayat, di panel dan aplikasi staff.
- PPF tidak berubah (panjang saja).

## Cara yang dipertimbangkan

1. **Isi ukuran potongan, sistem menghitung sisa dan menggambarnya** (dipilih): isian sedikit, gambar selalu cocok dengan data.
2. Staff menggambar sendiri potongannya di layar: bebas, tapi lambat dan susah di HP.
3. Staff mengetik ukuran sisa: tanpa hitungan, tapi rawan tidak cocok dengan potongan yang dipakai.

## Bukan bagian ini

Optimasi tata letak otomatis, bentuk potongan selain persegi panjang, lebar roll selain 152 cm.

## Keputusan saya (mohon dicek)

- Memotong sisa dihitung seperti roll: strip samping tetap utuh sepanjang sisa asal.
- Sisa lama yang tidak punya ukuran tetap bisa dipakai dengan cara lama, tanpa gambar.
- Pemakaian sisa yang salah input bisa dibatalkan akses penuh, selama sisa turunannya belum dipakai.
