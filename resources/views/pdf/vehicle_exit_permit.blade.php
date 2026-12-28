<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Surat Izin Keluar Kendaraan {{ $permit->permit_number }}</title>
    <style>
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; color: #333; font-size: 12px; line-height: 1.45; }
        .header { width: 100%; margin-bottom: 14px; border-bottom: 2px solid #222; padding-bottom: 10px; }
        .brand { font-size: 20px; font-weight: bold; color: #ED1651; }
        .brand img { height: 24px; vertical-align: middle; }
        .brand-sub { font-size: 9px; color: #666; margin-top: 2px; }
        .title { font-size: 15px; font-weight: bold; text-align: right; color: #111; text-transform: uppercase; }
        .title-sub { font-size: 10px; color: #666; font-weight: normal; text-transform: none; }
        table.meta { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.meta td { padding: 4px 0; vertical-align: top; }
        table.meta td.label { width: 34%; color: #666; }
        .note { border: 1px solid #ddd; background: #fafafa; padding: 8px 10px; font-size: 11px; margin-top: 10px; }
        .footer { margin-top: 16px; font-size: 10px; color: #888; border-top: 1px solid #e4e4e4; padding-top: 6px; }
    </style>
</head>
<body>
    {{-- Kop sama dengan SPK: logo Ginnva (base64 supaya dompdf tidak membuka berkas luar), alamat resmi perusahaan, judul rata kanan. --}}
    @php
        $wordmark = public_path('images/ginnva-wordmark-merah.png');
    @endphp
    <table class="header">
        <tr>
            <td style="width: 58%;">
                <div class="brand">
                    @if (is_file($wordmark))
                        <img src="data:image/png;base64,{{ base64_encode((string) file_get_contents($wordmark)) }}" alt="Ginnva">
                    @else
                        GINNVA HOUSE
                    @endif
                </div>
                <div class="brand-sub">
                    Thamrin Business Center, Jl. M.H Thamrin Blok 1 No. 52, PIK 2, Kosambi, Selembaran, Tangerang, Banten 15210<br>
                    www.ginnva.id
                </div>
            </td>
            <td class="title" style="width: 42%;">
                Surat Izin Keluar Kendaraan
                <div class="title-sub">Nomor: {{ $permit->permit_number }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr><td class="label">Plat</td><td><strong>{{ $permit->booking?->vehicle_plate ?? '-' }}</strong></td></tr>
        <tr><td class="label">Kendaraan</td><td>{{ trim(($permit->booking?->vehicle_brand ?? '') . ' ' . ($permit->booking?->vehicle_model ?? '')) ?: '-' }}</td></tr>
        <tr><td class="label">Pemilik</td><td>{{ ($permit->booking?->ownerContact()['name'] ?? '') ?: '-' }}</td></tr>
        <tr><td class="label">No. Booking</td><td>{{ $permit->booking?->booking_number }}</td></tr>
        <tr><td class="label">Pengambil</td><td>{{ $permit->pickup_name }} ({{ $permit->relationLabel() }})</td></tr>
        <tr><td class="label">Diterbitkan</td><td>{{ $permit->created_at?->translatedFormat('d F Y, H:i') }}@if ($permit->issuer) oleh {{ $permit->issuer->name }}@endif</td></tr>
        <tr><td class="label">Berlaku sampai</td><td>{{ $permit->expires_at?->translatedFormat('d F Y, H:i') }}</td></tr>
    </table>

    <div class="note">
        Kendaraan hanya boleh keluar dari lingkungan Ginnva House jika kode izin terverifikasi sama. Kode dikirim ke pemilik dan tidak tertulis di surat ini.
    </div>

    <div class="footer">Surat ini sah hanya bersama kode izin yang cocok.</div>
</body>
</html>
