<x-filament-panels::page>
    @php
        $guides = $this->getGuides();
        $haystacks = array_map(fn (array $guide) => \App\Filament\Pages\Panduan::searchText($guide), $guides);
        // Indeks panduan per kelompok: judul kelompok hanya tampil bila ada panduan di dalamnya yang cocok dengan pencarian.
        $groupIndexes = [];
        $categories = [];
        foreach ($guides as $i => $g) {
            $groupIndexes[$g['category'] ?? 'lainnya'][] = $i;
            $categories[$i] = $g['category'] ?? 'lainnya';
        }
        $firstGroup = array_key_first($groupIndexes);
    @endphp

    {{-- Pencarian murni di browser (Alpine): tidak ada permintaan ke server saat mengetik. --}}
    <div class="pg"
        x-data="{
            q: '',
            items: @js($haystacks),
            groups: @js($groupIndexes),
            cats: @js($categories),
            // Kelompok yang dibuka: bawaan hanya kelompok pertama; saat mencari, semua kelompok yang cocok terbuka.
            first: @js($firstGroup),
            opened: {},
            isOpen(key) {
                return this.q.trim() !== '' || (this.opened[key] ?? key === this.first);
            },
            toggle(key) {
                this.opened[key] = ! this.isOpen(key);
            },
            // Lompat ke kelompok dari daftar di samping: dibuka dulu, lalu digulir ke judulnya.
            go(key) {
                this.q = '';
                this.opened[key] = true;
                this.$nextTick(() => document.getElementById('pg-' + key)?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            },
            show(i) {
                return this.match(i) && this.isOpen(this.cats[i]);
            },
            groupVisible(key) {
                return (this.groups[key] || []).some((i) => this.match(i));
            },
            match(index) {
                const s = this.q.trim().toLowerCase();
                return s === '' || this.items[index].includes(s);
            },
            get none() {
                const s = this.q.trim().toLowerCase();
                return s !== '' && ! this.items.some((h) => h.includes(s));
            },
        }"
    >
        <div class="pg-top">
            <x-filament::input.wrapper class="pg-search" prefix-icon="heroicon-m-magnifying-glass">
                <x-filament::input
                    type="search"
                    x-model="q"
                    placeholder="Cari panduan, mis. voucher, maintenance, opname..."
                />
            </x-filament::input.wrapper>

            @if (\App\Support\AdminTour::enabled())
                <p class="pg-tour">
                    Baru memakai panel ini? <a href="{{ filament()->getUrl() }}?tur=1">Ulangi tur pengenalan</a>
                </p>
            @endif
        </div>

        <div class="pg-layout">
            {{-- Daftar kelompok: pintasan ke bagian yang dicari, tetap terlihat saat menggulir di layar lebar. --}}
            <nav class="pg-index" aria-label="Kelompok panduan">
                @foreach ($groupIndexes as $key => $indexes)
                    <button type="button" x-show="groupVisible('{{ $key }}')" x-on:click="go('{{ $key }}')">
                        <span>{{ \App\Filament\Pages\Panduan::categoryLabel($guides[$indexes[0]]) }}</span>
                        <span class="pg-count">{{ count($indexes) }}</span>
                    </button>
                @endforeach
            </nav>

            <div class="pg-main">
                @foreach ($guides as $index => $guide)
                    @php $cat = $guide['category'] ?? 'lainnya'; @endphp
                    @if ($index === 0 || ($guides[$index - 1]['category'] ?? null) !== ($guide['category'] ?? null))
                        <h2 id="pg-{{ $cat }}" data-guide-group="{{ $cat }}" x-show="groupVisible('{{ $cat }}')" class="pg-group">
                            <button
                                type="button"
                                x-on:click="toggle('{{ $cat }}')"
                                x-bind:aria-expanded="isOpen('{{ $cat }}') ? 'true' : 'false'"
                            >
                                <span>{{ \App\Filament\Pages\Panduan::categoryLabel($guide) }} <span class="pg-count">{{ count($groupIndexes[$cat]) }}</span></span>
                                <svg class="pg-chev" x-bind:class="isOpen('{{ $cat }}') ? 'is-open' : ''" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                            </button>
                        </h2>
                    @endif

                    <article x-show="show({{ $index }})" data-guide="{{ $guide['id'] }}" class="pg-card">
                        <details x-bind:open="q.trim() !== ''">
                            <summary>
                                <span class="pg-card-text">
                                    <span class="pg-title">{{ $guide['title'] }}</span>
                                    <span class="pg-summary">{{ $guide['summary'] }}</span>
                                </span>
                                @if (\App\Support\GuideCatalog::isOverdue($guide))
                                    <span class="pg-badge" data-guide-overdue>Perlu ditinjau ulang</span>
                                @endif
                                <svg class="pg-chev" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                            </summary>

                            <div class="pg-body">
                                <ol class="pg-steps">
                                    @foreach ($guide['steps'] as $step)
                                        <li>{!! \App\Filament\Pages\Panduan::format($step) !!}</li>
                                    @endforeach
                                </ol>

                                @if (! empty($guide['tips']))
                                    <div class="pg-tips">
                                        <p class="pg-label">Perlu diketahui</p>
                                        <ul>
                                            @foreach ($guide['tips'] as $tip)
                                                <li>{!! \App\Filament\Pages\Panduan::format($tip) !!}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                @if (! empty($guide['note']))
                                    <div data-guide-note class="pg-note">
                                        <p class="pg-label">Catatan perusahaan</p>
                                        <p>{!! nl2br(\App\Filament\Pages\Panduan::format($guide['note'])) !!}</p>
                                    </div>
                                @endif

                                <p data-guide-footer class="pg-foot">
                                    Versi {{ $guide['version'] }} · ditinjau {{ \Illuminate\Support\Carbon::parse($guide['reviewed_at'])->translatedFormat('d M Y') }}
                                </p>
                            </div>
                        </details>
                    </article>
                @endforeach

                <div x-show="none" x-cloak class="pg-empty">
                    <p>Tidak ada panduan yang cocok dengan pencarian.</p>
                    <p>Coba kata kunci yang lebih pendek, misalnya nama menu atau jenis dokumen.</p>
                </div>
            </div>
        </div>
    </div>

    <style>
        .pg { display: grid; gap: 1.5rem; }
        .pg-top { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 1rem; }
        .pg-search { flex: 1 1 22rem; max-width: 32rem; }
        .pg-tour { font-size: .8125rem; color: rgb(var(--gray-500)); }
        .pg-tour a { color: rgb(var(--primary-600)); font-weight: 600; text-decoration: underline; }
        .pg-layout { display: grid; gap: 2rem; align-items: start; }
        @media (min-width: 1024px) { .pg-layout { grid-template-columns: 13rem minmax(0, 1fr); } }
        .pg-index { display: none; }
        @media (min-width: 1024px) { .pg-index { display: flex; flex-direction: column; gap: .125rem; position: sticky; top: 5rem; } }
        .pg-index button { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .5rem .75rem; border-radius: .625rem; font-size: .8125rem; font-weight: 500; text-align: left; color: rgb(var(--gray-600)); cursor: pointer; }
        .pg-index button:hover { background: rgba(var(--gray-950), .04); color: rgb(var(--gray-950)); }
        .pg-count { font-size: .75rem; font-weight: 500; font-variant-numeric: tabular-nums; color: rgb(var(--gray-400)); }
        .pg-main { display: grid; gap: .75rem; min-width: 0; }
        .pg-group { margin-top: 1rem; scroll-margin-top: 5rem; }
        .pg-group:first-child { margin-top: 0; }
        .pg-group button { display: flex; width: 100%; align-items: center; justify-content: space-between; gap: .5rem; padding: .25rem 0; font-size: 1rem; font-weight: 600; text-align: left; cursor: pointer; }
        .pg-chev { width: 1.25rem; height: 1.25rem; flex-shrink: 0; color: rgb(var(--gray-400)); transition: transform .15s; }
        .pg-group .pg-chev { transform: rotate(-90deg); }
        .pg-group .pg-chev.is-open { transform: none; }
        details[open] > summary .pg-chev { transform: rotate(180deg); }
        .pg-card { background: #fff; border: 1px solid rgba(var(--gray-200), .8); border-radius: 1rem; }
        .dark .pg-card { background: rgb(var(--gray-900)); border-color: rgba(255, 255, 255, .08); }
        .pg-card summary { display: flex; align-items: center; gap: 1rem; padding: 1.125rem 1.5rem; cursor: pointer; list-style: none; }
        .pg-card summary::-webkit-details-marker { display: none; }
        .pg-card summary:focus-visible { outline: 2px solid rgba(var(--primary-500), .55); outline-offset: -2px; border-radius: 1rem; }
        .pg-card-text { display: grid; gap: .125rem; flex: 1; min-width: 0; }
        .pg-title { font-size: .9375rem; font-weight: 600; }
        .pg-summary { font-size: .8125rem; color: rgb(var(--gray-500)); }
        .pg-badge { flex-shrink: 0; padding: .125rem .5rem; border-radius: 9999px; font-size: .6875rem; font-weight: 600; background: rgb(var(--warning-50)); color: rgb(var(--warning-700)); }
        .dark .pg-badge { background: rgba(var(--warning-500), .15); color: rgb(var(--warning-400)); }
        .pg-body { display: grid; gap: 1.5rem; padding: 1.25rem 1.5rem 1.5rem; border-top: 1px solid rgba(var(--gray-200), .8); font-size: .875rem; line-height: 1.5rem; }
        .dark .pg-body { border-top-color: rgba(255, 255, 255, .08); }
        .pg-steps { display: grid; gap: .875rem; list-style: none; padding: 0; margin: 0; counter-reset: s; }
        .pg-steps li { position: relative; padding-inline-start: 2.25rem; counter-increment: s; }
        .pg-steps li::before { content: counter(s); position: absolute; inset-inline-start: 0; top: .125rem; display: flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; font-variant-numeric: tabular-nums; background: rgba(var(--gray-950), .06); color: rgb(var(--gray-700)); }
        .dark .pg-steps li::before { background: rgba(255, 255, 255, .1); color: rgb(var(--gray-200)); }
        .pg-label { margin-bottom: .375rem; font-size: .8125rem; font-weight: 600; }
        .pg-tips ul { display: grid; gap: .375rem; list-style: disc; padding-inline-start: 1.25rem; color: rgb(var(--gray-600)); }
        .dark .pg-tips ul { color: rgb(var(--gray-300)); }
        .pg-note { padding: 1rem 1.25rem; border-radius: .75rem; background: rgb(var(--warning-50)); }
        .dark .pg-note { background: rgba(var(--warning-500), .1); }
        .pg-foot { font-size: .75rem; color: rgb(var(--gray-400)); }
        .pg-empty { padding: 2rem; border: 1px dashed rgba(var(--gray-300), .9); border-radius: 1rem; text-align: center; font-size: .875rem; color: rgb(var(--gray-500)); }
        .pg-empty p:first-child { font-weight: 600; color: rgb(var(--gray-950)); }
        .dark .pg-empty p:first-child { color: #fff; }
        @media (max-width: 639px) { .pg-card summary { padding: 1rem; } .pg-body { padding: 1rem; } }
    </style>
</x-filament-panels::page>
