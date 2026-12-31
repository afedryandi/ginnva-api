<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\MaterialMemo;
use App\Models\MaterialMemoItem;
use App\Models\User;
use App\Services\MaterialMemoRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Alur persetujuan memo barang di mobile (2026-11-17): minta tambahan/ajukan ulang, setujui, tolak, catat penyerahan oleh gudang, selesai
 * diserahkan, isi meter gulungan, dan kotak masuk. Aturan siapa boleh apa ada di MaterialMemoRequestService; di sini hanya bentuk respons.
 * Penyetuju (store manager) dan gudang belum tentu punya menu Memo, jadi endpoint ini tidak mensyaratkannya.
 */
class MaterialMemoRequestController extends Controller
{
    public function __construct(private readonly MaterialMemoRequestService $service)
    {
    }

    private function shape(MaterialMemo $memo, User $user): array
    {
        $memo->load(['creator:id,name', 'store:id,name', 'takenBy:id,name', 'requestLines', 'items', 'booking:id,booking_number,customer_name']);

        return $memo->toArray() + [
            'request_status_label' => MaterialMemo::REQUEST_STATUS_LABELS[$memo->request_status] ?? null,
            'is_locked' => $memo->isLocked(),
            'can_approve' => $memo->request_status === MaterialMemo::REQ_PENDING && $this->service->canApprove($user, $memo),
            'can_hand_over' => $memo->request_status === MaterialMemo::REQ_APPROVED && $this->service->canHandOver($user, $memo),
            // Memo alur admin: gudang cukup menekan Serahkan (isi tidak bisa diubah); kalau tidak sesuai, dikembalikan ke admin dengan alasan.
            'uses_request_lines' => $memo->requestLines->isNotEmpty(),
            // Kode kemasan bernomor bahan pakai bersama: yang akan diserahkan (menunggu Serahkan) atau yang dibawa memo ini (sudah diserahkan).
            'shared_packs' => $this->sharedPacks($memo),
            'can_serahkan' => $memo->request_status === MaterialMemo::REQ_APPROVED && $memo->requestLines->isNotEmpty() && $this->service->canHandOver($user, $memo),
            // Pengembalian bahan tetap boleh dicatat setelah memo terkunci (Sudah diserahkan), selama booking-nya belum Selesai.
            'can_record_return' => $memo->request_status !== MaterialMemo::REQ_REJECTED
                && ! $memo->isBookingLocked() && ($user->isFullAccess() || $this->service->hasAnyStockAccess($user)),
            'can_request_more' => in_array($memo->request_status, [MaterialMemo::REQ_REJECTED, MaterialMemo::REQ_FULFILLED], true)
                && ((int) $memo->created_by === (int) $user->id || $user->isFullAccess()),
        ];
    }

    /** @return list<array{item_id: int, name: string, suggested: bool, codes: list<string>}> */
    private function sharedPacks(MaterialMemo $memo): array
    {
        $packService = app(\App\Services\RawMaterialPackService::class);
        $rows = [];

        if ($memo->request_status === MaterialMemo::REQ_APPROVED) {
            foreach ($memo->requestLines->where('item_type', 'raw_material')->where('use_opened', false) as $line) {
                $material = \App\Models\RawMaterial::find($line->item_id);
                $codes = $material ? $packService->suggestForMemo($material, (float) $line->qty, $memo->store_id) : [];

                if ($codes !== []) {
                    $rows[] = ['item_id' => (int) $line->item_id, 'name' => $material->name, 'suggested' => true, 'codes' => $codes];
                }
            }

            return $rows;
        }

        $packs = \App\Models\RawMaterialPack::with('material:id,name')->where('material_memo_id', $memo->id)->orderBy('id')->get()->groupBy('raw_material_id');

        foreach ($packs as $materialId => $group) {
            $rows[] = ['item_id' => (int) $materialId, 'name' => (string) $group->first()->material?->name, 'suggested' => false, 'codes' => $group->pluck('code')->all()];
        }

        return $rows;
    }

    private function fail(InvalidArgumentException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    }

    private function find(int $id): MaterialMemo|JsonResponse
    {
        $memo = MaterialMemo::withoutGlobalScopes()->find($id);

        return $memo && $memo->isRequestFlow() ? $memo : response()->json(['success' => false, 'message' => 'Memo pengajuan tidak ditemukan.'], 404);
    }

