{{-- Gambar potongan roll kaca film. Satuan cm: x = sepanjang gulungan (kiri ke kanan), y = selebar gulungan (bawah ke atas).
     Gaya inline, bukan kelas Tailwind (panel memakai CSS Filament terkompilasi). --}}
@if (! empty($layout))
    @php
        $length = max(1, $layout['length_cm']);
        $width = max(1, $layout['width_cm']);
        // Sesuai skala (50 x 50 tampil kotak), paling besar 360 x 240. Hanya tarikan yang sangat panjang (lebih dari 4 kali lebar) dipadatkan.
        $ratio = min(4, $length / $width);
        $boxWidth = min(360, 240 * $ratio);
        $boxHeight = $boxWidth / $ratio;
        $sx = $boxWidth / $length;
        $sy = $boxHeight / $width;
        $shapes = [];
        foreach ($layout['used'] ?? [] as $rect) {
            $shapes[] = $rect + ['fill' => '#d1d5db', 'label' => 'Dipakai'];
        }
        foreach ($layout['leftovers'] ?? [] as $rect) {
            $shapes[] = $rect + ['fill' => '#bbf7d0', 'label' => $rect['code'] ?? 'Sisa'];
        }
    @endphp
    <div>
        <svg viewBox="-1 -1 {{ $boxWidth + 2 }} {{ $boxHeight + 2 }}" style="width: 100%; max-width: {{ round($boxWidth) }}px; height: auto;" role="img" aria-label="Gambar potongan">
            @foreach ($shapes as $rect)
                @php
                    $x = $rect['x'] * $sx;
                    $w = $rect['length_cm'] * $sx;
                    $h = $rect['width_cm'] * $sy;
                    $y = $boxHeight - ($rect['y'] * $sy) - $h;
                @endphp
                <rect x="{{ round($x, 2) }}" y="{{ round($y, 2) }}" width="{{ round($w, 2) }}" height="{{ round($h, 2) }}" fill="{{ $rect['fill'] }}" stroke="#374151" stroke-width="1" />
                @if ($w >= 48 && $h >= 28)
                    <text x="{{ round($x + $w / 2, 2) }}" y="{{ round($y + $h / 2 - 3, 2) }}" text-anchor="middle" font-size="13" font-weight="600" fill="#111827">{{ $rect['label'] }}</text>
                    <text x="{{ round($x + $w / 2, 2) }}" y="{{ round($y + $h / 2 + 12, 2) }}" text-anchor="middle" font-size="12" fill="#111827">{{ $rect['length_cm'] }} x {{ $rect['width_cm'] }}</text>
                @endif
            @endforeach
        </svg>
        <div style="margin-top: 6px; font-size: 12px; opacity: .75;">
            Panjang {{ $length }} cm (arah gulungan), lebar {{ $width }} cm. Abu-abu dipakai, hijau sisa.
        </div>
        {{-- Daftar teks: potongan yang terlalu kecil untuk diberi tulisan di gambar tetap terbaca. --}}
        <ul style="margin-top: 4px; font-size: 13px;">
            @foreach ($shapes as $rect)
                <li>{{ $rect['label'] }}: {{ $rect['length_cm'] }} x {{ $rect['width_cm'] }} cm</li>
            @endforeach
        </ul>
    </div>
@else
    <div style="font-size: 13px; opacity: .75;">Tidak ada gambar untuk catatan ini.</div>
@endif
