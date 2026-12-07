<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\PartnershipInquiryResource;
use App\Filament\Resources\ProductInquiryResource;
use App\Models\PartnershipInquiry;
use App\Models\ProductInquiry;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Pecahan dari DashboardStatsWidget lama — lihat catatan lengkap di
 * BookingStatsWidget. Kartu di sini masuk navigationGroup 'Marketing/Konten'.
 */
class MarketingStatsWidget extends BaseWidget
{
    // Audit framework 2026-09-14, "Auto-polling widget Livewire" --
    // sebelumnya ikut default Filament (poll tiap 60 detik walau
    // halaman idle), tidak perlu real-time untuk widget ini.
    protected static ?string $pollingInterval = null;

    protected ?string $heading = 'Marketing/Konten';

    // Direnumber 2026-09-25 (audit Dashboard Utama) — digeser +1, lihat
    // catatan di WarrantyByStoreChart.php. Urutan lengkap di
    // BookingRevenueByCategoryChart.php.
    protected static ?int $sort = 8;

    protected function getStats(): array
    {
        $user = auth()->user();
        $stats = [];

        if ($user?->hasMenuAccess(ProductInquiryResource::class) ?? false) {
            $newInquiries = ProductInquiry::where('status', 'new')->count();
            $stats[] = Stat::make('Inquiry Produk Baru', $newInquiries)
                ->description($newInquiries > 0 ? 'Belum di-follow up' : 'Semua sudah ditindaklanjuti')
                ->descriptionIcon($newInquiries > 0 ? 'heroicon-m-question-mark-circle' : null)
                ->color($newInquiries > 0 ? 'warning' : 'gray')
                ->url(ProductInquiryResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'new']]]));
        }

        if ($user?->hasMenuAccess(PartnershipInquiryResource::class) ?? false) {
            $newPartners = PartnershipInquiry::where('status', 'new')->count();
            $stats[] = Stat::make('Kemitraan Baru', $newPartners)
                ->description($newPartners > 0 ? 'Pengajuan dealer atau distributor belum ditindaklanjuti' : 'Semua sudah ditindaklanjuti')
                ->descriptionIcon($newPartners > 0 ? 'heroicon-m-briefcase' : null)
                ->color($newPartners > 0 ? 'warning' : 'gray')
                ->url(PartnershipInquiryResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'new']]]));
        }

        return $stats;
    }

    public static function canView(): bool
    {
        $user = auth()->user();

        return ($user?->hasMenuAccess(ProductInquiryResource::class) ?? false)
            || ($user?->hasMenuAccess(PartnershipInquiryResource::class) ?? false);
    }
}