    private function ok(string $message, MaterialMemo $memo, Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $this->shape($memo->fresh(), $request->user('api'))]);
    }

    /** Memo yang menunggu keputusan akun ini: yang bisa disetujui, dan yang sedang/menunggu diserahkan. */
    public function inbox(Request $request)
    {
        $user = $request->user('api');

        $pending = MaterialMemo::withoutGlobalScopes()->with(['creator:id,name', 'store:id,name'])
            ->where('request_status', MaterialMemo::REQ_PENDING)->orderBy('submitted_at')->get()
            ->filter(fn (MaterialMemo $m) => $this->service->canApprove($user, $m))->values();

        $handover = MaterialMemo::withoutGlobalScopes()->with(['creator:id,name', 'store:id,name'])
            ->where('request_status', MaterialMemo::REQ_APPROVED)->orderBy('approved_at')->get()
            ->filter(fn (MaterialMemo $m) => $this->service->canHandOver($user, $m))->values();

        return response()->json([
            'success' => true,
            'data' => [
                'to_approve' => $pending->map(fn (MaterialMemo $m) => $this->shape($m, $user))->values(),
                'to_hand_over' => $handover->map(fn (MaterialMemo $m) => $this->shape($m, $user))->values(),
            ],
        ]);
    }

    public function showRequest(Request $request, int $id)
    {
        $memo = $this->find($id);
        $user = $request->user('api');

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $allowed = (int) $memo->created_by === (int) $user->id || $user->isFullAccess()
            || $this->service->canApprove($user, $memo) || $this->service->canHandOver($user, $memo)
            // Staf gudang (pemegang menu barang) selalu boleh melihat, termasuk saat putaran tambahan yang dicatat admin.
            || $this->service->hasAnyStockAccess($user);

        if (! $allowed) {
            return response()->json(['success' => false, 'message' => 'Anda tidak terkait dengan memo ini.'], 403);
        }

        return response()->json(['success' => true, 'data' => $this->shape($memo, $user)]);
    }

    /** POST /api/staff/memos/{id}/close: pembuat memo (gudang) menutup memo langsungnya setelah pengambilan pertama. */
    public function close(Request $request, int $id)
    {
        // Memo langsung (bukan pengajuan), jadi tidak lewat find() yang khusus memo pengajuan; hak menutup diperiksa di layanan (pembuatnya).
        $memo = MaterialMemo::withoutGlobalScopes()->find($id);

        if (! $memo) {
            return response()->json(['success' => false, 'message' => 'Memo tidak ditemukan.'], 404);
        }

        try {
            $memo = $this->service->closeDirect($memo, $request->user('api'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Memo ditutup. Pengambilan berikutnya perlu persetujuan store manager.', $memo, $request);
    }

    /** Ajukan ulang setelah ditolak, atau minta tambahan setelah selesai diserahkan. Body: {"note": "..."} (wajib untuk tambahan). */
    public function resubmit(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $validator = Validator::make($request->all(), [
            'note' => 'nullable|string|max:500',
            'lines' => 'nullable|array|max:50',
            'lines.*.item_type' => 'required|string|max:30',
            'lines.*.item_id' => 'required|integer',
            'lines.*.qty' => 'required|numeric|gt:0|max:1000000',
            'lines.*.note' => 'nullable|string|max:255',
            'lines.*.use_opened' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->resubmit($memo, $request->user('api'), $request->input('note'), $request->has('lines') ? (array) $request->input('lines') : null);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Pengajuan dikirim. Menunggu persetujuan store manager.', $memo, $request);
    }

    public function approve(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        try {
            $this->service->approve($memo, $request->user('api'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Memo disetujui. Gudang akan mencatat barang yang diambil.', $memo, $request);
    }

    public function reject(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $validator = Validator::make($request->all(), ['reason' => 'required|string|max:500']);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Isi alasan penolakan.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->reject($memo, $request->user('api'), (string) $request->reason);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Memo ditolak.', $memo, $request);
    }

    /** GET /api/staff/memos/pickup-staff?search=: installer dan leader installer aktif di toko admin untuk memilih pengambil barang (dicari lewat nama, maksimal 20 hasil). Hanya admin pengaju memo. */
    public function pickupStaff(Request $request)
    {
        $user = $request->user('api');

        if (! $user->canRequestMemo()) {
            return response()->json(['success' => false, 'message' => 'Hanya admin yang mengajukan memo.'], 403);
        }

        $search = trim((string) $request->query('search', ''));

        $staff = User::query()->where('is_active', true)->where('store_id', $user->store_id)->where('id', '!=', $user->id)
            ->role(['installer', 'installer_leader'])
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderBy('name')->limit(20)->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values();

        return response()->json(['success' => true, 'data' => $staff]);
    }

    /** POST /api/staff/memos/{id}/serahkan: gudang menyerahkan semua barang daftar admin; stok berkurang sekarang (semua atau tidak sama sekali). */
    public function serahkan(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        try {
            $this->service->handOverLines($memo, $request->user('api'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Barang diserahkan. Stok sudah dikurangi.', $memo, $request);
    }

    /** POST /api/staff/memos/{id}/return-to-requester: gudang mengembalikan memo ke admin karena isinya tidak sesuai. Body: {"reason": "..."}. */
    public function returnToRequester(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $validator = Validator::make($request->all(), ['reason' => 'required|string|max:500']);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Isi alasan pengembalian.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->returnToRequester($memo, $request->user('api'), (string) $request->reason);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Memo dikembalikan ke admin.', $memo, $request);
    }

    /** Gudang mencatat barang yang diserahkan. Bahan: qty wajib. Gulungan PPF/WF (inventory_item): tanpa meter. */
    public function addHandoverItem(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $validator = Validator::make($request->all(), [
            'item_type' => 'required|in:' . implode(',', \App\Support\HiddenInventoryTypes::allowed(['raw_material', 'consumable_item', 'inventory_item'])),
            'item_id' => 'required|integer',
            'qty' => 'nullable|numeric|min:0.01|max:1000000',
            'note' => 'nullable|string|max:500',
            'use_opened' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->addItem($memo, $request->user('api'), $request->item_type, (int) $request->item_id, $request->filled('qty') ? (float) $request->qty : null, $request->note, $request->boolean('use_opened'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Barang dicatat.', $memo, $request);
    }

    public function updateHandoverItem(Request $request, int $id, int $itemId)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $item = MaterialMemoItem::where('material_memo_id', $memo->id)->find($itemId);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Baris tidak ditemukan.'], 404);
        }

        $validator = Validator::make($request->all(), ['qty' => 'required|numeric|min:0.01|max:1000000']);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->updateItemQty($memo, $item, $request->user('api'), (float) $request->qty);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Jumlah diubah.', $memo, $request);
    }

    public function destroyHandoverItem(Request $request, int $id, int $itemId)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $item = MaterialMemoItem::where('material_memo_id', $memo->id)->find($itemId);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Baris tidak ditemukan.'], 404);
        }

        try {
            $this->service->removeItem($memo, $item, $request->user('api'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Barang dihapus dari catatan.', $memo, $request);
    }

    /** Gudang mencatat bahan sisa yang dikembalikan. Body: {"qty_returned": 1.5} */
    public function returnHandoverItem(Request $request, int $id, int $itemId)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $item = MaterialMemoItem::where('material_memo_id', $memo->id)->find($itemId);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Baris tidak ditemukan.'], 404);
        }

        $validator = Validator::make($request->all(), ['qty_returned' => ['required', 'numeric', 'min:0', 'max:1000000'], 'condition' => ['nullable', 'in:used,spent']]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Isi jumlah yang dikembalikan.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->recordReturn($memo, $item, $request->user('api'), $item->returnedFromInput((float) $request->qty_returned, $request->input('input_unit')), $request->input('condition'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Pengembalian dicatat.', $memo, $request);
    }

    public function complete(Request $request, int $id)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        try {
            $this->service->complete($memo, $request->user('api'));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Selesai diserahkan. Memo terkunci dan direksi diberi tahu.', $memo, $request);
    }

    /** Isi meter pemakaian gulungan yang diserahkan tanpa meter. Body: {"meters": 3.5} */
    public function setMeters(Request $request, int $id, int $itemId)
    {
        $memo = $this->find($id);

        if ($memo instanceof JsonResponse) {
            return $memo;
        }

        $item = MaterialMemoItem::where('material_memo_id', $memo->id)->find($itemId);

        if (! $item) {
            return response()->json(['success' => false, 'message' => 'Baris tidak ditemukan.'], 404);
        }

        $validator = Validator::make($request->all(), ['meters' => 'required|numeric|min:0.01|max:100000']);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Isi meter pemakaian.', 'errors' => $validator->errors()], 422);
        }

        try {
            $this->service->setMeters($memo, $item, $request->user('api'), (float) $request->meters);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e);
        }

        return $this->ok('Meter pemakaian dicatat.', $memo, $request);
    }
}
