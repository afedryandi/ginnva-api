<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\InstallFailureRequest;
use App\Models\Spk;
use App\Models\User;
use App\Services\InstallFailureService;
use App\Support\SensitiveFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Gagal pasang PPF/WF di aplikasi staf (Fase 2c rombakan alur, 2026-11-28): installer mengajukan, leader installer memverifikasi, store manager
 * menyetujui, direksi diberi tahu. Pengajuan tanpa meter; meter dicatat saat pengambilan lewat Catat Pemakaian roll yang ditautkan.
 */
class InstallFailureController extends Controller
{
    public function __construct(private readonly InstallFailureService $service)
    {
    }

    /** $allowWarehouse: petugas gudang (menu PPF/WF atau Barang) hanya boleh melihat daftar pengambilan bahan, apa pun perannya. */
    private function denies(Request $request, bool $allowWarehouse = false): ?\Illuminate\Http\JsonResponse
    {
        $user = $request->user('api');

        if (! $user || $user->hasRole('partner') || ! ($user->isFullAccess() || $user->hasAnyRole(['installer', 'installer_leader', 'store_manager']) || ($allowWarehouse && $user->isWarehouseStaff()))) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke gagal pasang.'], 403);
        }

        return null;
    }

    /** Bentuk satu pengajuan untuk aplikasi, termasuk tombol yang boleh dipakai akun ini. */
    private function present(InstallFailureRequest $r, User $viewer): array
    {
        $r->loadMissing(['booking:id,booking_number,customer_name', 'responsible:id,name', 'requester:id,name']);

        return [
            'id' => $r->id,
            'booking_id' => $r->booking_id,
            'booking_number' => $r->booking?->booking_number,
            'customer_name' => $r->booking?->customer_name,
            'spk_id' => $r->spk_id,
            'part' => $r->part,
            'product_type' => $r->product_type,
            'cause' => $r->cause,
            'cause_label' => InstallFailureRequest::CAUSES[$r->cause] ?? $r->cause,
            'cause_note' => $r->cause_note,
            'photo_url' => SensitiveFiles::url($r->photo),
            'responsible' => $r->responsible ? ['id' => $r->responsible->id, 'name' => $r->responsible->name] : null,
            'requested_by' => $r->requester?->name,
            'status' => $r->status,
            'reject_reason' => $r->reject_reason,
            'created_at' => $r->created_at?->toIso8601String(),
            'can_verify' => $r->status === InstallFailureRequest::STATUS_DIAJUKAN && $this->service->canVerify($viewer, $r),
            'can_approve' => $r->status === InstallFailureRequest::STATUS_DIVERIFIKASI && $this->service->canApprove($viewer, $r),
            'can_cancel' => $r->status === InstallFailureRequest::STATUS_DIAJUKAN && (int) $r->requested_by === (int) $viewer->id,
            'can_withdraw' => $r->status === InstallFailureRequest::STATUS_DISETUJUI,
        ];
    }

    private function scoped(Request $request)
    {
        $user = $request->user('api');
        $query = InstallFailureRequest::query()->with(['booking:id,booking_number,customer_name', 'responsible:id,name', 'requester:id,name']);

        if (! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);

            // Installer biasa hanya melihat pengajuan miliknya (diajukan atau ditanggungnya).
            if ($user->hasRole('installer') && ! $user->hasAnyRole(['installer_leader', 'store_manager'])) {
                $query->where(fn ($q) => $q->where('requested_by', $user->id)->orWhere('responsible_user_id', $user->id));
            }
        }

        return $query;
    }

    /**
     * GET /api/staff/failures?scope=inbox|mine|all&booking_id=&status=
     * inbox = yang menunggu tindakan akun ini (verifikasi untuk leader, persetujuan untuk store manager).
     * pickup = yang sudah disetujui dan menunggu bahan, untuk petugas gudang (menu PPF/WF atau Barang).
     */
    public function index(Request $request)
    {
        if ($denied = $this->denies($request, $request->query('scope') === 'pickup')) {
            return $denied;
        }

        $user = $request->user('api');
        $query = $this->scoped($request)->orderByDesc('id');

        // pickup = pengajuan Disetujui yang menunggu bahan, untuk petugas gudang yang mencatat pemakaian roll (bukan hanya penanggung jawabnya).
        if ($request->query('scope') === 'pickup') {
            if (! $user->isWarehouseStaff()) {
                return response()->json(['success' => true, 'data' => []]);
            }

            $query = InstallFailureRequest::query()
                ->with(['booking:id,booking_number,customer_name', 'responsible:id,name', 'requester:id,name'])
                ->where('status', InstallFailureRequest::STATUS_DISETUJUI)
                ->when(! $user->isFullAccess(), fn ($q) => $q->where('store_id', $user->store_id))
                ->orderByDesc('id');
        }

        if ($request->filled('booking_id')) {
            $query->where('booking_id', (int) $request->booking_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        match ($request->query('scope')) {
            'mine' => $query->where(fn ($q) => $q->where('requested_by', $user->id)->orWhere('responsible_user_id', $user->id)),
            'inbox' => $query->where(function ($q) use ($user) {
                // Tanpa kewenangan memutuskan, tidak ada yang menunggu tindakan akun ini (kondisi mustahil, bukan "semua").
                $q->whereRaw('1 = 0');

                if ($user->hasRole('installer_leader')) {
                    $q->orWhere('status', InstallFailureRequest::STATUS_DIAJUKAN);
                }
                if ($user->hasRole('store_manager') || $user->isFullAccess()) {
                    $q->orWhere('status', InstallFailureRequest::STATUS_DIVERIFIKASI);
                }
            }),
            default => null,
        };

        return response()->json(['success' => true, 'data' => $query->limit(100)->get()->map(fn ($r) => $this->present($r, $user))->values()]);
    }

    /** GET /api/staff/spks/{id}/failure-options : bagian yang boleh diajukan, penyebab, dan calon penanggung jawab. */
    public function options(Request $request, int $id)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $user = $request->user('api');
        $spk = Spk::withoutGlobalScopes()->with('booking')->find($id);

        if (! $spk || ! $this->service->canSubmitFor($user, $spk) || ! $spk->booking) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $canChooseResponsible = $user->isFullAccess() || $user->hasAnyRole(['store_manager', 'installer_leader']);

        return response()->json(['success' => true, 'data' => [
            'parts' => $this->service->partsFor($spk->booking)->map(fn ($p) => ['part' => $p->part, 'product_type' => $p->product_type])->values(),
            'causes' => collect(InstallFailureRequest::CAUSES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'can_choose_responsible' => $canChooseResponsible,
            'installers' => $canChooseResponsible
                ? User::where('is_active', true)->where('store_id', $spk->store_id)->role(['installer', 'installer_leader'])->orderBy('name')->get(['id', 'name'])
                : [],
        ]]);
    }

    /** POST /api/staff/spks/{id}/failures (multipart: photo, part, cause, cause_note, responsible_user_id) */
    public function store(Request $request, int $id)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'part' => 'required|string|max:120',
            'cause' => 'required|string|max:30',
            'cause_note' => 'nullable|string|max:1000',
            'responsible_user_id' => 'nullable|integer',
            'photo' => ['required', 'image', 'max:5120'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        $user = $request->user('api');
        $spk = Spk::withoutGlobalScopes()->find($id);

        if (! $spk) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        try {
            $r = $this->service->submit($user, $spk, $validator->validated(), $request->file('photo'));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Pengajuan gagal pasang terkirim.', 'data' => $this->present($r, $user)], 201);
    }

    public function show(Request $request, int $id)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $r = $this->scoped($request)->whereKey($id)->first();

        return $r
            ? response()->json(['success' => true, 'data' => $this->present($r, $request->user('api'))])
            : response()->json(['success' => false, 'message' => 'Pengajuan tidak ditemukan.'], 404);
    }

    private function act(Request $request, int $id, callable $action, string $message)
    {
        if ($denied = $this->denies($request)) {
            return $denied;
        }

        $r = $this->scoped($request)->whereKey($id)->first();

        if (! $r) {
            return response()->json(['success' => false, 'message' => 'Pengajuan tidak ditemukan.'], 404);
        }

        try {
            $updated = $action($r, $request->user('api'));
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $this->present($updated->fresh(), $request->user('api'))]);
    }

    public function verify(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($r, $u) => $this->service->verify($r, $u), 'Pengajuan diverifikasi. Menunggu persetujuan store manager.');
    }

    public function approve(Request $request, int $id)
    {
        $responsible = $request->filled('responsible_user_id') ? (int) $request->input('responsible_user_id') : null;

        return $this->act($request, $id, fn ($r, $u) => $this->service->approve($r, $u, $responsible), 'Pengajuan disetujui. Direksi diberi tahu.');
    }

    public function reject(Request $request, int $id)
    {
        $reason = (string) $request->input('reason', '');

        return $this->act($request, $id, fn ($r, $u) => $this->service->reject($r, $u, $reason), 'Pengajuan ditolak.');
    }

    public function cancel(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($r, $u) => $this->service->cancel($r, $u), 'Pengajuan dibatalkan.');
    }
}
