<?php

namespace App\Support;

use App\Exports\ActivityLogExport;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\BookingSaleLine;
use App\Models\User;
use App\Models\WarrantyMaintenanceSchedule;

/**
 * Isi halaman "Panduan Penggunaan" di panel admin: cara memakai sistem, ditulis dengan bahasa yang dipakai staf. Tiap panduan
 * punya daftar `menus` (nama class resource/halaman, tanpa namespace) -- panduan hanya ditampilkan ke staf yang punya akses ke
 * salah satu menu itu (akses penuh melihat semuanya). `menus` kosong = untuk semua.
 *
 * Isi harus mengikuti perilaku sistem yang sebenarnya (Panduan Fase 0, 2026-10-22). Angka dan label yang bisa berubah diambil dari
 * kode, bukan diketik ulang: tahap pengerjaan dari BookingMessage, jenis layanan dari BookingSaleLine, slot jam dari
 * config('booking.light_slots'), batas respons dari config('booking.confirm_sla_hours'), toleransi maintenance dari
 * WarrantyMaintenanceSchedule::GRACE_DAYS. GuideAccuracyTest menjaga keselarasan ini dan memastikan setiap istilah **tebal**
 * (nama tombol/menu) benar-benar ada sebagai label di kode.
 *
 * Teks tebal yang hanya ada di aplikasi staf (repositori terpisah, tidak bisa diperiksa tes ini) didaftarkan di MOBILE_LABELS
 * setelah diperiksa manual terhadap kode aplikasi.
 */
class GuideCatalog
{
    /** Label yang hanya ada di aplikasi staf; diperiksa manual terhadap kode aplikasi 2026-10-22. */
    public const MOBILE_LABELS = [
        'Booking yang Dilayani',
        '+ Tambah Booking',
        'Ambil Kemasan Ini',
        'Tambah ke Daftar (barang lain)',
        'Absen Masuk',
        'Absen Keluar',
        'Konfirmasi Booking',
        'Tetapkan Lama Pengerjaan',
        'Selesaikan Booking',
        'Ubah Jadwal',
        'Ajukan Izin/Cuti',
        'Akses chat booking',
        'Periksa',
        'Aksi',
        'Ajukan Lembur',
        'Ajukan Dinas Luar',
        'Cek Jarak Saya ke Toko',
        'Detail Pengerjaan',
        'K3 & Penilaian',
        'Saya Sudah Membaca',
        'Simpan Kondisi Kendaraan',
        'Simpan Perubahan',
        'Download Slip Gaji (PDF)',
        'Installer (bisa lebih dari satu)',
        'Kirim Hasil QC',
    ];

    /** Halaman yang tidak perlu panduan sendiri (halaman Panduan itu sendiri). */
    public const NO_GUIDE_NEEDED = ['Panduan'];

    /**
     * Kelompok panduan, berurutan seperti tampil di halaman Panduan dan aplikasi staf. Panduan per peran paling atas karena itulah titik
     * mulai tiap staf; daftar yang tampil sudah disaring menurut peran dan akses, jadi staf hanya melihat kelompok yang ada isinya.
     */
    public const CATEGORIES = [
        'peran' => 'Mulai dari peran',
        'layanan' => 'Per layanan',
        'booking' => 'Booking dan penjualan',
        'pelanggan' => 'Pelanggan, produk, dan promosi',
        'keuangan' => 'Keuangan',
        'karyawan' => 'Karyawan',
        'inventaris' => 'Inventaris dan stok',
        'marketing' => 'Marketing dan konten',
        'laporan' => 'Dashboard dan laporan',
        'sistem' => 'Sistem dan pengaturan',
        'referensi' => 'Referensi',
    ];

    /** Panduan => kelompok. Panduan baru WAJIB ditambahkan di sini (dijaga tes). */
    public const CATEGORY_BY_ID = [
        'installer-mulai' => 'peran', 'installer-pekerjaan' => 'peran', 'installer-hr' => 'peran', 'leader-harian' => 'peran',
        'store-manager-harian' => 'peran', 'admin-toko-harian' => 'peran', 'finance-harian' => 'peran', 'hr-harian' => 'peran',
        'direksi-harian' => 'peran',
        'layanan-ppf' => 'layanan', 'layanan-kaca-film' => 'layanan', 'layanan-detailing' => 'layanan', 'layanan-premium-wash' => 'layanan',
        'booking' => 'booking', 'spk' => 'booking', 'quotation-lead' => 'booking', 'invoice' => 'booking', 'penjualan' => 'booking',
        'teknisi' => 'booking', 'tanggal-tidak-tersedia' => 'booking', 'review-toko' => 'booking', 'pengaturan-booking' => 'booking',
        'garansi-maintenance' => 'booking',
        'pelanggan' => 'pelanggan', 'katalog-produk' => 'pelanggan', 'poin-promo' => 'pelanggan', 'reward-voucher' => 'pelanggan',
        'approval' => 'keuangan', 'transaksi-keuangan' => 'keuangan', 'kas-bank' => 'keuangan', 'jurnal-bagan-akun' => 'keuangan',
        'hutang-piutang' => 'keuangan', 'tutup-periode' => 'keuangan', 'anggaran' => 'keuangan', 'laporan-keuangan' => 'keuangan',
        'absensi' => 'karyawan', 'karyawan-akun' => 'karyawan', 'cuti-kontrak' => 'karyawan', 'penggajian' => 'karyawan',
        'k3-kinerja' => 'karyawan', 'hr-laporan' => 'karyawan', 'kebijakan-checklist' => 'karyawan',
        'stok' => 'inventaris', 'aset-tetap' => 'inventaris', 'permohonan-pembelian' => 'inventaris', 'riwayat-stok-dashboard' => 'inventaris',
        'lead-inquiry-kemitraan' => 'marketing', 'konten-beranda' => 'marketing', 'galeri-izin-foto' => 'marketing', 'klaim-bukti' => 'marketing',
        'dashboard' => 'laporan', 'laporan-penjualan' => 'laporan', 'laporan-operasional' => 'laporan', 'laporan-pelanggan-poin' => 'laporan',
        'laporan-persediaan' => 'laporan', 'laporan-karyawan' => 'laporan', 'analisa-laporan' => 'laporan',
        'kirim-notifikasi' => 'sistem', 'riwayat-notifikasi' => 'sistem', 'master-data' => 'sistem', 'histori-aktivitas' => 'sistem',
        'istilah' => 'referensi',
    ];

    /** Versi isi panduan dan tanggal terakhir isinya dicocokkan dengan kode; tiap panduan bisa menimpa lewat kunci `version` dan `reviewed_at`. */
    public const VERSION = '1.0';

    public const REVIEWED_AT = '2026-12-15';

    /** Panduan yang terakhir ditinjau lebih lama dari ini diberi penanda "perlu ditinjau ulang". */
    public const REVIEW_INTERVAL_DAYS = 180;

    /** Panduan sudah lewat masa tinjau? Dasarnya tanggal tinjau terakhir panduan itu. */
    public static function isOverdue(array $guide, ?\Carbon\CarbonInterface $now = null): bool
    {
        $reviewed = \Illuminate\Support\Carbon::parse($guide['reviewed_at'] ?? self::REVIEWED_AT);

        return $reviewed->copy()->addDays(self::REVIEW_INTERVAL_DAYS)->lt($now ?? now());
    }

    /**
     * Menempelkan catatan perusahaan (GuideNote) ke tiap panduan pada kunci `note` (null bila tidak ada). Satu kueri; dilewati bila
     * tabelnya belum ada (mis. basis data yang belum dimigrasi).
     *
     * @param  array<int, array<string, mixed>>  $guides
     * @return array<int, array<string, mixed>>
     */
    public static function withNotes(array $guides): array
    {
        $notes = \Illuminate\Support\Facades\Schema::hasTable('guide_notes')
            ? \App\Models\GuideNote::query()->pluck('body', 'guide_id')->all()
            : [];

        return array_map(fn (array $guide) => $guide + ['note' => $notes[$guide['id']] ?? null], $guides);
    }

    /**
     * Panduan umum yang juga berlaku untuk akun tanpa akses panel (installer). Selain ini installer hanya mendapat panduan ber-`audience`
     * installer (ditulis dari sudut pandang layar aplikasi). Akun tanpa batas `menu_access` dianggap berhak atas semua menu, jadi tanpa
     * daftar ini installer akan melihat panduan keuangan dan HR; panduan Booking dan layanan juga tidak cocok karena menjelaskan aksi
     * leader (konfirmasi, chat, QC, serah terima) yang ditolak untuk installer.
     */
    public const APP_ONLY_GUIDE_IDS = ['absensi', 'istilah'];

    /** Panduan yang hanya bermakna bila modul Keuangan menyala (FEATURE_FINANCE). 'approval' tidak termasuk: itu Persetujuan Transaksi (Booking). */
    public const FINANCE_GUIDE_IDS = [
        'transaksi-keuangan', 'kas-bank', 'jurnal-bagan-akun', 'hutang-piutang', 'tutup-periode', 'anggaran', 'laporan-keuangan', 'finance-harian',
    ];

    /**
     * Panduan yang boleh dilihat user ini: akses penuh melihat semua, staf panel melihat panduan modul yang bisa diaksesnya, dan akun
     * tanpa akses panel hanya APP_ONLY_GUIDE_IDS. Dipakai halaman Panduan di panel dan API aplikasi staf supaya keduanya sama.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forUser(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $canUsePanel = $user->canAccessStaffArea();

        $visible = array_values(array_filter(self::all(), function (array $guide) use ($user, $canUsePanel) {
            // Modul Keuangan mati (FEATURE_FINANCE): panduannya tidak ditampilkan karena menunya tidak ada.
            if (! config('features.finance') && in_array($guide['id'], self::FINANCE_GUIDE_IDS, true)) {
                return false;
            }

            // Payroll mati (FEATURE_PAYROLL): panduan Penggajian bulanan tidak ditampilkan karena menunya tidak ada.
            if (! config('features.payroll') && $guide['id'] === 'penggajian') {
                return false;
            }

            // Menu K3, Penilaian Kinerja, dan Pelatihan Karyawan disembunyikan (config/features.php): panduannya ikut hilang bila ketiganya mati.
            if ($guide['id'] === 'k3-kinerja' && ! (config('features.k3') || config('features.employee_training') || config('features.performance_reviews'))) {
                return false;
            }

            if (isset($guide['audience'])) {
                return $user->hasRole($guide['audience']) || $user->isFullAccess();
            }

            // Panduan untuk tugas tanpa role sendiri (mis. HR): hanya akun yang menunya DICENTANG eksplisit. Daftar menu kosong (null) berarti
            // semua menu terbuka, dan itu tidak boleh membuat panduan ini muncul di semua staf.
            if (isset($guide['audience_menus'])) {
                return $user->isFullAccess()
                    || (is_array($user->menu_access) && array_intersect($guide['audience_menus'], $user->menu_access) !== []);
            }

            if (! $canUsePanel) {
                return in_array($guide['id'], self::APP_ONLY_GUIDE_IDS, true);
            }

            // `open`: terbuka untuk semua staf panel walau menunya tidak ada di daftar Akses Menu (mis. Dashboard utama).
            return $guide['menus'] === []
                || ($guide['open'] ?? false)
                || $user->isFullAccess()
                || collect($guide['menus'])->contains(fn (string $menu) => $user->hasMenuAccess($menu));
        }));

        // Urut menurut kelompok (urutan CATEGORIES); di dalam kelompok tetap urutan katalog.
        $order = array_flip(array_keys(self::CATEGORIES));
        usort($visible, fn (array $a, array $b) => ($order[$a['category']] ?? 999) <=> ($order[$b['category']] ?? 999));

        return self::withNotes($visible);
    }

    /**
     * @return array<int, array{id: string, title: string, summary: string, menus: array<int, string>, steps: array<int, string>, tips: array<int, string>}>
     */
    public static function all(): array
    {
        return self::withoutHiddenInventory(self::allRaw());
    }

