{{--
    Gaya menu samping kiri (sub-navigasi klaster: Booking, Karyawan, Keuangan, dst.). Hanya mengubah tampilan, bukan isi atau urutan menu.
    Disisipkan global lewat render hook HEAD_END di AdminPanelProvider. Memakai nama kelas Filament (fi-page-sub-navigation-sidebar, fi-sidebar-*)
    dan variabel warna Filament (--gray-*, --primary-*) agar ikut warna primer perusahaan dan mode gelap (.dark).

    Ringkasnya: menu polos tanpa kotak (kartu isi di sebelahnya satu-satunya permukaan, supaya tidak ada kartu di dalam kartu); judul grup kecil
    huruf biasa redup; item 36px dengan ikon outline 18px; item aktif berlatar abu-abu netral, teks tebal, ikon berwarna primer (warna primer
    hanya menandai posisi, bukan mengisi seluruh baris); hover abu-abu lembut.
--}}
<style>
    .fi-page-sub-navigation-sidebar-ctn {
        --sb-surface: #fff;
        --sb-line: rgba(var(--gray-200), .7);
        --sb-muted: rgb(var(--gray-500));
        --sb-text: rgb(var(--gray-700));
        --sb-hover: rgba(var(--gray-100), .9);
        --sb-active-bg: rgba(var(--gray-950), .06);
        --sb-active-text: rgb(var(--gray-950));
        --sb-active-icon: rgb(var(--primary-600));
        width: 15.5rem;
    }
    /* Lebar dikunci (tidak ikut menyusut oleh flexbox), dan kolom isi di sebelahnya boleh menyusut; kalau tidak, label panjang membuat
       kartu menu meluber ke atas isi halaman. */
    @media (min-width: 768px) {
        .fi-page-sub-navigation-sidebar-ctn { flex: 0 0 15.5rem; min-width: 0; }
        .fi-page-sub-navigation-sidebar-ctn ~ div { min-width: 0; }
    }
    .dark .fi-page-sub-navigation-sidebar-ctn {
        --sb-surface: rgb(var(--gray-900));
        --sb-line: rgba(255, 255, 255, .08);
        --sb-muted: rgb(var(--gray-400));
        --sb-text: rgb(var(--gray-200));
        --sb-hover: rgba(255, 255, 255, .05);
        --sb-active-bg: rgba(255, 255, 255, .12);
        --sb-active-text: #fff;
        --sb-active-icon: rgb(var(--primary-400));
    }

    /* Wadah: polos, tanpa kotak. Jarak antar grup lega, jarak antar item rapat. */
    .fi-page-sub-navigation-sidebar {
        row-gap: 1.5rem !important;
        padding: .25rem .25rem 1rem !important;
        width: 100%; box-sizing: border-box; overflow-x: hidden;
        background: transparent;
        border: 0;
        scrollbar-color: rgba(var(--gray-400), .5) transparent;
    }

    /* Judul grup: kecil, huruf biasa, redup; hanya penanda, bukan pusat perhatian. */
    .fi-page-sub-navigation-sidebar .fi-sidebar-group { gap: .125rem; }
    .fi-page-sub-navigation-sidebar .fi-sidebar-group-button { padding: .25rem .75rem; gap: .5rem; }
    .fi-page-sub-navigation-sidebar .fi-sidebar-group-label {
        font-size: .75rem; line-height: 1rem; font-weight: 600; letter-spacing: 0; text-transform: none; color: var(--sb-muted);
    }
    .fi-page-sub-navigation-sidebar .fi-sidebar-group-icon { width: 1rem; height: 1rem; color: var(--sb-muted); }
    .fi-page-sub-navigation-sidebar .fi-sidebar-group-collapse-button { width: 1.5rem; height: 1.5rem; }
    .fi-page-sub-navigation-sidebar .fi-sidebar-group-collapse-button svg { width: 1rem; height: 1rem; }

    /* Item: tinggi seragam, ikon outline 18px, label 13px. */
    .fi-page-sub-navigation-sidebar .fi-sidebar-item-button {
        position: relative; gap: .625rem; padding: .5rem .75rem; border-radius: .625rem;
        transition: background-color .12s ease, color .12s ease;
    }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item-icon { width: 1.125rem; height: 1.125rem; color: var(--sb-muted); }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item-label { font-size: .8125rem; line-height: 1.25rem; font-weight: 500; color: var(--sb-text); }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item-button:hover { background: var(--sb-hover); }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item-button:focus-visible { outline: 2px solid rgba(var(--primary-500), .55); outline-offset: -2px; }

    /* Item aktif: latar abu-abu netral, teks tebal, ikon primer. */
    .fi-page-sub-navigation-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-button { background: var(--sb-active-bg); }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-button .fi-sidebar-item-label { color: var(--sb-active-text); font-weight: 600; }
    .fi-page-sub-navigation-sidebar .fi-sidebar-item.fi-active > .fi-sidebar-item-button .fi-sidebar-item-icon { color: var(--sb-active-icon); }

    /* Lencana jumlah (mis. lead baru): kecil, pastel, sejajar kanan. */
    .fi-page-sub-navigation-sidebar .fi-badge { font-size: .6875rem; min-width: 1.25rem; justify-content: center; padding: .0625rem .375rem; border-radius: .5rem; font-weight: 600; }
</style>
