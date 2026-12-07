@include('filament.partials.dashboard-styles')

{{-- Kepala Dashboard: judul dan ruang lingkup di kiri, filter toko + tombol utama di kanan (satu baris di layar lebar, menumpuk di layar sempit). --}}
<header class="gd-head">
    <div class="gd-head-text">
        <h1 class="gd-h1">{{ $heading }}</h1>
        @if ($subheading)
            <p class="gd-sub">{{ $subheading }}</p>
        @endif
    </div>

    @if ($canFilterStore || $newBookingUrl)
        <div class="gd-head-actions">
            @if ($canFilterStore)
                <label class="gd-filter">
                    <x-heroicon-o-building-storefront />
                    <select wire:model.live="storeId" aria-label="Filter toko">
                        <option value="">Semua toko</option>
                        @foreach ($storeOptions as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    <span wire:loading wire:target="storeId" class="gd-spin" aria-hidden="true">
                        <svg style="width: .875rem; height: .875rem; animation: spin 1s linear infinite;" viewBox="0 0 24 24" fill="none">
                            <circle style="opacity: .25;" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path style="opacity: .75;" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                    </span>
                </label>
            @endif

            @if ($newBookingUrl)
                <x-filament::button tag="a" :href="$newBookingUrl" icon="heroicon-m-plus">Booking Baru</x-filament::button>
            @endif
        </div>
    @endif
</header>
