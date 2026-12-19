<?php

namespace App\Filament\Pages;

use App\Models\Booking;
use App\Models\Store;
use App\Services\BookingCogsService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * "Bahan Non-Penjualan" (rancangan 2026-12-14): nilai bahan yang dipakai booking Giveaway dan Maintenance per kategori dan toko, supaya pemakaian
 * bahan yang tidak menghasilkan penjualan tetap terlacak. Booking dipilih menurut tanggal pengerjaan (preferred_date) dan tidak termasuk yang
 * dibatalkan. Nilai bahan memakai BookingCogsService (film menurut meter yang dipakai dan harga beli gulungan, bahan pendukung dari memo); harga
 * beli yang belum lengkap ditandai, bukan dihitung Rp 0 diam-diam. Dibuka lewat Hak Akses secara eksplisit karena menampilkan nilai bahan.
 */
class NonSalesMaterialUsageReport extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-gift';

    protected static ?string $cluster = \App\Filament\Clusters\PenjualanCluster::class;

    protected static ?string $navigationGroup = 'Laporan Jasa';

    protected static ?string $navigationLabel = 'Bahan Non-Penjualan';

    protected static ?string $title = 'Bahan Non-Penjualan';

    // 107 -- band grup 'Laporan Jasa' (lanjutan setelah Laporan SLA 106).
    protected static ?int $navigationSort = 107;

    protected static string $view = 'filament.pages.non-sales-material-usage-report';

    public ?array $data = [];

    #[Url(as: 'from')]
    public ?string $from = null;

    #[Url(as: 'to')]
    public ?string $to = null;

    #[Url(as: 'kategori')]
    public ?string $category = null;

    #[Url(as: 'cabang')]
    public ?int $storeIdFilter = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false)
            && $user->hasExplicitMenuAccess(static::class);
    }

    public function mount(): void
    {
        $this->from = $this->dateOrDefault($this->from, now()->startOfMonth());
        $this->to = $this->dateOrDefault($this->to, now()->endOfMonth());

        if (Carbon::parse($this->to)->lt(Carbon::parse($this->from))) {
            $this->to = $this->from;
        }

        if (! in_array($this->category, [Booking::CATEGORY_GIVEAWAY, Booking::CATEGORY_MAINTENANCE], true)) {
            $this->category = null;
        }

        if (! (auth()->user()?->isFullAccess() ?? false)) {
            $this->storeIdFilter = null;
        }

        $this->form->fill(['from' => $this->from, 'to' => $this->to, 'category' => $this->category, 'store_id' => $this->storeIdFilter]);
    }

    private function dateOrDefault(mixed $value, Carbon $default): string
    {
        if (! is_string($value) || $value === '') {
            return $default->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return $default->toDateString();
        }
    }

    public function updatedData(mixed $value, string $key): void
    {
        match ($key) {
            'from' => $this->from = $value,
            'to' => $this->to = $value,
            'category' => $this->category = $value ?: null,
            'store_id' => $this->storeIdFilter = $value ? (int) $value : null,
            default => null,
        };

        if (in_array($key, ['from', 'to'], true) && $this->from && $this->to && Carbon::parse($this->to)->lt(Carbon::parse($this->from))) {
            $this->to = $this->from;
            $this->data['to'] = $this->from;
        }
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            DatePicker::make('from')->label('Dari')->native(false)->required()->live(),
            DatePicker::make('to')->label('Sampai')->native(false)->required()->live(),
            Select::make('category')
                ->label('Kategori')
                ->options([Booking::CATEGORY_GIVEAWAY => 'Giveaway', Booking::CATEGORY_MAINTENANCE => 'Maintenance'])
                ->placeholder('Giveaway dan Maintenance')
                ->live(),
            Select::make('store_id')
                ->label('Toko')
                ->options(fn () => Store::where('is_active', true)->pluck('name', 'id'))
                ->searchable()
                ->placeholder('Semua Toko')
                ->live()
                ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
        ])->columns(4)->statePath('data');
    }

    /** Toko yang berlaku: akses penuh memilih (null = semua), staf toko dikunci ke tokonya (-1 bila tanpa toko). */
    private function effectiveStoreId(): ?int
    {
        $user = auth()->user();

        if ($user?->isFullAccess()) {
            return $this->storeIdFilter;
        }

        return $user?->store_id ? (int) $user->store_id : -1;
    }

    /**
     * @return array{from: Carbon, to: Carbon, rows: list<array{category: string, category_label: string, store_id: ?int, store_name: string, count: int, cost: float, has_missing_cost: bool}>, totalCount: int, totalCost: float, hasMissingCost: bool}
     */
    public function getResult(): array
    {
        $from = Carbon::parse($this->from)->startOfDay();
        $to = Carbon::parse($this->to)->endOfDay();
        $storeId = $this->effectiveStoreId();

        $bookings = Booking::query()
            ->where('booking_category', '!=', Booking::CATEGORY_PENJUALAN)
            ->when($this->category, fn ($q) => $q->where('booking_category', $this->category))
            ->where('status', '!=', 'cancelled')
            ->whereBetween('preferred_date', [$from->toDateString(), $to->toDateString()])
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->with('store:id,name')
            ->get(['id', 'store_id', 'booking_category']);

        $costs = app(BookingCogsService::class)->forBookings($bookings->pluck('id')->all());

        $rows = $bookings
            ->groupBy(fn (Booking $b) => $b->booking_category . '|' . $b->store_id)
            ->map(function ($group) use ($costs) {
                /** @var Booking $first */
                $first = $group->first();

                return [
                    'category' => $first->booking_category,
                    'category_label' => $first->categoryLabel(),
                    'store_id' => $first->store_id,
                    'store_name' => $first->store?->name ?? '—',
                    'count' => $group->count(),
                    'cost' => round((float) $group->sum(fn (Booking $b) => $costs[$b->id]['cost'] ?? 0.0), 2),
                    'has_missing_cost' => $group->contains(fn (Booking $b) => $costs[$b->id]['hasMissingCost'] ?? false),
                ];
            })
            ->sortBy(fn (array $r) => $r['category'] . '|' . $r['store_name'])
            ->values()
            ->all();

        return [
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totalCount' => (int) collect($rows)->sum('count'),
            'totalCost' => round((float) collect($rows)->sum('cost'), 2),
            'hasMissingCost' => collect($rows)->contains('has_missing_cost', true),
        ];
    }
}
