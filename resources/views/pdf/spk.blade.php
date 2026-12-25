<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>SPK {{ $spk->spk_number }}</title>
    <style>
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; color: #222; font-size: 11px; line-height: 1.4; }
        .header { width: 100%; margin-bottom: 14px; border-bottom: 2px solid #222; padding-bottom: 10px; }
        .brand { font-size: 20px; font-weight: bold; color: #ED1651; }
        .brand img { height: 24px; vertical-align: middle; }
        .brand-sub { font-size: 9px; color: #666; margin-top: 2px; }
        .title { font-size: 15px; font-weight: bold; text-align: right; color: #111; text-transform: uppercase; }
        .title-sub { font-size: 10px; color: #666; font-weight: normal; text-transform: none; }
        table.grid { width: 100%; border-collapse: collapse; border: 1px solid #222; margin-bottom: 10px; }
        table.grid > tbody > tr > td { border: 1px solid #222; padding: 8px; vertical-align: top; }
        .section-title { background: #111; color: #fff; font-weight: bold; text-transform: uppercase; font-size: 10px; padding: 4px 8px; }
        .field-table td { padding: 2px 0; vertical-align: top; }
        .field-label { width: 34%; }
        .checklist-title { font-weight: bold; font-size: 10px; margin: 6px 0 3px; }
        .checklist-item { padding: 1px 0; }
        .box { color: #16a34a; font-weight: bold; }
        .box-empty { color: #999; }
        .sign-table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        .sign-table td { border: 1px solid #222; padding: 6px 8px; width: 25%; vertical-align: top; height: 90px; }
        .sign-label { font-weight: bold; font-size: 10px; }
        .footer-note { margin-top: 14px; font-size: 9px; color: #555; }
        .footer-note ol { margin: 4px 0 0 14px; padding: 0; }
    </style>
</head>
<body>
    @php
        // Kaca film arsitektur: tanpa gambar mobil, kode kerusakan, Extra Services, dan Perlengkapan Kendaraan.
        $arsitektur = $spk->isArchitectural();
    @endphp

    <table class="header">
        <tr>
            <td style="width: 60%;">
                {{-- Logo Ginnva (lambang + kata). Disisipkan base64 supaya dompdf tidak perlu membuka berkas luar. --}}
                @php
                    $wordmark = public_path('images/ginnva-wordmark-merah.png');
                @endphp
                <div class="brand">
                    @if (is_file($wordmark))
                        <img src="data:image/png;base64,{{ base64_encode((string) file_get_contents($wordmark)) }}" alt="Ginnva">
                    @else
                        GINNVA HOUSE
                    @endif
                </div>
                {{-- Info perusahaan resmi (dikoreksi user 2026-09-16) --
                     BUKAN lagi data toko (Store). Tanpa nama PT,
                     telepon, & email (diminta user), cuma alamat +
                     website. --}}
                <div class="brand-sub">
                    Thamrin Business Center, Jl. M.H Thamrin Blok 1 No. 52, PIK 2, Kosambi, Selembaran, Tangerang, Banten 15210<br>
                    www.ginnva.id
                </div>
            </td>
            <td class="title" style="width: 40%;">
                Surat Perintah Kerja
                <div class="title-sub">Nomor: {{ $spk->spk_number }}</div>
            </td>
        </tr>
    </table>

    <table class="grid">
        <tr>
            <td style="width: 38%;">
                <div class="section-title">Data Pelanggan</div>
                <table class="field-table" style="width: 100%; margin-top: 6px;">
                    <tr><td class="field-label">Nama</td><td>: {{ $spk->customer_name }}</td></tr>
                    <tr><td class="field-label">Alamat</td><td>: {{ $spk->address }}</td></tr>
                    <tr><td class="field-label">Telepon</td><td>: {{ $spk->phone_number }}</td></tr>
                    {{-- Arsitektur tidak punya data kendaraan; cukup tanggal pemasangan. --}}
                    @if ($arsitektur)
                    <tr><td class="field-label">Tanggal<br>Pemasangan</td><td>: {{ $spk->checked_in_at?->translatedFormat('d M Y') ?? '-' }}</td></tr>
                    @else
                    <tr><td class="field-label">No. Polisi</td><td>: {{ $spk->vehicle_plate }}</td></tr>
                    <tr><td class="field-label">No. Rangka</td><td>: {{ $spk->vehicle_vin }}</td></tr>
                    <tr><td class="field-label">Merek / Model</td><td>: {{ $spk->vehicle_name }}</td></tr>
                    <tr><td class="field-label">Tahun</td><td>: {{ $spk->vehicle_year }}</td></tr>
                    <tr><td class="field-label">Jenis</td><td>: {{ \App\Models\Spk::VEHICLE_TYPE_LABELS[$spk->vehicle_type] ?? '-' }}</td></tr>
                    <tr><td class="field-label">Kilometer</td><td>: {{ $spk->vehicle_km ? number_format($spk->vehicle_km, 0, ',', '.') . ' Km' : '-' }}</td></tr>
                    <tr><td class="field-label">BBM / Battery</td><td>: {{ \App\Models\Spk::FUEL_LEVEL_LABELS[$spk->fuel_level] ?? '-' }} / {{ $spk->battery_note ?? '-' }}</td></tr>
                    <tr><td class="field-label">Masuk</td><td>: {{ $spk->checked_in_at?->translatedFormat('d M Y, H:i') ?? '-' }}</td></tr>
                    {{-- Kalau belum diisi & ini lembar buat tanda tangan
                         basah (bukan cetak ulang arsip), SENGAJA
                         dikosongkan (bukan "-") -- field ini memang
                         ditulis tangan staff nanti saat customer
                         benar-benar ambil kendaraan, sama seperti garis
                         kosong di form kertas asli (diminta user
                         2026-09-16). --}}
                    <tr><td class="field-label">Keluar</td><td>: {{ $spk->checked_out_at?->translatedFormat('d M Y, H:i') ?? (($isReprint ?? false) ? '-' : '') }}</td></tr>
                    @endif
                </table>
            </td>
            <td style="width: 62%;">
                <div class="section-title">{{ $arsitektur ? 'Kondisi Kaca' : 'Kondisi Kendaraan' }}</div>

                @if ($arsitektur)
                    {{-- Kotak kosong untuk digambar tangan. --}}
                    <div style="height: 312px; margin-top: 6px; border: 1px solid #ccc;"></div>
                @else

                {{-- Diagram visual -- titik kerusakan digambar LANGSUNG
                     ke bitmap-nya pakai GD (Spk::damageDiagramDataUri()),
                     BUKAN overlay CSS "position: absolute" seperti di
                     Filament/mobile -- DomPDF terbukti tidak bisa
                     diandalkan menempatkan elemen absolut di dalam sel
                     tabel dengan benar (titik meleset keluar border,
                     lihat screenshot user 2026-09-16). Kolom "Data
                     Pelanggan" dipersempit (50% -> 38%) supaya kolom
                     ini dapat jatah lebar lebih besar (62%), diagram
                     bisa diperbesar sampai dekat tepi bawah border
                     tanpa berebut ruang sama legenda kode di sampingnya. --}}
                @php
                    $diagramWidth = 250;
                    $diagramHeight = round($diagramWidth * 1400 / 1120);
                @endphp
                <table style="width: 100%; border-collapse: collapse;">
                    <tr>
                        <td style="width: 250px; vertical-align: top; padding: 0;">
                            <img
                                src="{{ $spk->damageDiagramDataUri() }}"
                                width="{{ $diagramWidth }}"
                                height="{{ $diagramHeight }}"
                                style="width: {{ $diagramWidth }}px; height: {{ $diagramHeight }}px; border: 1px solid #ccc;"
                            >
                            @if ($spk->damageMarks->isEmpty())
                                <p style="color: #888; font-size: 9px; margin-top: 6px;">
                                    (Belum ada titik kerusakan ditandai dari aplikasi)
                                </p>
                            @endif
                        </td>
                        <td style="vertical-align: top; padding: 0 0 0 10px; font-size: 9px; color: #333;">
                            <strong style="display: block; margin-bottom: 4px;">Kode Kerusakan</strong>
                            @foreach (\App\Models\Spk::DAMAGE_CODE_LABELS as $code => $label)
                                <div style="margin-bottom: 3px;">
                                    <strong>{{ $code }}</strong> = {{ $label }}
                                </div>
                            @endforeach
                        </td>
                    </tr>
                </table>
                @endif
            </td>
        </tr>
    </table>

    <table class="grid">
        <tr>
            <td style="width: {{ $arsitektur ? '100%' : '33.33%' }};">
                <div class="checklist-title">Uraian Pekerjaan</div>
                @foreach ($spk->checklistItems->where('category', 'pekerjaan')->filter(fn ($item) => ! $arsitektur || str_contains(mb_strtolower((string) $item->label), 'arsitektur')) as $item)
                    <div class="checklist-item">
                        <span class="{{ $item->is_checked ? 'box' : 'box-empty' }}">{{ $item->is_checked ? '[x]' : '[ ]' }}</span>
                        {{ $item->label }}
                    </div>
                @endforeach
                @if ($arsitektur)
                    {{-- Baris titik-titik untuk ditulis tangan di lapangan. --}}
                    @for ($i = 0; $i < 5; $i++)
                        <div class="write-line" style="height: 22px; border-bottom: 1px dotted #777;"></div>
                    @endfor
                @endif
            </td>
            @unless ($arsitektur)
            <td style="width: 33.33%;">
                <div class="checklist-title">Extra Services</div>
                @foreach ($spk->checklistItems->where('category', 'extra_service') as $item)
                    <div class="checklist-item">
                        <span class="{{ $item->is_checked ? 'box' : 'box-empty' }}">{{ $item->is_checked ? '[x]' : '[ ]' }}</span>
                        {{ $item->label }}
                    </div>
                @endforeach
            </td>
            <td style="width: 33.33%;">
                <div class="checklist-title">Perlengkapan Kendaraan</div>
                @foreach ($spk->checklistItems->where('category', 'perlengkapan') as $item)
                    <div class="checklist-item">
                        <span class="{{ $item->is_checked ? 'box' : 'box-empty' }}">{{ $item->is_checked ? '[x]' : '[ ]' }}</span>
                        {{ $item->label }}
                    </div>
                @endforeach
            </td>
            @endunless
        </tr>
    </table>

    @if ($spk->notes)
        <table class="grid">
            <tr>
                <td>
                    <div class="section-title">Catatan</div>
                    <p style="margin-top: 6px;">{!! nl2br(e($spk->notes)) !!}</p>
                </td>
            </tr>
        </table>
    @endif

    {{-- Kolom tanda tangan cuma di lembar ASLI (buat tanda tangan basah
         staff & customer) -- versi "Cetak Ulang" ($isReprint) adalah
         salinan arsip digital SETELAH lembar fisik sudah ditandatangani,
         jadi tidak perlu kolom kosong lagi (diminta user 2026-09-16). --}}
    @unless ($isReprint ?? false)
        <table class="sign-table">
            <tr>
                <td>
                    <div class="sign-label">Dikerjakan Oleh :</div>
                </td>
                <td>
                    <div class="sign-label">Diperiksa Oleh :</div>
                </td>
                <td>
                    <div class="sign-label">Konfirmasi Pelanggan :</div>
                </td>
                <td>
                    <div class="sign-label">Diterima dengan Baik :</div>
                </td>
            </tr>
        </table>
    @endunless

    <div class="footer-note">
        <strong>Perhatian:</strong>
        <ol>
            <li>Perintah kerja ini adalah pekerjaan yang telah disepakati antara <strong>Pelanggan</strong> dan <strong>Ginnva</strong>.</li>
            <li>Perintah Kerja sebagai <i>check list</i> kondisi {{ $arsitektur ? 'kaca' : 'kendaraan' }}, diketahui dan disetujui oleh Pelanggan.</li>
            @unless ($arsitektur)
            <li>Perintah kerja sebagai tanda terima saat pelanggan menerima kendaraan yang telah dikerjakan. Apabila hilang, tunjukkan STNK Asli.</li>
            <li>Ginnva Indonesia tidak bertanggung jawab atas kehilangan barang berharga yang ditinggalkan di dalam kendaraan.</li>
            @endunless
        </ol>
    </div>

</body>
</html>
