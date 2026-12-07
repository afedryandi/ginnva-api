<?php

namespace App\Filament\Resources\WarrantyResource\Pages;

use App\Filament\Resources\WarrantyResource;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\EditRecord;

class EditWarranty extends EditRecord
{
    protected static string $resource = WarrantyResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->warranty_code ?: 'Garansi baru';
    }

    public function getSubheading(): ?string
    {
        $r = $this->getRecord();

        return collect([$r->display_customer_name, $r->car_plate, $r->store?->name])->reject(fn ($v) => blank($v) || in_array(trim((string) $v), ['-', '—'], true))->implode(' · ');
    }

    // Tombol simpan dan batal menempel di bawah layar saat form digulir.
    public static bool $formActionsAreSticky = true;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('approve')
                ->label('Approve')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn () => auth()->user()?->isFullAccess() && $this->record->review_status === 'pending_review')
                ->requiresConfirmation()
                ->action(function () {
                    WarrantyResource::performApprove($this->record);
                    $this->refreshFormData(['review_status', 'reviewed_at', 'rejection_reason']);
                }),

            Actions\Action::make('reject')
                ->label('Reject')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn () => auth()->user()?->isFullAccess() && $this->record->review_status === 'pending_review')
                ->form([
                    Forms\Components\Textarea::make('rejection_reason')
                        ->label('Alasan Reject')
                        ->required(),
                ])
                ->action(function (array $data) {
                    WarrantyResource::performReject($this->record, $data['rejection_reason']);
                    $this->refreshFormData(['review_status', 'reviewed_at', 'rejection_reason']);
                }),

            Actions\ActionGroup::make([
            WarrantyResource::configureRevokeAction(Actions\Action::make('revoke')->record($this->record))
                ->action(function (array $data) {
                    WarrantyResource::performRevoke($this->record, $data['revoke_reason']);
                    $this->refreshFormData(['status', 'revoke_reason', 'revoked_at']);
                }),

            WarrantyResource::configureTransferAction(Actions\Action::make('transfer_ownership')->record($this->record))
                ->action(function (array $data) {
                    WarrantyResource::performOwnershipTransfer($this->record, $data);
                    $this->refreshFormData(['customer_id', 'customer_name', 'phone_number']);
                }),

            // Fitur "Kuota Maintenance" (2026-09-25) -- lihat
            // WarrantyResource::performRecordMaintenanceVisit().
            Actions\Action::make('record_maintenance_visit')
                ->label('Catat Kunjungan Maintenance')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('success')
                ->visible(fn () => $this->record->review_status === 'approved'
                    && $this->record->status !== 'revoked'
                    && $this->record->maintenance_quota !== null
                    && $this->record->maintenance_remaining > 0)
                ->form([
                    Forms\Components\DatePicker::make('visited_at')
                        ->label('Tanggal Kunjungan')
                        ->required()
                        ->default(now())
                        ->maxDate(now())
                        ->minDate(fn () => $this->record->installation_date),

                    Forms\Components\Textarea::make('note')
                        ->label('Catatan (opsional)')
                        ->placeholder('Contoh: cek kondisi PPF area kap mesin'),
                ])
                ->requiresConfirmation()
                ->modalDescription(fn () => "Sisa kuota saat ini: {$this->record->maintenance_remaining}/{$this->record->maintenance_quota} kunjungan.")
                ->action(function (array $data) {
                    WarrantyResource::performRecordMaintenanceVisit($this->record, $data);
                    // refresh() (bug diperbaiki 2026-09-26, audit ulang
                    // Garansi) -- SEBELUMNYA cuma refreshFormData(), tidak
                    // me-reset relasi maintenanceVisits yang sudah
                    // ter-cache di properti Eloquent kalau Placeholder
                    // "Riwayat Kunjungan Maintenance" sudah pernah
                    // me-lazy-load-nya -- visible()/modalDescription()
                    // action ini tetap baca maintenance_remaining LAMA
                    // sampai staff reload manual halaman.
                    $this->record->refresh();
                    $this->refreshFormData(['maintenance_quota']);
                }),

            // Gap "koreksi kunjungan salah catat" diperbaiki 2026-09-26 --
            // lihat WarrantyResource::performCancelMaintenanceVisit().
            Actions\Action::make('cancel_maintenance_visit')
                ->label('Batalkan Kunjungan Maintenance')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn () => auth()->user()?->isFullAccess()
                    && $this->record->activeMaintenanceVisits()->exists())
                ->form(fn () => [
                    Forms\Components\Select::make('visit_id')
                        ->label('Kunjungan yang Dibatalkan')
                        ->options(fn () => $this->record->activeMaintenanceVisits()
                            ->orderByDesc('visited_at')
                            ->get()
                            ->mapWithKeys(fn (\App\Models\WarrantyMaintenanceVisit $v) => [
                                $v->id => $v->visited_at->format('d M Y') . ($v->note ? " — {$v->note}" : ''),
                            ])
                        )
                        ->required(),

                    Forms\Components\Textarea::make('cancel_reason')
                        ->label('Alasan Pembatalan')
                        ->placeholder('Contoh: salah pilih garansi / salah tanggal')
                        ->required(),
                ])
                ->requiresConfirmation()
                ->modalDescription('Kunjungan yang dibatalkan mengembalikan kuota pelanggan. Riwayatnya tetap tersimpan (ditandai batal), bukan dihapus.')
                ->action(function (array $data) {
                    WarrantyResource::performCancelMaintenanceVisit($this->record, $data);
                    $this->record->refresh();
                    $this->refreshFormData(['maintenance_quota']);
                }),

            WarrantyResource::configureExtendAction(Actions\Action::make('extend')->record($this->record))
                ->action(function (array $data) {
                    WarrantyResource::performExtend($this->record, (int) $data['years']);
                    $this->refreshFormData(['expiry_date', 'extension_years']);
                }),
            ])->label('Tindakan lain')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),

            Actions\DeleteAction::make()
                ->visible(fn () => auth()->user()?->isFullAccess() ?? false),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();

        if ($user && ! $user->isFullAccess()) {
            $data['store_id'] = $user->store_id;
        }

        return $data;
    }

    /** Lebar penuh supaya tata letak 2:1 (isi garansi di kiri, status review di kanan) muncul. */
    public function getMaxContentWidth(): \Filament\Support\Enums\MaxWidth|string|null
    {
        return \Filament\Support\Enums\MaxWidth::SevenExtraLarge;
    }
}
