<?php

namespace App\Filament\Pages;

use App\Exports\MonthlyJobReportExport;
use App\Models\Store;
use App\Services\MonthlyJobReportService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Maatwebsite\Excel\Facades\Excel;

/**
 * "Laporan Bulanan" (Fase 5 rombakan alur, 2026-11-29): satu file Excel tiga sheet (Pekerjaan, Bahan, Pembayaran) dengan kunci No Booking, menggantikan
 * empat ekspor terpisah yang kuncinya berbeda. Acuan bulan: tanggal selesai (bawaan) atau tanggal masuk (jam masuk SPK).
 */
class MonthlyJobReport extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $cluster = \App\Filament\Clusters\PenjualanCluster::class;

    protected static ?string $navigationGroup = 'Laporan Jasa';

    protected static ?string $navigationLabel = 'Laporan Bulanan';

    protected static ?string $title = 'Laporan Bulanan';

    protected static ?int $navigationSort = 105;

    protected static string $view = 'filament.pages.monthly-job-report';

    public ?array $data = [];

    #[Url(as: 'bulan')]
    public ?string $month = null;

    #[Url(as: 'acuan')]
    public ?string $basis = null;

    #[Url(as: 'cabang')]
    public ?int $storeId = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return ($user?->canAccessStaffArea() ?? false) && $user->hasMenuAccess(static::class);
    }

    public function mount(): void
    {
        $this->month = $this->validMonth($this->month) ?? now()->subMonthNoOverflow()->format('Y-m');
        $this->basis = in_array($this->basis, [MonthlyJobReportService::BASIS_COMPLETED, MonthlyJobReportService::BASIS_CHECKIN], true) ? $this->basis : MonthlyJobReportService::BASIS_COMPLETED;

        if (! (auth()->user()?->isFullAccess() ?? false)) {
            $this->storeId = auth()->user()?->store_id;
        }

        $this->form->fill(['month' => $this->month, 'basis' => $this->basis, 'store_id' => $this->storeId]);
    }

    private function validMonth(?string $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    public function updatedData(mixed $value, string $key): void
    {
        match ($key) {
            'month' => $this->month = $this->validMonth((string) $value) ?? $this->month,
            'basis' => $this->basis = in_array($value, [MonthlyJobReportService::BASIS_COMPLETED, MonthlyJobReportService::BASIS_CHECKIN], true) ? $value : $this->basis,
            'store_id' => $this->storeId = $value ? (int) $value : null,
            default => null,
        };
    }

    public function form(Form $form): Form
    {
        $isFullAccess = auth()->user()?->isFullAccess() ?? false;
        $months = collect(range(0, 17))->mapWithKeys(fn ($i) => [now()->startOfMonth()->subMonths($i)->format('Y-m') => now()->startOfMonth()->subMonths($i)->translatedFormat('F Y')]);

        return $form->schema([
            Select::make('month')->label('Bulan')->options($months)->native(false)->required()->live(),
            Select::make('basis')->label('Acuan bulan')->options([
                MonthlyJobReportService::BASIS_COMPLETED => 'Tanggal selesai',
                MonthlyJobReportService::BASIS_CHECKIN => 'Tanggal masuk (jam masuk SPK)',
            ])->native(false)->required()->live(),
            Select::make('store_id')->label('Toko')->placeholder('Semua toko')->options(fn () => Store::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))->visible($isFullAccess)->live(),
        ])->columns($isFullAccess ? 3 : 2)->statePath('data');
    }

    /** Toko yang berlaku: akses penuh memilih (kosong = semua), staf toko dikunci ke tokonya (tanpa toko = tidak cocok mana pun). */
    private function effectiveStoreId(): ?int
    {
        $user = auth()->user();

        return ($user?->isFullAccess() ?? false) ? ($this->storeId ?: null) : ($user?->store_id ?? -1);
    }

    /** @return array<string, mixed> */
    public function getReport(): array
    {
        $from = Carbon::createFromFormat('Y-m-d', $this->month . '-01')->startOfMonth();

        return app(MonthlyJobReportService::class)->build($from, $from->copy()->endOfMonth(), $this->basis, $this->effectiveStoreId());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportExcel')
                ->label('Export ke Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->action(function () {
                    try {
                        activity('report_export')->causedBy(auth()->user())
                            ->withProperties(['report' => 'monthly_job', 'month' => $this->month, 'basis' => $this->basis, 'store_id' => $this->effectiveStoreId()])
                            ->log('Export Laporan Bulanan (xlsx)');
                    } catch (\Throwable $e) {
                        report($e);
                    }

                    return Excel::download(new MonthlyJobReportExport($this->getReport()), 'laporan-bulanan-' . $this->month . '.xlsx');
                }),
        ];
    }
}
