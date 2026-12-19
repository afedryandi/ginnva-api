{{--
    Pemakaian gulungan PPF/WF untuk SPK ini (halaman Lihat SPK), hanya baca. Gaya polos karena panel memakai CSS Filament terkompilasi.
--}}
@php
    $usages = $getRecord()->rollUsages();
@endphp

@if ($usages->isEmpty())
    <div style="color:rgb(107 114 128);font-size:.875rem;">Belum ada pemakaian roll untuk SPK ini.</div>
@else
    <div style="display:flex;flex-direction:column;">
        @foreach ($usages as $usage)
            <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5rem 1rem;padding:.7rem 0;{{ $loop->first ? '' : 'border-top:1px solid rgba(128,128,128,.2);' }}">
                <div>
                    <div style="font-weight:600;font-size:.875rem;">{{ $usage->scrollCode?->code ?? '—' }}</div>
                    <div style="font-size:.75rem;color:rgb(107 114 128);">
                        {{ $usage->scrollCode?->filmProduct?->name }} · {{ $usage->user?->name }} · {{ $usage->created_at?->translatedFormat('d M Y') }}{{ $usage->note ? ' · ' . $usage->note : '' }}
                    </div>
                </div>
                <span style="font-size:.875rem;font-weight:600;">{{ rtrim(rtrim(number_format((float) $usage->meters, 2, ',', '.'), '0'), ',') }} m</span>
            </div>
        @endforeach
        <div style="padding-top:.7rem;border-top:1px solid rgba(128,128,128,.2);font-size:.875rem;font-weight:700;text-align:right;">
            Total {{ rtrim(rtrim(number_format((float) $usages->sum('meters'), 2, ',', '.'), '0'), ',') }} m
        </div>
    </div>
@endif
