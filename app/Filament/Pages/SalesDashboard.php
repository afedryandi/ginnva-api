<?php

namespace App\Filament\Pages;

use App\Models\Booking;
use App\Models\Technician;
use App\Services\SalesSnapshotService;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * "Dashboard Penjualan" — diminta 2026-09-08, referensi
 * dashboard.majoo.id/sales-dashboard. Versi PERTAMA (widget statis
 * Hari Ini/Bulan Ini) TETAP ada di app/Filament/Widgets/
 * BookingRevenue*.php dan tetap tampil di Dashboard utama /admin —
 * halaman INI (tab Penjualan) diganti total jadi versi INTERAKTIF
 * (permintaan susulan): toggle Harian/Mingguan/Bulanan + navigasi
 * tanggal, sama pola Majoo persis. BUKAN extend Filament\Pages\
 * Dashboard atau merender StatsOverviewWidget/ChartWidget — Filament
 * Page sendiri sudah Livewire component, jadi $period/$referenceDate
 * cukup jadi public property biasa, tidak perlu wiring widget terpisah.
 *
 * Sejak audit 2026-09-10 seluruh perhitungan ditarik ke
 * App\Services\SalesSnapshotService — halaman ini tinggal memanggil
 * ->snapshot() lalu memetakan hasilnya ke bentuk yang dipakai blade.
 */
