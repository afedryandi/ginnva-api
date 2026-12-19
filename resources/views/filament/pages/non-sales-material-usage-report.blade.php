<x-filament-panels::page>
    {{-- Panel memakai CSS Filament yang sudah dikompilasi: gaya polos di bawah menggantikan kelas Tailwind yang tidak ikut terkompilasi. --}}
    @once
        <style>
            .ns-num { font-variant-numeric: tabular-nums; }
            .ns-r { text-align: right; }
            .ns-warn { color: #b45309; } .dark .ns-warn { color: #fbbf24; }
            .ns-table th, .ns-table td { padding: .5rem .75rem; vertical-align: top; }
            .ns-table th:first-child, .ns-table td:first-child { padding-left: 0; }
            .ns-table tfoot td { font-weight: 700; border-top: 2px solid rgba(107, 114, 128, .5); }
        </style>
    @endonce

    <x-filament::section>
        {{ $this->form }}
    </x-filament::section>

    @php
        $result = $this->getResult();
        $rupiah = fn ($n) => 'Rp' . number_format($n, 0, ',', '.');
    @endphp

    <div wire:loading.class="opacity-50 pointer-events-none" wire:target="data.from, data.to, data.category, data.store_id" class="space-y-6">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px">
            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">Jumlah Booking</div>
                <div class="mt-1 text-2xl font-bold ns-num">{{ number_format($result['totalCount'], 0, ',', '.') }}</div>
            </x-filament::section>

            <x-filament::section>
                <div class="text-xs text-gray-500 dark:text-gray-400">Nilai Bahan Terpakai</div>
                <div class="mt-1 text-2xl font-bold ns-num">{{ $rupiah($result['totalCost']) }}</div>
                @if ($result['hasMissingCost'])
                    <div class="mt-1 text-xs ns-warn">Harga beli belum lengkap: nilai sebenarnya bisa lebih besar.</div>
                @endif
            </x-filament::section>
        </div>

        <x-filament::section>
            <x-slot name="heading">Per Kategori dan Toko</x-slot>
            <x-slot name="description">
                Booking Giveaway dan Maintenance menurut tanggal pengerjaan, tidak termasuk yang dibatalkan. Nilai bahan dari film yang dipakai (meter dikali harga beli gulungan) dan bahan pendukung di memo.
            </x-slot>

            @if (count($result['rows']) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada booking Giveaway atau Maintenance pada periode ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm ns-table">
                        <thead>
                            <tr class="border-b border-gray-200 text-left text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th>Kategori</th>
                                <th>Toko</th>
                                <th class="ns-r">Booking</th>
                                <th class="ns-r">Nilai Bahan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($result['rows'] as $row)
                                <tr class="border-b border-gray-100 dark:border-white/5">
                                    <td>{{ $row['category_label'] }}</td>
                                    <td>{{ $row['store_name'] }}</td>
                                    <td class="ns-r ns-num">{{ number_format($row['count'], 0, ',', '.') }}</td>
                                    <td class="ns-r ns-num">
                                        {{ $rupiah($row['cost']) }}
                                        @if ($row['has_missing_cost'])
                                            <div class="text-xs ns-warn">Harga beli belum lengkap</div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="2">Total</td>
                                <td class="ns-r ns-num">{{ number_format($result['totalCount'], 0, ',', '.') }}</td>
                                <td class="ns-r ns-num">{{ $rupiah($result['totalCost']) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
