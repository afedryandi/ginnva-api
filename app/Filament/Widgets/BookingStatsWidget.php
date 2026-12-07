<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\QuotationResource;
use App\Filament\Resources\WarrantyResource;
use App\Models\Booking;
use App\Models\Quotation;
use App\Models\Warranty;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Pecahan dari DashboardStatsWidget lama — Dashboard sebelumnya menampilkan
 * sampai 11 kartu statistik lintas modul dalam SATU grid datar tanpa
 * pengelompokan sama sekali, padahal sistem ini sudah punya struktur
 * navigationGroups yang jelas (Booking, Marketing/Konten, Karyawan, Master
 * Data, dst). Dipecah per kategori supaya section yang stafnya tidak punya
 * akses menunya otomatis kosong seluruhnya (bukan kartu tercecer di tengah
 * grid), dan makin mudah di-scan sekilas begitu makin banyak modul dapat
 * kartu statistik ke depannya. Kartu di sini semua masuk navigationGroup
 * 'Booking' (Warranty/Quotation/Booking).
 */
class BookingStatsWidget extends BaseWidget
{
    // Audit framework 2026-09-14, "Auto-polling widget Livewire" --
    // sebelumnya ikut default Filament (poll tiap 60 detik walau
    // halaman idle), tidak perlu real-time untuk widget ini.
    protected static ?string $pollingInterval = null;

    protected ?string $heading = 'Booking';

    protected static ?int $sort = 1;

    /**
     * Override filter cabang (audit Dashboard Utama 2026-09-25) — diisi
     * lewat @livewire(..., ['storeId' => ...]) dari dashboard-home.blade.php,
     * sama pola dengan BookingRevenueStatsWidget. null = company-wide
     * untuk full-access (perilaku lama, tetap default).
     */
    public ?int $storeId = null;

    public function mount(?int $storeId = null): void
    {
        $this->storeId = $storeId;
    }

