@extends('emails.layout')

@section('subject', 'Kode izin keluar mobil')

@section('content')
<p style="margin:0 0 8px;color:#666666;font-size:13px;text-transform:uppercase;letter-spacing:1px;font-weight:700;">
    Izin Keluar Mobil
</p>
<h1 style="margin:0 0 20px;color:#333333;font-size:22px;font-weight:800;line-height:1.3;">
    Kode untuk mengambil mobil {{ $permit->booking?->vehicle_plate }}
</h1>

<p style="margin:0 0 16px;color:#666666;font-size:14px;line-height:1.6;">
    Mobil sudah selesai dikerjakan. {{ $permit->pickup_name }} ({{ $permit->relationLabel() }}) akan mengambilnya.
    Berikan kode ini hanya kepada orang yang Anda tunjuk, dan jangan bagikan ke orang lain. Penjaga toko akan memintanya sebelum mobil keluar.
</p>

<table width="100%" cellpadding="0" cellspacing="0" border="0">
    <tr>
        <td align="center" style="padding:24px 0;">
            <div style="display:inline-block;background:#f2f5fa;border-radius:12px;padding:20px 40px;border:2px dashed #e6e6e6;">
                <span style="font-size:40px;font-weight:800;letter-spacing:12px;color:#ed1651;">{{ $code }}</span>
            </div>
        </td>
    </tr>
</table>

<p style="margin:0 0 12px;color:#666666;font-size:14px;line-height:1.6;">
    Kode berlaku sampai <strong>{{ $permit->expires_at?->translatedFormat('d F Y, H:i') }}</strong>.
    Surat izin keluar No. {{ $permit->permit_number }} bisa dibuka dan diteruskan ke pengambil di
    <a href="{{ $pdfUrl }}" style="color:#ed1651;">tautan ini</a>.
</p>
@endsection