class SalesDashboard extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $cluster = \App\Filament\Clusters\PenjualanCluster::class;

    // 2026-09-10: KELUAR dari cluster. Struktur baru ala Majoo —
    // "Penjualan" jadi navigationGroup (bukan Cluster lagi), halaman ini
    // berdiri langsung di bawah grup itu sebagai sibling dari cluster
    // "Laporan" (bekas PenjualanCluster). Hasilnya di top-nav: dropdown
    // "Penjualan" > [Dashboard, Laporan].
    protected static ?string $navigationGroup = null;

    // 14 (bukan 1) — di top-nav, urutan grup ikut nilai sort TERKECIL
    // anggotanya (pola sama seperti sub-nav cluster, lihat memory
    // filament_cluster_navigation_group_order). Cluster 'Laporan' =
    // sort 15; item ini 14 supaya (a) grup 'Penjualan' mendarat di
    // posisi top-nav ~sama seperti dulu, (b) "Dashboard" tampil di atas
    // "Laporan" di dalam dropdown.
    protected static ?int $navigationSort = 0;

    // Diganti jadi "Dashboard" saja (diminta 2026-09-08) -- sudah jelas
    // dari konteksnya berada di tab Penjualan, "Penjualan" di nama jadi
    // berlebihan.
    protected static ?string $navigationLabel = 'Dashboard Penjualan';

    protected static ?string $title = 'Dashboard Penjualan';

    protected static string $view = 'filament.pages.sales-dashboard';

    // #[Url] (audit 2026-09-11) — filter disimpan di query string supaya
    // link bisa di-bookmark/dibagikan dalam kondisi filter tertentu dan
    // bertahan lewat refresh/tombol back, bukan cuma di state Livewire
    // yang hilang begitu halaman dimuat ulang. Alias nama query dibuat
    // ramah-baca (?periode=&tanggal=&cabang=) bukan nama property mentah.
    // Nilai dari query TIDAK dipercaya mentah-mentah — divalidasi/di-clamp
    // di mount() (sama seperti updatedReferenceDate()/setPeriod()).
    #[Url(as: 'periode')]
    public string $period = 'harian';

    #[Url(as: 'tanggal')]
    public string $referenceDate = '';

    /** Filter cabang — hanya untuk full-access. null = seluruh cabang. */
    #[Url(as: 'cabang')]
    public ?int $storeId = null;

    /**
     * Memoisasi hasil getResult() dalam 1 request Livewire. Property
     * private → tidak diserialisasi antar request, otomatis fresh tiap
     * re-render (toggle periode / navigasi tanggal) tapi tidak dihitung
     * ulang kalau dipanggil >1x dalam render yang sama.
     */
    private ?array $resultCache = null;

    private function snapshotService(): SalesSnapshotService
    {
        return app(SalesSnapshotService::class);
    }

    public static function canAccess(): bool
    {
        // Menu uang disembunyikan (keputusan pemilik 2026-12-16). Nyalakan lagi lewat FEATURE_MONEY_MENUS=true di .env.
        if (! config('features.money_menus')) {
            return false;
        }

        $user = auth()->user();

        // Permission SENDIRI (bukan lagi ikut BookingResource) — angka omzet
        // adalah data manajemen, tidak semua orang yang bisa input jadwal
        // booking perlu melihatnya. Diatur di "Akses Menu" akun user.
        // Omzet toko: hanya akses penuh atau yang dicentang eksplisit. Daftar menu yang masih kosong (belum diatur) TIDAK otomatis
        // membuka halaman ini, berbeda dari menu lain (keputusan pemilik 2026-11-04).
        return ($user?->canAccessStaffArea() ?? false)
            && $user->hasExplicitMenuAccess(static::class);
    }

    public function mount(): void
    {
        // referenceDate/period/storeId sudah di-hydrate dari query string
        // (#[Url]) SEBELUM mount() ini jalan — nilai kosong berarti tidak
        // ada di URL (kunjungan baru), nilai terisi berarti dari link yang
        // dibagikan/di-bookmark. Kedua kasus tetap divalidasi di sini,
        // supaya URL yang diutak-atik manual tidak bisa memaksa periode
        // tidak dikenal atau tanggal masa depan.
        if (! in_array($this->period, SalesSnapshotService::PERIODS, true)) {
            $this->period = 'harian';
        }

        $parsed = null;
        if ($this->referenceDate !== '') {
            try {
                $parsed = Carbon::parse($this->referenceDate);
            } catch (\Throwable) {
                $parsed = null;
            }
        }

        $this->referenceDate = (! $parsed || $parsed->greaterThan(now()))
            ? now()->toDateString()
            : $parsed->toDateString();
    }

    public function setPeriod(string $period): void
    {
        if (! in_array($period, SalesSnapshotService::PERIODS, true)) {
            return;
        }

        $this->period = $period;
        $this->referenceDate = now()->toDateString();
        $this->resultCache = null;
    }

    public function goPrev(): void
    {
        $this->referenceDate = $this->snapshotService()
            ->shift(Carbon::parse($this->referenceDate), $this->period, -1)
            ->toDateString();
        $this->resultCache = null;
    }

    public function goNext(): void
    {
        // Tidak boleh maju melewati periode yang mengandung hari ini —
        // sama pola dengan tombol '>' Majoo yang disabled begitu sampai
        // periode berjalan (lihat screenshot 08 Sep 26 - 08 Sep 26).
        if (! $this->canGoNext()) {
            return;
        }

        // Tanggal acuan hasil geser dijepit ke hari ini: periode berikutnya boleh dibuka selama AWALNYA belum
        // lewat hari ini (mis. dari 30 Sep ke Okt saat hari ini 8 Okt), tapi acuannya tidak boleh di masa depan.
        $next = $this->snapshotService()->shift(Carbon::parse($this->referenceDate), $this->period, 1);

        $this->referenceDate = ($next->greaterThan(now()) ? now() : $next)->toDateString();
        $this->resultCache = null;
    }

    // Dipicu date-picker "Lompat ke tanggal" — clamp ke hari ini supaya
    // tidak bisa lihat periode masa depan (konsisten dengan goNext()).
    public function updatedReferenceDate($value): void
    {
        // Nilai dari klien tidak dipercaya: tanggal rusak atau di masa depan dikembalikan ke hari ini.
        try {
            $parsed = $value ? Carbon::parse($value) : null;
        } catch (\Throwable) {
            $parsed = null;
        }

        if (! $parsed || $parsed->greaterThan(now())) {
            $this->referenceDate = now()->toDateString();
        }
        $this->resultCache = null;
    }

    public function updatedStoreId(): void
    {
        $this->resultCache = null;
    }

    /** Daftar toko untuk filter (full-access saja). */
    public function getStoreOptions(): array
    {
        return \App\Models\Store::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function currentRange(): array
    {
        return $this->snapshotService()->range($this->period, Carbon::parse($this->referenceDate));
    }

    public function getRangeLabel(): string
    {
        [$start, $end] = $this->currentRange();

        return $start->isSameDay($end)
            ? $start->translatedFormat('d M Y')
            : $start->translatedFormat('d M Y') . ' - ' . $end->translatedFormat('d M Y');
    }

    public function canGoNext(): bool
    {
        // Yang diukur AWAL periode berikutnya, bukan tanggal acuan hasil geser: acuan yang digeser bisa jatuh
        // setelah hari ini padahal periodenya (bulan/minggu berjalan) sudah dimulai dan boleh dibuka.
        $next = $this->snapshotService()->shift(Carbon::parse($this->referenceDate), $this->period, 1);
        [$nextStart] = $this->snapshotService()->range($this->period, $next);

        return $nextStart->lessThanOrEqualTo(now());
    }

    /**
     * Toko yang BENAR-BENAR berlaku setelah aturan akses: full-access
     * boleh pilih (null = semua cabang), staff toko SELALU dikunci ke
     * tokonya sendiri (tidak peduli isi $this->storeId). Satu method ini
     * dipakai untuk metrik ringkasan (getResult), drill-down link, DAN
     * kedua chart di blade (audit 2026-09-11, temuan #2) — supaya
     * semuanya konsisten scope ke cabang yang sama.
     */
    public function effectiveStoreId(): ?int
    {
        $user = auth()->user();

        return ($user?->isFullAccess() ?? false) ? $this->storeId : $user?->store_id;
    }

    /**
     * Indikator Penjualan (Penjualan Fase 6): per jenis layanan, layanan ganda, pelanggan kembali, potongan, per toko. Lihat SalesKpiService.
     */
    public function getKpis(): array
    {
        [$start, $end] = $this->currentRange();

        return app(\App\Services\SalesKpiService::class)->kpis($start, $end, $this->effectiveStoreId());
    }

    public function getResult(): array
    {
        if ($this->resultCache !== null) {
            return $this->resultCache;
        }

        $snapshot = $this->snapshotService()->snapshot(
            $this->period,
            Carbon::parse($this->referenceDate),
            $this->effectiveStoreId()
        );

        return $this->resultCache = [
            'current' => $snapshot['current'],
            'previous' => $snapshot['previous'],
            'monthToDateRevenue' => $snapshot['monthToDateNet'],
            'projection' => $snapshot['projection'],
            'growthDelta' => $snapshot['growthDelta'],
            'growthHasComparison' => $snapshot['growthHasComparison'],
            'pendingCount' => $snapshot['pendingCount'],
        ];
    }

    /**
     * "Ranking Teknisi" (audit Majoo, f1: "Penjualan per Kasir / Komisi
     * per Kasir") — widget ringkas periode berjalan di Dashboard,
     * pelengkap "Laporan Komisi Teknisi" yang sudah ada (halaman
     * terpisah, rentang tanggal bebas). Dihitung dari sumber yang SAMA
     * (Booking::installers() + journalEntry pada rentang tanggal),
     * supaya nilai "Penjualan" konsisten dengan laporan itu, hanya
     * di-scope ke periode dashboard yang sedang aktif & diurutkan
     * turun berdasar nilai penjualan (bukan alfabetis).
     *
     * SEBELUMNYA (audit 2026-09-25): 1 query per teknisi × 2 (count +
     * sum) = 2N query total, tidak scalable kalau jumlah teknisi
     * bertambah banyak. Sekarang 1 query agregat SQL (JOIN booking_installers
     * + bookings + journal_entries, GROUP BY user_id) menghitung
     * jobCount/salesTotal semua teknisi sekaligus, lalu dicocokkan ke
     * daftar Technician yang eligible di PHP (murni lookup di memori,
     * bukan query lagi).
     *
     * CATATAN PERILAKU (dipertahankan persis dari versi lama, BUKAN
     * perubahan scope): filter cabang ($storeId) cuma membatasi TEKNISI
     * mana yang ditampilkan (teknisi milik toko itu), TIDAK membatasi
     * booking yang dihitung ke toko yang sama — kalau teknisi kebetulan
     * mengerjakan booking di toko lain, itu tetap ikut ke total
     * penjualannya. Ini quirk yang sudah ada sebelum optimasi ini, sengaja
     * tidak diubah supaya angka tidak tiba-tiba beda dari sebelumnya.
     *
     * @return list<array{name: string, jobCount: int, salesTotal: float}>
     */
    public function getTechnicianRanking(): array
    {
        [$start, $end] = $this->currentRange();
        $storeId = $this->effectiveStoreId();

        $technicians = Technician::query()
            ->whereNotNull('user_id')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->get(['id', 'user_id', 'name']);

        if ($technicians->isEmpty()) {
            return [];
        }

        $userIds = $technicians->pluck('user_id')->all();

        // 1 query agregat utk SEMUA teknisi eligible sekaligus -- gantikan
        // 2N query (lihat catatan class di atas). JOIN ke booking_installers
        // secara alami memberi kredit PENUH per installer per booking (1
        // baris per pasangan booking-installer), sama seperti perilaku
        // whereHas('installers', ...) yang dipakai versi lama & konsisten
        // dgn kebijakan komisi tim (lihat project_installer_commission_policy).
        $aggregates = DB::table('booking_installers')
            ->join('bookings', 'bookings.id', '=', 'booking_installers.booking_id')
            ->whereIn('booking_installers.user_id', $userIds)
            // Tanggal penjualan: tanggal jurnal bila modul Keuangan menyala, selain itu bookings.sale_date.
            ->when(
                config('features.finance'),
                fn ($q) => $q->join('journal_entries', 'journal_entries.id', '=', 'bookings.journal_entry_id')
                    ->whereBetween('journal_entries.entry_date', [$start->toDateString(), $end->toDateString()]),
                fn ($q) => $q->whereBetween('bookings.sale_date', [$start->toDateString(), $end->toDateString()])
            )
            ->where('bookings.transaction_amount', '>', 0)
            ->where('bookings.booking_category', Booking::CATEGORY_PENJUALAN)
            ->groupBy('booking_installers.user_id')
            ->selectRaw('booking_installers.user_id, COUNT(*) as job_count, COALESCE(SUM(bookings.transaction_amount), 0) as sales_total')
            ->get()
            ->keyBy('user_id');

        return $technicians
            ->map(function (Technician $technician) use ($aggregates) {
                $row = $aggregates->get($technician->user_id);

                return [
                    'name' => $technician->name,
                    'jobCount' => (int) ($row->job_count ?? 0),
                    'salesTotal' => (float) ($row->sales_total ?? 0),
                ];
            })
            ->filter(fn (array $row) => $row['jobCount'] > 0)
            ->sortByDesc('salesTotal')
            ->take(5)
            ->values()
            ->all();
    }
}
