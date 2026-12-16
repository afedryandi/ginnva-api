<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

/**
 * "Grafik tren harian" ala Majoo (garis Total Penjualan vs Periode
 * Sebelumnya) — diminta 2026-09-08, prioritas kedua setelah split
 * Sudah Diterima/Piutang. Sumbu-X hari-dalam-bulan (1..akhir bulan),
 * 2 garis: bulan berjalan vs bulan lalu — perbandingan apple-to-apple
 * per tanggal, bukan cuma total kumulatif.
 *
 * Sumber sama dengan BookingRevenueStatsWidget/BookingRevenueByCategoryChart
 * (whereHas('journalEntry'), transaction_amount > 0) supaya SELALU
 * konsisten dengan Jurnal Umum & widget pendapatan lain.
 *
 * $storeId (audit 2026-09-11, temuan #2) — override filter cabang, DIISI
 * lewat @livewire(..., ['storeId' => ...], key(...)) dari
 * sales-dashboard.blade.php supaya chart ikut filter cabang yang dipilih
 * full-access di Dashboard Penjualan (SEBELUMNYA chart ini selalu
 * company-wide, tidak konsisten dengan metrik ringkasan di atasnya).
 * Dipanggil TANPA param dari Dashboard utama /admin (default null =
 * company-wide untuk full-access, seperti semula) — key widget di blade
 * itu sengaja tidak pakai storeId sama sekali jadi param ini tidak
 * pernah terisi di sana.
 */
class BookingRevenueTrendChart extends ChartWidget
{
    protected static ?string $heading = 'Tren Pendapatan Harian (Bulan Ini vs Bulan Lalu)';

    // Direnumber 2026-09-14 (audit "urutan metrics Dashboard") — SEBELUMNYA
    // sort=1 bentrok dengan BookingStatsWidget (juga 1). Lihat catatan
    // urutan lengkap di BookingRevenueByCategoryChart.php.
    protected static ?int $sort = 2;

    // EKSPLISIT dimatikan (audit 2026-09-11) — default ChartWidget di
    // Filament v3 auto-poll berkala walau halaman idle, artinya query
    // agregat (join journal_entries + GROUP BY) jalan otomatis di
    // background tanpa perlu. Data cuma berubah lewat "Proses Referral"
    // (aksi eksplisit staf), jadi tidak perlu live-refresh — Livewire
    // sudah re-render widget ini tiap kali dashboard di-render ulang
    // (ganti periode/tanggal/cabang).
    protected static ?string $pollingInterval = null;

    /** Override filter cabang — lihat catatan di atas class. */
    public ?int $storeId = null;

    public function mount(?int $storeId = null): void
    {
        $this->storeId = $storeId;
    }

    public static function canView(): bool
    {
        // Angka penjualan disembunyikan (keputusan pemilik 2026-12-16). Nyalakan lagi lewat FEATURE_MONEY_MENUS=true di .env.
        if (! config('features.money_menus')) {
            return false;
        }

        $user = auth()->user();

        // Dipakai di Dashboard utama (/admin) DAN Dashboard Penjualan —
        // salah satu akses cukup.
        return ($user?->hasMenuAccess(\App\Filament\Pages\SalesDashboard::class) ?? false)
            || ($user?->hasMenuAccess(BookingResource::class) ?? false);
    }

    protected function getData(): array
    {
        $user = auth()->user();
        $isSuperAdmin = $user?->isFullAccess() ?? false;

        $thisMonthStart = now()->startOfMonth();
        $lastMonthStart = now()->subMonthNoOverflow()->startOfMonth();
        $lastMonthEnd = now()->subMonthNoOverflow()->endOfMonth();
        $daysInThisMonth = now()->daysInMonth;

        $thisMonthByDay = $this->dailyRevenue($thisMonthStart, now()->endOfMonth(), $user, $isSuperAdmin);
        $lastMonthByDay = $this->dailyRevenue($lastMonthStart, $lastMonthEnd, $user, $isSuperAdmin);

        $labels = [];
        $thisMonthData = [];
        $lastMonthData = [];

        for ($day = 1; $day <= $daysInThisMonth; $day++) {
            $labels[] = (string) $day;
            // Hari yang belum terlewati bulan ini SENGAJA null (bukan 0)
            // — supaya garisnya berhenti di hari ini, bukan turun ke 0
            // seolah-olah pendapatan anjlok (garis Chart.js melompati
            // titik null, tidak menggambar sampai ke sana).
            $thisMonthData[] = $day <= now()->day ? ($thisMonthByDay[$day] ?? 0) : null;
            $lastMonthData[] = $lastMonthByDay[$day] ?? 0;
        }

        return [
            'datasets' => [
                [
                    'label' => 'Bulan Ini',
                    'data' => $thisMonthData,
                    'borderColor' => '#ED1651',
                    'backgroundColor' => 'rgba(237, 22, 81, 0.12)',
                    'pointBackgroundColor' => '#ED1651',
                    'pointBorderColor' => '#ffffff',
                    'pointRadius' => 2,
                    'pointHoverRadius' => 5,
                    'borderWidth' => 2,
                    'tension' => 0.3,
                    'fill' => true,
                    'spanGaps' => false,
                ],
                [
                    'label' => 'Bulan Lalu',
                    'data' => $lastMonthData,
                    'borderColor' => '#94a3b8',
                    'backgroundColor' => 'transparent',
                    'pointBackgroundColor' => '#94a3b8',
                    'pointBorderColor' => '#ffffff',
                    'pointRadius' => 0,
                    'pointHoverRadius' => 4,
                    'borderWidth' => 1.5,
                    'borderDash' => [4, 4],
                    'tension' => 0.3,
                    'fill' => false,
                ],
            ],
            'labels' => $labels,
        ];
    }