    /**
     * Barang Habis Pakai dan Aset Tetap dimatikan lewat saklar fitur (config/features.php, 2026-11-13): panduan Aset Tetap tidak
     * ditampilkan, menunya dicabut dari daftar menu panduan lain, dan kalimat yang menyebutnya disesuaikan.
     *
     * @param  array<int, array<string, mixed>>  $guides
     * @return array<int, array<string, mixed>>
     */
    private static function withoutHiddenInventory(array $guides): array
    {
        $consumables = (bool) config('features.consumables');
        $assets = (bool) config('features.assets');

        if ($consumables && $assets) {
            return $guides;
        }

        $join = fn (array $names) => count($names) <= 1 ? ($names[0] ?? '') : (count($names) === 2 ? "{$names[0]} atau {$names[1]}" : implode(', ', array_slice($names, 0, -1)) . ', atau ' . end($names));
        $tail = fn (array $parts) => $parts === [] ? '' : (count($parts) === 1 ? ", dan {$parts[0]}" : ', ' . implode(', ', array_slice($parts, 0, -1)) . ', dan ' . end($parts));
        $types = array_values(array_filter(['Bahan Baku', $consumables ? 'Barang Habis Pakai' : null, $assets ? 'Aset Baru' : null, 'Lainnya']));
        $dashboardParts = array_values(array_filter([$consumables ? '**Barang Habis Pakai Perlu Perhatian**' : null, $assets ? '**Aset Bermasalah** (rusak, diperbaiki, hilang)' : null]));

        $replace = [];

        if (! $consumables) {
            $replace += [
                '**Produk PPF/WF** (gulungan film), **Daftar Bahan Baku**, dan **Barang Habis Pakai**, dan riwayat pergerakannya di halaman Riwayat (keluar/masuk, bahan baku, barang habis pakai)'
                    => '**Produk PPF/WF** (gulungan film) dan **Daftar Bahan Baku**, dan riwayat pergerakannya di halaman Riwayat (keluar/masuk dan bahan baku)',
                '(ikon papan di menu Bahan Baku dan Barang Habis Pakai)' => '(ikon papan di menu Bahan Baku)',
                'Pada data Bahan Baku dan Barang Habis Pakai, isi' => 'Pada data Bahan Baku, isi',
                'per bahan baku dan barang habis pakai untuk satu rentang tanggal' => 'per bahan baku untuk satu rentang tanggal',
                'ikon grafik di menu Bahan Baku dan Barang Habis Pakai membuka' => 'ikon grafik di menu Bahan Baku membuka',
                '**Riwayat Keluar/Masuk** (produk film), **Riwayat Bahan Baku**, dan **Riwayat Barang Habis Pakai** adalah' => '**Riwayat Keluar/Masuk** (produk film) dan **Riwayat Bahan Baku** adalah',
                'Pada riwayat bahan baku dan barang habis pakai, **Cek' => 'Pada riwayat bahan baku, **Cek',
                'bahan baku dan barang habis pakai: **Terpakai**' => 'bahan baku: **Terpakai**',
                'merinci pergerakan stok bahan baku dan barang habis pakai dalam rentang' => 'merinci pergerakan stok bahan baku dalam rentang',
            ];
        }

        $replace += [
            ', **Barang Habis Pakai Perlu Perhatian**, dan **Aset Bermasalah** (rusak, diperbaiki, hilang)' => $tail($dashboardParts),
            '(Bahan Baku, Barang Habis Pakai, Aset Baru, atau Lainnya)' => '(' . $join($types) . ')',
            '(total, bahan baku, barang habis pakai, aset)' => '(total, bahan baku' . ($consumables ? ', barang habis pakai' : '') . ($assets ? ', aset' : '') . ')',
        ];

        if (! $assets) {
            $replace += [
                '**Barang** (atau **Nama Barang / Aset yang Diminta** untuk aset baru; untuk **Lainnya**' => '**Barang** (untuk **Lainnya**',
            ];
        }

        if (! $consumables && ! $assets) {
            $replace += ['Mengajukan pembelian bahan, barang habis pakai, atau aset;' => 'Mengajukan pembelian bahan;'];
        }

        $hiddenMenus = array_merge($consumables ? [] : ['ConsumableItemResource', 'ConsumableItemMovementResource'], $assets ? [] : ['AssetResource']);
        $scrub = fn ($text) => is_string($text) ? strtr($text, $replace) : $text;

        $result = [];

        foreach ($guides as $guide) {
            if (! $assets && $guide['id'] === 'aset-tetap') {
                continue;
            }

            $guide['summary'] = $scrub($guide['summary'] ?? '');
            $guide['menus'] = array_values(array_diff($guide['menus'] ?? [], $hiddenMenus));
            $guide['steps'] = array_map($scrub, $guide['steps'] ?? []);
            $guide['tips'] = array_map($scrub, $guide['tips'] ?? []);
            $result[] = $guide;
        }

        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    private static function allRaw(): array
    {
        // Gaji tidak dihitung di sistem ini bila FEATURE_PAYROLL mati (keputusan pemilik 2026-11-10): teks yang menyebut slip gaji menyesuaikan.
        $payroll = (bool) config('features.payroll');
        // Lembur belum diberlakukan (FEATURE_OVERTIME_REQUESTS mati, keputusan pemilik 2026-11-13): menu dan teks lembur ikut hilang.
        $overtime = (bool) config('features.overtime_requests');
        $sla = (int) config('booking.confirm_sla_hours', 4);
        $promoMax = (int) config('marketing.promo_max_campaigns_per_week', 2);
        $quietHours = QuietHours::label();
        $exportMax = number_format(ActivityLogExport::$maxRows, 0, ',', '.');
        $slots = implode(', ', (array) config('booking.light_slots', []));
        $services = implode(', ', BookingSaleLine::SERVICE_TYPES);
        $kacaFilmStages = implode(' → ', array_values(BookingMessage::PRODUCT_STAGES['kaca_film']));
        $ppfStages = implode(' → ', array_values(BookingMessage::PRODUCT_STAGES['ppf']));
        $sharedStages = implode(' → ', array_values(BookingMessage::SHARED_STAGES));
        $graceDays = WarrantyMaintenanceSchedule::GRACE_DAYS;
        $photoMonths = (int) config('booking.photo_retention_months', 24);

        $guides = [
            [
                'id' => 'booking',
                'title' => 'Booking: dari masuk sampai selesai',
                'summary' => "Alur satu booking untuk keempat layanan ({$services}) dari pesanan sampai serah terima. Langkah di lapangan dikerjakan di aplikasi karyawan; pengaturan dan pencatatan penjualan di panel.",
                'menus' => ['BookingResource', 'CapacityCalendar', 'BookingServiceTypeResource'],
                'steps' => [
                    "Pesanan masuk. Pelanggan memesan lewat aplikasi: pilih layanan, toko, dan tanggal (untuk Detailing dan Premium Wash wajib memilih jam). Karyawan juga bisa membuatnya di panel untuk pelanggan dari WhatsApp atau yang datang langsung. Status **Pending**; toko diharapkan merespons dalam {$sla} jam.",
                    'Konfirmasi di aplikasi karyawan (Store Manager, direksi, super admin, atau karyawan toko dengan akses menu Booking seperti Leader installer): periksa kapasitas, isi lama pengerjaan (hari kerja) kalau perlu, lalu **Konfirmasi Booking**. Status menjadi **Confirmed** dan slot toko terkunci. Angka hari di sini hanya perkiraan internal untuk mengunci kalender; pelanggan belum melihatnya sampai lama pengerjaan ditetapkan dari SPK. Kalau ada installer yang cuti atau libur pada tanggal itu, muncul peringatan (tidak memblokir konfirmasi).',
                    'Store Manager atau direksi menugaskan installer yang mengerjakan (satu atau lebih). Di aplikasi, sheet **Assignment Booking** punya sakelar **Akses chat booking** per installer: bawaannya mati, dan kalau dinyalakan installer itu ikut chat booking tersebut (teks, foto, dan tahap). Penugasan tercatat di riwayat aktivitas.',
                    'Saat unit datang, ambil foto penerimaan kendaraan dari empat sudut (depan, belakang, kiri, kanan) dan foto kerusakan yang sudah ada (maksimal 10, wajib diberi keterangan). Leader installer membuat **SPK** (inspeksi kendaraan) sebelum pengerjaan; installer melengkapinya dari booking yang ditugaskan kepadanya.',
                    "Progres ditandai lewat **Update Tahap** (tombol di Ringkasan booking, atau lewat menu **Aksi**) per tahap, boleh dengan foto; pelanggan mendapat notifikasi di setiap tahap. Tahap hanya bisa maju. Kaca Film: {$kacaFilmStages}. PPF: {$ppfStages}. Booking Kaca Film + PPF punya dua jalur tahap. Tahap bersama untuk semua layanan: {$sharedStages}. Detailing dan Premium Wash tidak punya tahap pengerjaan: setelah dikerjakan langsung ke Quality Check.",
                    'Buka **Update Tahap** dan tekan **Periksa** pada baris Quality Check (semua produk yang dipesan harus sudah sampai tahap terakhirnya) untuk mengisi checklist QC layanan itu; pemeriksanya Leader, Store Manager, atau akses penuh, bukan orang yang mengerjakan unit. Semua butir harus dijawab dan butir yang tidak lulus wajib diberi catatan. Kalau lulus, tahap Quality Check tertandai otomatis, booking ditandai **Siap Diambil**, dan pelanggan diberi tahu. Kalau tidak lulus, tahap tidak berubah dan serah terima belum terbuka.',
                    'Serah terima unit (baru terbuka setelah QC lulus; server menolak pencatatan sebelum itu): catat bahwa petunjuk perawatan sudah disampaikan. Untuk PPF dan Kaca Film tanda tangan basah di kertas wajib diterima (untuk Detailing dan Premium Wash opsional); sistem hanya mencatat bahwa tanda tangan sudah diterima. Foto akhir dan catatan boleh ditambahkan. Dicatat sekali per booking.',
                    'Terakhir, **Selesaikan Booking**. Status menjadi **Completed** dan tercatat di riwayat booking pelanggan. Syaratnya tahap Quality Check sudah ditandai.',
                    'Setelah selesai dan invoice terbit, nilai penjualan booking ikut invoice (lihat panduan Penjualan).',
                ],
                'tips' => [
                    'Kewajiban lulus QC dan mencatat serah terima sebelum booking boleh diselesaikan bisa dinyalakan admin sistem. Kalau menyala dan syaratnya belum terpenuhi, tombol Selesaikan Booking menolak dengan pesan yang menjelaskan apa yang kurang.',
                    "Kapasitas ada dua jenis. Layanan berat (PPF, Kaca Film) dihitung per hari; layanan ringan (Detailing, Premium Wash) dihitung per jam dengan slot {$slots}. Booking campuran dihitung sebagai berat. Tanggal yang penuh atau toko libur tidak bisa dipilih. Kapasitas harian diatur di Kalender Kapasitas & Libur; kapasitas per slot jam diatur di form Toko.",
                    'Yang boleh chat dengan pelanggan: leader installer, store manager, dan direksi. Installer tidak ikut chat, kecuali diberi **Akses chat booking** lewat Assignment (per booking: teks, foto, dan tahap). Nama pengirim di chat mengikuti jabatan: Ginnva Management (akses penuh), Store Manager (nama toko), Leader Installer, Tim Instalasi, atau Admin Toko (nama toko).',
                    'Pelanggan bisa mengajukan ganti tanggal atau pembatalan; karyawan menyetujui atau menolak di kartu pengajuan pada booking. Karyawan juga bisa memindahkan tanggal lewat **Ubah Jadwal**.',
                    'Pelanggan tidak datang: Store Manager atau akses penuh bisa menandai tidak datang kalau booking sudah Confirmed, tanggalnya sudah tiba, dan pengerjaan belum dimulai. Booking menjadi **Cancelled**, slot terlepas, dan DP yang sudah diterima dikembalikan penuh.',
                    'Pelanggan menerima pengingat otomatis H-2, H-1, dan pagi hari-H. Teks kebijakan pembatalan yang tampil di aplikasi diatur admin di Operasional, Teks Aplikasi.',
                    'Booking yang sudah dibatalkan atau selesai tidak bisa diaktifkan lagi.',
                    'Setelah dikonfirmasi, data inti booking terkunci di form Ubah: pelanggan, kendaraan, jenis layanan, produk, toko, tanggal, dan jam. Installer, catatan, dan status tetap bisa diubah. Untuk ganti jadwal, pakai **Pindah Jadwal** di halaman booking (alasan wajib, pelanggan diberi tahu). Salah input lain hanya bisa dikoreksi akses penuh lewat **Buka kunci data** dengan alasan yang tercatat di Riwayat Aktivitas.',
                    'Layar foto penerimaan, Quality Check, dan serah terima ada di aplikasi karyawan versi terbaru. Kalau tidak terlihat di aplikasi, perbarui aplikasi karyawan.',
                    'Surat izin keluar kendaraan: setelah Quality Check lulus (Siap Diambil) atau booking Completed, kasir atau admin (role Admin dan SPV Finance) menekan **Surat Izin Keluar** di menu baris booking atau di halaman booking aplikasi, lalu mengisi nama pengambil dan hubungannya dengan pemilik. Kode 6 angka dikirim ke pemilik mobil lewat aplikasi dan email; kasir juga menekan tombol WhatsApp yang muncul supaya pemilik cepat tahu (kalau pemilik tidak punya akun aplikasi dan email, hanya lewat tombol ini), dan kode tidak ditampilkan di layar. Surat berlaku 48 jam. Pengambil menyebut kode itu ke penjaga, yang memasukkannya di aplikasi sebelum mobil keluar. Kode berlaku 24 jam, terkunci setelah 5 kali salah, dan satu kali pakai.',
                    'Penjaga yang boleh memeriksa kode: leader installer dan akses penuh otomatis; akun lain dicentang di Akses Menu dengan **Verifikasi Surat Izin Keluar**. Akun yang menerbitkan surat tidak bisa memeriksa kodenya sendiri. Surat bisa dibatalkan (**Batalkan Surat Izin Keluar**), dan menerbitkan ulang otomatis membatalkan surat lama. Serah Terima Unit baru bisa dicatat setelah surat izin keluar terverifikasi oleh penjaga.',
                ],
            ],
            [
                'id' => 'layanan-ppf',
                'title' => 'Layanan PPF: langkah di sistem',
                'summary' => 'Yang dikerjakan karyawan di sistem untuk satu pekerjaan PPF, dari pesanan sampai garansi dan maintenance. Alur umum ada di panduan Booking; di sini hanya hal yang khusus PPF.',
                'menus' => ['BookingResource', 'WarrantyResource', 'InventoryItemResource'],
                'steps' => [
                    'PPF adalah layanan berat: memakai kapasitas harian toko dan bisa berlangsung beberapa hari. Saat **Konfirmasi Booking**, isi lama pengerjaan (hari kerja); sistem memeriksa seluruh hari kerja dalam rentang itu, dan tanggal mulai yang hari lanjutannya penuh tidak bisa dipilih.',
                    'Siapkan unit: tugaskan installer, ambil foto penerimaan (empat sudut), catat kerusakan cat yang sudah ada sebagai foto kerusakan lengkap dengan keterangannya, dan buat **SPK**.',
                    'Catat gulungan film yang dipakai: di menu **Produk PPF/WF** pilih gulungannya lalu **Catat Pemakaian**; nomor SPK pekerjaannya wajib diisi (ketik, atau pilih dari daftar lewat tanda panah). Untuk produk yang diatur **Wajib Lacak Roll (Batch Number)** di **Daftar Produk**, SPK baru bisa ditandai selesai setelah pemakaian roll dicatat.',
                    "Kirim progres lewat **chat booking** pada tahap {$ppfStages}. Pada booking PPF + Kaca Film, tahap PPF berjalan di jalur kedua. Tahap Detailing di jalur ini adalah salah satu tahap pengerjaan PPF, bukan pemesanan layanan Detailing.",
                    'Tekan **Periksa** pada baris Quality Check di **Update Tahap**, lalu isi checklist QC PPF. Butir bawaannya: tidak ada gelembung atau debu di bawah film, tepi dan sudut rapi dan menempel kuat, tidak ada kerutan atau potongan salah, bodi dan kaca bersih dari sisa larutan, tidak ada baret baru pada cat. Akses penuh bisa mengubah butirnya di menu **Checklist QC**.',
                    'Serah terima: sampaikan petunjuk perawatan dan terima tanda tangan basah di kertas (wajib untuk PPF), lalu **Selesaikan Booking**.',
                    'Buat **Garansi** (atau minta pelanggan mendaftarkannya di aplikasi): pilih kategori PPF, isi plat nomor, tipe mobil, seri produk, **Posisi Pemasangan** (penuh atau sebagian, dengan keterangan area), dan **Kode Gulungan** (isi kode kedua kalau satu gulungan tidak cukup). Isi **Kuota Maintenance** dan **Interval Maintenance** kalau garansi menawarkan maintenance.',
                    'Garansi dari pelanggan menunggu **review**; setelah disetujui, jadwal maintenance berjalan otomatis (lihat panduan Garansi dan Maintenance PPF). ' . ('Penjualannya mengikuti invoice booking dengan baris layanan PPF.'),
                ],
                'tips' => [
                    'Booking PPF + Kaca Film: Quality Check baru bisa ditandai setelah KEDUA produk sampai tahap terakhirnya.',
                    'Kode gulungan tetap muncul di pilihan garansi mobil berikutnya sampai ditandai habis lewat **Tandai Habis** di menu **Produk PPF/WF**.',
                    "Foto penerimaan, foto akhir serah terima, dan foto progres booking yang sudah selesai atau batal dihapus otomatis setelah {$photoMonths} bulan. Simpan bukti yang perlu lebih lama di tempat lain.",
                    'Garansi dan jadwal maintenance hanya ada untuk PPF dan Kaca Film.',
                ],
            ],
            [
                'id' => 'layanan-kaca-film',
                'title' => 'Layanan Kaca Film: langkah di sistem',
                'summary' => 'Yang dikerjakan karyawan di sistem untuk satu pekerjaan Kaca Film, dari pesanan sampai garansi. Alur umum ada di panduan Booking; di sini hanya hal yang khusus Kaca Film.',
                'menus' => ['BookingResource', 'WarrantyResource', 'InventoryItemResource'],
                'steps' => [
                    'Kaca Film adalah layanan berat: memakai kapasitas harian toko. Saat **Konfirmasi Booking**, isi lama pengerjaan (hari kerja) kalau perlu.',
                    'Siapkan unit: tugaskan installer, ambil foto penerimaan (empat sudut) dan foto kerusakan yang sudah ada, lalu buat **SPK**.',
                    'Catat gulungan film yang dipakai: di menu **Produk PPF/WF** pilih gulungannya lalu **Catat Pemakaian**; nomor SPK pekerjaannya wajib diisi (ketik, atau pilih dari daftar lewat tanda panah). Untuk produk yang diatur **Wajib Lacak Roll (Batch Number)** di **Daftar Produk**, SPK baru bisa ditandai selesai setelah pemakaian roll dicatat.',
                    "Kirim progres lewat **chat booking** pada tahap {$kacaFilmStages}. Pada booking Kaca Film + PPF, tahap Kaca Film berjalan di jalur pertama dan PPF di jalur kedua.",
                    'Tekan **Periksa** pada baris Quality Check di **Update Tahap**, lalu isi checklist QC Kaca Film. Butir bawaannya: tidak ada gelembung, debu, atau goresan pada film, tepi film rapi dan merata di semua kaca, kaca bersih tanpa sisa larutan, semua kaca naik-turun normal, defogger dan sensor tidak terganggu. Akses penuh bisa mengubah butirnya di menu **Checklist QC**.',
                    'Serah terima: sampaikan petunjuk perawatan dan terima tanda tangan basah di kertas (wajib untuk Kaca Film), lalu **Selesaikan Booking**.',
                    'Buat **Garansi** (atau minta pelanggan mendaftarkannya di aplikasi): pilih kategori Window Film, isi plat nomor, tipe mobil, dan seri produk. Di bagian Detail Instalasi isi **Kode Gulungan — Kaca Depan** dan, kalau mobil ini juga dipasang di posisi itu, **Kode Gulungan — Kaca Samping & Belakang**. Pilihan hanya menampilkan gulungan yang terdaftar untuk posisi itu.',
                    'Garansi dari pelanggan menunggu **review**. ' . ('Penjualannya mengikuti invoice booking dengan baris layanan Kaca Film.'),
                ],
                'tips' => [
                    'Satu gulungan kaca film dipakai untuk banyak mobil (sekitar 30) dan tetap muncul di pilihan garansi sampai ditandai habis lewat **Tandai Habis** di menu **Produk PPF/WF**.',
                    'Kaca Film tidak memakai kuota maintenance; kuota dan interval maintenance hanya untuk garansi PPF.',
                    "Foto penerimaan, foto akhir serah terima, dan foto progres booking yang sudah selesai atau batal dihapus otomatis setelah {$photoMonths} bulan.",
                ],
            ],
            [
                'id' => 'layanan-detailing',
                'title' => 'Layanan Detailing: langkah di sistem',
                'summary' => 'Yang dikerjakan karyawan di sistem untuk satu pekerjaan Detailing. Detailing adalah layanan ringan dengan jalur yang lebih singkat daripada PPF dan Kaca Film.',
                'menus' => ['BookingResource', 'BookingServiceTypeResource'],
                'steps' => [
                    "Detailing adalah layanan ringan: pelanggan wajib memilih jam, kapasitas dihitung per jam (slot {$slots}; jumlah per slot diatur di form Toko), dan tidak memakai kapasitas harian layanan berat. Harga paket tetap untuk semua ukuran kendaraan.",
                    'Konfirmasi dengan **Konfirmasi Booking**, lalu tugaskan installer.',
                    'Saat unit datang, ambil foto penerimaan (empat sudut) dan foto kerusakan yang sudah ada, lalu buat **SPK**.',
                    'Detailing tidak punya tahap pengerjaan. Kabari pelanggan lewat **chat booking** kalau perlu (teks atau foto); setelah selesai dikerjakan, langsung tandai tahap **Quality Check**.',
                    'Isi checklist QC Detailing. Butir bawaannya: interior bersih dan kering, eksterior bersih tanpa sisa pasta atau compound, kaca bersih tanpa noda, velg dan ban bersih, tidak ada kerusakan baru. Akses penuh bisa mengubah butirnya di menu **Checklist QC**.',
                    'Serah terima: sampaikan petunjuk perawatan. Tanda tangan basah di kertas opsional untuk Detailing. Lalu **Selesaikan Booking**.',
                    'Penjualannya mengikuti invoice booking dengan baris layanan Detailing.',
                ],
                'tips' => [
                    'Detailing tidak punya garansi atau jadwal maintenance di sistem; garansi hanya untuk PPF dan Kaca Film.',
                    'Nama, deskripsi, lama pengerjaan, dan kategori kapasitas layanan diatur di menu **Layanan Booking**.',
                    'Booking yang berisi layanan berat dan ringan sekaligus dihitung sebagai berat.',
                    'Tahap Detailing yang muncul di booking PPF adalah tahap pengerjaan PPF, bukan layanan ini.',
                ],
            ],
            [
                'id' => 'layanan-premium-wash',
                'title' => 'Layanan Premium Wash: langkah di sistem',
                'summary' => 'Yang dikerjakan karyawan di sistem untuk satu pekerjaan Premium Wash. Seperti Detailing, ini layanan ringan dengan jalur singkat.',
                'menus' => ['BookingResource', 'BookingServiceTypeResource'],
                'steps' => [
                    "Premium Wash adalah layanan ringan: pelanggan wajib memilih jam, kapasitas dihitung per jam (slot {$slots}; jumlah per slot diatur di form Toko), dan tidak memakai kapasitas harian layanan berat. Harga paket tetap untuk semua ukuran kendaraan.",
                    'Konfirmasi dengan **Konfirmasi Booking**, lalu tugaskan installer.',
                    'Saat unit datang, ambil foto penerimaan (empat sudut) dan foto kerusakan yang sudah ada, lalu buat **SPK**.',
                    'Premium Wash tidak punya tahap pengerjaan. Setelah selesai dikerjakan, langsung tandai tahap **Quality Check**.',
                    'Isi checklist QC Premium Wash. Butir bawaannya: bodi bersih tanpa sisa sabun, kaca bersih tanpa noda, velg dan ban bersih, interior disedot dan dilap, tidak ada kerusakan baru. Akses penuh bisa mengubah butirnya di menu **Checklist QC**.',
                    'Serah terima: sampaikan petunjuk perawatan. Tanda tangan basah di kertas opsional untuk Premium Wash. Lalu **Selesaikan Booking**.',
                    'Penjualannya mengikuti invoice booking dengan baris layanan Premium Wash.',
                ],
                'tips' => [
                    'Premium Wash tidak punya garansi atau jadwal maintenance di sistem; garansi hanya untuk PPF dan Kaca Film.',
                    'Nama, deskripsi, lama pengerjaan, dan kategori kapasitas layanan diatur di menu **Layanan Booking**.',
                    'Booking yang berisi layanan berat dan ringan sekaligus dihitung sebagai berat.',
                ],
            ],
            [
                'id' => 'penjualan',
                'title' => 'Penjualan: dari invoice, voucher, dan referral',
                'summary' => 'Nilai penjualan booking mengikuti invoice yang diterbitkan spv finance di panel. Saat booking selesai, nilainya masuk ke laporan.',
                'steps' => [
                    'Saat booking dikonfirmasi, invoice draf dibuat otomatis dari booking. Harga sengaja kosong karena dihitung di Accurate 5: spv finance atau akses penuh mengisinya di panel, menu **Invoice**.',
                    'Isi harga tiap baris dan **Jenis Layanan** per baris (wajib kalau booking punya lebih dari satu layanan). Pendapatan per jenis layanan di laporan mengikuti baris ini.',
                    'Isi kalau ada: **Voucher** (pilih dari voucher aktif milik pelanggan; nominalnya otomatis mengurangi total), **Kode Referral Partner**, dan **Ukuran Kendaraan**.',
                    'Klik **Terbitkan**. Invoice menjadi **Belum Lunas**. Pembayaran dicatat lewat **Catat Pembayaran**: pilih **Uang Muka** atau **Pelunasan**, metode, nominal, dan tanggal. Invoice otomatis **Lunas** begitu sisa tagihan nol.',
                    'Saat booking ditandai **Selesai**, nilai invoice disalin ke penjualan booking: nilai transaksi, uang diterima, rincian per layanan, dan tanggal jual. Voucher baru ditandai Terpakai dan poin referral diberikan pada saat itu.',
                ],
                'tips' => [
                    'Booking baru tidak bisa Selesai sebelum SPK keluar, memo ditutup, dan invoice terbit. Kalau pelanggan harus pulang sebelum invoice terbit, store manager mencatat serah terima dengan alasan; booking menunggu invoice dan Selesai terbuka setelah invoice terbit.',
                    'Invoice diubah setelah booking selesai? Nilainya disalin ulang. Invoice dibatalkan (Void): nilai penjualan dikosongkan dan voucher dilepas, tapi poin referral yang sudah diberikan tidak dicabut otomatis.',
                    'Refund dilakukan lewat **Proses Refund** pada booking; untuk karyawan tanpa akses penuh refund menunggu persetujuan.',
                    'Sisa tagihan yang belum dibayar tampil di tab **Piutang** pada daftar invoice; pelunasan dan pembukuannya dilakukan di Accurate.',
                    'Booking lama yang nilainya sudah diisi dari pencatatan penjualan sebelumnya tidak berubah.',
                ],
                'menus' => ['BookingResource', 'SalesResource'],
            ],
            [
                'id' => 'spk',
                'title' => 'SPK: surat perintah kerja kendaraan',
                'summary' => 'Form inspeksi SPK untuk satu booking: data kendaraan, daftar pekerjaan, perlengkapan, dan kerusakan yang sudah ada sebelum pengerjaan.',
                'menus' => ['SpkResource'],
                'steps' => [
                    'Buat SPK dari booking yang sudah Dikonfirmasi dan belum punya SPK (satu booking satu SPK), atau buat manual tanpa booking dan tautkan ke booking belakangan. Tombol **Buat SPK** di detail booking langsung membuka form untuk booking itu, tanpa memilih booking lagi. Yang bisa membuat SPK baru: installer (untuk booking yang ditugaskan padanya), leader installer, Store Manager, direksi, dan super admin. Karyawan lain dengan akses menu melengkapi SPK yang sudah ada, termasuk dari aplikasi karyawan.',
                    'Di tab **Informasi** lengkapi data pelanggan dan kendaraan (nama, telepon, alamat, no. polisi, no. rangka, merek, tahun, jenis, kilometer, BBM, battery) dan **Jam Masuk**. Sebagian data terisi otomatis dari booking.',
                    'Di tab **Checklist** daftar Uraian Pekerjaan, Extra Services, dan Perlengkapan Kendaraan sudah terisi daftar bawaan (mis. PPF, Kaca Film, STNK, Ban Serep). Centang yang sesuai; tambah atau hapus baris kalau perlu.',
                    'Di tab **Kondisi Kendaraan** tandai kerusakan yang sudah ada pada diagram kendaraan dengan kode: C (cat luka atau belang), B (baret dalam), P (penyok), G (kaca baret atau retak), M (komponen hilang), OS (over spray), lengkap dengan catatan. Ini bukti kondisi unit sebelum dikerjakan.',
                    'Tab **Catatan** untuk keterangan tambahan.',
                    'Setelah kondisi kendaraan diperiksa, di aplikasi karyawan tekan **Tetapkan Lama Pengerjaan** pada SPK (angkanya boleh disesuaikan dulu). Saat itulah pelanggan pertama kali diberi tahu lama pengerjaan dan perkiraan tanggal selesai; perubahan sesudahnya juga dikabarkan. Booking layanan ringan berdurasi tetap, jadi tidak melewati langkah ini.',
                    'Saat kendaraan keluar, isi **Jam Keluar** (SPK ditandai selesai). Untuk produk film yang diatur Wajib Lacak Roll, SPK baru bisa ditandai selesai setelah pemakaian roll dicatat di menu **Produk PPF/WF** lewat **Catat Pemakaian**.',
                    '**Cetak PDF** menghasilkan lembar kerja untuk ditandatangani basah. Setelah kendaraan keluar, **Cetak Ulang (Arsip)** menghasilkan salinan arsip.',
                ],
                'tips' => [
                    'Nomor SPK dibuat otomatis oleh sistem.',
                    'Daftar bawaan checklist bisa ditambah atau dikurangi per SPK tanpa memengaruhi SPK lain.',
                    'Menghapus SPK hanya boleh akses penuh atau karyawan yang diberi hak hapus.',
                ],
            ],
            [
                'id' => 'quotation-lead',
                'title' => 'Quotation (Lead): menindaklanjuti calon pelanggan',
                'summary' => 'Permintaan penawaran dari aplikasi atau website masuk sebagai lead. Tugas karyawan: menghubungi, mencatat perkembangan, dan menetapkan hasilnya.',
                'menus' => ['QuotationResource'],
                'steps' => [
                    'Lead baru berstatus New dan muncul sebagai angka badge di menu. Lead dari website yang belum punya toko diteruskan ke akun akses penuh dan karyawan yang punya akses menu Quotation.',
                    'Pakai tab di atas daftar (**Semua**, **New**, **Contacted**, **Closed**, **Cancelled**) untuk melihat lead menurut statusnya; angka di tiap tab menunjukkan jumlahnya. Lead New yang belum direspons lebih dari 24 jam diberi garis merah di kiri barisnya.',
                    'Hubungi calon pelanggan lewat ikon **WhatsApp** di baris lead, atau **Telepon** di menu titik tiga. Setelah dihubungi, ubah statusnya lewat **Ubah Status** di menu titik tiga: New, lalu Contacted, lalu Closed atau Cancelled.',
                    'Isi **Penanggung Jawab** (karyawan yang menangani), **Kanal Masuk** (dari mana lead datang: WhatsApp, telepon, datang langsung, dan sebagainya), dan periksa **Produk Diminati** dan catatan pelanggan.',
                    'Setelah ada kepastian, tetapkan **Hasil**: Deal kalau lead sudah jadi pelanggan, booking, atau partner; Tidak Jadi kalau batal. Untuk Tidak Jadi, **Alasan Tidak Jadi** wajib dipilih (harga di atas anggaran, memilih penyedia lain, tidak merespons lagi, belum butuh atau menunda, lokasi terlalu jauh, layanan tidak sesuai kebutuhan, atau lainnya).',
                ],
                'tips' => [
                    'Lead berstatus New yang belum ditindaklanjuti lebih dari 24 jam memicu pengingat otomatis ke karyawan.',
                    'Kolom **Direspons Setelah** menunjukkan berapa lama lead menunggu sampai karyawan merespons; dipakai laporan kecepatan respons.',
                    'Hasil dan alasan tercatat di riwayat lead; pilih alasan yang paling mendekati supaya laporan bisa mengelompokkannya.',
                ],
            ],
            [
                'id' => 'invoice',
                'title' => 'Invoice: tagihan dan pembayaran',
                'summary' => 'Membuat dokumen tagihan untuk pelanggan, mencatat pembayaran bertahap, dan mencetaknya.',
                'menus' => ['InvoiceResource'],
                'steps' => [
                    'Buat invoice baru: pilih **Toko**, isi **Referensi Booking (opsional)** kalau terkait booking, lalu **Tanggal Dibuat** dan **Jatuh Tempo**. Data pelanggan diisi manual atau dengan memilih **Akun Pelanggan (opsional)**.',
                    'Cara tercepat: buka halaman booking yang sudah Confirmed atau Completed lalu tekan **Buat Invoice**. Form invoice terisi dari booking itu (pelanggan, referensi, dan baris layanan; PPF Full Body mencantumkan Detailing dan Premium Wash dengan harga Rp 0). Harga yang belum ada di booking dikosongkan, isi manual. Kalau memilih **Referensi Booking** langsung di form invoice, isiannya sama, dan **Tarik ulang dari Booking** mengisi ulang. Semua isian tetap bisa diubah manual sebelum menekan Buat. Invoice yang baru dibuat tersimpan sebagai **Draf**; periksa harganya, lalu klik **Terbitkan**.',
                    'Di **Detail Produk** tambahkan baris: nama, jumlah, satuan, harga (Rp), dan diskon (%) per baris. Produk dari katalog boleh dipilih (opsional). Invoice harus punya minimal satu baris.',
                    'Di **Rincian Tagihan** atur **Jenis Diskon**, **Nilai Diskon**, **Biaya Pengiriman**, dan **Biaya Lainnya**. Total tagihan dihitung otomatis.',
                    'Cetak lewat **Cetak PDF**.',
                    'Pembayaran bertahap dicatat lewat **Catat Pembayaran**: nominal ditambahkan ke yang sudah dibayar, dan status berubah ke Lunas otomatis begitu terpenuhi. **Tandai Lunas** langsung mengisi sisa tagihan penuh; jangan dipakai untuk pembayaran bertahap. **Void** membatalkan invoice dan bersifat final.',
                ],
                'tips' => [
                    'Invoice hanya bisa diubah selama berstatus draft atau belum dibayar. Yang sudah Lunas atau Void tidak bisa diedit; koreksi lewat Void lalu buat invoice baru.',
                    'Invoice adalah dokumen tagihan: tidak menghitung pajak atau PPN. ' . ('Nilai penjualan booking mengikuti invoice saat booking selesai (lihat panduan Penjualan).'),
                    'Nomor invoice dibuat otomatis per toko dan hari.',
                    'Kaki invoice menampilkan nama perusahaan, NPWP, KLU, dan alamat dari menu **Profil Perusahaan** di Sistem (diisi akses penuh; NPWP 15 atau 16 angka dan disimpan dalam format baku). **Pratinjau Invoice** menunjukkan hasilnya sebelum disimpan, dan **Riwayat Perubahan** membuka siapa yang terakhir mengubahnya. Kalau kosong, hanya nama bawaan yang tampil. Invoice tetap bukan Faktur Pajak.',
                ],
            ],
            [
                'id' => 'teknisi',
                'title' => 'Installer: data, komisi, dan persetujuan',
                'summary' => 'Data installer dan installer, level sertifikasi, dan komisi per pekerjaan.',
                'menus' => ['TechnicianResource'],
                'steps' => [
                    'Isi **Nama Installer**, **Toko**, **No. Telepon / HP**, dan **Level Sertifikasi**. Hubungkan ke **Akun Installer** supaya level sertifikasi terlihat saat menugaskan installer di Booking; boleh dikosongkan kalau akun loginnya belum dibuat.',
                    'Installer baru berstatus Menunggu Review. Akses penuh menekan **Aktifkan** untuk menyetujui atau **Tolak** (alasan penolakan wajib diisi dan tersimpan di catatan installer).',
                    'Isi **Komisi per Pekerjaan (Rp)** kalau ada: nominal tetap per booking yang dikerjakan, bukan persentase. Kalau satu booking dikerjakan lebih dari satu installer, masing-masing mendapat nominal penuh, bukan dibagi.',
                    'Bagian Riwayat Pekerjaan di halaman installer menampilkan 10 pekerjaan terbarunya.',
                ],
                'tips' => [
                    'Komisi per Pekerjaan diabaikan begitu installer punya minimal satu baris di tab Tarif per Layanan; tarif per layanan yang dipakai.',
                    'Hanya akses penuh yang mengubah Status installer.',
                ],
            ],
            [
                'id' => 'tanggal-tidak-tersedia',
                'title' => 'Kalender Kapasitas & Libur: kapasitas harian dan menutup tanggal',
                'summary' => 'Mengatur berapa pekerjaan berat yang boleh masuk per hari, dan menutup tanggal tertentu (libur, renovasi, acara) supaya pelanggan tidak bisa memilihnya.',
                'menus' => ['CapacityCalendar'],
                'steps' => [
                    'Buka **Kalender Kapasitas & Libur** (grup Operasional). Admin memilih toko di pojok kanan atas; karyawan toko otomatis terkunci ke tokonya. Angka di tiap tanggal adalah booking yang menempati dibagi kapasitas harian layanan berat.',
                    'Klik tanggal (hari ini atau ke depan). Isi **Kapasitas** lalu **Simpan**. Nyalakan **Pakai kapasitas bawaan toko** untuk menghapus pengaturan manual tanggal itu. Untuk banyak tanggal sekaligus pakai **Atur Kapasitas Rentang**.',
                    'Menutup satu tanggal penuh (libur, renovasi, acara): klik tanggalnya, nyalakan **Tutup tanggal ini**, isi **Alasan (opsional)**, lalu **Simpan**. Tanggal yang ditutup tampil bergaris abu-abu bertuliskan Ditutup, tidak bisa dipilih pelanggan di aplikasi, dan kapasitasnya tidak berlaku.',
                    'Menutup beberapa hari sekaligus: **Tutup Rentang Tanggal**, isi **Dari Tanggal**, **Sampai Tanggal**, dan **Alasan (opsional)**. Booking yang sudah ada di rentang itu ditampilkan sebagai peringatan dan tidak dibatalkan. Tanggal yang sudah ditutup dilewati, tanggal lampau tidak bisa ditutup, dan satu kali paling banyak 120 hari.',
                    'Libur nasional atau cuti bersama untuk seluruh toko (hanya akses penuh): menu **Lainnya** > **Tutup Semua Toko**, isi tanggal dan **Alasan** (wajib). Semua toko aktif ditutup sekaligus; tanggal yang sudah tertutup dilewati dan alasannya tidak ditimpa. Menu **Lainnya** juga berisi **Hapus Semua Override** yang mengembalikan semua tanggal ke depan ke kapasitas bawaan toko.',
                    'Membuka kembali: klik tanggal yang ditutup, nyalakan **Buka kembali tanggal ini**, lalu **Simpan**; atau tekan **Buka Kembali** pada daftar **Tanggal ditutup yang akan datang** di bawah kalender. Alasan tanggal ditutup bisa diubah di kotak yang sama.',
                ],
                'tips' => [
                    'Menutup tanggal berbeda dengan kapasitas kecil: tanggal ditutup tidak menerima booking sama sekali, tidak dihitung Alpha dan jam kerjanya tidak dihitung di gaji. Kapasitas hanya membatasi jumlah booking berat per hari.',
                    'Libur rutin tiap minggu (mis. selalu libur hari Minggu) diatur di Toko > Jam Operasional, bukan di sini. Hari itu tampil Libur dan tidak bisa diklik.',
                    'Kapasitas hanya untuk layanan berat (PPF, Kaca Film). Detailing dan Premium Wash dihitung per jam dan diatur di data Toko.',
                    'Mengatur kapasitas mengikuti akses menu Booking Instalasi; menutup atau membuka tanggal mengikuti izin lama "Tanggal Tidak Tersedia" di Hak Akses (nama kotaknya kini Tutup/Buka Tanggal).',
                ],
            ],
            [
                'id' => 'review-toko',
                'title' => 'Review Toko: menindaklanjuti review pelanggan',
                'summary' => 'Review yang diberikan pelanggan setelah booking selesai, dan tindak lanjut untuk review yang kurang baik.',
                'menus' => ['StoreReviewResource'],
                'steps' => [
                    'Setelah booking selesai, pelanggan memberi review di aplikasi: **Sentimen**, **Aspek yang Disebut**, dan **Komentar**. Karyawan tidak membuat review; menu ini hanya untuk membaca dan menindaklanjuti.',
                    'Review negatif otomatis mengirim pemberitahuan ke akun akses penuh dan ke karyawan toko itu yang punya akses menu Review Toko. Karyawan tanpa akses menu itu, atau dari toko lain, tidak diberi tahu.',
                    'Buka review, hubungi pelanggan kalau perlu, lalu tekan **Tandai Ditindaklanjuti** dan isi **Catatan Tindak Lanjut**.',
                    'Pakai filter **Sudah Ditindaklanjuti** untuk melihat review yang masih terbuka.',
                ],
                'tips' => [
                    'Satu booking hanya bisa diberi satu review.',
                ],
            ],
            [
                'id' => 'pengaturan-booking',
                'title' => 'Pengaturan booking: Checklist QC, Aturan Gagal Pasang, dan Teks Aplikasi',
                'summary' => 'Pengaturan yang memengaruhi alur booking dan hanya diubah akses penuh.',
                'menus' => ['QcChecklistItemResource', 'FailurePartRuleResource', 'AppSettingResource'],
                'steps' => [
                    '**Checklist QC**: pilih **Layanan**, lalu tulis **Butir yang Diperiksa** sebagai pernyataan yang harus benar (mis. "Tepi film rapi dan menempel kuat"). Butir baru masuk di urutan paling akhir untuk layanannya. Untuk mengubah urutan, tekan **Urutkan Ulang** di atas daftar, seret barisnya ke posisi yang diinginkan, lalu tekan **Selesai Mengurutkan**.',
                    'Centang **Wajib Lulus** untuk butir yang menentukan: kalau butir wajib tidak lulus, Quality Check dinyatakan tidak lulus. Matikan **Dipakai** untuk berhenti memeriksa sebuah butir tanpa menghapus riwayatnya.',
                    '**Aturan Gagal Pasang**: daftar bagian kendaraan yang boleh diajukan installer saat gagal pasang. **Perlu Persetujuan** menyalakan verifikasi leader installer dan persetujuan store manager; matikan **Dipakai** supaya sebuah bagian tidak bisa diajukan lagi. Bagian yang tidak ada di daftar (mis. spion) tidak bisa diajukan.',
                    '**Teks Aplikasi**: ubah **Isi Teks** (saat ini kebijakan pembatalan booking) yang tampil ke pelanggan. Perubahan langsung berlaku tanpa rilis aplikasi. Kunci teksnya tetap; tidak ada tambah atau hapus.',
                ],
                'tips' => [
                    'Perubahan Checklist QC berlaku untuk pemeriksaan berikutnya; hasil lama menyimpan salinan butirnya sendiri.',
                    'Teks kebijakan pembatalan bawaan netral ("Tidak ada biaya pembatalan"); ganti dengan aturan toko yang sebenarnya.',
                    'Menu pengaturan ini hanya bisa diubah akses penuh.',
                ],
            ],
            [
                'id' => 'garansi-maintenance',
                'title' => 'Garansi dan Maintenance PPF',
                'summary' => 'Dari menerbitkan garansi sampai jadwal maintenance berulang dan kunjungan pelanggan.',
                'menus' => ['WarrantyResource', 'BookingReworkResource'],
                'steps' => [
                    'Garansi dibuat karyawan atau didaftarkan pelanggan di aplikasi. Garansi dari pelanggan menunggu **review**; saat disetujui, pelanggan mendapat poin registrasi garansi.',
                    'Untuk PPF, isi **Kuota Maintenance** (berapa kali boleh datang) dan **Interval** (jarak bulan antar kunjungan). Sistem menghitung tanggal kunjungan berikutnya sendiri.',
                    'Sekitar 7 hari sebelum jadwal, pelanggan menerima notifikasi **Konfirmasi Kedatangan**. Pelanggan bisa konfirmasi, memilih tanggal lain, atau menolak.',
                    'Karyawan atau sales boleh menghubungi pelanggan lebih dulu (mis. lewat WhatsApp) lalu memakai aksi **Buatkan Booking** di tab Jadwal Maintenance garansi itu. Maintenance yang dicatat manual dibuat lewat **Buat Booking** (di panel atau aplikasi karyawan) dengan **Kategori** Maintenance. Booking maintenance dari konfirmasi pelanggan atau aksi Buatkan Booking otomatis berkategori **Maintenance**: bukan penjualan (tidak masuk laporan penjualan dan komisi), tetapi kunjungannya tetap memberi poin maintenance. Kalau maintenance itu berbayar, ubah kategorinya ke **Penjualan** di Booking (hanya yang berwenang, dan sebelum ada pembayaran).',
                    'Pelanggan yang datang tanpa jadwal dicatat lewat **Catat Kunjungan Maintenance**. Setiap kunjungan mengurangi kuota.',
                    'Klaim after-sales dicatat di tab **Riwayat Klaim After-Sales** pada garansi yang sudah disetujui QA: pilih **Kategori After-Sales** dan tulis keluhan. Akses penuh memutuskan **Pass** atau **Reject** (Reject wajib memakai alasan); pelanggan mendapat notifikasi.',
                    '**Pekerjaan Ulang** (grup Setelah Layanan) mencatat booking yang perlu dikerjakan ulang: pilih **Booking** dan **Sumber**, isi **Apa yang perlu diperbaiki** dan **Catatan pembinaan (opsional)**. Installer yang bertugas pada booking itu otomatis ikut terhitung. Isi **Selesai dikerjakan ulang** saat pekerjaan selesai. Dipakai laporan Kompetensi Installer untuk pembinaan, bukan dasar potongan gaji atau komisi.',
                    'Untuk klaim yang berjalan, isi **Ditangani oleh** (installer) dan **Perkiraan Selesai** lewat Ubah. Perkiraan yang sudah lewat ditandai **Terlambat** di daftar.',
                    'Klaim yang disetujui punya tombol **Bahan Terpakai**: isinya Memo Pengambilan/Pengembalian booking kunjungan klaim itu (barang, diambil, dikembalikan, terpakai). Kalau memo belum ada, tautan di dalamnya membuka form memo yang sudah terisi booking, toko, dan kendaraan. Stok berubah lewat memo, bukan dari klaim.',
                    'Setelah ditangani, pakai **Catat Penyelesaian**: pilih **Hasil Penanganan** (Diperbaiki, Diganti atau dipasang ulang, Dana dikembalikan, atau Dibatalkan pelanggan) dan isi catatan. Pelanggan menerima notifikasi bahwa klaimnya sudah ditangani.',
                ],
                'tips' => [
                    "Ada masa toleransi {$graceDays} hari setelah tanggal jadwal. Setelah itu jadwal tidak hangus; pelanggan diminta memilih tanggal baru dan kuota tidak terpakai.",
                    'Jadwal hanya hangus kalau pelanggan menekan "Tidak bisa datang".',
                    'Kunjungan yang salah catat hanya bisa dibatalkan akses penuh; kuota dikembalikan.',
                    'Tab Jadwal Maintenance menunjukkan status tiap kunjungan: Menunggu Jadwal, Menunggu Konfirmasi, Dikonfirmasi, Hangus, Selesai.',
                    'Klaim lama atau yang dibuat manual tanpa booking kunjungan tidak punya tautan memo; tombol Bahan Terpakai hanya menjelaskan hal itu.',
                    'Catat Penyelesaian mengirim notifikasi ke pelanggan dan tidak bisa diulang untuk klaim yang sama, jadi pastikan hasilnya benar.',
                ],
            ],
            [
                'id' => 'reward-voucher',
                'title' => 'Reward dan Voucher',
                'summary' => 'Menyusun katalog tukar poin, termasuk voucher diskon, dan memakai voucher di transaksi.',
                'menus' => ['RewardResource', 'RewardRedemptionResource'],
                'steps' => [
                    'Buka **Katalog Reward** dan buat reward baru. Pilih jenis **Barang/Layanan** (diproses karyawan) atau **Voucher Diskon**.',
                    'Untuk voucher, isi nominal diskon dan masa berlaku (hari sejak ditukar), lalu harga poin dan stok. Reward langsung muncul di katalog pelanggan.',
                    'Pelanggan menukar poin. Untuk voucher, kode unik (GNV-...) langsung terbit di **Voucher Saya**. Untuk barang, penukaran masuk ke **Klaim Reward** dan menunggu diproses.',
                    'Saat pelanggan memakai voucher, pilih **Voucher** di form invoice booking (lihat panduan Penjualan). Nominal diskon mengurangi total tagihan dan voucher berstatus Terpakai saat booking selesai.',
                ],
                'tips' => [
                    'Voucher melekat ke akun yang menukarnya; tidak bisa dipakai di booking pelanggan lain.',
                    'Voucher yang kedaluwarsa atau sudah dipakai tidak bisa dipilih lagi.',
                    'Penukaran voucher bisa dibatalkan selama belum dipakai (poin dikembalikan). Setelah dipakai atau dibatalkan, statusnya terkunci.',
                    'Jenis reward tidak bisa diubah setelah pernah ditukar. Nonaktifkan reward dengan toggle Aktif, jangan dihapus.',
                ],
            ],
            [
                'id' => 'approval',
                'title' => 'Approval: refund, referral, dan uang muka',
                'summary' => 'Aksi sensitif yang harus disetujui atasan sebelum berlaku.',
                'menus' => ['TransactionApprovalRequestResource', 'FinanceTransactionApprovalRequestResource', 'FinanceTransactionResource', 'FinanceSettingsPage'],
                'steps' => [
                    'Karyawan mengajukan refund. Pengajuan masuk ke **Persetujuan Transaksi** dengan status menunggu. Nilai penjualan dan uang muka tidak lagi diajukan di sini karena mengikuti invoice.',
                    'Atasan membuka daftar yang sesuai, memeriksa rinciannya, lalu **Setujui** atau **Tolak**.',
                    'Aksi baru dijalankan setelah disetujui. Yang ditolak tidak mengubah data apa pun.',
                ],
                'tips' => [
                    'Refund, referral, dan uang muka dari karyawan non-akses-penuh wajib disetujui akses penuh.',
                    'Semua keputusan tercatat di Riwayat Aktivitas (siapa dan kapan).',
                ],
            ],
            [
                'id' => 'transaksi-keuangan',
                'title' => 'Transaksi Keuangan: pemasukan dan pengeluaran toko',
                'summary' => 'Mencatat uang masuk dan keluar harian toko, lengkap dengan kategori, rekening, dan bukti.',
                'menus' => ['FinanceTransactionResource', 'FinanceCategoryResource'],
                'steps' => [
                    'Buka Transaksi Keuangan dan buat transaksi baru: pilih **Tipe** (pemasukan atau pengeluaran), **Kategori**, isi **Nominal**, **Toko**, **Rekening Kas/Bank** (dari mana uang keluar atau ke mana uang masuk), **Tanggal Transaksi**, dan **Keterangan**. Lampirkan **Bukti/Nota (opsional)** berupa foto atau PDF maksimal 5 MB.',
                    'Pemasukan langsung dicatat dan menjadi jurnal. Pengeluaran dari karyawan tanpa akses penuh tidak langsung dicatat: masuk antrean persetujuan (karyawan, Store Manager, lalu direksi; lihat panduan Approval) dan baru menjadi jurnal setelah disetujui.',
                    'Pengeluaran kecil dari rekening Kas Kecil dicatat dengan memilih rekening itu. Sampai batas per bukti yang diatur di Rekening Kas & Bank, karyawan toko yang sama atau pemegang kas tidak perlu menunggu persetujuan direksi.',
                    'Kolom **No. Jurnal** menunjukkan jurnal dari transaksi itu; **Belum terposting ke jurnal** menandai transaksi yang belum punya jurnal.',
                    'Akses penuh yang mengubah transaksi yang sudah punya jurnal wajib mengisi **Alasan Perubahan**; menghapusnya wajib mengisi **Alasan Penghapusan**. Keduanya tercatat.',
                    'Kategori diatur di **Kategori Keuangan**: tiap kategori bertipe masuk atau keluar dan terhubung ke satu akun di Bagan Akun. Kategori yang belum terhubung ditandai **Belum terhubung akun**. Kategori yang sudah dipakai tidak bisa dihapus; nonaktifkan saja.',
                    'Transaksi serupa dibuat cepat lewat **Duplikat** di baris daftar: form Buat terisi kategori, rekening, toko, nominal, dan keterangan; tanggal diisi hari ini, sedangkan nomor, bukti, dan jurnal tidak ikut. Periksa isinya, lalu tekan Buat.',
                ],
                'tips' => [
                    'Setiap transaksi wajib terikat ke satu toko; Store Manager hanya melihat dan mencatat transaksi tokonya sendiri.',
                    'Kategori nonaktif tidak muncul lagi di transaksi baru, tapi riwayat lamanya tetap utuh.',
                    'Data identik (nominal, kategori, toko, tanggal, keterangan) dari akun yang sama dalam 10 menit terakhir ditolak, untuk mencegah klik ganda. Cek daftar kalau sudah merasa mengirim.',
                    'Pengeluaran dari rekening Kas Kecil ditolak kalau nominalnya melebihi saldo kas kecil itu.',
                    'Nilai penjualan booking tidak dicatat di sini; nilainya mengikuti invoice (lihat panduan Penjualan).',
                    'Duplikat tidak melewati aturan lain: pengeluaran dari karyawan tetap masuk antrean persetujuan, dan data identik dalam 10 menit tetap ditolak.',
                ],
            ],
            [
                'id' => 'kas-bank',
                'title' => 'Kas dan bank: rekening, pemindahan, hitung kas, rekonsiliasi',
                'summary' => 'Mengatur rekening kas dan bank, memindahkan uang antar rekening, menghitung kas fisik harian, dan mencocokkan mutasi bank dengan jurnal.',
                'menus' => ['PaymentAccountResource', 'CashTransferResource', 'CashCountResource', 'BankStatementLineResource', 'CashBalanceReport'],
                'steps' => [
                    'Buat rekening di **Rekening Kas & Bank**: isi nama, jenis, **Akun di Bagan Akun** (satu akun untuk satu rekening supaya saldonya terpisah), dan toko (kosongkan untuk rekening perusahaan yang dipakai semua toko). **Menerima metode bayar** menentukan pembayaran booking dengan metode mana yang masuk ke rekening itu; rekening toko didahulukan atas rekening pusat. **Rekening bawaan** dipakai kalau metode bayar tidak cocok atau tidak diisi (satu per toko dan satu untuk pusat). Rekening tidak dihapus; nonaktifkan.',
                    'Untuk kas kecil isi **Plafon dana** (saldo yang dijaga), **Batas per bukti** (pengeluaran di atas ini tetap lewat persetujuan; kosong berarti semua lewat persetujuan), dan **Pemegang kas**. Aksi **Isi ulang** menambah kas sebesar plafon dikurangi saldo dari rekening yang dipilih di **Diambil dari**.',
                    '**Pemindahan Kas** memindahkan uang antar akun kas atau bank (mis. setor tunai toko ke bank): isi **Dari**, **Ke**, **Nominal**, **Tanggal**, dan **Catatan**. Pemindahan tidak diedit atau dihapus; salah catat dibatalkan lewat **Batalkan** dengan alasan, yang membuat jurnal pembalik.',
                    '**Hitung Kas Harian**: pilih **Kas yang dihitung**, isi **Tanggal hitung** dan **Uang yang dihitung**. Sistem membandingkannya dengan saldo sistem sampai akhir tanggal itu. Kalau ada selisih, **Catatan** wajib diisi untuk menjelaskan kemungkinan penyebabnya. Hanya akses penuh yang menjurnalkan selisih lewat **Jurnal selisih** (kekurangan ke akun 7900, kelebihan ke akun 7200). Hitungan tidak diedit atau dihapus.',
                    '**Rekonsiliasi Bank** (akses penuh): unggah mutasi lewat **Import Mutasi** (CSV atau Excel dengan 3 kolom: tanggal, keterangan, nominal; nominal positif uang masuk dan negatif uang keluar; baris pertama dianggap judul). Lalu **Cocokkan Otomatis**; sisanya dicocokkan manual lewat **Cocokkan** ke baris jurnal. Mutasi yang belum ada jurnalnya, seperti biaya admin atau bunga bank, dicatat lewat **Catat sebagai Transaksi** (akses penuh): pilih **Kategori** dan **Toko**, dan sistem langsung membuat transaksinya, jurnalnya, dan kecocokannya. Mutasi yang memang tidak perlu dicocokkan (mis. saldo pembuka atau mutasi ganda) ditandai **Tandai Diabaikan**. Kecocokan atau pengabaian bisa dibatalkan lewat **Batalkan Kecocokan** atau **Batalkan Pengabaian**. Bukti diekspor lewat **Export Bukti Rekonsiliasi**.',
                    '**Saldo Kas & Bank** menampilkan saldo semua akun kas dan bank hari ini dari jurnal yang sudah diposting, beserta rekening dan tokonya. Akun kas yang belum terhubung ke rekening tetap tampil supaya total kas lengkap.',
                ],
                'tips' => [
                    'Rekonsiliasi tidak pernah mengoreksi jurnal. Mutasi bank yang tidak punya jurnal diabaikan dulu, lalu koreksinya dibuat manual di Jurnal Umum supaya jejak audit jelas.',
                    'Pemindahan Kas dan Hitung Kas Harian bisa diberikan ke Spv Finance lewat Hak Akses Detail; Rekening Kas & Bank dan Rekonsiliasi Bank terutama untuk akses penuh.',
                    'Pengeluaran kecil dari kas kecil dicatat di Transaksi Keuangan dengan memilih rekening kas kecilnya.',
                ],
            ],
            [
                'id' => 'jurnal-bagan-akun',
                'title' => 'Jurnal Umum dan Bagan Akun',
                'summary' => 'Membuat dan mengoreksi jurnal manual dan mengelola struktur akun. Hanya akses penuh; karyawan toko memakai Transaksi Keuangan yang lebih sederhana.',
                'menus' => ['JournalEntryResource', 'ChartOfAccountResource'],
                'steps' => [
                    '**Bagan Akun**: tiap akun punya kode, nama, klasifikasi, dan saldo normal. **Akun Induk (opsional)** hanya bisa memilih akun header dengan klasifikasi yang sama. Matikan **Bisa Diposting Transaksi** untuk akun header (pembungkus seperti "Aset Lancar") yang tidak boleh menerima transaksi langsung.',
                    'Aktifkan **Akun Kas / Bank** untuk akun kas dan setara kas: jurnal yang menyentuhnya dihitung sebagai arus kas. Untuk akun non-kas, pilih **Kategori Arus Kas** (kosong dianggap Operasional). Struktur akun yang sudah dipakai jurnal dikunci.',
                    '**Import Akun** dari Excel atau CSV hanya membuat akun baru; kode yang sudah ada dilewati. Kalau ada satu baris yang salah, tidak ada akun yang dibuat. Pakai hasil **Export Excel** sebagai template.',
                    '**Jurnal Umum**: buat jurnal baru dengan **Tanggal**, **Keterangan**, **Toko (opsional)**, lalu baris **Akun**, **Debit**, dan **Kredit**. Minimal 2 baris dan total debit harus sama dengan total kredit. Lampiran (foto atau PDF, maksimal 5 MB) opsional.',
                    'Jurnal disimpan sebagai draf, lalu **Posting**. Jurnal yang sudah diposting terkunci total. Jurnal buatan sendiri tidak bisa diposting sendiri; harus orang lain yang berwenang.',
                    'Koreksi hanya lewat **Balik Jurnal**: isi **Tanggal Jurnal Pembalik** (tidak boleh sebelum tanggal jurnal asli atau di periode yang sudah ditutup) dan **Alasan Pembalikan**. Jurnal asli tetap tersimpan. Jurnal otomatis dari modul lain (booking, penggajian, dan sebagainya) tidak dibalik di sini, melainkan lewat modul asalnya (**Dibalik lewat modul asal**).',
                ],
                'tips' => [
                    'Jurnal bertanggal di periode yang sudah ditutup tidak bisa dibuat, diubah, atau diposting (lihat panduan Tutup periode).',
                    'Sumber jurnal tampil di daftar: jurnal buatan sistem (booking, penggajian, penyusutan, dan lainnya) berbeda dari jurnal manual.',
                    '**Export Excel** di Jurnal Umum mengikuti rentang tanggal yang dipilih.',
                ],
            ],
            [
                'id' => 'hutang-piutang',
                'title' => 'Hutang, Piutang, dan Tagihan Rutin',
                'summary' => 'Mencatat dan membayar tagihan supplier, memantau umur hutang dan piutang, dan membuat tagihan berulang otomatis.',
                'menus' => ['PayableResource', 'ReceivableResource', 'PayableAgingReport', 'ReceivableAgingReport', 'SupplierResource', 'RecurringBillTemplateResource'],
                'steps' => [
                    'Sebagian besar tagihan di **Hutang Usaha** lahir otomatis dari Permohonan Pembelian yang ditandai Terpenuhi. Tagihan yang tidak lewat permohonan (mis. sewa atau jasa pihak ketiga) dicatat lewat **Catat Tagihan Manual**: isi **Nama Supplier**, **Nominal Tagihan**, **Akun yang Didebit** (akun beban atau aset yang sesuai), **Tanggal Tagihan / Invoice**, dan opsional jatuh tempo dan lampiran. Jurnalnya langsung diposting.',
                    'Bayar tagihan lewat **Catat Pembayaran**: isi **Nominal Dibayar**, **Dibayar dari**, dan **Tanggal Bayar**. Boleh bertahap; sisa tagihan dan statusnya menyesuaikan.',
                    'Koreksi lewat **Batalkan Pembayaran** (jurnal pembayaran dibalik dan tagihan kembali berstatus belum atau sebagian dibayar) atau **Batalkan Tagihan** (jurnal pengakuan dibalik dan tagihan tidak bisa dibayar lagi). Keduanya meminta **Alasan**. Nominal tagihan yang sudah tercatat tidak diedit karena jurnalnya terkunci.',
                    '**Supplier** adalah master yang dipakai tagihan: isi nama, NPWP (15 atau 16 digit tanpa titik atau strip, opsional), kontak, dan rekening pembayaran. Supplier yang sudah punya tagihan tidak bisa dihapus; nonaktifkan, dan supplier nonaktif tidak muncul di pilihan tagihan baru.',
                    '**Template Tagihan Rutin** membuat tagihan berulang otomatis tiap bulan (mis. sewa): isi **Nama Template**, **Supplier / Penerima**, **Akun Beban (Debit)** (kreditnya selalu akun 2110 Hutang Usaha), **Nominal per Periode**, **Tanggal Generate Tiap Bulan** (kalau bulan itu tidak punya tanggalnya, jatuh ke tanggal terakhir bulan itu), dan **Mulai Generate Dari**. Opsional: **Berakhir Pada**, **Maksimal Jumlah Tagihan**, dan **Jeda Sampai**. **Jalankan Sekarang** membuat tagihan seketika; **Lewati Bulan Berikutnya** melewatkan satu bulan; nonaktifkan untuk menghentikannya tanpa menghapus riwayat.',
                    '**Umur Hutang** dan **Umur Piutang** mengelompokkan sisa tagihan aktif menurut keterlambatan dari jatuh tempo, per supplier atau per pelanggan. Karyawan toko otomatis dibatasi ke tokonya; akses penuh bisa memilih toko atau "Pusat / Tanpa Toko". Bisa diekspor ke Excel atau PDF.',
                    'Di atas tabel Umur Piutang ada bagian **Perputaran Piutang dan Hari Penagihan**. Pilih **Periode Perputaran Piutang** (30 sampai 365 hari terakhir): sistem menampilkan **Piutang Terbit**, **Dibayar**, **Rata-rata Piutang**, **Perputaran Piutang**, dan **Hari Penagihan**. Makin kecil Hari Penagihan, makin cepat piutang tertagih.',
                ],
                'tips' => [
                    'Template Tagihan Rutin memposting jurnal otomatis tiap bulan, jadi hanya akses penuh yang membuat atau mengubahnya.',
                    'Template yang belum pernah menghasilkan tagihan cukup dinonaktifkan kalau hanya ingin dijeda.',
                    'Piutang Usaha menampilkan sisa tagihan pelanggan yang belum dibayar (lihat panduan Penjualan).',
                    'Untuk template serupa, pakai **Duplikat** di daftar Template Tagihan Rutin: nama diberi "(salinan)"; supplier, toko, akun, nominal, dan tanggal tiap bulan ikut, sedangkan jadwal mulai dan batas diisi baru.',
                ],
            ],
            [
                'id' => 'tutup-periode',
                'title' => 'Tutup periode dan tutup tahun buku',
                'summary' => 'Mengunci bulan yang pembukuannya sudah selesai, dan memindahkan laba tahunan ke Laba Ditahan. Hanya akses penuh.',
                'menus' => ['ClosePeriodPage', 'YearEndClosingPage', 'LedgerReconciliationReport'],
                'steps' => [
                    'Buka **Tutup Periode** dan pilih **Tahun**. Tiap bulan punya **Daftar periksa** dengan dua jenis butir. **Harus diselesaikan dulu (memblokir penutupan)**: jurnal berstatus Draft di bulan itu, dan total debit-kredit jurnal posted yang tidak seimbang. **Perlu diperiksa (peringatan)**: pengajuan pengeluaran atau transaksi yang masih menunggu persetujuan, slip gaji Draft, aset aktif tanpa jurnal penyusutan, mutasi bank yang belum dicocokkan, dan booking selesai yang belum diproses ke pendapatan (kalau pengaturan itu aktif).',
                    'Tutup satu bulan. Bulan harus ditutup berurutan dari yang paling lama. Kalau ada peringatan, centang pernyataan bahwa peringatannya sudah diperiksa; **Catatan penutupan (opsional)** boleh diisi. Setelah ditutup, jurnal bertanggal di bulan itu tidak bisa lagi dibuat, diubah, atau diposting.',
                    '**Tutup Beberapa Bulan** menutup semua bulan terbuka mulai dari yang paling lama sampai **Tutup sampai bulan** yang dipilih, berurutan. Proses berhenti di bulan pertama yang gagal (ada draf, tidak seimbang, atau peringatan belum dikonfirmasi).',
                    'Di atas daftar bulan, bagian **Batas penguncian** menampilkan **Periode tertutup terbaru** (siapa dan kapan menutupnya, sekaligus batas jurnal yang terkunci) dan **Aktivitas terakhir** (tutup atau buka kembali terakhir, oleh siapa).',
                    'Membuka kembali sebuah bulan butuh **Alasan membuka kembali**; keputusannya tercatat. Jurnal di bulan itu bisa dibuat atau diubah lagi sampai ditutup ulang.',
                    '**Tutup Tahun Buku**: setelah tahun berlalu, pilih **Tahun**, baca **Yang akan terjadi**, isi **Catatan**, lalu **Tutup Tahun Buku**. Sistem membuat jurnal penutup bertanggal 31 Desember per toko (dan satu untuk jurnal tanpa toko) yang menolkan akun Laba Rugi ke Laba Ditahan (3200). Syaratnya: tidak ada jurnal Draft di tahun itu dan periode Desember belum ditutup. Jadi tutup tahun dulu, baru tutup Desember.',
                    '**Batalkan Penutupan** (butuh **Alasan**) membalik jurnal penutup. Periode Desember harus terbuka untuk membatalkannya.',
                    '**Rekonsiliasi Sub-Buku** membandingkan saldo akun kontrol di Buku Besar dengan total sub-buku (Piutang, Hutang, DP, Aset Tetap, Persediaan). Selisih perlu dijelaskan akuntan. **Sinkronkan Persediaan** membuat satu jurnal penyesuaian yang menyamakan akun persediaan dengan nilai stok sekarang; pilih akun lawan dengan hati-hati dan minta akuntan memeriksanya.',
                ],
                'tips' => [
                    'Laporan Laba Rugi periode tidak ikut menghitung jurnal penutup tahun, jadi laba tahun itu tetap terlihat.',
                    'Peringatan di checklist boleh diabaikan dengan sadar; butir yang memblokir tidak bisa.',
                    'Di atas setiap halaman Keuangan ada bilah **Status buku**: bulan ini dan bulan lalu, Terbuka atau Ditutup, beserta siapa yang menutup. Jurnal bertanggal di bulan yang Ditutup tidak bisa dibuat.',
                ],
            ],
            [
                'id' => 'anggaran',
                'title' => 'Anggaran dan realisasi',
                'summary' => 'Menetapkan anggaran bulanan per akun beban dan membandingkannya dengan realisasi.',
                'menus' => ['BudgetResource', 'BudgetVsActualReport'],
                'steps' => [
                    'Buka **Anggaran** dan tambah data: pilih **Bulan** (tanggal mana pun di bulan itu), **Toko** (kosongkan untuk seluruh perusahaan), **Akun beban**, dan isi **Anggaran** dan **Catatan**.',
                    'Pakai **Salin dari bulan lalu** (pilih **Bulan tujuan**) untuk menyalin anggaran bulan sebelumnya.',
                    'Buka **Anggaran vs Realisasi** dan pilih **Bulan** dan **Toko** untuk melihat anggaran tiap akun dibandingkan realisasinya.',
                ],
                'tips' => [
                    'Anggaran hanya peringatan: transaksi yang melebihi anggaran tidak diblokir.',
                    'Menu Anggaran bisa diberikan ke Spv Finance lewat Hak Akses Detail.',
                ],
            ],
            [
                'id' => 'laporan-keuangan',
                'title' => 'Laporan keuangan: cara membaca dan mengekspor',
                'summary' => 'Neraca, Neraca Saldo, Buku Besar, Laba Rugi, Arus Kas, ringkasan bulanan, dan dasbor, semuanya dari jurnal yang sudah diposting.',
                'menus' => ['BalanceSheetReport', 'TrialBalanceReport', 'GeneralLedgerReport', 'IncomeStatementReport', 'MonthlyIncomeStatementReport', 'CashFlowReport', 'FinanceReport', 'FinanceDashboard'],
                'steps' => [
                    '**Neraca**: Aset sama dengan Kewajiban ditambah Modal pada **Per Tanggal** yang dipilih; **Bandingkan Dengan** menampilkan periode pembanding.',
                    '**Neraca Saldo**: saldo tiap akun pada tanggal yang dipilih. Isi **Dari Tanggal (opsional)** untuk melihat Saldo Awal, Mutasi, dan Saldo Akhir. Akun Laba Rugi dihitung sejak 1 Januari tahun laporan.',
                    '**Buku Besar**: rincian tiap baris jurnal pada satu akun dalam rentang tanggal, dengan saldo berjalan. Dipakai untuk mengecek kenapa saldo sebuah akun sebesar itu. **Akun Sebelumnya** dan **Akun Berikutnya** pindah antar akun.',
                    '**Laporan Laba Rugi**: untuk satu rentang periode (bukan kumulatif), dengan **Bandingkan Dengan** untuk periode lain.',
                    '**Laba Rugi Bulanan**: satu tahun penuh dengan satu kolom per bulan dan kolom **Total**, per akun dan per kelompok sampai Laba Bersih. Pilih **Tahun** dan **Toko**; angka tiap bulan sama dengan Laporan Laba Rugi untuk bulan itu. Bisa diekspor; di PDF tabelnya dicetak mendatar dengan huruf kecil.',
                    '**Laporan Arus Kas**: metode langsung, dikelompokkan Operasional, Investasi, dan Pendanaan menurut Kategori Arus Kas tiap akun. **Tampilkan rincian per jurnal** menampilkan jurnal satu per satu.',
                    '**Laporan Keuangan**: ringkasan bulanan pemasukan dan pengeluaran dari Transaksi Keuangan dengan rincian per kategori. **Kelola Widget** memilih akun yang dipin sebagai kartu saldo.',
                    '**Dashboard Keuangan**: kas, laba bulan ini, piutang dan hutang, dan hal yang perlu ditindak dalam satu layar. **Saldo Kas & Bank** dan **Anggaran vs Realisasi** punya panduan sendiri.',
                    'Semua laporan bisa diekspor lewat **Export ke Excel** atau **Export ke PDF**; export tercatat di Riwayat Aktivitas.',
                ],
                'tips' => [
                    'Memilih toko tidak mencakup jurnal pusat (tanpa toko, mis. gaji pusat atau penyusutan). Pilih "Pusat / Tanpa Toko" untuk melihatnya, atau kosongkan pilihan toko untuk semuanya.',
                    'Laporan keuangan menghitung hanya jurnal yang sudah diposting.',
                    'Menu ini terbuka untuk akses penuh; karyawan lain bisa diberi izin lihat lewat Hak Akses Detail, dan karyawan yang punya toko dikunci ke tokonya.',
                    'Saldo Kas & Bank, Anggaran vs Realisasi, dan Rekonsiliasi Sub-Buku juga punya tombol **Export ke Excel** dan **Export ke PDF** di kanan atas, mengikuti pilihan bulan dan toko yang sedang tampil. Angka di Excel berupa angka biasa sehingga bisa dijumlahkan.',
                ],
            ],
            [
                'id' => 'stok',
                'title' => 'Stok dan Inventaris',
                'summary' => 'Memantau stok, mengoreksi selisih, dan mencatat barang keluar atau terbuang.',
                'menus' => ['InventoryItemResource', 'InstallFailureRequestResource', 'RawMaterialResource', 'SharedMaterialCycleResource', 'ConsumableItemResource', 'StockBatchResource', 'StockOpnameResource', 'StockWriteOffResource', 'MaterialMemoResource'],
                'steps' => [
                    'Lihat posisi stok di **Produk PPF/WF** (gulungan film), **Daftar Bahan Baku**, dan **Barang Habis Pakai**, dan riwayat pergerakannya di halaman Riwayat (keluar/masuk, bahan baku, barang habis pakai).',
                    '**Batch Penerimaan** mengelompokkan barang yang masuk bersamaan, dan nomornya (BTH-tanggal-urutan) dibuat otomatis: satu import Excel, satu produk PPF/WF yang ditambahkan, atau satu **Catat Stok Masuk** bahan baku adalah satu batch. **Pemasok** dan **No. Faktur/Surat Jalan** boleh dikosongkan. Daftarnya ada di menu **Batch Penerimaan** (saring menurut Jenis PPF/WF atau Bahan Baku, Pemasok, dan tanggal), dan kolom **Batch** tampil di Produk PPF/WF serta batch bahan baku. Data lama sebelum fitur ini tidak punya batch. Nomor roll pabrik tetap diisi manual lewat **Kode Gulungan**.',
                    'Barang di **Produk PPF/WF** (kardus gulungan) berstatus Ada Stok atau Sudah Keluar. Mengeluarkannya dari gudang dicatat dengan **Catat Keluar** pada barangnya (akses penuh memilih **Toko Tujuan**; karyawan lain otomatis memakai tokonya), atau lewat scan QR di aplikasi karyawan. Gulungan terkait otomatis dialokasikan ke toko itu. **Catat Masuk** mengembalikannya ke gudang dan mengosongkan alokasinya. Tombol **Alokasi ke Toko** di Kode Gulungan hanya untuk gulungan yang belum terhubung ke barang gudang; gulungan milik barang yang masih Ada Stok dilewati.',
                    'Pengambilan atau pengembalian barang untuk pekerjaan dicatat lewat **Memo Pengambilan/Pengembalian**. Pilih barang dan jumlahnya; stok ikut berubah. Memo hanya untuk bahan baku: gulungan PPF/WF tidak lewat memo, keluar gudangnya dicatat dengan **Catat Keluar** dan pemakaiannya dengan **Catat Pemakaian** per SPK.',
                    '**Bahan Pakai Bersama** untuk bahan yang tidak bisa diambil sedikit-sedikit dan pemakaiannya per mobil tidak pasti (tabung semprot, clay): nyalakan pilihannya di **Daftar Bahan Baku**. Stok tetap per kemasan. Admin mengatur booking yang dilayani tiap kemasan langsung di memo, lewat kartu **Booking yang Dilayani** (booking pada memo otomatis ikut; tambah booking lain dengan **+ Tambah Booking**), berdasarkan kabar dari installer. Tidak ada lagi centang di SPK. Menu **Siklus Kemasan** menampilkan satu kemasan melayani berapa **Booking Dilayani** sampai **Habis**, dan **Biaya per Booking** (biaya kemasan dibagi jumlah booking). Daftar booking terkunci setelah kemasan habis. Kemasan dianggap habis dengan dua cara: otomatis saat kemasan berikutnya diambil lewat memo, atau manual lewat aksi **Tandai Habis** di baris siklus (untuk kemasan yang sudah habis padahal kemasan berikutnya belum diambil). Siklus yang sudah ditandai habis tidak bisa dibuka lagi; kalau salah, koreksi lewat memonya. **Lihat Booking** menampilkan booking apa saja yang dilayani kemasan itu.',
                    '**Label QR per kemasan** untuk Bahan Pakai Bersama: tiap kali stok masuk, sistem membuat satu kemasan bernomor (PK-000123). Buka bahannya, tab **Kemasan Bernomor (Label QR)**, pilih kemasan, lalu **Cetak Label** dan tempel di kemasan fisik. **Sinkronkan dengan Stok** membuatkan kemasan yang kurang (stok lama) dan menandai habis yang berlebih; ini juga jalan otomatis saat opname atau barang terbuang mengubah stok. Saat memo diserahkan, layar memo menampilkan kode kemasan yang harus diserahkan (yang sudah dibuka lebih dulu) dan kemasannya otomatis berstatus dibawa. Saat sisa dikembalikan lewat memo, kemasan yang kembali menjadi **Dibuka (Pakai Dulu)** dan yang tidak kembali otomatis habis. Di aplikasi, scan label kemasan untuk **Ambil Kemasan Ini**, **Kembalikan ke Gudang**, atau **Tandai Habis**. Kemasan yang ditandai habis menutup Siklus Kemasannya, dan **Tandai Habis** di siklus ikut menghabiskan kemasan yang dibawa memonya. Hanya status yang dicatat, tanpa angka sisa.',
                    '**Pengajuan Gagal Pasang** (grup Permintaan & Memo): installer mengajukan bahan tambahan di aplikasi saat pemasangan gagal (bagian, penyebab, foto bukti). Leader installer toko itu memverifikasi, lalu store manager (atau akses penuh) menyetujui atau menolak dengan alasan; direksi diberi tahu saat disetujui. Di panel tombolnya Verifikasi, Setujui, Tolak, dan Foto Bukti, dan antrean yang menunggu juga muncul di **Pusat Persetujuan**. Menu ini hanya terbuka untuk akun yang dicentang di Hak Akses.',
                    'Alur memo: installer menyebutkan kebutuhannya ke admin, lalu **admin** yang mengajukan memo lengkap dengan **Installer Pengambil** (dipilih dari karyawan) dan daftar **Barang yang Diminta** (jenis, barang, jumlah). Installer tidak mengajukan sendiri. Store manager toko itu menyetujui atau menolak (alasan wajib). Setelah disetujui, **staff gudang** mengambil barangnya lalu menekan **Serahkan**: baru di sini stok berkurang, semua barang sekaligus (kalau satu barang stoknya kurang, tidak ada yang berubah), dan memo terkunci. Gudang tidak bisa mengubah isi daftar; kalau tidak sesuai kenyataan, tekan **Batalkan Pengajuan** dengan alasan, lalu admin memakai **Ajukan Ulang** dengan daftar yang benar dan store manager menyetujui lagi. Pengambilan kedua dan seterusnya memakai **Minta Tambahan** dengan daftar barang tambahannya, alur persetujuannya sama. Memo lama yang tidak punya daftar barang tetap dicatat gudang satu per satu lalu ditutup lewat **Selesai Diserahkan**, dan memo langsung buatan akses penuh ditutup lewat **Tutup Memo**.',
                    'Memo dibuat dari SPK: di halaman SPK, tombol **Buat Memo Barang** membuka form memo yang sudah terisi nomor SPK, kendaraan, dan toko. Di form memo, cari SPK-nya di **SPK Terkait**; kalau tidak ada di daftar, ketik nomornya di **SPK No**. Memo yang tertaut tampil di halaman Lihat SPK.',
                    'Barang rusak, kedaluwarsa, atau hilang dicatat lewat **Catat Stok Terbuang** dengan alasan; untuk alasan **Hilang** dan **Lainnya**, catatan wajib diisi. Stok berkurang (alasan Kedaluwarsa mengurangi batch yang sudah lewat masa pakainya lebih dulu) dan jejaknya tercatat di menu **Stok Terbuang**, lengkap dengan ringkasan bulan ini. Nilai kerugian hanya terlihat oleh akses penuh atau pemegang izin Lihat. Salah catat dibatalkan akses penuh lewat tombol **Batalkan** (alasan wajib): stok dipulihkan, jurnal dibalik kalau ada, dan barisnya tetap tersimpan bertanda Dibatalkan. Di aplikasi karyawan, daftar Stok Terbuang dibuka dari ikon tempat sampah di layar riwayat bahan atau barang.',
                    'Hitung fisik berkala lewat **Stok Opname**, dalam dua tahap. Tahap 1: karyawan berizin Tambah menekan **Buat Sesi Stok Opname** (atau **Import Hasil Hitung** dari lembar Excel yang diunduh lewat **Download Lembar Hitung**) dan mengisi **Hasil Hitung Fisik**; stok sistem sengaja tidak ditampilkan (hitung buta) dan stok BELUM berubah, sesi tersimpan sebagai draf. Selisih besar wajib diberi **Catatan**. Tahap 2: akses penuh meninjau selisih di halaman sesi lalu menekan **Terapkan**; selisih diterapkan ke stok terkini, jadi barang yang keluar atau masuk setelah dihitung tidak merusak hasilnya. Draf yang tidak jadi dipakai dibuang lewat **Buang Draf**. Sesi yang sudah diterapkan tidak dibatalkan, tapi dikoreksi dengan menghitung ulang. Tanggal opname tidak boleh di masa depan. Di aplikasi karyawan, layar **Hitung** (ikon papan di menu Bahan Baku dan Barang Habis Pakai) mengirim hasil hitung sebagai draf yang sama, dan daftar sesinya ada di ikon daftar.',
                    'Bahan baku cair dibeli per botol tapi dipakai per ml? Isi **Satuan Dasar (Stok & Konsumsi)** dengan satuan pakai (mis. ml), lalu **Satuan Beli (opsional)** dengan satuan beli (mis. botol) dan **1 Satuan Beli = Berapa Satuan Dasar** dengan isinya (mis. 400). Stok, pengambilan, dan laporan selalu dalam Satuan Dasar; Satuan Beli hanya mempermudah mencatat barang masuk lewat **Catat Stok**. Satuan Dasar terkunci setelah ada riwayat stok, jadi tetapkan sebelum stok pertama. Untuk banyak bahan sekaligus, pakai **Download Template** lalu **Import Excel**: kolom **Satuan Beli** dan **Isi per Satuan Beli** di ujung kanan boleh dikosongkan, tapi kalau diisi harus keduanya, dan **Stok Awal** diisi dalam Satuan Dasar.',
                    'Pada data Bahan Baku dan Barang Habis Pakai, isi **Pemasok Utama** (opsional) dengan supplier langganan barang itu. Namanya tampil di peringatan stok menipis dan menjadi isian awal **Supplier** saat permohonan pembelian ditandai terpenuhi.',
                ],
                'tips' => [
                    'Data stok dibatasi per toko; karyawan toko hanya melihat tokonya sendiri.',
                    'Riwayat pergerakan stok adalah jejak audit; jangan mengedit catatan lama, pakai aksi koreksi yang tersedia.',
                    'Jangan menghapus memo utuh; hapus baris barang yang salah, atau hubungi admin.',
                    '**Potongan sisa (wasted)** PPF disimpan gudang tanpa dicatat ukurannya. Saat **Catat Pemakaian**, isi **Potongan Sisa yang Disimpan** (opsional) untuk mencatat jumlah potongannya (atau lewat tab **Potongan Sisa** di detail Kode Gulungan); roll yang masih menyimpan potongan diberi lencana dan filter **Punya potongan sisa**. Untuk memakainya, di tab **Potongan Sisa** pilih potongannya lalu **Pakai Potongan**, isi SPK-nya (pilih atau ketik nomor) dan **Bagian Mobil yang Dikerjakan**; di aplikasi karyawan lewat layar barangnya. Potongan bukan stok dan tanpa nilai uang; garansinya memakai kode roll asal. Hanya akses penuh yang bisa menandai potongan **Dibuang**.',
                    'Memo juga dipakai untuk bahan klaim garansi: dari klaim yang disetujui, tombol **Bahan Terpakai** membuka memo booking kunjungannya, atau membuka form memo baru yang sudah terisi kalau belum ada.',
                ],
            ],
            [
                'id' => 'aset-tetap',
                'title' => 'Aset Tetap: kode QR, serah terima, dan penyusutan',
                'summary' => 'Mendaftarkan peralatan dan perlengkapan toko, mencetak kode QR, mencatat serah terima, dan melacak nilai bukunya.',
                'menus' => ['AssetResource'],
                'steps' => [
                    'Tambah aset di **Aset Tetap**: isi **Nama Aset**, **Kategori**, **Status**, **Dipegang Oleh**, **Lokasi (Toko)**, **Tanggal Masuk**, dan **Catatan**. **Kode Aset / QR** dibuat otomatis oleh sistem dan tidak bisa diubah.',
                    'Status aset: **Aktif Dipakai**, **Sedang Diperbaiki**, **Rusak**, **Dijual**, atau **Hilang**. Aset yang rusak, diperbaiki, atau hilang muncul di widget Aset Bermasalah pada Dashboard Inventaris.',
                    'Banyak aset sekaligus: pilih **Download Template**, isi Excel mengikuti formatnya, lalu **Import Excel**. Baris pertama (judul) dilewati. **Dipegang Oleh** dicocokkan persis ke nama user dan **Lokasi** ke nama toko; kalau tidak ketemu, kolom itu dikosongkan tapi asetnya tetap dibuat, jadi periksa hasilnya.',
                    'Cetak label dengan **Download QR** (satu aset) atau **Download QR (PDF Massal)** (beberapa aset terpilih). Tempel label di aset supaya bisa dipindai.',
                    'Pindah tangan atau pindah toko dicatat lewat **Serah Terima**: isi **Diserahkan Ke**, **Pindah Ke Toko** (hanya akses penuh), **Kondisi Fisik Saat Ini**, dan **Alasan / Keterangan Serah Terima**. Riwayat serah terima tersimpan sebagai jejak.',
                    'Isi **Jadwal Maintenance Berikutnya** kalau aset butuh servis atau kalibrasi berkala; admin diberi tahu otomatis saat jatuh tempo.',
                    'Untuk nilai buku, isi **Tanggal Beli**, **Harga Beli**, **Umur Ekonomis (tahun)**, dan **Nilai Residu** (boleh 0); sistem menghitung **Nilai Buku Saat Ini** dengan garis lurus. Kosongkan semuanya kalau aset tidak perlu dilacak nilainya.',
                    '**Lepas Aset** (hanya akses penuh) dipakai untuk aset yang dijual atau hilang atau dibuang. Pilih **Jenis Pelepasan** dan **Tanggal Pelepasan**; kalau dijual, isi **Hasil Penjualan**.',
                    'Sistem mengisi status aset (Dijual atau Hilang) beserta tanggal dan hasil pelepasannya. Pembukuan laba atau rugi pelepasan dilakukan di Accurate.',
                ],
                'tips' => [
                    'Data aset dibatasi per toko; karyawan toko hanya melihat aset tokonya.',
                    'Aset baru yang dibeli lewat Permohonan Pembelian belum otomatis menjadi baris Aset; tambahkan sendiri di sini.',
                    'Satu aset hanya bisa dilepas satu kali, dan tidak bisa dibatalkan dari tombolnya.',
                    'Nilai Buku Saat Ini adalah perkiraan garis lurus dari harga beli, umur ekonomis, dan nilai residu; pembukuan resmi penyusutan dilakukan di Accurate.',
                ],
            ],
            [
                'id' => 'permohonan-pembelian',
                'title' => 'Permohonan Pembelian barang dan aset',
                'summary' => 'Mengajukan pembelian bahan, barang habis pakai, atau aset; persetujuan; sampai ditandai terpenuhi.',
                'menus' => ['PurchaseRequestResource', 'SupplierResource'],
                'steps' => [
                    'Karyawan membuat permohonan di **Permohonan Pembelian**: pilih **Toko / Workshop**, **Jenis Barang** (Bahan Baku, Barang Habis Pakai, Aset Baru, atau Lainnya), **Barang** (atau **Nama Barang / Aset yang Diminta** untuk aset baru; untuk **Lainnya** nama dan satuannya diketik bebas karena barangnya di luar stok inventori), **Jumlah**, dan **Alasan / Catatan**. Permohonan masih bisa diubah selama statusnya menunggu.',
                    'Lebih dari satu barang? Di panel pakai **Ajukan Beberapa Barang** (isi daftar barang dengan **Tambah Barang**), di aplikasi isi satu barang lalu tekan **Tambah ke Daftar (barang lain)**, ulangi, lalu **Kirim**. Semua barang masuk dalam satu **Permohonan Induk** bernomor PP-tahunbulan-urutan, dan tiap barang tetap punya nomor PR sendiri. Atasan bisa menyetujui atau menolak per barang, atau sekaligus dengan memilih barisnya lalu **Setujui yang Dipilih** atau **Tolak yang Dipilih**. Penerimaan dicatat per barang. Satu barang tidak boleh muncul dua kali dalam satu permohonan.',
                    'Hanya akses penuh (super admin atau direksi) yang menekan **Setujui** atau **Tolak** (isi **Alasan Ditolak**). Permohonan yang sudah diproses terkunci; kalau dua orang menekan bersamaan, yang kedua mendapat pemberitahuan "sudah diproses".',
                    'Setelah barang diterima, catat dulu masuknya lewat **Catat Stok** pada barangnya, baru tekan **Tandai Terpenuhi**. Aksi ini bisa dilakukan akses penuh atau pengaju permohonan.',
                    'Saat **Tandai Terpenuhi** isi **Supplier** dan **Total Biaya Aktual** kalau perlu (keduanya opsional; supplier baru bisa dibuat langsung di sini). Pembukuan pembelian dilakukan di Accurate.',
                    'Menu **Supplier** menyimpan kontak pemasok (nama, telepon, email, alamat). Supplier yang dipilih saat **Tandai Terpenuhi** tercatat di permohonan, jadi halaman supplier menampilkan **Riwayat Pembelian**-nya sejak dicatat. Supplier yang masih jadi **Pemasok Utama** bahan atau barang, atau pernah tercatat di permohonan, tidak bisa dihapus; nonaktifkan saja.',
                    'Permohonan juga bisa dibuat dari peringatan stok menipis di Dashboard Inventaris lewat **Buat Permintaan Beli**. Satu barang hanya punya satu permintaan berjalan; kalau barangnya punya **Pemasok Utama**, kolom **Supplier** saat **Tandai Terpenuhi** sudah terisi dengan pemasok itu.',
                    'Saat barang tiba, pakai **Tandai Terpenuhi** dan isi **Jumlah Diterima** (terisi sama dengan jumlah diminta; ubah kalau kurang atau lebih). Daftar menampilkan kolom **Diterima** dan, kalau kurang, tulisan **Kurang** berikut jumlahnya. Filter **Diterima kurang dari diminta** menampilkan permohonan yang kirimannya kurang; sisanya diajukan sebagai permohonan baru.',
                ],
                'tips' => [
                    'Menandai terpenuhi TIDAK menambah stok; stok hanya bertambah lewat Catat Stok.',
                    'Karyawan toko hanya melihat permohonan tokonya sendiri.',
                    'Jumlah Diterima dan Total Biaya Aktual hanya catatan pemantauan; tidak ada jurnal atau tagihan yang dibuat di sini.',
                ],
            ],
            [
                'id' => 'riwayat-stok-dashboard',
                'title' => 'Dashboard Inventaris, Daftar Stok, dan riwayat pergerakan',
                'summary' => 'Memantau stok yang perlu perhatian, melihat Awal/Masuk/Keluar/Akhir per periode, dan menelusuri atau membatalkan catatan pergerakan terakhir.',
                'menus' => ['InventoryDashboard', 'StockCardReport', 'InventoryMovementResource', 'RawMaterialMovementResource', 'ConsumableItemMovementResource'],
                'steps' => [
                    '**Dashboard Inventaris** merangkum yang perlu tindakan: **Bahan Baku Perlu Perhatian** (stok di bawah titik pesan ulang, kedaluwarsa dalam 30 hari, atau lama tidak bergerak, 60 hari), **Barang Habis Pakai Perlu Perhatian**, dan **Aset Bermasalah** (rusak, diperbaiki, hilang). Tekan **Tandai Ditinjau** setelah item diperiksa; item muncul lagi kalau datanya berubah. Pada barang yang stoknya menipis, tekan **Buat Permintaan Beli**: pilih **Toko / Workshop**, periksa **Jumlah** (terisi selisih ambang dan stok), lalu simpan. Permintaan masuk ke **Permohonan Pembelian** berstatus menunggu, kolom **Permintaan Beli** menampilkan nomornya, dan tombolnya hilang selama permintaan itu masih berjalan.',
                    '**Daftar Stok** (Kartu Stok) menampilkan Awal, Masuk, Keluar, dan Akhir per bahan baku dan barang habis pakai untuk satu rentang tanggal. Atur dengan **Periode Cepat**, **Dari**, **Sampai**, **Jenis**, **Cari**, **Kategori**, **Urutan**, dan **Hanya yang bergerak di periode**. Baris **Total** menjumlah Masuk dan Keluar; **Rincian** pada tiap barang membuka mutasi periode itu beserta saldo berjalan. Penanda **Menipis**, **Nonaktif**, dan angka merah (stok dan riwayat tidak sinkron, cek Rekonsiliasi) membantu menemukan yang perlu ditangani. Hasilnya bisa diunduh lewat **Export ke Excel** atau **Export ke PDF**. Di aplikasi karyawan, ikon grafik di menu Bahan Baku dan Barang Habis Pakai membuka **Rekap Stok** dengan angka yang sama.',
                    '**Riwayat Keluar/Masuk** (produk film), **Riwayat Bahan Baku**, dan **Riwayat Barang Habis Pakai** adalah daftar pergerakan lintas semua barang; saring dengan **Dari Tanggal** dan **Sampai Tanggal**, dan download lewat **Export Excel**. Daftar ini hanya untuk dibaca; catatan baru dibuat dari aksi pada barangnya atau pemindaian QR di aplikasi.',
                    'Salah catat? Akses penuh bisa menekan **Batalkan** pada baris itu. Stok kembali ke sebelumnya dan baris "Koreksi" ditambahkan sebagai jejak. Pembatalan hanya bisa untuk kejadian PALING TERAKHIR barang itu.',
                    'Pada riwayat bahan baku dan barang habis pakai, **Cek Rekonsiliasi** memeriksa apakah stok semua barang cocok dengan penjumlahan riwayat pergerakannya; selisih berarti ada data yang perlu ditelusuri.',
                ],
                'tips' => [
                    'Kartu di dashboard dibagi tiga baris: **Perlu perhatian** (total, bahan baku, barang habis pakai, aset), **Aktivitas stok** (permohonan pembelian menunggu, stok terbuang bulan ini, opname terakhir, ready stock), dan **Nilai persediaan** (rupiah, hanya bagi yang punya izin Lihat). Ketuk kartu untuk membuka daftar yang sudah terfilter.',
                    '**Tandai Ditinjau** menyembunyikan baris selama 7 hari, lalu muncul lagi. Baris juga muncul lagi lebih cepat kalau datanya berubah atau bahan baku itu kedaluwarsa sesudah ditinjau. Lihat yang disembunyikan lewat filter **Tinjauan** > **Sudah ditinjau**, dan tekan **Batalkan Tinjauan** untuk menampilkannya kembali.',
                    'Dashboard Inventaris hanya terbuka bagi akses penuh atau akun yang menunya dicentang di Hak Akses. Kartu nilai rupiah butuh izin **Lihat**, dan **Tandai Ditinjau** butuh izin **Ubah** pada menu barangnya.',
                    'Stok pada Daftar Stok masih nasional (belum per toko). "Akhir" dihitung mundur dari stok saat ini, bukan dari foto stok harian.',
                    'Riwayat pergerakan adalah jejak audit; koreksi lewat Batalkan, jangan mengubah catatan lama.',
                ],
            ],
            [
                'id' => 'katalog-produk',
                'title' => 'Katalog produk, harga, dan resep bahan',
                'summary' => 'Mengatur produk film yang dijual: harga per ukuran kendaraan, harga khusus per grup pelanggan, import harga massal' . (config('features.master_resep') ? ', dan resep bahan standar.' : '.'),
                'menus' => ['FilmProductResource', 'MasterResepResource', 'ProductImportLogResource', 'ScheduledPriceChangeResource'],
                'steps' => [
                    'Di **Daftar Produk** isi **SKU**, **Nama Produk**, **Tipe Produk**, dan **Posisi Kaca**. Harga bisa flat lewat **Harga Jual (Dasar / Flat)** (satu harga untuk semua ukuran, mis. Panoramic) atau berbeda per ukuran lewat bagian **Harga Jual per Ukuran Kendaraan** (pilih **Ukuran Kendaraan** lalu **Harga Jual**). Kalau kedua-duanya diisi, harga per ukuran yang dipakai, dan Harga Dasar boleh dikosongkan. Di tabel, kolom **Harga Jual** menampilkan harga yang berlaku (rentang kalau per ukuran); saring dengan **Harga belum diisi** untuk menemukan produk tanpa harga.',
                    'Harga khusus untuk grup pelanggan tertentu (mis. Member atau Korporat) diisi di bagian **Harga Khusus per Grup Pelanggan**: pilih **Grup Pelanggan**, lalu harganya. Pelanggan harus sudah dimasukkan ke grupnya (lihat panduan Pelanggan).',
                    '**Aktif (tampil di pilihan produk)** menentukan apakah produk muncul di pilihan quotation, booking, dan penjualan, dan ikut perubahan harga massal. Matikan untuk produk yang sudah tidak dijual; riwayat lama tetap utuh. Produk yang masih dipakai kode gulungan tidak bisa dihapus: nonaktifkan saja, atau habiskan dulu gulungannya.',
                    '**Wajib Lacak Roll (Batch Number)**: kalau aktif, booking dengan produk ini tidak bisa ditandai selesai sebelum karyawan mencatat gulungan yang dipakai lewat Catat Pemakaian di menu Produk PPF/WF.',
                    'Harga massal: download dengan **Download Template Import**, isi Excel, lalu **Import Excel**. Kolom kosong tidak mengubah data yang ada, dan SKU yang tidak ditemukan dilewati (import tidak membuat produk baru). Hasil tiap import tercatat di **Riwayat Import Produk**; tekan **Lihat Detail** untuk membaca **Perubahan yang Dilakukan** (SKU, nilai lama dan baru) dan baris yang dilewati atau error. Import hanya mengubah Harga Dasar (flat): produk yang harganya per ukuran kendaraan tidak berubah harga jualnya, dan import memberi tahu kalau itu terjadi.',
                    ...(config('features.master_resep') ? ['**Master Resep** mencatat bahan standar untuk satu kali pemasangan tiap produk (pilih produk, lalu isi **Bahan** dan **Jumlah** di bagian **Bahan Standar per 1x Pemasangan**). Resep hanya berisi kuantitas, bukan harga atau HPP, dan dipakai sebagai acuan perkiraan bahan dan perencanaan stok. Produk dibuat di Daftar Produk; Master Resep hanya mengisi resepnya.'] : []),
                    'Daftar Produk bisa diekspor lewat **Export ke Excel** atau **Export ke PDF**.',
                    '**Perubahan Harga Terjadwal** (hanya akses penuh) menaikkan atau menurunkan harga banyak produk sekaligus pada tanggal tertentu. Isi **Nama**, **Berlaku Mulai**, **Persen** (positif naik, negatif turun), dan **Pembulatan**; pilih **Produk** tertentu atau kosongkan untuk semua produk aktif. Bagian **Pratinjau** menunjukkan contoh harga lama dan baru dan jumlah harga per produk sebelum disimpan. Kalau sudah ada perubahan lain pada tanggal dan produk yang sama, form memberi peringatan karena keduanya berlaku beruntun dan bertumpuk.',
                    'Pada tanggal berlaku, harga berubah otomatis pada dini hari: harga dasar, harga per ukuran kendaraan, dan harga khusus per grup kalau **Ikut ubah harga khusus per grup pelanggan** dinyalakan. **Terapkan Sekarang** menerapkannya langsung kalau tanggalnya sudah tiba; **Batalkan** membatalkan yang masih terjadwal. **Kembalikan** memulihkan harga yang sudah berlaku ke nilai sebelum perubahan; harga yang sudah diubah lagi sesudahnya dilewati.',
                ],
                'tips' => [
                    'Ubah harga lewat Daftar Produk atau import; booking yang sudah dibuat tidak ikut berubah harganya.',
                    'Riwayat Import Produk hanya untuk dibaca dan tidak bisa diubah.',
                    'Booking, SPK, dan invoice yang sudah dibuat menyimpan harganya sendiri dan tidak ikut berubah. Harga lama dan baru tiap produk tercatat di riwayat aktivitas.',
                    'Perubahan yang sudah berlaku bisa dikembalikan lewat **Kembalikan**, dan harga yang sudah diubah lagi sesudahnya tidak ditimpa. Perubahan yang berlaku sebelum fitur ini ada hanya bisa dibalik dengan perubahan baru berpersen kebalikan, dengan selisih kecil karena pembulatan.',
                ],
            ],
            [
                'id' => 'pelanggan',
                'title' => 'Daftar Pelanggan dan Grup Pelanggan',
                'summary' => 'Melihat dan melengkapi data pelanggan, memasukkan pelanggan ke grup untuk harga khusus, mencatat referral, dan menghapus data atas permintaan pelanggan.',
                'menus' => ['CustomerResource', 'CustomerGroupResource'],
                'steps' => [
                    'Cari pelanggan di **Daftar Pelanggan** lewat **Nama**, **Email**, atau **No. WhatsApp**. Kolom **Jumlah Booking** dan **Jumlah Garansi** memberi gambaran riwayatnya; **Setuju Promo** menunjukkan apakah ia bersedia menerima promosi.',
                    'Data tambahan seperti **Jenis Kelamin** dan **Alamat** diisi admin lewat aksi **Data Pribadi** di daftar.',
                    '**Grup Pelanggan** mengelompokkan pelanggan untuk harga khusus produk. Buat grup dengan **Nama Grup**, **Deskripsi (opsional)**, dan **Urutan** (angka kecil tampil lebih dulu). **Diskon (%)** memotong harga normal produk bagi pelanggan grup itu; produk yang punya harga khusus (tab **Harga Khusus Produk** di halaman grup) memakai harga khusus, bukan diskon. Nonaktifkan grup supaya tidak muncul sebagai pilihan baru tanpa mengubah pelanggan yang sudah memakainya; grup yang masih dipakai pelanggan tidak bisa dihapus.',
                    'Masukkan banyak pelanggan sekaligus ke grup: cari atau saring dulu, pilih beberapa baris, lalu **Atur Grup Pelanggan**; untuk satu pelanggan pakai aksi **Atur Grup** di barisnya. Kolom **Grup** dan filter **Grup Pelanggan** membantu menyaring. **Ubah No. WhatsApp** mengoreksi nomor yang salah ketik (email tidak bisa diubah admin). Halaman **Lihat** pelanggan menampilkan **Riwayat Booking** dan **Riwayat Garansi**.',
                    'Pelanggan datang lewat ajakan teman atau mitra? Pakai **Set Referral**. Ini hanya penanda; poin baru diberikan saat booking pelanggan itu selesai dan invoice-nya sudah terbit.',
                    'Daftar bisa diunduh lewat **Export Excel**.',
                    'Penghapusan memakai **Hapus**: nama, email, dan nomor WhatsApp dihapus PERMANEN (dianonimkan) dan tidak bisa dipulihkan, sedangkan riwayat booking dan garansi tetap tersimpan tanpa identitas. Lakukan hanya atas permintaan pelanggan atau kebijakan perusahaan.',
                ],
                'tips' => [
                    'Hapus massal juga bersifat permanen; periksa pilihan baris sebelum konfirmasi.',
                ],
            ],
            [
                'id' => 'poin-promo',
                'title' => 'Poin pelanggan dan partner, dan promo total pembelian',
                'summary' => 'Membaca dan mengoreksi buku poin, dan membuat potongan harga berdasarkan total pembelian.',
                'menus' => ['PointTransactionResource', 'PartnerPointTransactionResource', 'SpendPromoResource'],
                'steps' => [
                    '**Riwayat Poin Pelanggan** adalah buku besar poin pelanggan: tiap baris mencatat **Pelanggan**, **Tipe** (Dapat Poin atau Pakai Poin), **Jumlah Poin**, **Sumber** (booking, ajak teman, registrasi garansi, tukar reward, dan lain-lain), dan **Keterangan**. Saring berdasarkan tipe atau sumber untuk menelusuri.',
                    'Baris yang sudah tersimpan tidak bisa diubah atau dihapus. Kalau ada kesalahan atau perlu pemberian khusus (mis. bonus permintaan maaf), akses penuh mencatat entri baru: pilih **Pelanggan**, **Tipe**, **Jumlah Poin**, dan isi **Keterangan** yang jelas. Entri koreksi inilah jejak auditnya.',
                    '**Riwayat Poin Partner** bekerja sama: entri baru bisa dicatat, tapi tidak bisa diubah atau dihapus. Setiap entri langsung menambah atau mengurangi saldo poin partner.',
                    '**Promo Total Pembelian** membuat potongan flat Rupiah untuk booking yang nilai kotornya mencapai ambang. Isi **Nama Promo**, **Minimal Pembelian (kotor)**, **Potongan Harga**, **Mulai Berlaku**, **Berakhir** (kosong berarti tanpa batas), dan **Deskripsi**. Matikan **Aktif** untuk menghentikan.',
                    'Promo ini diterapkan MANUAL oleh karyawan di form Booking (kolom Promo Total Pembelian); sistem tidak memasangnya otomatis.',
                ],
                'tips' => [
                    'Poin belum punya masa kedaluwarsa; pemberian bonus perlu terukur.',
                    'Kolom **Dipakai** di Promo Total Pembelian menunjukkan seberapa sering promo diterapkan.',
                ],
            ],
            [
                'id' => 'analisa-laporan',
                'title' => 'Analisa: kepuasan, waktu teramai, dan perputaran stok',
                'summary' => 'Empat laporan analisa untuk membaca review pelanggan, hari tersibuk, dan seberapa cepat stok terpakai.',
                'menus' => ['CustomerSatisfactionReport', 'PeakProductTimeReport', 'PeakSalesTimeReport', 'StockTurnoverReport'],
                'steps' => [
                    'Semua laporan memakai **Periode Cepat** atau **Dari** dan **Sampai**; sebagian punya **Toko**. Hasil bisa diunduh lewat **Export ke Excel** atau **Export ke PDF**.',
                    '**Kepuasan Pelanggan** merangkum review toko: **Total Review**, **Positif**, **Netral**, **Negatif**, dan **Skor Bersih** ((positif dikurangi negatif) dibagi total, dari -100 sampai +100). Tingkat respons membandingkan jumlah review dengan booking yang selesai pada rentang yang sama, dan **Lama Tindak Lanjut** adalah rata-rata waktu review negatif ditindaklanjuti. Tag dipisah menjadi **Aspek yang Disukai** dan **Aspek yang Perlu Diperbaiki**, ada tren per minggu (per bulan untuk rentang panjang) dan tabel per toko. Daftar review bisa disaring menurut sentimen dan status tindak lanjut tanpa mengubah angka di atasnya. Dasarnya review yang diisi pelanggan setelah booking selesai; review negatif ditindaklanjuti di menu Review Toko.',
                    ...(config('features.report_peak_time') ? [
                        '**Waktu Teramai Penjualan** menunjukkan hari dalam seminggu yang paling ramai: **Penjualan (Rp)**, **Transaksi**, **Produk**, dan **Pelanggan** (pelanggan unik per hari). Hari dihitung dari tanggal pendapatan tercatat.',
                        '**Waktu Teramai Produk** memecahnya per produk dan hari. Booking yang belum diisi SKU-nya masuk ke baris "Belum Diisi SKU", jadi lengkapi SKU supaya angkanya akurat.',
                    ] : []),
                    '**Perputaran Stok** menunjukkan kecepatan pemakaian bahan baku dan barang habis pakai: **Terpakai** (pengambilan dikurangi bahan yang dikembalikan lewat memo), **Rata-rata Stok**, **Konsumsi/Hari**, dan **Estimasi Habis**, dengan penanda "segera beli" bagi yang diperkirakan habis dalam 14 hari. Konsumsi harian hanya menghitung hari yang sudah berjalan. Rata-rata stok disederhanakan dari stok awal dan akhir periode; stok awal dihitung mundur dari stok saat ini. Pilih **Jenis** untuk menyaring, dan nyalakan **Tampilkan yang tidak terpakai** untuk melihat stok yang tidak bergerak (stok mati). Stok bersifat nasional, bukan per toko.',
                ],
                'tips' => [
                    'Laporan ini dihitung dari data yang tercatat, jadi booking yang belum diselesaikan atau belum dicatat pendapatannya tidak ikut terhitung.',
                ],
            ],
            [
                'id' => 'laporan-penjualan',
                'title' => 'Laporan penjualan, refund, dan pembatalan',
                'summary' => 'Membaca ringkasan penjualan, tren per periode, per outlet, per jasa dan produk, uang masuk, refund, dan booking yang dibatalkan.',
                'menus' => ['InvoiceSalesReport', 'SalesSummaryReport', 'SalesByPeriodReport', 'SalesByOutletReport', 'LayananReport', 'JenisOrderReport', 'ProductSalesReport', 'PaymentBookReport', 'RefundReport', 'VoidReport'],
                'steps' => [
                    '**Laporan Penjualan** dihitung dari **invoice**, bukan dari booking: yang masuk adalah invoice berstatus **Belum Lunas** dan **Lunas**, menurut **tanggal terbit**; **Draf** dan **Void** tidak dihitung. Nilai penjualannya adalah **Total Tagihan**, dan **Terbayar** serta **Sisa Tagihan** ditampilkan terpisah. Kelompokkan per hari, minggu, atau bulan, lalu klik nomor invoice di daftar untuk membukanya.',
                    'Cara umum: pilih rentang lewat **Periode Cepat** atau **Dari** dan **Sampai**, lalu **Toko** atau **Toko** kalau tersedia. Karyawan toko hanya melihat tokonya; pilihan toko khusus akses penuh. Hampir semua laporan bisa diunduh lewat **Export ke Excel** atau **Export ke PDF**.',
                    'Penjualan dihitung dari booking selesai yang invoice-nya sudah diterbitkan (tanggal penjualannya tercatat). Booking yang selesai tapi invoice-nya belum terbit tidak ikut; **Ringkasan Penjualan** menampilkan peringatan jumlah booking seperti itu dengan tautan langsung ke daftarnya.',
                    '**Ringkasan Penjualan** menyusun penjualan kotor, biaya promosi (voucher dan promo total pembelian), pengembalian, sampai penjualan bersih; nominal penjualan kotor sudah setelah potongan promo. Pakai **Bandingkan Dengan** (periode sebelumnya yang sama panjang, atau periode yang sama tahun lalu) untuk melihat naik turunnya.',
                    '**Penjualan Per Periode** menampilkan satu baris per periode untuk melihat tren; atur dengan **Kelompokkan Per** (bawaannya Bulanan; bisa Harian atau Mingguan). Nyalakan **Sembunyikan periode tanpa transaksi** untuk memangkas baris kosong. Kolomnya: **Transaksi**, **Penjualan**, ' . (config('features.finance') ? '**Diterima**, **Piutang**, ' : '') . '**Pengembalian**, dan **Komisi**, dengan baris Total di bawahnya.',
                    '**Penjualan Outlet** membandingkan toko: **Penjualan (bersih)**, **Pengembalian**, ' . (config('features.finance') ? '**Rata-rata/Transaksi**, dan **Piutang** per outlet' : 'dan **Rata-rata/Transaksi** per outlet') . ', dengan baris Total di bawahnya. Outlet nonaktif hanya tampil kalau punya transaksi pada rentang itu.',
                    '**Laporan Jasa** merekap per jenis layanan (Kaca Film, PPF, Detailing, Premium Wash): **Jumlah**, **Pendapatan**, **Rata-rata**, **Pengembalian**, dan **Bersih**, ditambah tabel per toko yang merinci pendapatan tiap jenis. Transaksi berjenis ganda dibagi menurut rincian harga dan terhitung di tiap jenisnya; grafik mengikuti Dari, Sampai, dan Toko di atasnya' . (config('features.report_jenis_order') ? '; **Laporan Jenis Order** menampilkan data yang sama dengan nama menu yang berbeda' : '') . '. **Penjualan Produk** merinci per SKU: **Jumlah Transaksi**, **Penjualan**, **Refund**, dan **Komisi**. Nilai tiap transaksi dibagi ke produknya menurut Rincian Harga per Layanan, dan transaksi berproduk ganda dihitung di tiap produknya. Baris tanpa SKU terkumpul di "Belum Diisi SKU" per jenis layanan, jadi pilih produknya (wajib untuk PPF dan Kaca Film) saat mencatat penjualan supaya angkanya akurat.',
                    '**Buku Pembayaran** mendaftar semua uang masuk dari booking dalam satu rentang: uang muka (DP) dan pembayaran saat penjualan diproses, lengkap dengan **Metode**' . (config('features.finance') ? ' dan rekeningnya' : '') . '. Pakai **Periode Cepat** atau **Dari** dan **Sampai**; nomor booking bisa diklik, dan ada baris Total. DP yang dicatat sebelum kolom metode ada tampil "—" di kolom Metode. Laporan ini hanya membaca dan tidak menyalin data.',
                    '**Laporan Refund** mendaftar uang yang dikembalikan ke pelanggan: refund penjualan (parsial boleh) dan **Refund DP** saat booking dibatalkan, dengan **Metode**, **Alasan**, **Diproses Oleh**, dan **Disetujui Oleh**. Kolom **Sisa Setelah Refund** menunjukkan nilai transaksi yang masih tersisa, dan "Penuh" berarti sudah habis di-refund. Refund diproses lewat Proses Refund di Booking: **Metode Pengembalian** dan **Alasan Refund** wajib diisi, dan refund dari karyawan menunggu persetujuan akses penuh. Refund lama tanpa metode tampil "—".',
                    '**Laporan Pembatalan** merekap booking yang dibatalkan dalam satu rentang, termasuk pelanggan yang tidak datang (kolom **Jenis**), beserta **Dibatalkan Oleh** dan **Alasan**. Ringkasan di atas tabel menghitung pembatalan menurut alasan dan pelaku. **DP Belum Dikembalikan** seharusnya Rp0 karena DP dikembalikan otomatis saat booking dibatalkan; kalau ada angkanya, cek booking itu. Data lama tanpa alasan tercatat memakai pelaku log sebagai pengganti.',
                ],
                'tips' => [
                    'Selisih antara laporan sering berasal dari perbedaan dasar: laporan penjualan berbasis tanggal pendapatan, sedangkan Reservasi berbasis tanggal jadwal pemasangan.',
                    'Laporan omzet (Ringkasan, Detail, Per Periode, Outlet, Buku Pembayaran, Refund, Void, Jasa, dan Penjualan Produk) hanya terbuka untuk akses penuh atau karyawan yang menunya dihidupkan di tab Laporan pada Akses Menu; akses yang dibiarkan penuh tanpa daftar tidak otomatis membukanya.',
                    'Biaya yang tidak pernah dicatat sistem (mis. ongkos kirim atau biaya platform) tidak muncul di Ringkasan Penjualan.',
                ],
            ],
            [
                'id' => 'laporan-operasional',
                'title' => 'Laporan reservasi, kapasitas, durasi kerja, dan nomor seri',
                'summary' => 'Membaca jadwal dan kapasitas toko, kecepatan konfirmasi, durasi pengerjaan, dan jejak pemakaian gulungan film.',
                'menus' => ['ReservationReport', 'ReservationUtilizationReport', 'BookingServiceLevelReport', 'JobDurationReport', 'JobDurationByServiceReport', 'FixedCommissionReport', 'SerialNumberReport', 'MonthlyJobReport', 'NonSalesMaterialUsageReport'],
                'steps' => [
                    '**Laporan Reservasi** mendaftar jadwal pemasangan berdasarkan **Tanggal Diinginkan**, termasuk yang masih menunggu konfirmasi dan belum tentu menjadi pendapatan. Saring dengan **Status**, **Periode Cepat**, dan **Toko**.',
                    '**Laporan Reservasi & Utilisasi** menghitung per toko: **Kapasitas/Hari**, **Total Kapasitas**, **Terpakai**, **Kosong**, **Dibatalkan**, **Tingkat Pembatalan**, dan **Utilisasi**. Kapasitas diambil dari pengaturan toko di Toko/Dealer.',
                    '**Laporan SLA & Tidak Datang** mengukur kecepatan konfirmasi dibanding target, konversi dari menunggu ke terkonfirmasi, tingkat tidak datang, dan pembatalan beserta alasannya. Waktu tunggu hanya dihitung untuk booking yang tercatat waktunya.',
                    '**Proses Order** menampilkan durasi tiap pekerjaan (satu SPK) dengan **Installer** dan **Jenis Layanan**. **Proses Produk** merangkumnya per jenis layanan: **Jumlah Job**, **Rata-rata**, **Tercepat**, dan **Terlama**. Dipakai untuk menilai waktu standar, bukan untuk menghitung komisi.',
                    '**Komisi Tetap** menampilkan komisi installer per periode: **Jumlah Pekerjaan**, **Penjualan**, **Skema Tarif**, dan **Total Komisi**. Komisi Ginnva berupa nominal tetap per pekerjaan; komisi bertingkat berdasarkan volume tidak ada. Nominal komisi diatur di data Installer.',
                    '**Laporan Serial Number** menelusuri gulungan film PPF dan kaca film: **Kode Serial**, **Produk**, **Panjang Total**, **Sisa Panjang**, tanggal alokasi dan habis, dan riwayat **Meter Dipakai** per pemakaian. Saring dengan **Status**.',
                    '**Laporan Bulanan** meng-Export satu file Excel berisi tiga sheet dengan kunci **No Booking**: **Pekerjaan** (satu baris per booking), **Bahan** (satu baris per barang atau pemakaian roll, termasuk bahan terbuang karena gagal pasang), dan **Pembayaran**. Pilih **Bulan** dan **Acuan bulan** (tanggal selesai atau tanggal masuk SPK); kedua tanggal tetap tampil di tiap baris. Hanya booking yang sudah Selesai.',
                    '**Bahan Non-Penjualan** menjumlahkan nilai bahan yang dipakai booking **Giveaway** dan **Maintenance** per kategori dan toko, menurut tanggal pengerjaan dan tanpa booking yang dibatalkan. Saring dengan **Dari**, **Sampai**, dan **Kategori**. Nilai film dihitung dari meter yang dipakai dikali harga beli gulungan; kalau harga beli belum diisi, barisnya diberi tanda dan nilainya bisa lebih besar dari yang tampil. Menu ini hanya muncul bila dicentang di Hak Akses.',
                ],
                'tips' => [
                    'Ubah kapasitas dan jumlah slot di Toko/Dealer; laporan kapasitas tidak berarti kalau angkanya belum diisi.',
                    'Durasi pekerjaan bergantung pada pencatatan tahap oleh installer; tahap yang tidak dicatat membuat durasi tidak lengkap.',
                ],
            ],
            [
                'id' => 'laporan-pelanggan-poin',
                'title' => 'Laporan pelanggan, poin, dan promo',
                'summary' => 'Membaca perilaku belanja pelanggan, pergerakan poin, dan performa voucher dan reward.',
                'menus' => ['CustomerReport', 'PointReport', 'PromoLoyaltyReport', 'CouponReport'],
                'steps' => [
                    '**Laporan Pelanggan** membandingkan pelanggan baru dan berulang untuk periode terpilih: **Booking (Periode Ini)**, **Belanja (Periode Ini)**, **Total Belanja (Sepanjang Waktu)**, **Kunjungan Terakhir**, dan rata-rata per bulan. Hanya pelanggan yang punya akun yang dihitung.',
                    '**Laporan Poin** merinci harian: **Poin Didapat**, **Poin Ditukar**, dan nilai Rupiahnya. Laporan ini nasional, tidak dipisah per toko.',
                    '**Laporan Promo** memuat performa Promo Total Pembelian dan potongan yang diterapkan, voucher (**Diklaim**, **Dipakai**, **Tingkat Pakai**, **Sisa Stok**), dan reward (**Ditukar**, **Terpenuhi**, **Poin Terpakai**).' . (config('features.report_voucher') ? ' **Laporan Voucher** menampilkan data voucher yang sama; "voucher" di Ginnva adalah voucher.' : '') . '',
                ],
                'tips' => [
                    'Poin belum punya masa kedaluwarsa, jadi saldo yang beredar terus bertambah; pantau lewat Laporan Poin.',
                ],
            ],
            [
                'id' => 'laporan-persediaan',
                'title' => 'Laporan persediaan dan stok kedaluwarsa',
                'summary' => 'Melihat nilai stok per barang, rincian pergerakan dalam periode, dan bahan yang mendekati kedaluwarsa.',
                'menus' => ['PersediaanRingkasanReport', 'PersediaanDetailReport', 'ExpiringStockReport'],
                'steps' => [
                    '**Lap. Ringkasan Persediaan** menilai stok saat ini per barang: **Kuantitas**, **Satuan**, **Harga Modal**, dan **Total Nilai Persediaan**. Ini posisi hari ini, bukan per tanggal tertentu.',
                    ...(config('features.report_persediaan_detail') ? ['**Lap. Detail Persediaan** merinci pergerakan stok bahan baku dan barang habis pakai dalam rentang **Dari** dan **Sampai**: **Jenis**, **Jumlah**, **Harga Beli**, **Oleh**, dan **Catatan**.'] : []),
                    '**Laporan Stok Kedaluwarsa** mendaftar batch bahan baku dengan **Tanggal Kedaluwarsa** di rentang yang dipilih: **Sisa Qty**, **Nilai**, dan **Status**. Berbeda dari widget Dashboard Inventaris yang hanya menunjukkan 30 hari ke depan.',
                ],
                'tips' => [
                    'Laporan persediaan bersifat nasional (tidak dibatasi per toko). Untuk selisih stok, bandingkan dengan Daftar Stok dan Cek Rekonsiliasi (lihat panduan Dashboard dan riwayat stok).',
                ],
            ],
            [
                'id' => 'laporan-karyawan',
                'title' => 'Laporan absensi dan laporan karyawan',
                'summary' => 'Membaca kehadiran harian dan ringkasan bulanan per karyawan.',
                'menus' => ['AttendanceReport', 'EmployeeReport'],
                'steps' => [
                    '**Laporan Absensi** (menu Karyawan, grup Absensi & Cuti) menampilkan kehadiran harian mentah: **Absen Masuk**, **Absen Keluar**, **Terlambat**, **Pulang Cepat**, dan **Jenis**, dengan ringkasan keterlambatan di atasnya. Saring dengan **Periode Cepat**, **Dari**, **Sampai**, dan **Toko**. Koreksi absensi yang disetujui ikut tampil.',
                    $payroll
                        ? '**Laporan Karyawan** adalah ringkasan BULANAN dari Penggajian: **Hari Kerja**, **Telat (Menit)**, **Alpha (Hari)**, **Gaji Bersih**, dan **Status**. Pilih **Bulan** dan **Toko**. Datanya baru ada setelah payroll bulan itu digenerate.'
                        : 'Untuk rekap BULANAN per karyawan, pilih **Periode Cepat** (mis. Bulan lalu) lalu tekan **Export Rekap per Karyawan**. Excel-nya berisi No. Karyawan, Hadir, Terlambat (kali), Telat (Menit), Pulang Cepat (kali, termasuk hari pulang cepat yang sudah diizinkan), Belum Absen Keluar (hari), dan Alpha per karyawan, lalu satu kolom per jenis izin/cuti yang muncul pada periode itu (mis. Cuti Tahunan, Izin, Sakit), dengan baris TOTAL di bawahnya; nama sheet dan berkasnya memuat rentang tanggal. Hari yang lupa absen keluar ditandai di kolom Belum Absen Keluar. Siap dikirim ke HR atau Accurate.',
                ],
                'tips' => [
                    $payroll
                        ? 'Untuk membuat atau memperbaiki data dasarnya, lihat panduan Absensi Karyawan dan Penggajian bulanan.'
                        : 'Untuk membuat atau memperbaiki data dasarnya, lihat panduan Absensi Karyawan.',
                ],
            ],
            [
                'id' => 'lead-inquiry-kemitraan',
                'title' => 'Inquiry produk, kemitraan, partner, dan Dashboard Lead',
                'summary' => 'Menindaklanjuti calon pelanggan dan calon mitra dari website dan aplikasi, mencatat hasilnya, mengelola partner, dan membaca kecepatan respons.',
                'menus' => ['ProductInquiryResource', 'PartnershipInquiryResource', 'PartnerResource', 'LeadFunnelReport'],
                'steps' => [
                    'Inquiry masuk dari formulir website atau aplikasi sebagai **Inquiry Produk** (lead berstatus baru). Lead dari WhatsApp, telepon, atau datang langsung dicatat karyawan lewat **Catat Lead Manual**; kanalnya dipilih di **Kanal Masuk**.',
                    'Buka lead, isi **Penanggung Jawab**, hubungi calon pelanggan, lalu ubah **Status Follow-up**. Catat perkembangan di **Catatan Internal Sales**. Waktu respons pertama tercatat otomatis saat status pertama kali berubah dari baru.',
                    'Setelah ada kepastian, isi **Hasil**: Deal kalau lead sudah jadi pelanggan, booking, atau partner; Tidak Jadi kalau batal. Untuk Tidak Jadi, pilih **Alasan Tidak Jadi** supaya laporan bisa mengelompokkan sebabnya.',
                    '**Kemitraan & Sales Referral** berisi pengajuan jadi mitra dari website. Penanganannya sama: **Penanggung Jawab**, **Status**, **Hasil**, dan **Alasan Tidak Jadi**. Untuk pengajuan yang disetujui, tekan **Jadikan Partner**, lalu isi **Nama Partner / Usaha**, **Email (untuk login)** (wajib kalau pemohon tidak mencantumkan email), dan **Password Awal**. Password awal disampaikan ke partner secara manual; ia bisa menggantinya lewat fitur lupa password di aplikasi.',
                    '**Partner** mendaftar semua mitra. **Kode Referral** dibuat otomatis dan dibagikan partner ke kenalannya. **Download QR** (atau **Download QR (PDF Massal)**) menghasilkan kode QR menuju halaman pendaftaran partner. Isi **Sumber Pendaftaran** supaya QR memakai landing page yang tepat; kalau kosong, dipakai halaman partner umum. **Saldo Poin** diperbarui dari buku poin partner.',
                    '**Dashboard Lead** merangkum corong lead dari quotation, inquiry produk, dan kemitraan dalam rentang **Dari** dan **Sampai** (saring dengan **Jenis Lead**): berapa lead masuk, sudah direspons, median waktu respons, berapa dalam target, deal, tidak jadi, masih terbuka, dan tingkat deal. Rinciannya per jenis lead, per kanal, dan per kampanye (utm_campaign), ditambah alasan tidak jadi.',
                ],
                'tips' => [
                    'Lead baru yang belum ditindak melewati target (bawaan 24 jam) memicu pengingat harian ke penanggung jawab, atau ke karyawan yang punya akses menu kalau belum ada penanggung jawab.',
                    'Lead lama sebelum fitur ini belum punya waktu respons, jadi tampil sebagai belum ditindak sampai statusnya diperbarui. Rapikan lead lama supaya pengingat tidak ramai.',
                    'Lead dari website dan aplikasi mengisi kanal dan kampanye otomatis; lead manual hanya punya kanal.',
                ],
            ],
            [
                'id' => 'konten-beranda',
                'title' => 'Konten website dan aplikasi: banner, seri produk, berita, lowongan, materi',
                'summary' => 'Mengelola konten yang tampil ke pelanggan dan publik: banner, kartu seri produk di beranda, berita, lowongan kerja, dan materi unduhan.',
                'menus' => ['CarouselResource', 'FeaturedProductResource', 'NewsResource', 'JobOpeningResource', 'MaterialResource', 'MaterialCategoryResource'],
                'steps' => [
                    '**Banner / Carousel**: unggah **Gambar Banner** (maksimal 3 MB, rasio ideal 2:1, mis. 1200 x 600 px) dan wajib isi **Teks Alternatif Gambar** untuk pembaca layar. **Judul (opsional)**, **Sub-judul (opsional)**, dan **Link (opsional)** (harus diawali http:// atau https://) bersifat tambahan. **Tampil Untuk** menentukan audiens, dan **Urutan** mengatur susunan. Atur **Mulai Tayang (opsional)** dan **Berhenti Tayang (opsional)** supaya banner tayang dan berhenti sendiri; kosongkan untuk tayang langsung atau tanpa batas. Kolom **Klik** dan **Status Tayang** membantu menilai banner.',
                    '**Seri Produk (Beranda)** mengatur kartu di beranda aplikasi: **Gambar Beranda (Thumbnail)** (maksimal 3 MB, ukuran contoh 800 x 1000 px) dan **Gambar Isi (Detail)** yang tampil utuh saat kartu diketuk (kosongkan untuk memakai gambar beranda). **Link (opsional)** dipakai tombol "Lihat Selengkapnya". Matikan **Tampilkan** untuk menyembunyikan tanpa menghapus.',
                    '**Berita**: isi **Judul**, **Slug**, **Ringkasan Singkat**, dan **Isi Berita**, unggah **Gambar Cover** (maksimal 2 MB) dengan **Teks Alternatif Cover**. Untuk Google, isi **Judul untuk Google (opsional)** (maksimal 70 karakter) dan **Deskripsi untuk Google (opsional)** (maksimal 170 karakter); kosong berarti memakai judul dan ringkasan. Berita yang hanya tautan keluar memakai **Link Sumber**. Terbitkan lewat **Publikasikan** dan **Tanggal Publish**.',
                    '**Lowongan Kerja**: isi **Nama Posisi**, **Departemen**, **Lokasi**, **Tipe**, **Deskripsi Pekerjaan**, dan **Kualifikasi** (satu baris satu poin). **Tanggal Terbit** dipakai Google Jobs sebagai tanggal dibuka. **Berlaku Sampai (opsional)** membuat lowongan hilang sendiri dari website dan Google setelah lewat; kosongkan kalau belum ada batas. Matikan **Tampilkan di Website** untuk menyembunyikan tanpa menghapus.',
                    '**Materi Download** menyimpan berkas untuk diunduh (PDF, ZIP, JPG, PNG, PPTX, maksimal 50 MB) lewat **Upload File**, di bawah sebuah **Kategori**. **Tampilkan ke Publik** menentukan apakah tampil di website. **Kategori Materi** mengatur nama dan **Urutan Tampil** kategori; kategori yang masih berisi materi tidak bisa dihapus, pindahkan atau hapus materinya dulu.',
                ],
                'tips' => [
                    'Banner, berita, dan lowongan lama tanpa jadwal tetap tayang seperti sebelumnya.',
                    'Teks alternatif membantu pembaca layar dan mesin pencari; jangan dikosongkan.',
                ],
            ],
            [
                'id' => 'galeri-izin-foto',
                'title' => 'Galeri pemasangan, galeri pelanggan, dan izin foto',
                'summary' => 'Menayangkan foto hasil kerja sebagai materi pemasaran hanya dengan izin pelanggan, dan menarik izin kalau diminta.',
                'menus' => ['CaseStudyResource', 'CustomerGalleryPhotoResource', 'MarketingConsentResource'],
                'steps' => [
                    'Izin foto direkam saat serah terima: pelanggan memberi izin lewat kotak opt-in, dan bawaannya TIDAK ada izin. **Izin Foto Pelanggan** menampilkan semua izin (**Booking**, **Pelanggan**, **Kendaraan**, **Diberikan**, **Status**) dan hanya untuk dibaca.',
                    'Pelanggan meminta izin ditarik? Tekan **Tarik Izin** (isi **Catatan (opsional)**). Materi galeri dari booking itu langsung dinonaktifkan. Foto yang sudah telanjur dibagikan di luar sistem perlu ditarik manual.',
                    'Di **Galeri Pemasangan** tekan **Nominasikan dari Booking** untuk menyiapkan materi. Hanya booking yang pelanggannya memberi izin dan sudah punya foto akhir serah terima yang bisa dipilih; pilih juga **Foto sebelum (opsional)**. Materi dibuat dalam keadaan TIDAK tayang.',
                    'Lengkapi materi: **Judul Lengkap**, **Judul Singkat**, **Merek Mobil**, **Tipe Mobil**, **Produk Film** (kosongkan untuk Detailing dan Premium Wash), dan **Teks Alternatif Foto**. Centang **Plat nomor tertutup stiker di foto** HANYA kalau plat memang tertutup; kalau masih terlihat, unggah foto lain. Foto maksimal 2 MB (JPG, PNG, WebP).',
                    'Materi dari booking hanya bisa tayang kalau izin pelanggan aktif, plat tertutup stiker di foto, dan teks alternatif terisi. Setelah itu aktifkan **Tampilkan di Website**.',
                    '**Galeri Pelanggan** berisi foto hasil terbaik per pelanggan yang tampil di beranda aplikasi pelanggan itu: pilih **Pelanggan**, unggah **Foto** (maksimal 5 MB), isi **Keterangan (opsional)**, dan atur **Urutan Tampil**. Matikan **Tampilkan di Beranda** untuk menyembunyikan tanpa menghapus.',
                ],
                'tips' => [
                    'Penarikan izin tidak bisa membatalkan foto yang sudah dipakai di luar sistem; catat di mana saja foto pernah dipakai.',
                ],
            ],
            [
                'id' => 'klaim-bukti',
                'title' => 'Klaim & Bukti: arsip angka produk',
                'summary' => 'Mencatat angka yang dipakai dalam pemasaran (TSER, UV, VLT, garansi) beserta buktinya, supaya perusahaan terlindungi kalau diragukan.',
                'menus' => ['ProductClaimResource'],
                'steps' => [
                    'Karyawan menyusun klaim di **Klaim & Bukti**: isi **Seri / Produk** (mis. A70, H70, atau "Umum" untuk yang berlaku ke semua), **Jenis Klaim**, **Teks yang Tampil**, dan **Nilai** persis seperti yang akan dipakai (mis. "61%" atau "10 tahun").',
                    'Lampirkan bukti lewat **Berkas Bukti (laporan uji / sertifikat)** (PDF, JPG, atau PNG, maksimal 5 MB), atau isi **Catatan Sumber** kalau tidak ada berkas, dan **Tanggal Uji / Dokumen**. Angka hanya bisa disetujui kalau ada berkas bukti atau catatan sumber, dan tanggalnya jelas.',
                    'Hanya akses penuh yang menekan **Setujui**; angka itu dicatat sebagai terbukti dan boleh dipakai di materi pemasaran. **Tarik** menandai angka tidak boleh lagi dipakai. Mengubah klaim yang sudah disetujui mengembalikannya ke draft.',
                ],
                'tips' => [
                    'Menu ini arsip internal: menyetujui atau menarik klaim TIDAK mengubah angka yang tampil di website, yang tetap mengikuti kodenya.',
                ],
            ],
            [
                'id' => 'absensi',
                'title' => 'Absensi Karyawan',
                'summary' => 'Karyawan absen lewat aplikasi karyawan; atasan memeriksa dan menyetujui koreksi.',
                'menus' => ['MyAttendance', 'AttendanceResource', 'AttendanceCorrectionRequestResource'],
                'steps' => [
                    'Karyawan menekan **Absen Masuk** saat tiba dan **Absen Keluar** saat pulang di aplikasi karyawan. Absen memakai lokasi dan hanya bisa dilakukan di dalam radius toko (diatur di form Toko).',
                    'Karyawan yang belum bisa memakai aplikasi karyawan (mis. iPhone) bisa absen lewat **Absen Saya** di panel: ambil foto selfie, lalu tekan **Absen Masuk** atau **Absen Keluar** dan izinkan lokasi. Aturan radius toko dan selfie sama dengan aplikasi. Menu ini muncul kalau admin mencentang **Absen Saya** di Hak Akses pengguna itu.',
                    'Halaman **Absen Saya** juga menjadi pintu masuk fitur karyawan bagi pengguna tanpa aplikasi, dengan tiga tab: **Absen**, **Pengajuan**, dan **Riwayat**. Di tab **Pengajuan** tersedia **Ajukan Izin / Cuti / Sakit** (jatah cuti tahun ini tampil di atasnya; izin dan cuti boleh diajukan untuk tanggal yang sudah lewat dan diperiksa atasan, sakit hanya sampai sehari sesudahnya, dan lampiran seperti surat dokter boleh diunggah), **Ajukan Izin Sebagian Hari** (terlambat masuk, keluar lingkungan kantor, atau pulang cepat), **Ajukan Dinas Luar** (sehari penuh, atau sebagian hari dengan jam mulai dan selesai), dan **Ajukan Koreksi Absensi** (isi minimal salah satu jam dan alasannya). Aturannya sama dengan aplikasi karyawan, dan pengajuan yang masih menunggu bisa dibatalkan dari daftar di bawah tiap tombol. Tab **Riwayat** menampilkan absensi sendiri per bulan beserta total telat dan pulang cepat, dan baris yang Alpha atau tidak lengkap punya tombol **Ajukan Koreksi**. Cukup hak **Absen Saya**: karyawan tidak perlu dicentang di menu Izin & Cuti, Dinas Luar, atau Koreksi Absensi, dan tidak melihat menu itu. Foto awal dan foto akhir dinas luar dikirim lewat tautan di baris pengajuan yang sudah disetujui.',
                    'Karyawan baru yang absensinya belum diwajibkan: isi **Mulai Wajib Absen** di form karyawan. Sebelum tanggal itu tidak ada Alpha otomatis, pengingat belum absen, atau potongan Alpha di Payroll. Kosong berarti wajib sejak **Tanggal Mulai Kerja**.',
                    'Keterlambatan dihitung dari jam buka toko, dengan toleransi keterlambatan yang diatur di form Toko. Semua karyawan mengikuti jam buka toko; Ginnva tidak memakai shift.',
                    'Kalau karyawan lupa absen, ia mengajukan koreksi di aplikasi karyawan; atasan menyetujui atau menolak di menu **Koreksi Absensi**.',
                    'Rekap kehadiran dilihat di **Absensi Karyawan** (panel).',
                ],
                'tips' => [
                    'Laporan Absensi memakai jam hadir ini, jadi koreksi yang disetujui ikut memengaruhi laporan.',
                    'Menu Jadwal Kerja (shift) tidak dipakai dan disembunyikan; abaikan kalau ada petunjuk lama yang menyebutnya.',
                ],
            ],
            [
                'id' => 'karyawan-akun',
                'title' => 'Karyawan: akun, role, dan akses menu',
                'summary' => 'Membuat akun karyawan, menentukan jabatan dan toko, mengisi data personalia, mengatur akses menu, dan menonaktifkan akun.',
                'menus' => ['UserResource', 'RoleResource', 'EmployeeTypeResource'],
                'steps' => [
                    'Buat akun di **User** (semua akun di sini adalah karyawan; partner dan pelanggan tidak termasuk). Isi **Nama**, **Email** dan/atau **No. HP** (salah satunya wajib; karyawan tanpa email masuk dengan No. HP, yang harus unik), **No. Karyawan**, **Tanggal Mulai Kerja**, **Password**, dan **Konfirmasi Password**.',
                    'Pilih **Jabatan**. Super admin dan direksi berakses penuh. Store manager dan installer wajib memilih **Toko**; tanpa toko, akun tidak bisa mengakses booking atau chat toko mana pun. Installer tidak bisa login ke panel, hanya lewat aplikasi karyawan. Jabatan baru (mis. hrd, warehouse_staff) dibuat sendiri di **Jabatan & Divisi** tanpa developer; nama jabatan memakai huruf kecil dan garis bawah. Hanya Super Admin, Direksi, Store Manager, Spv Finance, Installer Leader, Installer, dan Partner yang membawa wewenang bawaan; jabatan lain hanya nama.',
                    'Isi data personalia: **Tipe Karyawan**, **Gaji Pokok** (dasar Penggajian bulanan), **Masa Percobaan Berakhir** (kosongkan kalau tidak ada; maksimal 3 bulan untuk PKWTT dan PKWT tidak boleh ada masa percobaan), dan **Tanggal Berakhir Kontrak** untuk kontrak pertama. Perpanjangan berikutnya dicatat lewat menu **Perpanjang Kontrak**, bukan diedit di sini. NIK, NPWP, BPJS, kontak darurat, dan rekening gaji juga diisi di bagian ini.',
                    'Bagian **Akses Menu & Hak Akses Detail** hanya untuk karyawan panel (jabatan selain Super Admin, Direksi, Installer, dan Partner). Pilih **Akses penuh** (semua menu; paling aman kalau belum yakin), **Dibatasi ke modul tertentu**, atau **Hanya aplikasi** untuk karyawan yang tidak perlu panel (di panel hanya halaman Absen Saya; absen, izin, dan slip gaji lewat aplikasi karyawan). Pada Dibatasi, buka tab (Booking, Penjualan, Laporan, Inventaris, Karyawan, dan seterusnya) lalu hidupkan modul yang boleh dibuka; angka di tab menunjukkan jumlah modul terpilih, dan **Pilih semua** / **Kosongkan** mengisi satu tab sekaligus. Setelah modul menyala, kotak **Lihat**, **Buat**, **Ubah**, dan **Hapus** muncul di sebelahnya dan hanya MENAMBAH izin; untuk banyak modul sekaligus pakai tombol di atas tab: **Centang semua aksi**, **Semua Lihat**, **Semua Buat**, **Semua Ubah**, **Semua Hapus** (tiap tombol bekerja sebagai sakelar: dicentang di semua modul yang sudah menyala, atau dilepas kalau sudah tercentang di semuanya), dan **Kosongkan aksi**; tombol ini hanya memengaruhi modul yang menunya sudah menyala di tab itu, dan tidak menyentuh Void. **Void** hanya ada untuk Booking dan Surat Peringatan. Dibatasi tanpa satu modul pun ditolak. **Salin akses dari karyawan lain** mengisi semuanya sekaligus.',
                    'Karyawan pindah toko: ubah **Toko** dan isi **Alasan Perpindahan Toko (opsional)**; perpindahan tercatat di riwayat karir.',
                    'Karyawan resign atau cuti panjang: pakai **Nonaktifkan** (mematikan **Akun Aktif**) untuk mencabut akses login panel dan aplikasi tanpa menghapus riwayat. Akun yang punya riwayat HR (absensi, cuti, gaji, surat peringatan, kontrak) tidak bisa dihapus permanen, dan penghapusan massal melewatinya.',
                    '**Tipe Karyawan** adalah daftar status kepegawaian yang didefinisikan sendiri (mis. Tetap, Kontrak, Freelance, Magang). **Memiliki Tanggal Berakhir** menentukan apakah Tanggal Berakhir Kontrak wajib diisi untuk tipe itu. Tipe yang masih dipakai karyawan tidak bisa dihapus; nonaktifkan saja.',
                    'Karyawan yang aksesnya sama dengan rekan lain: di bagian akses (hanya terlihat oleh akses penuh), pilih **Salin akses dari karyawan lain**. Kotak modul dan hak detail terisi sesuai karyawan itu; Jabatan dan Toko tidak ikut. Periksa, lalu tekan Simpan, karena belum tersimpan sebelum itu. Kalau yang dipilih berakses penuh, semua kotak dikosongkan (artinya akses penuh).',
                ],
                'tips' => [
                    'Kolom Status Kontrak di daftar User membantu melihat kontrak yang akan berakhir; ringkasannya juga muncul di Dashboard HR.',
                    'Perubahan akses menu dan role tercatat di riwayat aktivitas akun.',
                ],
            ],
            [
                'id' => 'cuti-kontrak',
                'title' => 'Izin, cuti, kontrak, dan surat peringatan',
                'summary' => 'Memproses pengajuan izin dan cuti, mengatur jenis dan batasnya, mencatat perpanjangan kontrak, dan menerbitkan surat peringatan.',
                'menus' => ['LeaveRequestResource', ...($overtime ? ['OvertimeRequestResource'] : []), 'FieldDutyRequestResource', 'PartialLeaveRequestResource', 'LeaveTypeResource', 'ContractExtensionResource', 'WarningLetterResource'],
                'steps' => [
                    'Karyawan mengajukan izin atau cuti lewat aplikasi karyawan, atau HR mengisinya di **Izin & Cuti**: **Karyawan**, **Jenis**, **Dari Tanggal**, **Sampai Tanggal**, **Alasan**, dan **Lampiran** (mis. surat dokter). Wajib atau tidaknya lampiran mengikuti aturan jenis yang dipilih.',
                    'Atasan menekan **Setujui** atau **Tolak** (isi **Alasan Ditolak**). Karyawan mendapat pemberitahuan atas keputusannya.',
                    ...($overtime ? ['Lembur wajib diajukan dan disetujui lebih dulu. Karyawan mengajukannya dari aplikasi sebelum lembur dimulai, dengan pekerjaan yang jelas (pilih Booking atau tulis uraian). Store manager toko itu atau akses penuh memutuskannya di **Pengajuan Lembur** lewat **Setujui** atau **Tolak** (isi **Alasan Penolakan**), sebelum jam lembur dimulai. Hanya jam yang disetujui diakui sebagai lembur; jam kerja di luar jam resmi tanpa persetujuan tidak diakui dan ditandai di rekap absensi. Batasnya 4 jam per hari dan 18 jam per minggu per karyawan. Upah lembur dihitung di luar sistem.',] : []),
                    'Karyawan yang bekerja di luar toko (mis. kanvasing) tidak bisa absen di sana karena absen dibatasi radius toko. Ia membuka **Pengajuan Dinas Luar** dari layar Absensi di aplikasi karyawan, memilih tanggal, mengisi tujuan atau pekerjaan (wajib), lalu menekan **Ajukan Dinas Luar**. Bisa sehari penuh, atau sebagian hari dengan jam mulai dan selesai. Boleh diajukan susulan sampai 7 hari ke belakang dan paling jauh 14 hari ke depan. Store manager toko itu, akses penuh, atau pengguna yang diberi aksi Ubah pada menu ini di Hak Akses Detail memutuskannya di **Pengajuan Dinas Luar** lewat **Setujui** atau **Tolak** (isi **Alasan Penolakan**); untuk dinas sebagian hari, jamnya boleh diubah sebelum menyetujui.',
                    'Dinas sehari penuh: absensi hari itu tercatat sebagai Dinas Luar dan tidak dihitung telat atau pulang cepat; hari yang sudah ditandai Alpha diganti, dan hari yang sudah punya absen di toko atau izin/cuti tidak bisa diajukan sehari penuh. Dinas sebagian hari: karyawan tetap absen masuk dan keluar di toko, tapi menit telat dan pulang cepat yang tercakup jam yang disetujui tidak dihitung. Kalau dinas ternyata lebih lama dari rencana, karyawan mengajukan susulan dengan jam yang sebenarnya. Kalau jam yang disetujui berlangsung sampai jam tutup toko atau lebih, karyawan tidak perlu kembali: absen keluar yang kosong ditutup otomatis dengan jam tutup. Jam dinas melewati jam tutup bukan lembur; lembur tetap lewat Pengajuan Lembur.',
                    'Di hari dinas, karyawan wajib mengambil dua foto lewat aplikasi karyawan, seperti absen masuk dan keluar: foto awal saat tiba di lokasi dan foto akhir saat dinas selesai (tombol foto akhir muncul setelah foto awal terkirim, tanpa jeda minimum). Foto awal juga saat pengajuannya belum sempat disetujui (fotonya ikut dinilai begitu disetujui). Lokasi GPS ponselnya terbaca otomatis dan dicatat bersama foto (tidak diketik), jadi GPS harus menyala dan izin lokasi diberikan. Lokasi palsu ditolak. Atasan membuka titiknya di Google Maps lewat ikon peta di daftar pengajuan. Untuk pengajuan susulan (tanggal sudah lewat), foto tetap diminta tetapi boleh dari galeri dan lokasi tidak dicatat. Foto akhir memakai aturan yang sama dengan foto awal. Aplikasi mengingatkan karyawan 15 menit sebelum jam selesai dinas (untuk dinas sehari penuh: 15 menit sebelum jam tutup atau jam selesai shift). Tanpa kedua foto, dinas sehari penuh tidak dihitung hadir. Foto susulan yang melengkapi syarat dalam 7 hari memulihkan kehadiran dinas otomatis; lebih lama dari itu, atau bila perlu dipulihkan tanpa foto, atasan memakai tombol **Pulihkan Kehadiran** di daftar Pengajuan Dinas Luar.',
                    'Izin Sebagian Hari dipakai untuk keperluan pribadi yang singkat, bukan pekerjaan di luar toko: Terlambat Masuk Kerja (isi jam paling lambat tiba), Pulang Cepat (isi jam mulai pulang), atau Keluar Lingkungan Kantor (isi jam keluar dan kembali). Karyawan membukanya dari layar Absensi di aplikasi karyawan, memilih kategori dan tanggal, mengisi jam dan alasan (wajib), lalu mengirim. Boleh diajukan susulan sampai 3 hari ke belakang dan paling jauh 14 hari ke depan. Izin ini tidak memotong jatah cuti maupun gaji. Store manager toko itu atau akses penuh memutuskannya di Pusat Persetujuan atau menu Pengajuan Izin Sebagian Hari. Setelah disetujui, menit telat atau pulang cepat yang tercakup jam itu tidak dihitung di rekap absensi; Keluar Lingkungan Kantor hanya tercatat.',
                    '**Jenis Izin & Cuti** mengatur tiap jenis: **Maksimal hari per pengajuan** (kosong berarti batas umum 30 hari), **Wajib lampiran mulai (hari)**, dan **Memotong jatah cuti tahunan** (aktifkan hanya untuk Cuti Tahunan; cuti khusus seperti menikah atau melahirkan tidak memotong jatah). Angka bawaan hanyalah titik awal dan perlu disesuaikan dengan Peraturan Perusahaan. Jenis yang sudah dipakai pengajuan tidak bisa dihapus; nonaktifkan.',
                    '**Perpanjang Kontrak**: pilih **Karyawan**, isi **Tanggal Berakhir Kontrak Baru** (harus lebih baru dari tanggal akhir yang berlaku) dan **Catatan (opsional)**. Riwayat perpanjangan tersimpan dengan tanggal **Sebelumnya** dan **Diperpanjang Sampai**.',
                    '**Surat Peringatan**: isi **Toko**, **Karyawan**, **Tingkat**, **Tanggal Diterbitkan**, **Berlaku Sampai (opsional)**, dan **Alasan / Pelanggaran**; unggah **Scan Surat (opsional)**. **Riwayat SP Karyawan Ini** menampilkan surat peringatan sebelumnya, dan **Dibaca Karyawan** menandai surat sudah dilihat di aplikasi.',
                ],
                'tips' => [
                    'Menghapus riwayat perpanjangan kontrak TIDAK mengembalikan tanggal akhir kontrak di User; sesuaikan manual di menu User kalau perlu.',
                    'Scan surat peringatan disimpan privat; buka lewat **Lihat Scan**.',
                ],
            ],
            [
                'id' => 'penggajian',
                'title' => 'Penggajian bulanan',
                'summary' => 'Dari menyiapkan aturan potongan dan data karyawan, menghasilkan slip gaji bulanan, menambah komponen, sampai pembayaran.',
                'menus' => ['PayrollResource', 'PayrollItemCategoryResource', 'SalaryGradeResource', 'AttendanceDeductionRuleResource'],
                'steps' => [
                    'Sebelum generate, periksa laporan **Kelengkapan Data Karyawan** (karyawan aktif yang datanya belum lengkap, dipisah antara yang wajib dan yang disarankan). Data yang kurang memengaruhi gaji dan absensi.',
                    'Atur **Aturan Potongan Absensi**: satu baris per tanggal **Berlaku Mulai** (isi awal bulan). Isi **Ukuran Blok Telat (menit)**, **Potongan per Blok Telat (Rp)**, dan **Denda Tetap per Hari Alpha (Rp)** (ditambahkan di atas potongan Alpha per jam kerja). Hanya blok penuh yang dipotong; contoh blok 15 menit: total telat 14 menit tidak dipotong, 40 menit sama dengan 2 blok. Aturan yang sudah dipakai payroll tidak bisa diubah atau dihapus; perubahan dibuat sebagai baris baru dengan tanggal berlaku baru.',
                    'Di **Penggajian** pilih **Generate Payroll Bulanan**: isi **Bulan** (pilih bulan yang sudah selesai penuh; potongan telat dan Alpha bulan berjalan belum lengkap) dan **Toko** (kosongkan untuk semua toko). Baris yang sudah ditandai dibayar terkunci dari generate ulang.',
                    'Tambahan (tunjangan, bonus, THR) dan potongan (BPJS, PPh 21, kasbon) per karyawan diisi lewat **Komponen Gaji**: **Kategori**, **Nominal (Rp)**, dan **Nama di slip (opsional)**. Sistem hanya mencatat; sistem TIDAK menghitung pajak dan iuran, itu sesuai hitungan akuntan. **Salin dari Bulan Lalu** menyalin komponen yang ditandai untuk disalin ke bulan depan; komponen yang sudah ada dilewati.',
                    '**Kategori Komponen Gaji** (diatur akuntan) mendaftarkan jenis komponen: **Jenis** (tambahan menambah gaji bersih, potongan menguranginya; tidak bisa diubah setelah dipakai) dan **Biasanya ikut disalin ke bulan berikutnya**. Kategori yang sudah dipakai tidak bisa dihapus; nonaktifkan.',
                    'Pembayaran: **Ajukan Pembayaran** mengirim pengajuan ke direksi. Direksi atau akses penuh menekan **Setujui & Tandai Dibayar** atau **Tolak Pengajuan** (isi **Alasan Penolakan**). Setelah ditandai dibayar, barisnya terkunci, jadi pastikan gaji benar-benar sudah ditransfer. **Tandai Dibayar** langsung hanya untuk direksi atau akses penuh.',
                    '**Download Slip Gaji** menghasilkan slip per karyawan.',
                ],
                'tips' => [
                    'Aturan potongan sebaiknya tertulis di Peraturan Perusahaan yang sudah diterima karyawan (lihat panduan Kebijakan dan checklist).',
                    'Slip dengan status dibayar tidak digenerate ulang; koreksi dibuat sebagai komponen di bulan berikutnya, bukan menimpa slip.',
                ],
            ],
            [
                'id' => 'k3-kinerja',
                'title' => 'K3, pelatihan, dan penilaian kinerja',
                'summary' => 'Mencatat pembagian APD, kejadian K3, pelatihan, dan penilaian kinerja.',
                'menus' => ['PpeTypeResource', 'PpeIssuanceResource', 'SafetyIncidentResource', 'EmployeeTrainingResource', 'PerformanceReviewResource'],
                'steps' => [
                    '**Jenis APD** mendaftarkan perlengkapan beserta **Umur pakai (bulan)**, dasar jatuh tempo penggantian (kosongkan kalau tidak ada jadwal ganti). Jenis yang sudah pernah dibagikan tidak bisa dihapus; nonaktifkan.',
                    '**Pembagian APD** mencatat siapa menerima apa: **Karyawan**, **Jenis APD**, **Jumlah**, dan **Tanggal dibagikan**. **Jatuh tempo ganti** terisi otomatis dari umur pakai kalau dikosongkan. Isi **Dikembalikan/diganti pada** saat barang lama dikembalikan; barang itu tidak dihitung jatuh tempo lagi. Filter **Perlu diganti** menampilkan yang sudah waktunya diganti.',
                    '**Kejadian K3**: catat **Waktu kejadian**, **Jenis**, **Tingkat**, **Karyawan terlibat/terdampak**, **Apa yang terjadi**, dan **Tindakan saat itu**. Isi **Penyebab** dan **Tindak lanjut/pencegahan** (wajib sebelum kejadian bisa ditutup), lalu tekan **Tutup**. Kejadian tidak bisa dihapus. Untuk kejadian cedera, periksa kewajiban pelaporan ke BPJS Ketenagakerjaan; cedera yang belum ditutup ditandai di Dashboard HR.',
                    '**Pelatihan Karyawan** mencatat pelatihan K3, pengetahuan produk, dan sejenisnya: **Karyawan**, **Nama pelatihan**, **Penyelenggara**, **Tanggal pelatihan**, **Berlaku sampai** (kosongkan kalau tidak kedaluwarsa), dan **Berkas sertifikat (opsional)** yang disimpan privat. Pelatihan installer per layanan tetap dicatat di Installer, Pelatihan & Sertifikat.',
                    '**Penilaian Kinerja** menilai empat aspek dengan skor 1 sampai 5, ditambah **Kekuatan**, **Yang perlu diperbaiki**, dan **Target periode berikutnya**. Satu penilaian per karyawan per **Periode**. Untuk pembinaan, bukan dasar gaji atau potongan. Penilaian yang sudah dibaca karyawan terkunci dari perubahan nilai.',
                ],
                'tips' => [
                    'Pelatihan yang sudah kedaluwarsa atau akan kedaluwarsa dalam 30 hari ditandai di daftar dan di Dashboard HR.',
                ],
            ],
            [
                'id' => 'hr-laporan',
                'title' => 'Dashboard HR dan laporan karyawan',
                'summary' => 'Satu layar tindakan HR, dan laporan kelengkapan data, kompetensi installer, dan utilisasi installer.',
                'menus' => ['HrDashboard', 'EmployeeDataCompletenessReport', 'InstallerCompetencyReport', 'TechnicianServiceDurationReport', 'TechnicianUtilizationReport'],
                'steps' => [
                    '**Dashboard HR** menampilkan angka yang butuh tindakan: kontrak yang akan berakhir, masa percobaan, data belum lengkap, peraturan yang belum diterima, APD jatuh tempo, sertifikat kedaluwarsa, kejadian K3 yang masih terbuka, dan karyawan yang belum dinilai. Pilih **Toko** untuk menyaringnya.',
                    '**Kelengkapan Data Karyawan** mendaftar karyawan aktif yang datanya belum lengkap, dipisah antara yang WAJIB (memengaruhi gaji dan absensi) dan yang DISARANKAN. Periksa sebelum menggenerate payroll.',
                    '**Kompetensi Installer** menampilkan matriks keterampilan installer per layanan, sertifikat yang kedaluwarsa atau hampir kedaluwarsa, dan mutu pekerjaan (lulus QC pertama, pekerjaan ulang) per installer pada rentang tanggal yang dipilih. Untuk pembinaan, bukan dasar potongan gaji atau komisi.',
                    '**Durasi Servis Installer** adalah laporan akumulasi durasi layanan selesai per installer. Laporan ini belum menghitung komisi bertingkat.',
                    'Laporan installer bisa diekspor lewat **Export ke Excel** atau **Export ke PDF**.',
                ],
                'tips' => [
                    'Laporan Kompetensi Installer dan Pekerjaan Ulang dipakai untuk pembinaan, tidak menjadi dasar potongan gaji.',
                ],
            ],
            [
                'id' => 'kebijakan-checklist',
                'title' => 'Peraturan perusahaan dan kebijakan',
                'summary' => 'Menerbitkan Peraturan Perusahaan dan SOP ke aplikasi karyawan dengan bukti penerimaan.',
                'menus' => ['CompanyPolicyResource', 'ChecklistTemplateResource', 'EmployeeChecklistItemResource'],
                'steps' => [
                    'Di **Peraturan & Kebijakan** buat dokumen baru: **Judul**, **Jenis**, **Versi**, **Berlaku Sejak**, **Berkas (PDF)**, dan **Ringkasan untuk karyawan**. Berkas disimpan privat; karyawan membukanya lewat aplikasi dengan tautan sementara.',
                    'Aktifkan **Karyawan wajib menyatakan menerima** untuk peraturan yang mengikat (mis. aturan potongan), dan **Terbit di aplikasi karyawan** supaya dokumen terlihat karyawan. Hanya dokumen yang terbit terlihat.',
                    'Dokumen yang sudah punya bukti penerimaan terkunci (judul, versi, dan berkas tidak bisa diubah). Untuk versi baru, buat dokumen baru lalu cabut terbit versi lama. Filter **Belum menerima** menampilkan karyawan yang belum menyatakan menerima.',
                ],
                'tips' => [
                    'Aturan potongan telat dan Alpha sebaiknya tertulis di Peraturan Perusahaan yang sudah diterima karyawan; Dashboard HR menandai peraturan yang belum diterima.',
                ],
            ],
            [
                'id' => 'installer-mulai',
                'title' => 'Installer: mulai memakai aplikasi karyawan',
                'audience' => 'installer',
                'summary' => 'Apa saja yang ada di aplikasi untuk installer, apa tugas installer di sana, dan apa yang dipegang leader atau Store Manager.',
                'menus' => [],
                'steps' => [
                    'Masuk lewat aplikasi karyawan dengan email atau No. HP, dan password dari admin. Installer tidak memakai panel web; semuanya lewat aplikasi. Lupa password? Pakai fitur lupa password di layar masuk (butuh email), atau minta admin; yang masuk dengan No. HP tanpa email meminta admin mengatur ulang. Ganti password lewat nama di bagian atas **Beranda**.',
                    $payroll
                        ? 'Bilah bawah berisi **Beranda**, **Absensi**, **Booking**, **Gaji**, dan **Profil**. Menu lain ada sebagai kotak di Beranda: **SPK**, **Kotak Masuk**, **Slip Gaji**, **K3 & Penilaian**, **Peraturan & Kebijakan**, dan **Panduan**.'
                        : 'Bilah bawah berisi **Beranda**, **Absensi**, **Booking**, dan **Profil**. Menu lain ada sebagai kotak di Beranda: **SPK**, **Kotak Masuk**, **K3 & Penilaian**, **Peraturan & Kebijakan**, dan **Panduan**.',
                    'Pekerjaan muncul di **Booking Toko** dan **SPK**, hanya untuk booking yang DITUGASKAN, bukan seluruh booking toko. Saat leader menugaskan atau mencopot dari sebuah booking, ada pemberitahuan "Penugasan Instalasi Baru" atau "Penugasan Dicabut"; riwayatnya ada di **Kotak Masuk**. Periksa kotak masuk di awal hari.',
                    'Yang dipegang leader installer, Store Manager, atau atasan, bukan installer: konfirmasi dan pembatalan booking, chat dengan pelanggan (kecuali installer yang diberi **Akses chat booking**), foto penerimaan, Quality Check, serah terima, dan penugasan installer. Layar-layar itu ditolak untuk akun installer; hubungi leader kalau ada kendala di lapangan.',
                    $payroll
                        ? 'Tugas di aplikasi: melihat detail pengerjaan, melengkapi SPK, absen, mengajukan izin dan koreksi, dan membaca slip gaji, perlengkapan, dan peraturan. Langkah tiap tugas ada di panduan Installer: mengerjakan satu booking dan Installer: absensi, gaji, dan K3.'
                        : 'Tugas di aplikasi: melihat detail pengerjaan, melengkapi SPK, absen, mengajukan izin dan koreksi, dan membaca perlengkapan dan peraturan. Langkah tiap tugas ada di panduan Installer: mengerjakan satu booking dan Installer: absensi, izin, dan K3.',
                ],
                'tips' => [
                    'Booking yang belum ditugaskan tidak muncul sama sekali; itu normal, bukan error.',
                    'Daftar kotak di Beranda bisa berbeda antar akun menurut hak akses.',
                ],
            ],
            [
                'id' => 'installer-pekerjaan',
                'title' => 'Installer: mengerjakan satu booking',
                'audience' => 'installer',
                'summary' => 'Dari melihat detail pengerjaan sampai melengkapi SPK dan menandai kendaraan keluar.',
                'menus' => [],
                'steps' => [
                    "Buka **Booking Toko** lalu pilih booking. Layar **Detail Pengerjaan** menampilkan Layanan, Tanggal, Lama Pengerjaan, Toko, Plat Nomor, Kendaraan, Warna, Ukuran Kendaraan, Pelanggan, Status, dan rekan Installer, dan Catatan. Layanan berat (PPF, Kaca Film) bisa berlangsung beberapa hari; layanan ringan (Detailing, Premium Wash) berlangsung per jam, dan jamnya tertulis di Tanggal.",
                    'Kalau SPK sudah dibuat, tekan **Lihat SPK**. Kalau belum, tekan **Buat SPK** (installer yang ditugaskan di booking itu boleh membuatnya). Daftar semua SPK ada di **Surat Perintah Kerja**.',
                    'Di SPK, lengkapi data kendaraan (**No. Polisi**, **No. Rangka**, merek, tahun, jenis, kilometer, BBM, battery), centang daftar **Uraian Pekerjaan**, **Extra Services**, dan **Perlengkapan Kendaraan** yang sesuai, lalu isi **Catatan** kalau perlu. Tekan **Simpan Perubahan** supaya tersimpan.',
                    'Ketuk **Kondisi Kendaraan** untuk menandai kerusakan yang sudah ada sebelum pengerjaan pada diagram kendaraan (C cat luka, B baret dalam, P penyok, G kaca baret atau retak, M komponen hilang, OS over spray). Ini bukti kondisi unit saat diterima; tandai teliti, lalu tekan **Simpan Kondisi Kendaraan**.',
                    'Jam keluar SPK terisi otomatis saat penjaga memeriksa kode **Surat Izin Keluar** kendaraan itu; tidak ada tombol tandai keluar di SPK. Untuk produk film yang wajib dilacak gulungannya, pemeriksaan kode ditolak sampai pemakaian gulungan dicatat (suratnya tetap berlaku); catat dulu di Produk PPF/WF, lalu penjaga memeriksa lagi.',
                    'Kendala lain, mis. unit tidak sesuai data, kerusakan baru, atau jadwal mundur, sampaikan ke leader installer. Chat dengan pelanggan dipegang leader, kecuali kamu diberi **Akses chat booking** (lalu booking punya tab Chat dan kamu bisa menandai tahap lewat **Update Tahap**).',
                ],
                'tips' => [
                    'SPK yang sudah keluar tetap bisa dibuka, tapi pastikan datanya benar sebelum kendaraan keluar lewat Surat Izin Keluar.',
                    'Foto penerimaan dan serah terima dikelola leader atau Store Manager, bukan installer.',
                ],
            ],
            [
                'id' => 'installer-hr',
                'title' => $payroll ? 'Installer: absensi, izin, gaji, dan K3' : 'Installer: absensi, izin, dan K3',
                'audience' => 'installer',
                'summary' => $payroll
                    ? 'Absen masuk dan keluar, koreksi, izin dan cuti, slip gaji dan komisi, perlengkapan, dan peraturan.'
                    : 'Absen masuk dan keluar, koreksi, izin dan cuti, perlengkapan, dan peraturan.',
                'menus' => [],
                'steps' => [
                    'Di **Absensi**, tekan **Absen Masuk** saat tiba dan **Absen Keluar** saat pulang. Absen memakai lokasi dan hanya berhasil di dalam radius toko; aktifkan GPS. Tekan **Cek Jarak Saya ke Toko** kalau absen ditolak karena jarak.',
                    'Lupa absen? Tekan **Ajukan Koreksi Absensi**, isi Tanggal, Jam Masuk, Jam Keluar, dan Alasan. Atasan menyetujui atau menolak; hasilnya ada di Riwayat Pengajuan.',
                    'Tidak masuk karena sakit atau keperluan lain: tekan tombol Ajukan / Lihat Izin & Cuti, lalu **Ajukan Izin/Cuti** (pilih Jenis, **Dari Tanggal**, **Sampai Tanggal**, tulis Alasan, dan lampirkan foto kalau dibutuhkan). Pengajuan menunggu persetujuan admin; bisa dibatalkan selama belum diproses.',
                    ...($overtime ? ['Perlu lembur? Lembur harus diajukan dan disetujui LEBIH DULU, tidak boleh seenaknya. Buka **Pengajuan Lembur** dari layar Absensi, isi tanggal dan jam, pilih Booking yang dikerjakan atau jelaskan pekerjaannya, lalu tekan **Ajukan Lembur**. Kerjakan lembur hanya setelah disetujui; hanya jam yang disetujui diakui sebagai lembur (batas 4 jam per hari dan 18 jam per minggu). Absen keluar tetap harus dilakukan di dalam radius toko.',] : []),
                    ...($payroll ? ['**Slip Gaji** menampilkan Gaji Pokok, Gaji Berjalan, Komisi Installer, dan Gaji Bersih per bulan, dan bisa diunduh lewat **Download Slip Gaji (PDF)**. Kalau ada pekerjaan yang tarif komisinya belum diatur, aplikasi memberi tahu bahwa komisi itu belum ikut ditotal; tanyakan ke atasan.'] : []),
                    '**K3 & Penilaian** menampilkan perlengkapan (APD) atas nama sendiri beserta jatuh tempo ganti, pelatihan dan sertifikat, dan penilaian kinerja. Tekan **Saya Sudah Membaca** setelah membaca penilaian. Penilaian untuk pembinaan, bukan penentu gaji.',
                    '**Peraturan & Kebijakan** berisi peraturan perusahaan dan SOP. Baca dokumennya dan tekan tombol penerimaan kalau diminta. Aturan potongan telat dan Alpha hanya sah kalau tertulis di peraturan yang sudah diterima.',
                    '**Profil** menampilkan masa kerja dan kontrak, data diri, kontak darurat, dan dokumen. Kalau ada data yang salah, minta HR memperbaikinya. Surat peringatan yang pernah diterbitkan ada di **Riwayat Surat Peringatan** pada layar Absensi.',
                ],
                'tips' => [
                    $payroll ? 'Koreksi absensi yang disetujui ikut memengaruhi perhitungan telat dan gaji.' : 'Koreksi absensi yang disetujui ikut memengaruhi perhitungan telat.',
                    $payroll ? 'Aturan ini sama untuk semua karyawan; yang khusus installer hanyalah komisi pada Slip Gaji.' : 'Aturan ini sama untuk semua karyawan.',
                ],
            ],
            [
                'id' => 'kirim-notifikasi',
                'title' => 'Kirim Notifikasi, kampanye, dan template',
                'summary' => 'Mengirim pesan push ke pelanggan atau partner, menjadwalkannya, menyimpan template, dan memantau hasil tiap kampanye.',
                'menus' => ['SendNotification', 'NotificationCampaignResource', 'NotificationTemplateResource'],
                'steps' => [
                    "Di **Kirim Notifikasi** pilih **Kirim Ke**: Pelanggan (aplikasi utama) atau Partner (mitra referral). Tentukan penerima: **Kirim ke semua pengguna** atau **Pilih Pelanggan** (untuk partner: **Kirim ke semua partner** atau **Pilih Partner**). Untuk pelanggan, kalau tidak dikirim ke semua, pilih **Sasaran**: **Pilih pelanggan satu per satu** atau **Segmen pelanggan (berdasarkan kriteria)** dengan **Grup Pelanggan**, **Riwayat Booking**, **Belum Booking Sejak (bulan)**, dan **Punya garansi aktif**. Semua kriteria yang diisi berlaku bersamaan, dan anggota segmen dihitung saat notifikasi dikirim, termasuk pada kiriman terjadwal. Tekan **Pratinjau Penerima** untuk melihat jumlahnya; pratinjau hilang sendiri kalau sasaran atau jenis pesan diubah.",
                    "Pilih **Jenis Pesan** untuk pelanggan. **Promosi** (diskon, penawaran, ajakan membeli) hanya dikirim ke pelanggan yang sudah menyetujui menerima promo di aplikasi, dibatasi {$promoMax} kampanye per 7 hari, dan tidak dikirim pada jam tenang ({$quietHours}). **Informasi penting** (jadwal, perubahan layanan) dikirim ke semua pelanggan dan jangan dipakai untuk promosi.",
                    'Isi **Judul Notifikasi** dan **Isi Pesan**, atau mulai dari **Pakai Template (opsional)**. Pada bagian Deep Link (hanya notifikasi Pelanggan) pilih **Tujuan Halaman** supaya ketukan notifikasi membuka halaman tertentu; penghitung karakter di Judul dan Isi Pesan membantu, karena layar kunci hanya menampilkan sekitar 40 dan 100 karakter pertama; **ID Record (opsional)** diisi kalau tujuannya halaman detail garansi atau booking.',
                    "Sebelum kirim ke banyak orang, tekan **Kirim Uji ke Perangkat Saya** untuk melihat tampilannya di HP sendiri (hanya ke akun sendiri, tidak ke pelanggan, dan tidak tercatat sebagai kampanye). Kirim sekarang, atau aktifkan **Jadwalkan pengiriman** lalu isi **Waktu Kirim (WIB)** (minimal 2 menit dari sekarang). Promosi tidak bisa dijadwalkan pada jam tenang ({$quietHours}).",
                    'Pesan yang akan dipakai lagi disimpan dengan **Simpan sebagai template** (isi **Nama Template**; judul dan isi wajib ada). Di **Template Notifikasi** template bisa diubah namanya, disunting, dihapus, atau dipakai lagi lewat **Pakai**.',
                    '**Kampanye Notifikasi** mencatat setiap kiriman: **Status** (Terjadwal, Sedang dikirim, Terkirim, Gagal, Dibatalkan), **Penerima**, **Dilewati** (mis. belum menyetujui promo), perangkat **Terkirim** dan **Gagal / Token Mati**, dan hasil kuitansi dari Expo. Kolom **Sasaran** menyebut siapa yang dituju, **Dibaca** menunjukkan berapa pelanggan sudah membuka promosi itu, dan angka hasil bisa diklik untuk membuka Log Pengiriman kampanye itu. **Duplikat** membuka Kirim Notifikasi dengan isi dan sasaran kampanye itu sudah terisi (jadwal tidak ikut). Kampanye yang masih terjadwal bisa dihentikan dengan **Batalkan**; ini tidak bisa diurungkan. **Export Excel** tersedia untuk akses penuh.',
                ],
                'tips' => [
                    'Notifikasi booking dan transaksi dikirim otomatis oleh sistem dan tidak terpengaruh jam tenang atau batas promosi.',
                    'Pelanggan yang menolak promo tidak menerima Promosi, jadi jumlah Penerima bisa lebih kecil dari jumlah pelanggan.',
                ],
            ],
            [
                'id' => 'riwayat-notifikasi',
                'title' => 'Riwayat Notifikasi, Log Pengiriman, dan Katalog Notifikasi',
                'summary' => 'Menelusuri notifikasi yang pernah dikirim, memeriksa apakah sebuah push sampai ke perangkat, dan melihat daftar semua titik pengiriman otomatis.',
                'menus' => ['CustomerNotificationResource', 'PartnerNotificationResource', 'NotificationDeliveryResource', 'NotificationCatalogPage'],
                'steps' => [
                    '**Riwayat Notifikasi** (pelanggan) dan **Riwayat Notifikasi Partner** mendaftar pesan yang dikirim admin: **Judul**, **Isi**, **Target**, **Deep Link**, **Dikirim Oleh**, dan **Dikirim**. Saring dengan **Siaran ke semua pelanggan** atau **Khusus pelanggan tertentu** (partner: **Siaran ke semua partner** atau **Khusus partner tertentu**), dan **Dari Tanggal** dan **Sampai Tanggal**. Di Riwayat Notifikasi pelanggan, kolom **Jenis** membedakan Promosi dan Informasi, dan pencarian bisa memakai nama atau nomor pelanggan.',
                    '**Log Pengiriman** menjawab "apakah notifikasi ini sampai ke orang itu": satu baris per perangkat dengan **Penerima**, **Judul**, **Hasil**, dan **Keterangan**. Hasilnya: Menunggu kuitansi, Terkirim, Gagal, Token mati, atau Tidak diketahui. Hasil "Menunggu kuitansi" berubah sendiri setelah kuitansi Expo diperiksa (**Kuitansi Diperiksa**). Token mati berarti aplikasi sudah dihapus atau perangkat tidak lagi terdaftar; itu bukan kesalahan pesan. Saring dengan **Kampanye**, cari nama penerima, atau **Export Excel** (90 hari terakhir, akses penuh). "Perangkat tanpa akun" berarti perangkat belum ditautkan ke akun mana pun.',
                    'Karyawan yang bekerja lewat panel (mis. pengguna iPhone tanpa aplikasi karyawan) bisa menerima notifikasi di HP: buka menu avatar di pojok kanan atas, pilih **Notifikasi di HP**, lalu tekan **Aktifkan notifikasi**. Di iPhone, panel harus dipasang dulu ke Layar Utama lewat Safari (Bagikan, lalu Tambahkan ke Layar Utama; butuh iOS 16.4 atau lebih baru) dan dibuka dari ikonnya. Setelah aktif, semua pemberitahuan yang muncul di lonceng panel (permohonan menunggu persetujuan, memo barang, pengajuan karyawan) ikut masuk sebagai notifikasi di HP, dan ketukannya membuka halaman terkait. Satu akun bisa mengaktifkannya di beberapa perangkat.',
                    '**Katalog Notifikasi** adalah daftar baca-saja semua titik di sistem yang mengirim push, beserta penerimanya (pelanggan atau karyawan) dan apakah karyawan juga mendapat catatan di lonceng panel. Pakai untuk menjawab "notifikasi ini datang dari mana". Kolom **Terakhir terkirim** (dari Log Pengiriman 90 hari) membantu menemukan jenis notifikasi yang tidak pernah terpicu; hanya judul yang tetap yang bisa dicocokkan.',
                ],
                'tips' => [
                    'Log Pengiriman dibersihkan otomatis setelah 90 hari.',
                    'Pelanggan selalu mendapat baris di kotak masuk aplikasinya; karyawan punya Kotak Masuk sendiri di aplikasi karyawan.',
                ],
            ],
            [
                'id' => 'master-data',
                'title' => 'Master Data: toko, kendaraan, dan luas kaca',
                'summary' => 'Mengisi data dasar yang dipakai booking, harga, absensi, dan laporan, dan memeriksa kelengkapannya di Pusat Master Data.',
                'menus' => ['MasterDataCenter', 'StoreResource', 'VehicleResource', 'VehicleGlassAreaResource'],
                'steps' => [
                    '**Pusat Master Data** menghitung data yang masih kurang (kendaraan, luas kaca, toko, produk) dan menautkan ke tempat memperbaikinya lewat tombol **Buka**. Butir bertanda penting perlu ditindak; butir lain hanya saran. Tombol **Lihat daftarnya** di tiap butir membuka daftar menu terkait dengan filter yang sudah menyala, sehingga yang tampil hanya baris yang bermasalah. Angka di menu menunjukkan jumlah butir penting yang masih perlu ditindak. Halaman ini hanya membaca.',
                    'Di **Toko/Dealer** isi **Nama Toko**, **Kode Toko** (singkat dan unik, untuk laporan), **Penanggung Jawab**, **Kota**, dan **No. Telepon**. Tempel **Tempel Link Google Maps** supaya **Latitude** dan **Longitude** terisi otomatis; koordinat dibutuhkan untuk absen berbasis lokasi. Isi **Google Place ID** untuk tombol review di aplikasi.',
                    'Kapasitas: **Kapasitas Instalasi / Hari (Default)** untuk PPF dan Kaca Film (nilai awal saat booking dikonfirmasi, masih bisa diubah per booking), **Kapasitas Layanan Ringan / Jam** untuk Detailing dan Premium Wash, dan **Jumlah Slot Detailing** dan **Jumlah Slot Instalasi & QC** untuk laporan utilisasi zona. Toko yang belum diisi slotnya dilewati laporan itu.',
                    'Absensi: **Radius Absen (meter)** (kosong berarti 150 m) dan **Toleransi Pengingat Absen & Pulang Cepat (menit)** (kosong berarti 15 menit). Toleransi ini hanya untuk pengingat dan bukan dasar potongan telat; aturan potongan ada di Aturan Potongan Absensi.',
                    '**Jam Operasional**: satu baris per kelompok hari dengan **Jam Buka**, **Jam Tutup**, dan istirahat **Mulai Istirahat (opsional)** dan **Selesai Istirahat (opsional)** kalau ada; tandai hari **Libur** kalau tutup. Jam istirahat dikurangi dari jam kerja efektif untuk potongan Alpha per jam.',
                    'Form Toko dibagi tab: **Identitas**, **Jam Operasional**, **Kapasitas & Absen**, dan **Lokasi & Review**. Kode Toko, Penanggung Jawab, status Aktif, dan seluruh tab Kapasitas & Absen hanya bisa diubah akses penuh; karyawan dengan izin ubah hanya mengubah data lainnya, mis. telepon dan jam operasional. Di daftar, kolom **Kelengkapan** menyebut data yang masih kurang, dan filter **Data belum lengkap** menyaringnya.',
                    'Toko yang sudah punya data (booking, karyawan, installer, garansi) tidak bisa dihapus: matikan **Aktif (tampil di web publik)**. Form memberi peringatan kalau toko masih punya karyawan aktif atau booking yang belum selesai. Di aplikasi pelanggan, daftar toko menampilkan tanda **Buka** atau **Tutup** menurut jam operasional hari ini (waktu WIB).',
                    '**Kendaraan** adalah katalog yang muncul di aplikasi dan formulir: **Merek**, **Tipe / Model**, **Varian**, **Kategori Ukuran** (S, M, L, XL, XXL; menentukan harga), dan **Tipe Bodi**. Satu merek+model sebaiknya hanya punya satu ukuran; ukuran ganda membuat harga ambigu. Kendaraan yang tidak ditawarkan lagi dinonaktifkan lewat **Nonaktifkan**, bukan dihapus; riwayat penawaran dan kendaraan pelanggan tetap utuh.',
                    '**Luas Kaca** menyimpan luas kaca (m2) per merek+model: **Depan**, **Samping**, **Belakang**, **Sunroof**, dan **Total**, untuk menghitung kebutuhan bahan dan harga kaca film. Samakan penulisan merek dan modelnya dengan menu Kendaraan supaya terhubung (kolom **Di katalog**). Hanya akses penuh yang mengubah data ini dan menjalankan **Import dari Google Sheet**; karyawan lain hanya melihat, kecuali diberi izin aksi.',
                    'Saat import, baca **Pratinjau** dulu. Bawaannya hanya menambah baris baru; aktifkan **Perbarui juga baris yang nilainya berbeda dari data di sistem** kalau memang ingin menimpa data yang ada.',
                    'Katalog kendaraan bisa diisi massal: **Export Excel** menghasilkan file dengan format yang sama dengan **Import Kendaraan**, jadi alurnya export, koreksi di Excel, lalu import. **Hanya pratinjau (tidak menyimpan)** menyala bawaan; matikan lalu jalankan lagi untuk menyimpan. **Duplikat sebagai varian** membuat varian baru dari kendaraan yang ada, dan **Isi Luas Kaca** mengisi luas kaca langsung dari baris kendaraan. Filter seperti **Tanpa tipe bodi**, **Tanpa luas kaca**, dan **Ukuran bentrok (satu model, beda ukuran)** membantu membersihkan katalog; kolom **Dipakai** menunjukkan berapa penawaran, kendaraan pelanggan, dan studi kasus yang memakainya.',
                    'Di **Luas Kaca**, filter **Belum di katalog kendaraan** menampilkan baris yatim dan aksi **Buat Kendaraan** menambahkannya ke katalog. Riwayat perubahan tiap baris ada di bagian bawah halaman ubah.',
                ],
                'tips' => [
                    'Kapasitas yang salah memengaruhi kemungkinan tanggal booking yang bisa dipilih; ubah dengan hati-hati.',
                ],
            ],
            [
                'id' => 'histori-aktivitas',
                'title' => 'Riwayat Aktivitas: jejak siapa mengubah apa',
                'summary' => 'Menelusuri perubahan data dan kejadian keamanan akun, melihat nilai sebelum dan sesudah, dan mengekspornya.',
                'menus' => ['ActivityResource'],
                'steps' => [
                    'Menu ini hanya untuk akses penuh, atau karyawan yang kotak **Riwayat Aktivitas** dicentang secara eksplisit di Akses Menu akunnya (mis. supervisor Finance atau IT). Akun dengan akses menu kosong (semua menu) TIDAK otomatis melihatnya karena isinya sensitif.',
                    'Daftar menampilkan **Waktu (WIB)**, **Pelaku**, **Modul**, **Aksi**, **Asal** (Panel Admin, Aplikasi Karyawan, Aplikasi Pelanggan, API, Web, atau Sistem), **Objek**, dan **Deskripsi**. Tab **Semua**, **Perubahan Berisiko** (mis. gaji, akses, periode, harga, hapus), dan **Keamanan Akun** (masuk gagal, ganti dan reset password) menyempitkan tampilan.',
                    'Saring dengan **Modul**, **Pelaku**, **Pelaku (Pelanggan)**, **Asal**, **Aksi** (dibuat, diubah, dihapus, masuk, dan seterusnya), **Rentang Cepat** (Hari ini, 7 hari terakhir, 30 hari terakhir), **Dari Tanggal (WIB)** dan **Sampai Tanggal (WIB)**, atau **Objek** (**Jenis Objek** dan **Nomor Objek**) untuk menelusuri riwayat satu data, mis. satu booking. Kotak cari Deskripsi juga mengenali nama modul dan nomor objek ("12" atau "#12").',
                    'Buka sebuah baris untuk melihat **Email Pelaku**, **Alamat IP**, **Perangkat**, **Alasan** (kalau diisi), dan **Nilai Sebelumnya** dan **Nilai Baru** per kolom. **Riwayat Objek** membuka semua aktivitas pada data yang sama. Bagi karyawan non-akses-penuh, nilai gaji, rentang gaji, dan data rekening atau NPWP pemasok tampil "(disembunyikan)" di layar dan export. IP dan perangkat hanya dicatat untuk karyawan, bukan pelanggan.',
                    "Export hasil filter lewat **Export ke Excel** (maksimal {$exportMax} baris; persempit rentang kalau lebih). Export itu sendiri tercatat sebagai kejadian di riwayat.",
                ],
                'tips' => [
                    'Log tidak bisa diubah atau dihapus oleh siapa pun; koreksi data dilakukan di modul aslinya dan akan muncul sebagai catatan baru.',
                    'Perubahan oleh sistem terjadwal tercatat sebagai "Sistem (otomatis)" tanpa pelaku.',
                ],
            ],
            [
                'id' => 'leader-harian',
                'title' => 'Leader installer: tugas harian di aplikasi',
                'audience' => 'installer_leader',
                'summary' => 'Dari menugaskan installer dan menerima unit sampai chat progres, Quality Check, serah terima, dan menyelesaikan booking; plus apa yang hanya boleh dilakukan Store Manager.',
                'menus' => [],
                'steps' => [
                    'Leader installer memegang sisi lapangan: menugaskan installer, menerima unit, berbicara dengan pelanggan lewat chat, memeriksa hasil, dan menyerahkan unit. Installer biasanya tidak ikut chat dan tidak melihat layar-layar ini, kecuali yang diberi **Akses chat booking**. Di chat, nama tampil sebagai "Leader Installer". Yang terlihat hanya booking toko sendiri, dan perlu akses menu Booking (diatur admin).',
                    'Awal hari: buka **Booking Toko**, periksa booking Confirmed yang jadwalnya hari ini dan beberapa hari ke depan. Ada booking baru berstatus Pending? Tekan **Konfirmasi Booking** (isi lama pengerjaan kalau perlu; **Kapasitas Instalasi per Tanggal** menunjukkan hari mana yang masih longgar untuk layanan berat) atau ubah tanggalnya lewat **Ubah Jadwal** (alasan wajib untuk booking yang sudah Confirmed). Pengajuan ganti jadwal dari pelanggan disetujui atau ditolak di kartu pengajuan pada booking.',
                    'Tugaskan installer lewat **Assignment Booking**: pilih satu atau lebih di **Installer (bisa lebih dari satu)**, lalu nyalakan **Akses chat booking** untuk installer yang boleh ikut chat booking itu (bawaannya mati), lalu **Simpan**. Hanya installer aktif toko itu yang bisa dipilih. Sistem memberi peringatan kalau installer sudah bertugas di booking lain pada tanggal yang bertumpuk; peringatan tidak memblokir. Installer yang ditambahkan atau dicopot menerima pemberitahuan.',
                    'Saat unit datang, buka **Foto Penerimaan**: foto empat sudut (depan, belakang, kiri, kanan) dan setiap **Kerusakan yang sudah ada** lengkap dengan keterangan bagiannya (wajib). Lalu buat SPK lewat tombol Buat SPK di booking; installer akan melengkapinya (lihat panduan SPK).',
                    'Tandai progres lewat **Update Tahap** (tombol di Ringkasan booking, atau lewat menu **Aksi**), boleh dengan foto; pesan teks dikirim di tab Chat. Pelanggan menerima notifikasi tiap tahap. Tahap hanya bisa maju. Salah memilih tahap? Hanya Store Manager atau akses penuh yang bisa memperbaikinya lewat **Koreksi Tahap**. Detailing dan Premium Wash tidak punya tahap pengerjaan.',
                    'Setelah pengerjaan selesai, buka **Update Tahap** dan tekan **Periksa** pada baris Quality Check, lalu isi daftar periksanya: jawab **Lulus** atau **Tidak lulus** tiap butir (butir tidak lulus wajib diberi catatan), lalu **Kirim Hasil QC**. Unit yang dikerjakan sendiri tidak bisa diperiksa sendiri; minta leader atau Store Manager lain. Pada booking dua produk, kedua produk harus sudah di tahap akhirnya.',
                    'Setelah QC lulus, buka **Serah Terima Unit** (tombol **Serah Terima** di Update Tahap, atau lewat menu **Aksi**) saat pelanggan mengambil kendaraan: centang bahwa petunjuk perawatan sudah disampaikan, dan untuk PPF dan Kaca Film pastikan tanda tangan basah di kertas sudah diterima (wajib; untuk Detailing dan Premium Wash opsional). Tambahkan foto kondisi akhir kalau perlu. Centang izin foto pemasaran HANYA kalau pelanggan menyetujuinya; bawaannya tidak ada izin. Tekan **Catat Serah Terima** (hanya sekali per booking), lalu **Selesaikan Booking**.',
                    'Yang TIDAK bisa dilakukan dan harus diteruskan ke Store Manager atau akses penuh: membatalkan booking, menandai pelanggan tidak datang, menyetujui pembatalan dari pelanggan, dan mengoreksi tahap. Aplikasi menolaknya dengan pesan yang jelas.',
                    'Kendala installer di lapangan (unit tidak sesuai data, kerusakan baru, jadwal mundur) diteruskan ke leader; leader yang berbicara dengan pelanggan dan memutuskan langkah berikutnya.',
                ],
                'tips' => [
                    'Foto penerimaan dan kerusakan yang sudah ada adalah bukti kondisi unit; lengkapi sebelum pengerjaan dimulai.',
                    'Alur lengkap semua layanan dan syarat selesai ada di panduan Booking; panduan ini hanya merangkum bagian leader.',
                ],
            ],
            [
                'id' => 'store-manager-harian',
                'title' => 'Store Manager: tugas harian dan wewenang',
                'audience' => 'store_manager',
                'summary' => 'Yang diputuskan setiap hari untuk satu toko: booking, absensi, pengeluaran, dan persetujuan, dan batas wewenang dibanding Leader dan akses penuh.',
                'menus' => [],
                'steps' => [
                    'Lingkup kerja adalah SATU toko: booking, absensi, pengeluaran, dan pengajuan yang terlihat hanya milik tokonya. Hal yang diputuskan Store Manager dan akses penuh (direksi, super admin) tersebar di aplikasi karyawan dan panel; panduan ini merangkum yang paling sering dan batasnya.',
                    'Awal hari: buka **Kotak Masuk** dan **Booking Toko**. Booking baru berstatus Pending perlu direspons dalam batas jam yang ditetapkan sistem; pengingat otomatis dikirim kalau ada yang tertunda. Tekan **Konfirmasi Booking** (periksa kapasitas dan lama pengerjaan), atau pakai **Ubah Jadwal** kalau tanggalnya perlu digeser (alasan wajib untuk booking Confirmed). Pengajuan ganti jadwal dan pembatalan dari pelanggan dijawab di kartu pengajuan pada booking: **Setujui** atau **Tolak** (alasan penolakan dikirim ke pelanggan).',
                    'Sebagian wewenang booking hanya milik Store Manager dan akses penuh, tidak dimiliki Leader maupun karyawan lain: **Batalkan Booking** (alasan wajib untuk booking Confirmed), **Tandai Tidak Datang** (hanya kalau booking Confirmed, tanggalnya sudah tiba, dan pengerjaan belum dimulai; DP yang sudah diterima dikembalikan penuh), **Koreksi Tahap** (alasan wajib; tidak mengirim notifikasi ke pelanggan), dan menyetujui pembatalan dari pelanggan.',
                    'Tugaskan installer di **Assignment Booking**, pastikan SPK dan foto penerimaan dibuat Leader atau Store Manager, dan periksa hasil kerja lewat **Quality Check**. Unit yang tidak dikerjakan sendiri boleh diperiksa.',
                    'Absensi: koreksi absensi karyawan tokonya diputuskan di menu **Koreksi Absensi** di panel dengan **Setujui** atau **Tolak**. Koreksi yang diajukan sendiri tidak bisa disetujui sendiri. Izin dan cuti tokonya juga diputuskan di menu **Izin & Cuti** (kecuali milik sendiri).',
                    'Keuangan di aplikasi: layar **Keuangan** menampilkan Saldo Kas, ringkasan hari ini (pengeluaran tercatat), dan piutang lewat jatuh tempo. Catat pengeluaran lewat **Catat Pengeluaran** dan hitung kas laci lewat **Hitung Kas**. Pengajuan pengeluaran dari karyawan tokonya muncul di **Persetujuan Pengeluaran**; tekan **Setujui** atau **Tolak Pengajuan**. Pengajuan sendiri langsung naik ke direksi.',
                    'Batas persetujuan pengeluaran: secara bawaan setelah Store Manager setuju, pengajuan tetap naik ke direksi. Kalau akses penuh mengisi batas di **Pengaturan Keuangan**, pengeluaran sampai nominal itu langsung dicatat setelah Store Manager menyetujuinya. Pengajuan sendiri tidak boleh disetujui sendiri.',
                    'Refund: bisa diajukan, tapi baru berlaku setelah akses penuh menyetujuinya di **Persetujuan Transaksi**. Yang terlihat hanya pengajuan tokonya.',
                ],
                'tips' => [
                    'Semua keputusan tercatat di Riwayat Aktivitas dengan nama dan waktu.',
                    'Kalau sebuah tombol tidak muncul, kemungkinan itu wewenang akses penuh atau tahap berikutnya dalam alur persetujuan, bukan error.',
                ],
            ],
            [
                'id' => 'finance-harian',
                'title' => 'Spv Finance: rutinitas dan batas wewenang',
                'audience' => 'spv_finance',
                'summary' => 'Yang dikerjakan harian, mingguan, dan akhir bulan di panel, dan hal-hal yang sengaja hanya boleh dilakukan direksi atau akses penuh.',
                'menus' => [],
                'steps' => [
                    'Akses diatur admin lewat Akses Menu akun. Bagan Akun, Jurnal Umum, Rekonsiliasi Bank, dan Penggajian hanya berlaku untuk jabatan Spv Finance; mencentang menu itu untuk role lain tidak membukanya. Spv Finance bekerja lintas toko dan melihat jurnal seluruh perusahaan. Hak membuat, mengubah, menghapus, dan memposting TIDAK ada bawaan; tiap hak itu harus diberikan admin di Hak Akses Detail. Tanpa hak itu, hanya bisa melihat.',
                    'Harian: periksa **Transaksi Keuangan** toko (kategori, rekening, nota), lalu **Rekonsiliasi Bank** (import mutasi dan cocokkan dengan transaksi), dan pantau Hutang Usaha dan Piutang Usaha yang jatuh tempo. Persetujuan pengeluaran toko berjalan lewat Store Manager lalu direksi; itu bukan keputusan Spv Finance.',
                    '**Jurnal Umum**: jurnal manual dibuat sebagai draft dan harus seimbang. Jurnal buatan sendiri tidak bisa diposting atau dibalik sendiri; minta orang lain yang berhak (direksi atau Spv Finance lain dengan hak ubah) memprosesnya. Direksi diberi tahu setiap kali Spv Finance memposting jurnal. Jurnal otomatis (booking, transaksi keuangan, penyusutan, DP) dibalik lewat modul asalnya, bukan dari sini.',
                    'Akhir bulan, penggajian: pastikan **Kelengkapan Data Karyawan** beres, jalankan **Generate Payroll Bulanan** untuk bulan yang sudah selesai penuh, isi **Komponen Gaji**, lalu tekan **Ajukan Pembayaran**. Penandaan dibayar tidak bisa dilakukan sendiri: direksi yang menekan **Setujui & Tandai Dibayar**, dan baru saat itu gaji diposting ke Jurnal Umum.',
                    '**Tutup Periode** dan **Tutup Tahun Buku** hanya untuk akses penuh; menunya tidak terbuka untuk Spv Finance. Yang perlu disiapkan: tidak ada jurnal Draft yang tertinggal di bulan itu (posting atau hapus), jurnal seimbang, rekonsiliasi bank selesai, dan selisih sub-buku sudah dijelaskan. Setelah itu minta direksi menutup periode, bulan demi bulan dari yang paling lama.',
                    'Untuk membaca hasilnya pakai laporan keuangan (Laba Rugi, Neraca, Arus Kas, Buku Besar); langkah rinci tiap menu ada di panduan Transaksi Keuangan, Kas dan Bank, Jurnal dan Bagan Akun, Hutang dan Piutang, Penggajian bulanan, dan Laporan Keuangan.',
                ],
                'tips' => [
                    'Kalau sebuah tombol tidak muncul, kemungkinan itu hak yang belum diberikan atau wewenang direksi (pemisahan tugas), bukan error.',
                    'Koreksi untuk periode yang sudah ditutup tidak dibuat dengan mengubah jurnal lama; minta direksi membuka kembali bulannya dengan alasan tertulis.',
                ],
            ],
            [
                'id' => 'hr-harian',
                'title' => 'HR: rutinitas karyawan dan batas wewenang',
                'audience_menus' => ['LeaveRequestResource', 'ContractExtensionResource', 'WarningLetterResource', 'CompanyPolicyResource'],
                'summary' => 'Urutan kerja HR dari karyawan baru sampai kontrak, cuti, disiplin, K3, dan peraturan, dan hal-hal yang hanya boleh dilakukan akses penuh atau role lain.',
                'menus' => [],
                'steps' => [
                    'Di sistem tidak ada jabatan "HR": tugas HR dijalankan akun yang menu Karyawannya dicentang admin di Akses Menu. Panduan ini muncul bagi akun yang menu Izin & Cuti, Riwayat Kontrak, Surat Peringatan, atau Peraturan & Kebijakan-nya dicentang secara eksplisit.',
                    'Yang TIDAK bisa dilakukan, karena sengaja hanya untuk pihak lain: membuat atau mengubah akun, jabatan, dan tipe karyawan (hanya akses penuh); mencabut persetujuan izin atau cuti yang sudah diberikan (hanya akses penuh); menyetujui koreksi absensi (Store Manager toko itu atau akses penuh); dan menjalankan penggajian (Spv Finance atau akses penuh). Kalau tombol tidak muncul, itu pemisahan tugas, bukan error.',
                    'Karyawan baru: minta akses penuh membuat akunnya di User (tipe karyawan, tanggal mulai, kontrak, toko). Setelah itu pastikan peraturan yang wajib diterima sudah terbit dan periksa **Kelengkapan Data Karyawan** sampai butir yang wajib beres, karena data itu dipakai gaji dan absensi.',
                    'Setiap hari mulai dari **Dashboard HR**: kontrak dan masa percobaan yang akan berakhir, data belum lengkap, peraturan belum diterima, APD jatuh tempo, sertifikat kedaluwarsa, kejadian K3 terbuka, dan karyawan yang belum dinilai. Kerjakan yang paling dekat jatuh tempo lebih dulu.',
                    '**Izin & Cuti**: bisa mencatatkan pengajuan atas nama karyawan dan mengubahnya selama masih menunggu, tapi keputusan **Setujui** atau **Tolak** ada pada akses penuh, Store Manager, dan Spv Finance toko itu (kecuali pengajuan mereka sendiri); ingatkan mereka kalau pengajuan menumpuk. Aturan tiap jenis (maksimal hari, lampiran, memotong jatah) diatur di Jenis Izin & Cuti.',
                    '**Perpanjang Kontrak** mencatat tanggal berakhir yang baru dan tidak bisa diedit setelah tersimpan; kalau salah, catat perpanjangan baru yang benar. Menghapus riwayat tidak mengembalikan tanggal akhir kontrak di akun karyawan.',
                    '**Surat Peringatan**: boleh diterbitkan kalau admin memberi hak Buat untuk menu ini di Hak Akses Detail akun, tapi setelah terbit hanya akses penuh (atau pemegang hak ubah yang diberikan admin) yang bisa mengoreksi tingkat, alasan, dan tanggalnya, dan hanya akses penuh yang menghapus. Periksa Riwayat SP Karyawan Ini sebelum menetapkan tingkat. yang bisa diterbitkan hanya SP 1; SP 2 dan SP 3 (yang bisa berujung PHK) hanya diterbitkan akses penuh, jadi ajukan ke mereka kalau pelanggarannya layak.',
                    'K3 dan kinerja: catat pembagian APD dan pelatihan, laporkan **Kejadian K3** (tidak bisa dihapus; ditutup setelah penyebab dan tindak lanjut terisi), isi **Penilaian Kinerja** per periode (terkunci setelah dibaca karyawan), dan catat **Pekerjaan Ulang** untuk pembinaan. Semuanya bukan dasar gaji.',
                    '**Peraturan & Kebijakan**: terbitkan dokumen dengan versi dan tanggal berlaku. Dokumen yang sudah punya bukti penerimaan terkunci; untuk perubahan buat versi baru lalu cabut terbit versi lama. Potongan telat dan Alpha hanya sah kalau tertulis di peraturan yang sudah diterima karyawan.',
                    'Akhir bulan: sebelum Spv Finance menjalankan Generate Payroll Bulanan, pastikan Kelengkapan Data Karyawan dan Aturan Potongan Absensi sudah benar, dan koreksi absensi dan pengajuan cuti bulan itu sudah diputuskan.',
                ],
                'tips' => [
                    'Akun yang menu Karyawannya kosong (semua menu) tidak otomatis melihat panduan ini; panduan hanya muncul kalau menunya dicentang eksplisit.',
                    'Panduan menu per menu ada di Karyawan: akun, jabatan, dan akses menu; Izin, cuti, kontrak, dan surat peringatan; K3, pelatihan, penilaian kinerja, dan pekerjaan ulang; dan Peraturan perusahaan dan checklist karyawan.',
                ],
            ],
            [
                'id' => 'admin-toko-harian',
                'title' => 'Admin/Kasir toko: rutinitas harian dan batas wewenang',
                'audience_menus' => ['BookingResource', 'InvoiceResource'],
                'summary' => 'Dari pesanan yang masuk sampai penjualan dicatat dan kas dihitung, dan hal-hal yang hanya boleh dilakukan Store Manager atau akses penuh.',
                'menus' => [],
                'steps' => [
                    'Admin/kasir toko adalah karyawan toko tanpa jabatan khusus: akun dengan menu Booking atau Invoice yang dicentang admin. Yang terlihat dibatasi ke toko sendiri, dan di chat booking nama tampil sebagai "Admin Toko" diikuti nama tokonya. Panduan ini muncul bagi akun yang menu Booking atau Invoice-nya dicentang eksplisit.',
                    'Pesanan masuk: booking dari aplikasi muncul sebagai Pending. Pelanggan dari WhatsApp, telepon, atau yang datang langsung dibuatkan booking-nya di panel (pilih layanan; Detailing dan Premium Wash wajib memilih jam; tanggal yang penuh atau toko libur tidak bisa dipilih). Respons booking Pending dalam batas jam yang ditetapkan sistem; pengingat otomatis dikirim kalau ada yang tertunda. Calon pelanggan yang meminta penawaran masuk di Quotation (Lead): hubungi, catat, dan tetapkan hasilnya.',
                    'Hari pelaksanaan: pantau status booking toko dan jawab pesan pelanggan di chat booking kalau punya akses menu Booking. Penugasan installer, Quality Check, dan serah terima dipegang Leader atau Store Manager (lihat panduan Booking).',
                    'Penjualan booking mengikuti **Invoice** yang diterbitkan spv finance di panel (harga, voucher, dan kode referral diisi di sana). Booking baru tidak bisa **Completed** sebelum invoice terbit.',
                    'Uang muka dan pelunasan dicatat spv finance di invoice lewat **Catat Pembayaran**. Sisa tagihan yang belum dibayar tampil di tab **Piutang** pada daftar invoice; pembukuannya dilakukan di Accurate.',
                    'Refund diajukan lewat **Proses Refund** pada booking; refund dari karyawan toko menunggu persetujuan akses penuh.',
                    'Yang TIDAK bisa dilakukan, karena sengaja dibatasi: membatalkan booking, menandai pelanggan tidak datang, dan mengoreksi tahap (Store Manager atau akses penuh), dan menghapus data. Di panel, hak Void (pembatalan) dan Hapus bisa diberikan admin sebagai hak tambahan di Hak Akses Detail. Kalau tombolnya tidak muncul, minta Store Manager.',
                ],
                'tips' => [
                    'Salah mengisi invoice? Hubungi spv finance atau akses penuh; invoice yang sudah terbit hanya bisa diubah akses penuh.',
                    'Panduan menu per menu ada di Booking: dari masuk sampai selesai, Penjualan, Invoice, Quotation (Lead), dan Approval.',
                ],
            ],
            [
                'id' => 'direksi-harian',
                'title' => 'Direksi: antrian keputusan dan pengawasan',
                'audience' => 'direksi',
                'summary' => 'Semua yang bermuara ke akses penuh: persetujuan, pengaturan, dan cara mengawasi tanpa menyetujui diri sendiri.',
                'menus' => ['GuideNoteResource'],
                'steps' => [
                    'Direksi (CEO, CCO, CFO) setara dengan super admin: akses penuh ke semua menu dan semua toko, tanpa pembatasan Akses Menu. Tidak ada hak khusus per jabatan; keputusan keuangan dan karyawan dipegang semua akun akses penuh. Banyak tombol di sistem sengaja hanya muncul untuk akses penuh.',
                    'Antrian keputusan, lewat notifikasi dan menu terkait: **Persetujuan Transaksi** (refund, referral, dan DP dari karyawan), ' . ($payroll ? '**Penggajian** (**Setujui & Tandai Dibayar** atau **Tolak Pengajuan** untuk pengajuan Spv Finance), ' : '') . '**Izin & Cuti** (**Setujui** atau **Tolak**), **Permohonan Pembelian**, installer baru yang menunggu review (**Aktifkan** atau tolak), dan **Klaim & Bukti**.',
                    'Pemisahan tugas: pengajuan sendiri tidak bisa disetujui sendiri (transaksi). Pengajuan penggajian datang dari Spv Finance. Kalau perlu mengajukan sesuatu, minta akses penuh lain yang memutuskannya.',
                    'Booking: semua toko terlihat dan wewenang Store Manager dimiliki (membatalkan booking, menandai tidak datang, mengoreksi tahap). Akun ini juga bisa ditunjuk sebagai Direksi Pemantau pada sebuah booking untuk ikut memantau progresnya.',
                    'Pengaturan yang hanya dipegang akses penuh: **Profil Perusahaan** (identitas di kop invoice), akun karyawan, jabatan, dan Akses Menu di User, Aturan Potongan Absensi, Checklist QC, dan import Master Data. Atur hak tambahan seperti Void dan Hapus untuk karyawan di Hak Akses Detail, dan beri hak itu seperlunya.',
                    '**Catatan Panduan** (menu Sistem) untuk menambah catatan perusahaan di bawah panduan tertentu tanpa menunggu rilis, mis. aturan toko, batas, atau kebijakan. Satu catatan per panduan; tampil di halaman Panduan dan aplikasi karyawan, dan setiap perubahan tercatat di Riwayat Aktivitas. Jangan menulis password atau data pribadi di sana.',
                    'Pengawasan: **Riwayat Aktivitas** (tab Perubahan Berisiko dan Keamanan Akun) menunjukkan siapa mengubah apa, termasuk gaji, akses, harga, dan periode; Dashboard Lead untuk kecepatan tindak lanjut calon pelanggan; Dashboard HR untuk kontrak, data, dan K3; dan laporan penjualan.',
                ],
                'tips' => [
                    'Setiap keputusan tercatat dengan nama dan waktu di Riwayat Aktivitas.',
                    'Pengajuan pengeluaran yang menunggu terlalu lama memicu pengingat otomatis; periksa antrian di awal hari.',
                ],
            ],
            [
                'id' => 'dashboard',
                'title' => 'Dashboard: membaca angka harian dan penjualan',
                'open' => true,
                'summary' => 'Arti kartu dan grafik di Dashboard utama, dan cara memakai Dashboard Penjualan (harian, mingguan, bulanan).',
                'menus' => ['DashboardHome', 'SalesDashboard'],
                'steps' => [
                    'Dashboard utama terbuka untuk semua karyawan, tapi kartu dan grafiknya mengikuti akses menu. Karyawan toko selalu melihat tokonya sendiri. Akses penuh dengan lebih dari satu toko bisa memilih **Semua toko** atau satu toko; pilihan itu ikut tersimpan di alamat halaman.',
                    "Mulai dari **Perlu Perhatian**: tiap kartu menghitung pekerjaan yang menunggu tindakan, yaitu Garansi Hampir Kedaluwarsa (30 hari ke depan), Garansi Menunggu Review QA, Booking Pending Lewat SLA (belum dikonfirmasi lewat batas {$sla} jam), Pengajuan Jadwal Ulang Menunggu, Pengajuan Pembatalan Menunggu, Booking Lewat Tanggal (dikonfirmasi tapi belum dikerjakan), Booking Belum Lunas (Bulan Ini), dan Karyawan Belum Absen Hari Ini. Angka nol berarti beres; tindak lanjuti lewat menu yang bersangkutan.",
                    '**Pendapatan Booking**: Pendapatan Hari Ini (dibanding kemarin), Pendapatan Bulan Ini (dibanding bulan lalu), Rata-rata Nilai Booking, Sudah Diterima (Bulan Ini), dan Piutang (Bulan Ini). Angka ini hanya menghitung booking yang penjualannya SUDAH diproses, jadi penjualan yang masih menunggu persetujuan atau belum diproses belum masuk.',
                    '**Booking** menampilkan Booking Hari Ini, Garansi Aktif, Menunggu Review QA, Garansi Hampir Kedaluwarsa, dan Quotation Baru (7 Hari). Grafik di bawahnya: Tren Pendapatan Harian (bulan ini dibanding bulan lalu), Pendapatan per Kategori dan per Metode Pembayaran (bulan ini), Tren Pengajuan Garansi, Garansi per Toko, Tren Quotation, Grafik Jenis Order, dan Grafik Penjualan Outlet.',
                    '**Dashboard Penjualan** (menu terpisah; perlu dicentang di Akses Menu karena memuat omzet) bisa diatur dengan tombol **Harian**, **Mingguan**, atau **Bulanan**, ditambah panah tanggal dan **Lompat ke**. Akses penuh juga bisa memilih toko. Badge persentase di tiap angka membandingkan dengan periode sebelumnya yang sama panjang.',
                    'Angka utamanya: **Total Penjualan** (bersih, yaitu penjualan tercatat dikurangi pengembalian), ' . (config('features.finance') ? '**Penjualan Belum Dibayar (Piutang)**, **Penjualan Terbayar**, ' : '') . '**Transaksi**, **Penjualan per Transaksi**, **Produk Terjual**, dan **Produk per Transaksi**. Di bawahnya **Indikator Penjualan** (Transaksi Multi-Layanan, Pelanggan Kembali, Potongan Diberikan), penjualan per jenis layanan dan per toko, **Akumulasi dari Awal Bulan** dan **Proyeksi Bulan Ini** (selalu bulan berjalan, tidak mengikuti periode yang dipilih), dan **Ranking Installer**.',
                    'Kalau muncul peringatan kuning "booking sudah selesai tapi belum diproses ke pendapatan", nominalnya belum masuk angka. Terbitkan dulu invoice booking itu (lihat panduan Penjualan). Untuk rincian dan export pakai tautan Lihat & Export di Ringkasan Penjualan, yang membawa rentang tanggal yang sama.',
                ],
                'tips' => [
                    'Dashboard memperbarui angka saat halaman dibuka atau filter diubah, tidak terus-menerus; muat ulang halaman untuk data terbaru.',
                    'Selisih antara dashboard dan laporan biasanya berasal dari dasar yang berbeda; baca catatan "Cara baca angka" di Dashboard Penjualan dan panduan Laporan penjualan.',
                    'Akses penuh juga melihat kartu **Cadangan Database**: waktu dan ukuran cadangan terakhir di server, peringatan kalau sudah lebih dari 30 jam, dan apakah salinan di luar server (off-site) sudah diatur. Cadangan berjalan harian jam 03:00.',
                ],
            ],
            [
                'id' => 'istilah',
                'title' => 'Istilah yang sering muncul',
                'summary' => 'Arti singkat istilah di layar dan laporan.',
                'menus' => [],
                'steps' => [
                    '**Pending / Confirmed / Completed / Cancelled**: status booking (menunggu, dikonfirmasi, selesai, dibatalkan).',
                    '**Layanan berat** adalah PPF dan Kaca Film (dihitung per hari, tahap pengerjaan, tanda tangan basah wajib). **Layanan ringan** adalah Detailing dan Premium Wash (dihitung per jam, tanpa tahap pengerjaan).',
                    '**SPK**: Surat Perintah Kerja, form inspeksi kendaraan sebelum pengerjaan.',
                    '**Quality Check** (QC): pemeriksaan hasil kerja sebelum unit diserahkan. **Siap Diambil** adalah tanda hasil QC lulus, bukan status booking baru.',
                    "**Kapasitas**: jumlah pekerjaan yang bisa dikerjakan toko. Berat per hari, ringan per jam. Hanya booking Confirmed yang memakainya. **Batas respons** adalah waktu {$sla} jam bagi toko untuk merespons booking Pending.",
                    '**Opname**: penghitungan fisik stok untuk dicocokkan dengan catatan sistem.',
                    '**DP**: uang muka booking. **PPN**: pajak yang dihitung pada transaksi sesuai pengaturan. **Piutang**: sisa tagihan booking yang belum dibayar.',
                    '**Akses penuh**: peran super admin dan direksi; melihat semua toko dan semua menu.',
                ],
                'tips' => [
                    'Bingung dengan isian tertentu? Banyak kolom di form punya teks bantuan kecil di bawahnya.',
                ],
            ],
        ];

        return array_map(fn (array $guide) => $guide + [
            'category' => self::CATEGORY_BY_ID[$guide['id']] ?? 'lainnya',
            'version' => self::VERSION,
            'reviewed_at' => self::REVIEWED_AT,
        ], $guides);
    }
}
