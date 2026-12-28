<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tur pengenalan panel admin
    |--------------------------------------------------------------------------
    | Disembunyikan dulu (keputusan 2026-10-12). Kodenya tetap ada; untuk menyalakan lagi isi FEATURE_ADMIN_TOUR=true di
    | .env lalu jalankan `php artisan config:cache`. Saat mati, jendela tur tidak tampil dan tautan "Ulangi tur" di halaman
    | Panduan ikut disembunyikan.
    */
    'admin_tour' => (bool) env('FEATURE_ADMIN_TOUR', false),

    /*
    |--------------------------------------------------------------------------
    | Jadwal Kerja (shift dan pola mingguan)
    |--------------------------------------------------------------------------
    | Dimatikan (keputusan pemilik 2026-10-17): Ginnva tidak memakai shift, karyawan mengikuti jam operasional toko. Menu Shift,
    | Jadwal Kerja, dan Kalender Jadwal di panel serta layar Jadwal Kerja di aplikasi staf disembunyikan; data dan kodenya tetap ada.
    | Absensi, telat, dan gaji tetap benar tanpa jadwal (jatuh ke jam buka toko). Untuk menyalakan lagi isi FEATURE_WORK_SCHEDULES=true di
    | .env lalu jalankan `php artisan config:cache`.
    */
    'work_schedules' => (bool) env('FEATURE_WORK_SCHEDULES', false),

    /*
    |--------------------------------------------------------------------------
    | Persediaan dan HPP di Buku Besar (Keuangan Fase 2)
    |--------------------------------------------------------------------------
    | Mati bawaan. Bila menyala: HPP tiap booking dijurnal otomatis (Debit 5100/5200, Kredit 1130/1131/1132) dan selisih Stok Opname dijurnal
    | ke Beban Kerugian Persediaan (6520). Nyalakan HANYA setelah saldo awal persediaan disinkronkan lewat tombol "Sinkronkan Persediaan" di
    | Rekonsiliasi Sub-Buku, kalau tidak akun persediaan menjadi negatif. Isi FEATURE_INVENTORY_GL=true di .env lalu `php artisan config:cache`.
    */
    'inventory_gl' => (bool) env('FEATURE_INVENTORY_GL', false),

    /*
    |--------------------------------------------------------------------------
    | Pendapatan diakui pada tanggal pekerjaan selesai (Penjualan Fase 3)
    |--------------------------------------------------------------------------
    | Mati bawaan: jurnal pendapatan booking bertanggal hari kasir menyimpan (perilaku lama). Bila menyala: bertanggal Booking::completed_at
    | selama tanggal itu tidak di masa depan dan periodenya masih terbuka (kalau tidak, hari ini, dengan catatan di deskripsi jurnal).
    | Nyalakan setelah kolom completed_at dicek terisi benar dan akuntan setuju. Isi FEATURE_REVENUE_ON_COMPLETION=true di .env.
    */
    'revenue_on_completion' => (bool) env('FEATURE_REVENUE_ON_COMPLETION', false),

    /*
    |--------------------------------------------------------------------------
    | Daftar harga kaca film membaca luas kaca dari database (Master Data Fase 2)
    |--------------------------------------------------------------------------
    | Mati bawaan: daftar merek, tipe, dan luas kaca (m²) di kalkulator Price List dibaca dari Google Sheet "Data Ukuran" seperti
    | sebelumnya. Bila menyala: dibaca dari tabel vehicle_glass_areas (menu Master Data > Luas Kaca). Nyalakan HANYA setelah impor dari
    | Sheet dicek lengkap dan benar. Harga produk (sheet "Harga") tidak ikut berpindah. Isi FEATURE_PRICELIST_FROM_DATABASE=true di .env.
    */
    'pricelist_from_database' => (bool) env('FEATURE_PRICELIST_FROM_DATABASE', false),

    /*
    |--------------------------------------------------------------------------
    | Modul Keuangan buatan sendiri (keputusan 2026-10-29: pembukuan memakai Accurate 5)
    |--------------------------------------------------------------------------
    | Mati bawaan: klaster Keuangan (jurnal, kas, anggaran, hutang/piutang, laporan keuangan) tidak tampil di panel, endpoint
    | /finance di aplikasi staf ditolak, jadwal otomatis keuangan tidak jalan, dan fitur lain (booking, refund, DP, penggajian,
    | pembelian, stok terbuang, penyusutan) TIDAK membuat jurnal. Kode dan tabel tetap ada; data lama tidak dihapus.
    | Untuk menyalakan lagi isi FEATURE_FINANCE=true di .env. Tes menyalakannya (phpunit.xml) supaya tes keuangan tetap berjalan.
    */
    'finance' => (bool) env('FEATURE_FINANCE', false),

    /*
    |--------------------------------------------------------------------------
    | Menu HR yang disembunyikan (keputusan pemilik 2026-10-29)
    |--------------------------------------------------------------------------
    | Mati bawaan; kode dan data tetap ada, dan menyala lagi dengan mengisi true di .env.
    |   FEATURE_K3                  Jenis APD, Pembagian APD, dan Kejadian K3 (belum ada kewajiban K3).
    |   FEATURE_PERFORMANCE_REVIEWS Penilaian Kinerja (skor per karyawan per periode).
    |   FEATURE_EMPLOYEE_TRAINING   Pelatihan Karyawan (catatan sertifikat karyawan; sertifikat installer tetap di Kompetensi Installer).
    | Ikut tersembunyi: layar "K3 & Penilaian" di aplikasi staf, butir terkait di Dasbor HR, dan panduannya.
    */
    'k3' => (bool) env('FEATURE_K3', false),
    'performance_reviews' => (bool) env('FEATURE_PERFORMANCE_REVIEWS', false),
    'employee_training' => (bool) env('FEATURE_EMPLOYEE_TRAINING', false),

    /*
    | Menu Karyawan lain yang disembunyikan (audit modul Karyawan, 2026-10-29), mati bawaan:
    |   FEATURE_SALARY_GRADES         Struktur & Skala Upah (dan pilihan Golongan Upah di form User).
    |   FEATURE_EMPLOYEE_CHECKLISTS   Checklist Masuk & Keluar dan Template Checklist (onboarding/offboarding).
    |   FEATURE_INSTALLER_UTILIZATION Utilisasi Installer (jam pekerjaannya hanya estimasi; Durasi Servis memakai jam nyata dari SPK).
    */
    'salary_grades' => (bool) env('FEATURE_SALARY_GRADES', false),
    'employee_checklists' => (bool) env('FEATURE_EMPLOYEE_CHECKLISTS', false),
    'installer_utilization' => (bool) env('FEATURE_INSTALLER_UTILIZATION', false),

    /*
    |--------------------------------------------------------------------------
    | Master Resep (keputusan pemilik 2026-11-03: tidak diperlukan)
    |--------------------------------------------------------------------------
    | Mati bawaan: menu Master Resep (bahan standar per produk) tidak tampil di panel dan tombol "Isi dari Master Resep" di Memo hilang.
    | Memo tetap diisi manual, dan stok tetap berkurang lewat Memo. Kode dan tabel resep tetap ada; data lama tidak dihapus.
    | Untuk menyalakan lagi isi FEATURE_MASTER_RESEP=true di .env.
    */
    'master_resep' => (bool) env('FEATURE_MASTER_RESEP', false),

    /*
    |--------------------------------------------------------------------------
    | Barang Habis Pakai dan Aset Tetap (keputusan pemilik 2026-11-13: tidak dipakai, fokus ke Bahan Baku)
    |--------------------------------------------------------------------------
    | Mati bawaan: menu Barang Habis Pakai, Riwayat Barang Habis Pakai, dan Aset Tetap tidak tampil di panel maupun aplikasi staf, dan
    | semua yang terkait ikut hilang: kartu di Dashboard Inventaris, pilihan jenis barang di Memo, Permohonan Pembelian, Stok Opname dan
    | Stok Terbuang, baris di laporan stok, pengingat perawatan aset, dan panduannya. Kode dan data tetap ada, tidak dihapus.
    | Untuk menyalakan lagi isi FEATURE_CONSUMABLES=true dan/atau FEATURE_ASSETS=true di .env. Tes menyalakannya (phpunit.xml).
    */
    'consumables' => (bool) env('FEATURE_CONSUMABLES', false),
    'assets' => (bool) env('FEATURE_ASSETS', false),

    /*
    |--------------------------------------------------------------------------
    | Laporan kembar (keputusan pemilik 2026-11-04)
    |--------------------------------------------------------------------------
    | Mati bawaan. Laporan Jenis Order = isi sama dengan Laporan Jasa, Laporan Voucher = isi sama dengan Laporan Promo, dan
    | Lap. Detail Persediaan tumpang tindih dengan Daftar Stok serta Riwayat Bahan Baku/Barang Habis Pakai. Kode dan data tetap ada.
    | Untuk menyalakan lagi isi FEATURE_REPORT_JENIS_ORDER, FEATURE_REPORT_VOUCHER, atau FEATURE_REPORT_PERSEDIAAN_DETAIL=true di .env.
    */
    'report_jenis_order' => (bool) env('FEATURE_REPORT_JENIS_ORDER', false),

    /*
    |--------------------------------------------------------------------------
    | Laporan Utilisasi Zona/Bay (keputusan pemilik 2026-11-16)
    |--------------------------------------------------------------------------
    | Mati bawaan: Ginnva tidak punya entitas bay, jadi laporannya disembunyikan dari menu (halaman, kode, dan data tetap ada; alamat
    | langsung tetap bisa dibuka oleh yang berhak). Untuk memunculkan lagi isi FEATURE_REPORT_BAY_ZONE=true di .env.
    */
    'report_bay_zone' => (bool) env('FEATURE_REPORT_BAY_ZONE', false),
    // Tautan Memo Barang ke Booking: mati dulu (2026-11-17), kolom booking di form, daftar, dan filter memo disembunyikan. Data dan kode tetap ada;
    // isi FEATURE_MEMO_BOOKING_LINK=true untuk menampilkannya lagi.
    'memo_booking_link' => (bool) env('FEATURE_MEMO_BOOKING_LINK', false),
    // SPK dan Memo baru WAJIB terikat ke booking (rombakan alur Booking, SPK, Memo, Fase 0, keputusan pemilik 2026-11-27): SPK harus dibuat dari booking,
    // memo harus dibuat dari SPK atau booking. Mati bawaan sampai aplikasi staf dengan alur barunya beredar, supaya aplikasi lama tidak terkunci; isi
    // FEATURE_BOOKING_REQUIRED_FOR_SPK_MEMO=true setelah build baru dirilis. Data lama dibiarkan.
    // Invoice draf dibuat otomatis saat booking dikonfirmasi (rombakan alur, Fase 3, keputusan pemilik 2026-12-16). Mati bawaan sampai aplikasi staf dengan
    // layar Invoice beredar; isi FEATURE_INVOICE_AUTO_DRAFT=true setelah itu. Booking yang sudah dikonfirmasi sebelumnya tidak dibuatkan.
    // Salin nilai invoice ke penjualan booking saat booking selesai (Fase 3, rancangan 2026-11-29): voucher, poin referral, dan rincian per layanan ikut
    // invoice. Mati bawaan; nyalakan bersama FEATURE_INVOICE_AUTO_DRAFT setelah build aplikasi baru beredar.
    // Checklist Selesai (Fase 4 rombakan alur): booking baru hanya bisa Selesai bila SPK sudah keluar, memo ditutup, dan invoice terbit. Berlaku untuk booking
    // yang dibuat pada atau sesudah tanggal ini (Y-m-d); kosong = mati (bawaan). Booking lama dibiarkan. Isi FEATURE_COMPLETION_CHECKLIST_FROM dengan tanggal
    // rilis build aplikasi baru.
    'completion_checklist_from' => env('FEATURE_COMPLETION_CHECKLIST_FROM') ?: null,
    'invoice_auto_draft' => (bool) env('FEATURE_INVOICE_AUTO_DRAFT', false),
    'booking_required_for_spk_memo' => (bool) env('FEATURE_BOOKING_REQUIRED_FOR_SPK_MEMO', false),
    // Koordinat GPS wajib saat foto di lokasi dinas luar dikirim dari aplikasi (keputusan pemilik 2026-12-18). Mati bawaan sampai aplikasi
    // dengan pembaca lokasi beredar, supaya versi lama tidak terkunci; isi FEATURE_FIELD_DUTY_COORDS_REQUIRED=true setelah build baru dirilis.
    // SPK wajib saat "Catat Pemakaian" roll dari aplikasi staf (keputusan pemilik 2026-12-20): pilih dari daftar atau ketik nomornya. Mati bawaan sampai
    // aplikasi dengan kolom SPK beredar (versi lama tidak punya kolomnya); isi FEATURE_USAGE_SPK_REQUIRED=true setelah build baru dirilis. Panel selalu mewajibkan.
    // PPF/WF (gulungan) lewat Memo Pengambilan/Pengembalian: mati bawaan (keputusan pemilik 2026-12-20). PPF/WF berdiri sendiri: keluar gudang lewat Catat Keluar
    // dan pemakaian lewat Catat Pemakaian per SPK; memo hanya untuk bahan baku. Pilihan PPF/WF hilang dari form memo (panel dan aplikasi), memo lama yang berisi
    // roll tetap terbaca. Isi FEATURE_MEMO_PPF_WF=true untuk menyalakan lagi.
    'memo_ppf_wf' => (bool) env('FEATURE_MEMO_PPF_WF', false),
    'usage_spk_required' => (bool) env('FEATURE_USAGE_SPK_REQUIRED', false),
    // Pemakaian roll kaca film wajib diisi sebagai ukuran potongan (keputusan pemilik 2026-12-24). Mati bawaan supaya aplikasi lama yang hanya mengirim meter
    // tetap diterima; isi FEATURE_WF_CUT_REQUIRED=true setelah build baru dirilis. Panel selalu meminta ukuran.
    'wf_cut_required' => (bool) env('FEATURE_WF_CUT_REQUIRED', false),
    // Foto AKHIR dinas luar (selain foto awal) wajib supaya dinas sehari penuh dianggap hadir (keputusan pemilik 2026-12-21). Mati bawaan sampai aplikasi
    // dengan tombol foto akhir beredar; isi FEATURE_FIELD_DUTY_END_PHOTO_REQUIRED=true setelah build baru dirilis. Foto akhir tetap bisa dikirim kapan pun.
    'field_duty_end_photo_required' => (bool) env('FEATURE_FIELD_DUTY_END_PHOTO_REQUIRED', false),
    'field_duty_coords_required' => (bool) env('FEATURE_FIELD_DUTY_COORDS_REQUIRED', false),
    'report_voucher' => (bool) env('FEATURE_REPORT_VOUCHER', false),
    'report_persediaan_detail' => (bool) env('FEATURE_REPORT_PERSEDIAAN_DETAIL', false),

    // Waktu Teramai Penjualan dan Waktu Teramai Produk (keputusan pemilik 2026-11-04): mengukur tanggal Proses Referral, bukan keramaian toko.
    // Keramaian terlihat di Kalender Kapasitas dan Reservasi & Utilisasi. Untuk menyalakan lagi isi FEATURE_REPORT_PEAK_TIME=true.
    'report_peak_time' => (bool) env('FEATURE_REPORT_PEAK_TIME', false),

    /*
    |--------------------------------------------------------------------------
    | Penggajian / Payroll (keputusan pemilik 2026-11-10)
    |--------------------------------------------------------------------------
    | Mati bawaan: gaji tidak dihitung di sistem ini. Menu Penggajian, Kategori Komponen Gaji, Aturan Potongan Absensi, dan Laporan
    | Karyawan (ringkasan dari slip gaji) tidak tampil di panel, layar Slip Gaji dan tab Gaji di aplikasi staf hilang, endpoint /payroll
    | ditolak (404), dan pengingat kelengkapan data menjelang payroll tidak jalan. Absensi, Alpha, telat, cuti, dan Laporan Komisi
    | Teknisi tetap berjalan; rekap absen per karyawan ada di Laporan Absensi (Export Rekap per Karyawan).
    | Kode, tabel, dan data slip lama tetap ada. Untuk menyalakan lagi isi FEATURE_PAYROLL=true di .env. Tes menyalakannya (phpunit.xml).
    */
    'payroll' => (bool) env('FEATURE_PAYROLL', false),

    /*
    |--------------------------------------------------------------------------
    | Pengajuan Lembur (keputusan pemilik 2026-11-13)
    |--------------------------------------------------------------------------
    | Mati bawaan: perusahaan belum memberlakukan lembur. Menu Pengajuan Lembur di panel, tile Lembur di layar Absensi aplikasi, jenis Lembur
    | di Pusat Persetujuan, endpoint /overtime-requests (404), kolom jam lembur di Export Rekap Absensi, serta teks panduan dan daftar
    | notifikasinya disembunyikan. Kode, tabel, dan data pengajuan lama tetap ada. Untuk menyalakan lagi isi FEATURE_OVERTIME_REQUESTS=true
    | di .env lalu `php artisan config:cache`. Tes menyalakannya (phpunit.xml).
    */
    'overtime_requests' => (bool) env('FEATURE_OVERTIME_REQUESTS', false),

    /*
    |--------------------------------------------------------------------------
    | Menu penjualan dan harga (keputusan pemilik 2026-12-16)
    |--------------------------------------------------------------------------
    | Mati bawaan: nilai uang (penjualan, refund, promo, harga) tidak dikelola di sistem ini kecuali lewat Invoice. Menu Persetujuan Transaksi,
    | Detail Penjualan, Dashboard Penjualan, Ringkasan Penjualan, Penjualan Per Periode, Penjualan Outlet, Penjualan Produk, Laporan Refund,
    | Laporan Pembatalan, Buku Pembayaran, Koefisien Harga, Perubahan Harga Terjadwal, Promo Total Pembelian, dan Laporan Promo tidak tampil
    | dan ditolak. Laporan Jenis Order, Laporan Voucher, dan Skala Upah punya saklar sendiri (juga mati bawaan). Kode, tabel, dan data tetap
    | ada. Untuk menyalakan lagi isi FEATURE_MONEY_MENUS=true di .env lalu `php artisan config:cache`. Tes menyalakannya (phpunit.xml).
    */
    'money_menus' => (bool) env('FEATURE_MONEY_MENUS', false),

    /*
    |--------------------------------------------------------------------------
    | Komisi installer (keputusan pemilik 2026-12-16)
    |--------------------------------------------------------------------------
    | Mati bawaan: perusahaan tidak memakai komisi installer. Laporan Komisi Installer dan Komisi Tetap, tab Tarif Layanan di data installer, dan
    | angka komisi di dashboard serta laporan tidak tampil. Kode, tabel, dan data tarif lama tetap ada. Untuk menyalakan lagi isi
    | FEATURE_INSTALLER_COMMISSION=true di .env lalu `php artisan config:cache`. Tes menyalakannya (phpunit.xml).
    */
    'installer_commission' => (bool) env('FEATURE_INSTALLER_COMMISSION', false),

];