    /**
     * @return array<int, float> [hari-ke => total pendapatan]
     */
    private function dailyRevenue(Carbon $start, Carbon $end, $user, bool $isSuperAdmin): array
    {
        // Agregasi & bucket per hari di SQL (GROUP BY DAY) — bukan tarik
        // semua booking lalu group di PHP. Join ke journal_entries setara
        // whereHas('journalEntry') karena bookings.journal_entry_id FK.
        // Tanggal penjualan: tanggal jurnal bila modul Keuangan menyala, selain itu bookings.sale_date.
        $finance = (bool) config('features.finance');
        $dateColumn = $finance ? 'journal_entries.entry_date' : 'bookings.sale_date';

        $query = Booking::query()
            ->when($finance, fn ($q) => $q->join('journal_entries', 'journal_entries.id', '=', 'bookings.journal_entry_id'))
            ->whereBetween($dateColumn, [$start->toDateString(), $end->toDateString()])
            ->where('bookings.transaction_amount', '>', 0)
            ->where('bookings.booking_category', Booking::CATEGORY_PENJUALAN);

        // Staff toko SELALU dikunci ke tokonya (tidak boleh dioverride
        // oleh $this->storeId) — full-access boleh override lewat filter
        // cabang Dashboard Penjualan (lihat catatan $storeId di atas class).
        if (! $isSuperAdmin) {
            $query->where('bookings.store_id', $user->store_id);
        } elseif ($this->storeId) {
            $query->where('bookings.store_id', $this->storeId);
        }

        $rows = $query
            ->groupByRaw("DAY({$dateColumn})")
            ->selectRaw("DAY({$dateColumn}) as d, COALESCE(SUM(bookings.transaction_amount), 0) as total")
            ->toBase()
            ->get();

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(int) $row->d] = (float) $row->total;
        }

        return $byDay;
    }

    protected function getType(): string
    {
        return 'line';
    }

    /**
     * RawJs (bukan array PHP biasa) -- diperbaiki 2026-09-25: percobaan
     * pertama pakai method extraJsOptions() yang TERNYATA tidak ada di
     * Filament v3.3.54 (verifikasi ke source asli, dicek langsung ke
     * GitHub filamentphp/filament tag v3.3.54 -- signature getOptions()
     * yg benar adalah `array|RawJs|null`). RawJs::make() dipakai supaya
     * callback tooltip/ticks (fungsi JS, tidak bisa lewat array PHP yang
     * di-JSON-encode) bisa dikirim ke Chart.js. Rupiah di tooltip &
     * sumbu-Y (audit 2026-09-25, "gap dibanding standar enterprise
     * dashboard" — sebelumnya angka mentah tanpa "Rp").
     */
    protected function getOptions(): array|RawJs|null
    {
        return RawJs::make(<<<'JS'
        {
            plugins: {
                legend: { display: true, position: 'top', align: 'end' },
                tooltip: {
                    callbacks: {
                        label: function (context) {
                            const value = context.parsed.y ?? 0;
                            return context.dataset.label + ': Rp' + new Intl.NumberFormat('id-ID').format(value);
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        precision: 0,
                        callback: function (value) {
                            return 'Rp' + new Intl.NumberFormat('id-ID', { notation: 'compact', compactDisplay: 'short' }).format(value);
                        }
                    },
                    grid: { color: 'rgba(148, 163, 184, 0.12)' }
                },
                x: {
                    grid: { display: false }
                }
            }
        }
        JS);
    }
}
