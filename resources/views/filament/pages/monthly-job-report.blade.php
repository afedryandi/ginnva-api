<x-filament-panels::page>
    <x-filament::section>
        {{ $this->form }}
    </x-filament::section>

    @php($report = $this->getReport())
    @php($summary = $report['ringkasan'])

    <div wire:loading.class="opacity-50 pointer-events-none" wire:target="data.month, data.basis, data.store_id" class="space-y-6">
        <x-filament::section>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                Satu file Excel dengan tiga sheet: Pekerjaan (satu baris per booking), Bahan (satu baris per barang atau pemakaian roll), dan Pembayaran. Kunci semua sheet adalah No Booking.
                Hanya booking yang sudah Selesai. Nilai bahan memakai harga yang tersimpan; barang tanpa harga ditandai di kolom Keterangan.
            </p>
        </x-filament::section>

        @if ($summary['booking'] === 0)
            <x-filament::section>
                <p class="py-6 text-center text-sm text-gray-600 dark:text-gray-300">Belum ada booking selesai pada bulan dan acuan ini.</p>
            </x-filament::section>
        @else
            <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
                <x-filament::section><div class="text-xs text-gray-500">Booking selesai</div><div class="text-2xl font-bold">{{ number_format($summary['booking'], 0, ',', '.') }}</div></x-filament::section>
                <x-filament::section><div class="text-xs text-gray-500">Penjualan (invoice terbit)</div><div class="text-2xl font-bold">Rp{{ number_format($summary['penjualan'], 0, ',', '.') }}</div></x-filament::section>
                <x-filament::section><div class="text-xs text-gray-500">Nilai bahan</div><div class="text-2xl font-bold">Rp{{ number_format($summary['nilai_bahan'], 0, ',', '.') }}</div></x-filament::section>
                <x-filament::section><div class="text-xs text-gray-500">Belum ada invoice terbit</div><div class="text-2xl font-bold">{{ number_format($summary['tanpa_invoice'], 0, ',', '.') }}</div></x-filament::section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
