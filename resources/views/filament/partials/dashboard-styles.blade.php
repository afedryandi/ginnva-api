{{--
    Gaya Dashboard (visual redesign). Panel memakai CSS Filament yang sudah dikompilasi, jadi semua aturan di sini CSS polos berprefiks .gd-
    dan hanya berlaku di dalam <div class="gd"> (halaman Dashboard); halaman lain tidak berubah. Warna memakai variabel abu-abu Filament
    (--gray-*) dan --primary-* supaya ikut warna primer perusahaan dan mode gelap (kelas .dark di <html>).
    Angka memakai tabular-nums supaya kolom nominal sejajar.
--}}
@once
    <style>
        .gd, .gd-head {
            /* Garis 1px abu-abu slate 200 pada 80% (border-slate-200/80), tanpa bayangan; sudut 1rem (rounded-2xl). */
            --gd-line: rgba(var(--gray-200), .8);
            --gd-surface: #fff;
            --gd-soft: rgba(var(--gray-100), .8);
            --gd-ink: rgb(var(--gray-950));
            --gd-muted: rgb(var(--gray-500));
            --gd-radius: 1rem;
        }
        .gd {
            font-feature-settings: 'tnum' 1, 'cv11' 1;
            font-variant-numeric: tabular-nums;
        }
        .dark .gd, .dark .gd-head {
            --gd-line: rgba(255, 255, 255, .08);
            --gd-surface: rgb(var(--gray-900));
            --gd-soft: rgba(255, 255, 255, .04);
            --gd-ink: #fff;
            --gd-muted: rgb(var(--gray-400));
        }

        /* Kepala halaman: judul di kiri, filter toko dan tombol utama di kanan, sejajar vertikal di tengah. */
        .gd-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem 1.5rem; margin-bottom: 2rem; }
        .gd-h1 { margin: 0; font-size: 1.625rem; line-height: 2rem; font-weight: 700; letter-spacing: -.02em; color: var(--gd-ink); }
        .gd-sub { margin: .25rem 0 0; font-size: .875rem; color: var(--gd-muted); }
        .gd-head-actions { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }

        /* Tata letak: jarak antar blok 2rem, antar kartu 1.5rem. Kolom utama 2/3 dan kolom samping 1/3 di layar lebar. */
        .gd { display: flex; flex-direction: column; gap: 2rem; }
        .gd-block { display: flex; flex-direction: column; gap: 1.5rem; }
        .gd-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 2rem; }
        .gd-col { display: flex; flex-direction: column; gap: 2.5rem; min-width: 0; }
        .gd-col--side { order: -1; }
        @media (min-width: 1280px) {
            .gd-layout--side { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); align-items: start; }
            .gd-col--side { order: 0; }
        }
        .gd-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.5rem; }
        @media (min-width: 1024px) {
            .gd-grid--2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .gd-grid--3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        .gd-grid > * { min-width: 0; }

        /* Judul blok: kalimat biasa, tebal sedang, warna teks utama; penanda kelompok, bukan hiasan. */
        .gd-title { margin: 0; font-size: 1rem; line-height: 1.5rem; font-weight: 600; letter-spacing: -.005em; color: var(--gd-ink); }

        /* Filter toko: kapsul di kepala halaman, tinggi sama dengan tombol utama (2.25rem). */
        .gd-filter {
            display: inline-flex; align-items: center; gap: .5rem; height: 2.25rem; padding: 0 1rem;
            border: 1px solid var(--gd-line); border-radius: 9999px; background: var(--gd-surface); font-size: .8125rem;
        }
        .gd-filter svg { width: 1rem; height: 1rem; color: var(--gd-muted); }
        .gd-filter select {
            border: 0; background-color: transparent; box-shadow: none; outline: none; padding: 0 1.5rem 0 0;
            font: inherit; font-weight: 500; color: var(--gd-ink); cursor: pointer;
        }
        .gd-filter select:focus { box-shadow: none; outline: none; }
        .dark .gd-filter select { color-scheme: dark; }

        /* Kartu: sudut 1rem, garis 1px, tanpa bayangan; latar putih (gelap: abu-abu 900). */
        .gd .fi-section,
        .gd .fi-wi-stats-overview-stat {
            background: var(--gd-surface); border: 1px solid var(--gd-line); border-radius: var(--gd-radius);
            box-shadow: none; --tw-ring-shadow: 0 0 #0000; --tw-ring-color: transparent;
        }
        .gd .fi-section { overflow: visible; }
        .gd .fi-section-header { padding: 1rem 1.25rem .25rem; }
        .gd .fi-section-header-heading { font-size: .875rem; font-weight: 600; letter-spacing: -.005em; color: var(--gd-ink); }
        .gd .fi-section-header-description { font-size: .75rem; color: var(--gd-muted); }
        .gd .fi-section-content { padding: .75rem 1.25rem 1.25rem; }

        /* Kartu angka: label redup di atas, nilai besar, keterangan kecil berwarna. */
        .gd .fi-wi-stats-overview-stat { padding: 1.25rem 1.5rem; transition: border-color .15s ease; }
        .gd a.fi-wi-stats-overview-stat:hover,
        .gd .fi-wi-stats-overview-stat:hover { border-color: rgba(var(--primary-500), .35); }
        .gd .fi-wi-stats-overview-stat-label { font-size: .8125rem; font-weight: 500; color: var(--gd-muted); }
        .gd .fi-wi-stats-overview-stat-value {
            font-size: 1.625rem; line-height: 2rem; font-weight: 600; letter-spacing: -.02em; color: var(--gd-ink);
            font-variant-numeric: tabular-nums;
        }
        .gd .fi-wi-stats-overview-stat-description { font-size: .75rem; font-weight: 500; }
        .gd .fi-wi-stats-overview { gap: 1.5rem; }
        /* Kartu angka berderet menurut lebar tersedia, bukan tiga kolom kaku. */
        .gd .fi-wi-stats-overview-stats-ctn { grid-template-columns: repeat(auto-fill, minmax(13rem, 1fr)); gap: 1rem; }
        /* Judul kelompok kartu angka (mis. "Booking"): anak judul kecil abu-abu di bawah judul blok, bukan judul kedua. */
        .gd .fi-wi-stats-overview-header-heading { font-size: .8125rem; line-height: 1.25rem; font-weight: 600; color: var(--gd-muted); }
        /* Keterangan kartu: abu-abu netral; warna (kuning atau merah) hanya muncul bila ada yang perlu ditindak (diatur di tiap widget). */
        .gd .fi-wi-stats-overview-stat-description { line-height: 1.15rem; }

        /* Grafik: ruang napas dan tinggi seragam. */
        .gd .fi-wi-chart .fi-section-content { padding-top: .5rem; }

        /* Lencana status: pastel lembut, teks tajam. */
        .gd .fi-badge { flex: none; max-width: none; border-radius: .5rem; font-weight: 600; font-variant-numeric: tabular-nums; }
        /* Angka di lencana tidak boleh terpotong titik-titik di layar sempit. */
        .gd .fi-badge .truncate { overflow: visible; text-overflow: clip; }

        /* Perlu Perhatian: tiap item kartu kecil dengan ikon di lingkaran pastel. */
        .gd-attn { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: 1rem; }
        .gd-attn-item {
            display: flex; align-items: flex-start; gap: .75rem; padding: .875rem 1rem; text-decoration: none; color: inherit;
            border: 1px solid var(--gd-line); border-radius: .875rem; background: var(--gd-surface); transition: background .15s ease, border-color .15s ease;
        }
        .gd-attn-item:hover { background: var(--gd-soft); }
        .gd-attn-icon { width: 2.25rem; height: 2.25rem; border-radius: .75rem; display: flex; align-items: center; justify-content: center; flex: none; }
        .gd-attn-icon svg { width: 1.25rem; height: 1.25rem; }
        .gd-attn-item--danger .gd-attn-icon { background: rgba(var(--danger-500), .1); color: rgb(var(--danger-600)); }
        .gd-attn-item--warning .gd-attn-icon { background: rgba(var(--warning-500), .12); color: rgb(var(--warning-600)); }
        .gd-attn-item--info .gd-attn-icon { background: rgba(var(--info-500), .1); color: rgb(var(--info-600)); }
        .dark .gd-attn-item--danger .gd-attn-icon { color: rgb(var(--danger-400)); }
        .dark .gd-attn-item--warning .gd-attn-icon { color: rgb(var(--warning-400)); }
        .dark .gd-attn-item--info .gd-attn-icon { color: rgb(var(--info-400)); }
        .gd-attn-title { display: flex; align-items: center; gap: .5rem; font-size: .875rem; font-weight: 600; color: var(--gd-ink); }
        .gd-attn-text { margin-top: .125rem; font-size: .75rem; line-height: 1.15rem; color: var(--gd-muted); }
        .gd-ok { display: flex; align-items: center; gap: .625rem; padding: .25rem 0; font-size: .875rem; color: var(--gd-muted); }
        .gd-ok svg { width: 1.25rem; height: 1.25rem; color: rgb(var(--success-500)); flex: none; }

        /* Baris atas asimetris: Perlu perhatian di kolom lebar (7/12), kartu aktivitas di kolom sempit (5/12); menumpuk di layar sempit. */
        .gd-split { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.5rem; align-items: start; }
        @media (min-width: 1280px) { .gd-split--two { grid-template-columns: minmax(0, 7fr) minmax(0, 5fr); } }
        .gd-stack { display: flex; flex-direction: column; gap: 1.5rem; min-width: 0; }

        /* Kartu aktivitas: daftar ringkas bersekat tipis dalam satu kartu. */
        .gd-act { background: var(--gd-surface); border: 1px solid var(--gd-line); border-radius: var(--gd-radius); padding: 1.125rem 1.25rem; }
        .gd-act-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; margin-bottom: .875rem; }
        .gd-act-title { font-size: .875rem; font-weight: 600; color: var(--gd-ink); }
        .gd-act-sub { margin-top: .125rem; font-size: .75rem; color: var(--gd-muted); }
        .gd-act-link { font-size: .8125rem; font-weight: 600; color: rgb(var(--primary-600)); text-decoration: none; white-space: nowrap; }
        .gd-act-link:hover { text-decoration: underline; }
        .dark .gd-act-link { color: rgb(var(--primary-400)); }
        .gd-act-list { list-style: none; margin: 0; padding: 0; }
        .gd-act-row { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; padding: .625rem 0; border-top: 1px solid var(--gd-line); }
        .gd-act-row:first-child { border-top: 0; padding-top: 0; }
        .gd-act-main { min-width: 0; }
        .gd-act-line { font-size: .8125rem; line-height: 1.25rem; color: var(--gd-muted); overflow-wrap: anywhere; }
        .gd-act-actor { font-weight: 600; color: var(--gd-ink); }
        .gd-act-target { color: var(--gd-ink); }
        .gd-act-meta { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; margin-top: .125rem; font-size: .75rem; color: var(--gd-muted); }
        .gd-act-module { display: inline-flex; align-items: center; height: 1.25rem; padding: 0 .4375rem; border-radius: .4375rem; background: var(--gd-soft); font-size: .6875rem; font-weight: 600; }
        .gd-act-risky { display: inline-flex; align-items: center; height: 1.25rem; padding: 0 .4375rem; border-radius: .4375rem; background: rgba(var(--warning-500), .14); color: rgb(var(--warning-700)); font-size: .6875rem; font-weight: 600; }
        .dark .gd-act-risky { color: rgb(var(--warning-300)); }
        .gd-act-note { overflow-wrap: anywhere; }
        .gd-act-time { flex: none; font-size: .75rem; color: var(--gd-muted); white-space: nowrap; }
        .gd-act-empty { padding: 1.5rem .5rem; text-align: center; font-size: .8125rem; color: var(--gd-muted); }
    </style>
@endonce
