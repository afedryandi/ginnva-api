<?php

namespace App\Support\Approvals\Sources;

use App\Models\InstallFailureRequest;
use App\Models\User;
use App\Services\InstallFailureService;
use App\Support\Approvals\ApprovalItem;
use App\Support\SensitiveFiles;
use Illuminate\Support\Collection;

/**
 * Pengajuan gagal pasang yang menunggu store manager (atau akses penuh); tanpa verifikasi leader sejak 2026-12-22. Dulu hanya bisa diputuskan di aplikasi
 * staf; store manager yang memakai iPhone hanya punya panel, jadi sekarang bisa dari Pusat Persetujuan juga. Tombol Buka menampilkan foto bukti.
 */
class InstallFailureSource extends BaseSource
{
    public function key(): string
    {
        return 'install_failure';
    }

    public function label(): string
    {
        return 'Gagal Pasang';
    }

    public function icon(): string
    {
        return 'heroicon-o-exclamation-triangle';
    }

    public function inline(): bool
    {
        return true;
    }

    public function items(User $user): Collection
    {
        $service = app(InstallFailureService::class);

        return InstallFailureRequest::query()
            ->with(['requester:id,name', 'responsible:id,name', 'booking:id,booking_number', 'spk:id,spk_number'])
            ->whereIn('status', [InstallFailureRequest::STATUS_DIAJUKAN, InstallFailureRequest::STATUS_DIVERIFIKASI])
            ->orderBy('created_at')
            ->get()
            ->filter(fn (InstallFailureRequest $r) => $service->canApprove($user, $r))
            ->map(fn (InstallFailureRequest $r) => new ApprovalItem(
                source: $this->key(),
                id: $r->id,
                typeLabel: $this->label(),
                icon: $this->icon(),
                who: $r->requester?->name ?? '—',
                summary: collect([
                    $r->part,
                    InstallFailureRequest::CAUSES[$r->cause] ?? $r->cause,
                    $r->cause_note,
                    $r->spk?->spk_number ? "SPK {$r->spk->spk_number}" : ($r->booking?->booking_number),
                    $r->responsible ? "penanggung jawab {$r->responsible->name}" : null,
                ])->filter()->implode(' · '),
                store: \App\Models\Store::withoutGlobalScopes()->whereKey($r->store_id)->value('name'),
                submittedAt: $r->created_at,
                url: $r->photo ? SensitiveFiles::url($r->photo) : null,
                inline: true,
            ))
            ->values();
    }

    public function approve(int $id, User $by, array $data = []): string
    {
        $request = InstallFailureRequest::findOrFail($id);
        app(InstallFailureService::class)->approve($request, $by);

        return 'Pengajuan gagal pasang disetujui. Direksi diberi tahu.';
    }

    public function reject(int $id, User $by, string $note): string
    {
        $request = InstallFailureRequest::findOrFail($id);
        app(InstallFailureService::class)->reject($request, $by, $note);

        return 'Pengajuan gagal pasang ditolak.';
    }
}
