<x-filament-panels::page>
    {{-- Panel memakai CSS Filament terkompilasi: gaya polos berawalan .nh-, tanpa bergantung pada Tailwind. --}}
    @once
        <style>
            .nh-layout { display: grid; gap: 1.5rem; align-items: start; }
            @media (min-width: 1024px) { .nh-layout { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); } }
            .nh-col { display: grid; gap: 1.5rem; min-width: 0; }
            .nh-card { background: #fff; border: 1px solid rgba(var(--gray-200), .8); border-radius: 1rem; }
            .dark .nh-card { background: rgb(var(--gray-900)); border-color: rgba(255, 255, 255, .08); }
            .nh-head { padding: 1.125rem 1.5rem; border-bottom: 1px solid rgba(var(--gray-200), .8); font-size: .9375rem; font-weight: 600; }
            .dark .nh-head { border-bottom-color: rgba(255, 255, 255, .08); }
            .nh-body { display: grid; gap: 1.25rem; padding: 1.5rem; font-size: .875rem; line-height: 1.5rem; }
            .nh-state { display: flex; align-items: flex-start; gap: .875rem; }
            .nh-dot { flex-shrink: 0; width: .625rem; height: .625rem; margin-top: .5rem; border-radius: 9999px; background: rgb(var(--gray-400)); }
            .nh-dot.is-ok { background: rgb(var(--success-500)); }
            .nh-dot.is-warn { background: rgb(var(--warning-500)); }
            .nh-state-title { font-size: 1rem; font-weight: 600; }
            .nh-text { color: rgb(var(--gray-500)); }
            .dark .nh-text { color: rgb(var(--gray-400)); }
            .nh-steps { display: grid; gap: .75rem; margin: 0; padding: 0; list-style: none; counter-reset: s; }
            .nh-steps li { position: relative; padding-inline-start: 2.25rem; counter-increment: s; }
            .nh-steps li::before { content: counter(s); position: absolute; inset-inline-start: 0; top: .125rem; display: flex; align-items: center; justify-content: center; width: 1.5rem; height: 1.5rem; border-radius: 9999px; font-size: .75rem; font-weight: 600; background: rgba(var(--gray-950), .06); }
            .dark .nh-steps li::before { background: rgba(255, 255, 255, .1); }
            .nh-row { display: flex; flex-wrap: wrap; gap: .75rem; }
            .nh-btn { min-height: 2.5rem; padding: 0 1.25rem; border-radius: .625rem; border: 1px solid transparent; font-size: .875rem; font-weight: 600; cursor: pointer; background: rgb(var(--primary-600)); color: #fff; }
            .nh-btn:hover { background: rgb(var(--primary-500)); }
            .nh-btn:focus-visible { outline: 2px solid rgba(var(--primary-500), .55); outline-offset: 2px; }
            .nh-btn.is-ghost { background: transparent; color: inherit; border-color: rgba(var(--gray-300), .9); }
            .nh-btn.is-ghost:hover { background: rgba(var(--gray-950), .04); }
            .nh-btn[disabled] { opacity: .45; cursor: default; }
            .nh-msg { font-size: .875rem; font-weight: 500; }
            .nh-list { display: grid; margin: 0; padding: 0; list-style: none; }
            .nh-list li { display: flex; justify-content: space-between; gap: 1rem; padding: .75rem 0; border-top: 1px solid rgba(var(--gray-200), .8); }
            .nh-list li:first-child { border-top: 0; padding-top: 0; }
            .nh-list li:last-child { padding-bottom: 0; }
            .dark .nh-list li { border-top-color: rgba(255, 255, 255, .08); }
            .nh-device { font-weight: 600; }
            .nh-when { color: rgb(var(--gray-500)); font-size: .8125rem; text-align: right; }
            .nh-bullets { display: grid; gap: .625rem; margin: 0; padding-inline-start: 1.25rem; list-style: disc; }
        </style>
    @endonce

    @if (! $this->enabledOnServer())
        <div class="nh-card" style="max-width: 40rem">
            <div class="nh-head">Belum aktif di server</div>
            <div class="nh-body"><span class="nh-text">Kunci push belum dipasang. Minta admin menjalankan <code>php artisan webpush:keys</code> di server.</span></div>
        </div>
    @else
        <div class="nh-layout"
             x-data="webPushSetup({
                publicKey: @js($this->publicKey()),
                subscribeUrl: @js(route('web-push.subscribe')),
                unsubscribeUrl: @js(route('web-push.unsubscribe')),
                testUrl: @js(route('web-push.test')),
             })"
             x-init="init()">

            <div class="nh-col">
                <section class="nh-card">
                    <div class="nh-head">Status perangkat ini</div>
                    <div class="nh-body">
                        {{-- Satu status aktif pada satu waktu; titik berwarna menandai apakah perlu tindakan (kuning) atau sudah beres (hijau). --}}
                        <div class="nh-state" x-show="state === 'on'" x-cloak>
                            <span class="nh-dot is-ok"></span>
                            <div><div class="nh-state-title">Aktif</div><div class="nh-text">Pemberitahuan baru akan muncul di perangkat ini, termasuk saat panel sedang ditutup.</div></div>
                        </div>
                        <div class="nh-state" x-show="state === 'off'" x-cloak>
                            <span class="nh-dot"></span>
                            <div><div class="nh-state-title">Belum aktif</div><div class="nh-text">Aktifkan supaya pemberitahuan masuk ke perangkat ini tanpa harus membuka panel.</div></div>
                        </div>
                        <div class="nh-state" x-show="state === 'needs-install'" x-cloak>
                            <span class="nh-dot is-warn"></span>
                            <div><div class="nh-state-title">Pasang ke Layar Utama dulu</div><div class="nh-text">Di iPhone, notifikasi baru bisa diaktifkan setelah panel dipasang sebagai aplikasi.</div></div>
                        </div>
                        <div class="nh-state" x-show="state === 'denied'" x-cloak>
                            <span class="nh-dot is-warn"></span>
                            <div><div class="nh-state-title">Izin ditolak</div><div class="nh-text">Browser memblokir notifikasi dari panel ini.</div></div>
                        </div>
                        <div class="nh-state" x-show="state === 'unsupported'" x-cloak>
                            <span class="nh-dot"></span>
                            <div><div class="nh-state-title">Tidak didukung browser ini</div><div class="nh-text">Coba buka panel di Chrome (Android) atau Safari (iPhone).</div></div>
                        </div>

                        <template x-if="state === 'needs-install'">
                            <div class="nh-text">
                                <ol class="nh-steps">
                                    <li>Buka panel ini di <strong>Safari</strong>.</li>
                                    <li>Ketuk tombol <strong>Bagikan</strong> (kotak dengan panah ke atas).</li>
                                    <li>Pilih <strong>Tambahkan ke Layar Utama</strong>, lalu <strong>Tambah</strong>.</li>
                                    <li>Buka panel dari ikon <strong>Ginnva</strong> di Layar Utama, lalu kembali ke halaman ini.</li>
                                </ol>
                                <p style="margin-top: .75rem">Butuh iOS 16.4 atau lebih baru.</p>
                            </div>
                        </template>

                        <template x-if="state === 'denied'">
                            <div class="nh-text">Buka Pengaturan HP, cari <strong>Ginnva</strong> (atau Safari), lalu izinkan Notifikasi. Setelah itu muat ulang halaman ini.</div>
                        </template>

                        <div class="nh-row">
                            <button type="button" class="nh-btn" x-show="state === 'off'" x-cloak :disabled="busy" @click="enable()">Aktifkan notifikasi</button>
                            <button type="button" class="nh-btn" x-show="state === 'on'" x-cloak :disabled="busy" @click="test()">Kirim tes</button>
                            <button type="button" class="nh-btn is-ghost" x-show="state === 'on'" x-cloak :disabled="busy" @click="disable()">Matikan di perangkat ini</button>
                        </div>
                        <div class="nh-msg" x-text="message" x-show="message" x-cloak></div>
                    </div>
                </section>

                <section class="nh-card">
                    <div class="nh-head">Apa yang dikirim?</div>
                    <div class="nh-body">
                        <p class="nh-text">Semua pemberitahuan yang juga muncul di lonceng panel. Ketuk pemberitahuan untuk langsung membuka halaman terkait.</p>
                        <ul class="nh-bullets">
                            <li>Permohonan yang menunggu persetujuan</li>
                            <li>Memo barang</li>
                            <li>Pengajuan karyawan: izin, cuti, lembur, dan dinas luar</li>
                        </ul>
                    </div>
                </section>
            </div>

            <section class="nh-card">
                <div class="nh-head">Perangkat yang terdaftar</div>
                <div class="nh-body">
                    @php $devices = $this->devices(); @endphp
                    @if ($devices->isEmpty())
                        <p class="nh-text">Belum ada perangkat. Aktifkan di HP yang dipakai sehari-hari.</p>
                    @else
                        <ul class="nh-list">
                            @foreach ($devices as $device)
                                <li>
                                    <span class="nh-device">{{ $this->deviceLabel($device->user_agent) }}</span>
                                    <span class="nh-when">Terakhir dipakai {{ ($device->last_used_at ?? $device->created_at)?->diffForHumans() }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        </div>
    @endif
</x-filament-panels::page>