    /**
     * store_manager (admin toko) hanya melihat angka Warranty & Quotation
     * milik tokonya sendiri (+ data lama yang store_id-nya masih null),
     * sama persis dengan scope yang dipakai di WarrantyResource &
     * QuotationResource, supaya angka di widget ini selalu cocok dengan
     * apa yang admin toko lihat saat klik ke tabel listing-nya.
     */
    protected function getStats(): array
    {
        $user = auth()->user();
        $isSuperAdmin = $user?->isFullAccess() ?? false;

        $stats = [];

        if ($user?->hasMenuAccess(BookingResource::class) ?? false) {
            // Warna kartu angka punya satu arti: kuning atau merah hanya bila ada yang perlu ditindak; selain itu abu-abu netral tanpa ikon
            // (visual redesign 2026-12-03). Sparkline dibuang: bentuknya tidak membantu keputusan dan datar saat angkanya kecil.
            $stats[] = Stat::make('Booking Hari Ini', $this->countTodayBookings($user, $isSuperAdmin))
                ->description('Jadwal yang masuk hari ini')
                ->color('gray')
                ->url(BookingResource::getUrl('index'));
        }

        if ($user?->hasMenuAccess(WarrantyResource::class) ?? false) {
            $stats[] = Stat::make('Garansi Aktif', $this->countActiveWarranties($user, $isSuperAdmin))
                ->description('Sudah disetujui dan belum kedaluwarsa')
                ->color('gray')
                ->url(WarrantyResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'active']]]));

            $pendingReview = $this->countPendingReview($user, $isSuperAdmin);
            $stats[] = Stat::make('Menunggu Review QA', $pendingReview)
                ->description($pendingReview > 0 ? 'Sertifikat QA belum disetujui atau ditolak' : 'Tidak ada yang menunggu')
                ->descriptionIcon($pendingReview > 0 ? 'heroicon-m-clock' : null)
                ->color($pendingReview > 0 ? 'warning' : 'gray')
                ->url(WarrantyResource::getUrl('index', ['tableFilters' => ['review_status' => ['value' => 'pending_review']]]));

            $expiring = $this->countExpiringWarranties($user, $isSuperAdmin);
            $stats[] = Stat::make('Garansi Hampir Kedaluwarsa', $expiring)
                ->description($expiring > 0 ? 'Berakhir dalam 30 hari ke depan' : 'Tidak ada dalam 30 hari ke depan')
                ->descriptionIcon($expiring > 0 ? 'heroicon-m-exclamation-triangle' : null)
                ->color($expiring > 0 ? 'danger' : 'gray')
                ->url(WarrantyResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'active']]]));
        }

        if ($user?->hasMenuAccess(QuotationResource::class) ?? false) {
            $stats[] = Stat::make('Quotation Baru (7 Hari)', $this->countRecentQuotations($user, $isSuperAdmin))
                ->description('Permintaan masuk minggu ini')
                ->color('gray')
                ->url(QuotationResource::getUrl('index'));
        }

        return $stats;
    }

    public static function canView(): bool
    {
        $user = auth()->user();

        return ($user?->hasMenuAccess(BookingResource::class) ?? false)
            || ($user?->hasMenuAccess(WarrantyResource::class) ?? false)
            || ($user?->hasMenuAccess(QuotationResource::class) ?? false);
    }

    protected function countActiveWarranties($user, bool $isSuperAdmin): int
    {
        $query = Warranty::query()->where('review_status', 'approved');

        if (! $isSuperAdmin) {
            $query->where(function ($q) use ($user) {
                $q->where('store_id', $user->store_id)
                    ->orWhereNull('store_id');
            });
        } elseif ($this->storeId) {
            $query->where('store_id', $this->storeId);
        }

        // status dihitung manual di sini (bukan accessor model) karena
        // accessor getStatusAttribute() butuh load tiap record satu-satu,
        // sedangkan untuk hitung total kita cukup bandingkan expiry_date
        // langsung lewat query supaya tetap efisien untuk data banyak.
        return $query->whereDate('expiry_date', '>=', now())->count();
    }

    protected function countPendingReview($user, bool $isSuperAdmin): int
    {
        $query = Warranty::query()->where('review_status', 'pending_review');

        if (! $isSuperAdmin) {
            $query->where(function ($q) use ($user) {
                $q->where('store_id', $user->store_id)
                    ->orWhereNull('store_id');
            });
        } elseif ($this->storeId) {
            $query->where('store_id', $this->storeId);
        }

        return $query->count();
    }

    protected function countRecentQuotations($user, bool $isSuperAdmin): int
    {
        $query = Quotation::query();

        if (! $isSuperAdmin) {
            $query->where(function ($q) use ($user) {
                $q->where('store_id', $user->store_id)
                    ->orWhereNull('store_id');
            });
        } elseif ($this->storeId) {
            $query->where('store_id', $this->storeId);
        }

        return $query->where('created_at', '>=', now()->subDays(7))->count();
    }

    protected function countExpiringWarranties($user, bool $isSuperAdmin): int
    {
        $query = Warranty::query()
            ->where('review_status', 'approved')
            ->whereDate('expiry_date', '>=', now())
            ->whereDate('expiry_date', '<=', now()->addDays(30));

        if (! $isSuperAdmin) {
            $query->where(function ($q) use ($user) {
                $q->where('store_id', $user->store_id)
                    ->orWhereNull('store_id');
            });
        } elseif ($this->storeId) {
            $query->where('store_id', $this->storeId);
        }

        return $query->count();
    }

    protected function countTodayBookings($user, bool $isSuperAdmin): int
    {
        // Cuma 'confirmed' yang dianggap slot yang benar-benar terisi —
        // sama pola dengan Booking::hasScheduleConflict().
        // Pekerjaan multi-hari yang sedang berjalan ikut dihitung (sama dengan
        // daftar mobile): rentang preferred_date .. +(duration_days-1) memuat hari ini.
        $query = Booking::query()
            ->whereDate('preferred_date', '<=', now()->toDateString())
            ->whereRaw('DATE_ADD(preferred_date, INTERVAL (COALESCE(duration_days, 1) - 1) DAY) >= ?', [now()->toDateString()])
            ->where('status', 'confirmed');

        if (! $isSuperAdmin) {
            $query->where(function ($q) use ($user) {
                $q->where('store_id', $user->store_id)
                    ->orWhereNull('store_id');
            });
        } elseif ($this->storeId) {
            $query->where('store_id', $this->storeId);
        }

        return $query->count();
    }
}
