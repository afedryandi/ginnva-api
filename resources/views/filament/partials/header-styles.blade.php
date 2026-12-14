{{--
    Gaya kepala halaman (breadcrumb, judul, subjudul, tombol aksi di kanan atas) untuk SEMUA halaman panel admin. Hanya mengubah tampilan,
    bukan isi, urutan, atau perilaku. Disisipkan global lewat render hook HEAD_END di AdminPanelProvider. Memakai kelas Filament (fi-header*,
    fi-breadcrumbs*, fi-btn) dan variabel warna Filament (--gray-*) agar ikut mode gelap (.dark).

    Ringkasnya: breadcrumb kecil dan redup (halaman aktif sedikit lebih gelap); judul 24px semi-bold dengan jarak huruf rapat; subjudul 14px;
    tombol aksi dipusatkan secara vertikal terhadap blok judul, bersudut 0.625rem, tanpa bayangan; hanya tombol utama (dan tombol bahaya) yang
    berwarna penuh, aksi sekunder seperti Export Excel berupa tombol putih bergaris netral supaya tidak bersaing dengan tombol utama;
    jarak vertikal kepala dan isi dirapatkan (32px menjadi 24px).
--}}
<style>
    .fi-page > section { padding-block: 1.5rem; gap: 1.5rem; }

    .fi-header { gap: 1rem; }
    @media (min-width: 640px) { .fi-header { align-items: center; } }
    /* Judul tidak dijepit tombol (nomor booking pecah jadi tiga baris); kalau tombolnya banyak, barisnya turun ke bawah judul dan rata kanan. */
    @media (min-width: 640px) {
        .fi-header { flex-wrap: wrap; }
        .fi-header > div:first-child { flex: 0 0 auto; max-width: 100%; }
        .fi-header > div:last-child:not(:first-child) { flex: 1 1 auto; flex-wrap: wrap; justify-content: flex-end; }
    }

    /* Breadcrumb: kecil dan redup; pemisah tipis; halaman aktif (terakhir) lebih gelap. */
    .fi-header .fi-breadcrumbs { margin-bottom: .625rem; }
    .fi-breadcrumbs-list { gap: .375rem; }
    .fi-breadcrumbs-item { gap: .375rem; }
    .fi-breadcrumbs-item-separator { width: .875rem; height: .875rem; color: rgb(var(--gray-300)); }
    .dark .fi-breadcrumbs-item-separator { color: rgb(var(--gray-600)); }
    .fi-breadcrumbs-item-label { font-size: .8125rem; line-height: 1.125rem; font-weight: 400; color: rgb(var(--gray-500)); }
    .dark .fi-breadcrumbs-item-label { color: rgb(var(--gray-400)); }
    a.fi-breadcrumbs-item-label:hover { color: rgb(var(--gray-900)); text-decoration: underline; text-underline-offset: 3px; }
    .dark a.fi-breadcrumbs-item-label:hover { color: #fff; }
    .fi-breadcrumbs-item:last-child .fi-breadcrumbs-item-label { color: rgb(var(--gray-700)); font-weight: 500; }
    .dark .fi-breadcrumbs-item:last-child .fi-breadcrumbs-item-label { color: rgb(var(--gray-200)); }

    /* Judul dan subjudul. */
    .fi-header-heading { font-size: 1.5rem; line-height: 2rem; font-weight: 600; letter-spacing: -.02em; color: rgb(var(--gray-950)); }
    .dark .fi-header-heading { color: #fff; }
    @media (min-width: 640px) { .fi-header-heading { font-size: 1.75rem; line-height: 2.25rem; } }
    .fi-header-subheading { margin-top: .25rem; font-size: .875rem; line-height: 1.375rem; color: rgb(var(--gray-500)); }
    .dark .fi-header-subheading { color: rgb(var(--gray-400)); }

    /* Tombol aksi: sejajar dengan baris judul (bukan turun 28px), kecil, bersudut halus. Tombol utama tanpa bayangan. */
    .fi-header > div:last-child { margin-top: 0 !important; gap: .5rem; }
    .fi-header .fi-btn { border-radius: .625rem; padding: .5rem .875rem; font-size: .8125rem; font-weight: 600; }
    .fi-header .fi-btn.fi-color-primary,
    .fi-header .fi-btn.fi-color-danger { box-shadow: none; --tw-ring-shadow: 0 0 #0000; }

    /* Aksi sekunder (Export, Import, Unduh, dst.): putih bergaris netral. Hijau/kuning/biru penuh di samping tombol utama saling berebut perhatian
       dan warnanya tidak memberi informasi; warna penuh dicadangkan untuk aksi utama (primer) dan aksi berbahaya (merah). */
    .fi-header .fi-btn:not(.fi-color-primary):not(.fi-color-danger) {
        background-color: #fff !important; color: rgb(var(--gray-700)) !important;
        box-shadow: inset 0 0 0 1px rgba(var(--gray-300), .9) !important; --tw-ring-shadow: 0 0 #0000;
    }
    .fi-header .fi-btn:not(.fi-color-primary):not(.fi-color-danger):hover { background-color: rgb(var(--gray-50)) !important; }
    .fi-header .fi-btn:not(.fi-color-primary):not(.fi-color-danger) .fi-btn-icon { color: rgb(var(--gray-500)) !important; }
    .dark .fi-header .fi-btn:not(.fi-color-primary):not(.fi-color-danger) {
        background-color: rgba(255, 255, 255, .04) !important; color: rgb(var(--gray-200)) !important;
        box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .12) !important;
    }
    .dark .fi-header .fi-btn:not(.fi-color-primary):not(.fi-color-danger):hover { background-color: rgba(255, 255, 255, .08) !important; }
    /* Aksi berbahaya (Hapus) di kepala halaman: putih bergaris merah lembut dengan teks merah; terisi merah penuh hanya saat disorot. Tombol utama
       tetap satu-satunya yang berwarna penuh sejak awal. */
    .fi-header .fi-btn.fi-color-danger {
        background-color: #fff !important; color: rgb(var(--danger-600)) !important;
        box-shadow: inset 0 0 0 1px rgba(var(--danger-500), .35) !important;
    }
    .fi-header .fi-btn.fi-color-danger:hover { background-color: rgb(var(--danger-50)) !important; }
    /* Ikon tombol merah bawaan Filament putih (untuk latar merah penuh); di atas latar putih di sini harus ikut merah, kalau tidak tampak hilang (ikon Tolak). */
    .fi-header .fi-btn.fi-color-danger .fi-btn-icon { color: rgb(var(--danger-600)) !important; }
    .dark .fi-header .fi-btn.fi-color-danger .fi-btn-icon { color: rgb(var(--danger-400)) !important; }
    .dark .fi-header .fi-btn.fi-color-danger { background-color: transparent !important; color: rgb(var(--danger-400)) !important; box-shadow: inset 0 0 0 1px rgba(var(--danger-400), .4) !important; }
    .dark .fi-header .fi-btn.fi-color-danger:hover { background-color: rgba(var(--danger-500), .12) !important; }
    .fi-header .fi-btn:focus-visible { outline: 2px solid rgba(var(--primary-500), .55); outline-offset: 2px; }
</style>
