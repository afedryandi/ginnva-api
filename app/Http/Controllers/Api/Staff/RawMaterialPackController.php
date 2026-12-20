<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\RawMaterialPack;
use App\Models\RawMaterialPackEvent;
use App\Services\RawMaterialPackService;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Kemasan bernomor Bahan Pakai Bersama (label QR): lihat hasil scan, ambil, kembalikan, tandai habis, dan daftar kemasan dibuka per bahan.
 * Hanya akun yang punya akses menu Bahan Baku, dan dibatasi ke toko akunnya (akses penuh semua toko).
 */
class RawMaterialPackController extends Controller
{
    public function __construct(private RawMaterialPackService $service)
    {
    }

    /** GET /api/staff/stock-packs/{code} */
    public function show(Request $request, string $code)
    {
        $pack = $this->resolve($request, $code);

        return $pack instanceof \Illuminate\Http\JsonResponse ? $pack : $this->ok($pack);
    }

    /** GET /api/staff/stock-packs?raw_material_id=&status=dibuka : daftar kemasan yang ada di gudang (belum habis). */
    public function index(Request $request)
    {
        $user = $request->user('api');

        if (! $user->hasMaterialAccess()) {
            return $this->denied();
        }

        $packs = RawMaterialPack::query()->with('material:id,name,unit')
            ->where('status', '!=', RawMaterialPack::STATUS_HABIS)
            ->when($request->filled('raw_material_id'), fn ($q) => $q->where('raw_material_id', (int) $request->query('raw_material_id')))
            ->when($request->filled('status') && array_key_exists($request->query('status'), RawMaterialPack::STATUS_LABELS), fn ($q) => $q->where('status', $request->query('status')))
            ->when(! $user->isFullAccess(), fn ($q) => $q->where(fn ($w) => $w->whereNull('store_id')->orWhere('store_id', $user->store_id)))
            // Yang sudah dibuka duluan (dipakai dulu), lalu yang lebih lama diterima.
            ->orderByRaw("FIELD(status, 'dibuka', 'diambil', 'baru')")->orderBy('received_date')->orderBy('id')
            ->limit(100)->get();

        return response()->json(['success' => true, 'data' => $packs->map(fn (RawMaterialPack $p) => $this->shape($p, false))->values()]);
    }

    public function take(Request $request, string $code)
    {
        return $this->act($request, $code, fn ($pack, $uid, $note) => $this->service->take($pack, $uid, $note), 'Kemasan dicatat diambil.');
    }

    public function returnPack(Request $request, string $code)
    {
        return $this->act($request, $code, fn ($pack, $uid, $note) => $this->service->returnToWarehouse($pack, $uid, $note), 'Kemasan dikembalikan ke gudang. Pakai kemasan ini lebih dulu.');
    }

    public function finish(Request $request, string $code)
    {
        return $this->act($request, $code, fn ($pack, $uid, $note) => $this->service->finish($pack, $uid, $note), 'Kemasan ditandai habis.');
    }

    private function act(Request $request, string $code, callable $step, string $success)
    {
        $pack = $this->resolve($request, $code);

        if ($pack instanceof \Illuminate\Http\JsonResponse) {
            return $pack;
        }

        $user = $request->user('api');

        // Tindakan mengubah catatan kemasan: akun yang boleh mengubah bahan baku (sama dengan Catat Stok).
        if (! $user->hasModuleAction(\App\Filament\Resources\RawMaterialResource::class, 'update', false) && ! $user->isFullAccess()) {
            return $this->denied('Akun ini tidak boleh mengubah data stok bahan baku.');
        }

        try {
            $updated = $step($pack, $user->id, $request->filled('note') ? (string) $request->input('note') : null);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->ok($updated, $success);
    }

    /** @return RawMaterialPack|\Illuminate\Http\JsonResponse */
    private function resolve(Request $request, string $code)
    {
        $user = $request->user('api');

        if (! $user->hasMaterialAccess()) {
            return $this->denied();
        }

        $pack = $this->service->find($code);

        if (! $pack) {
            return response()->json(['success' => false, 'message' => 'Kemasan tidak ditemukan. Pastikan label berasal dari Kemasan Bahan Pakai Bersama.'], 404);
        }

        if (! $user->isFullAccess() && $pack->store_id !== null && (int) $pack->store_id !== (int) $user->store_id) {
            return response()->json(['success' => false, 'message' => 'Kemasan ini milik toko lain.'], 403);
        }

        return $pack;
    }

    private function denied(string $message = 'Akun ini tidak punya akses ke menu Bahan Baku.')
    {
        return response()->json(['success' => false, 'message' => $message], 403);
    }

    private function ok(RawMaterialPack $pack, ?string $message = null)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $this->shape($pack, true)]);
    }

    private function shape(RawMaterialPack $pack, bool $withEvents): array
    {
        $data = [
            'code' => $pack->code,
            'status' => $pack->status,
            'status_label' => $pack->statusLabel(),
            'raw_material' => ['id' => $pack->raw_material_id, 'name' => $pack->material?->name, 'unit' => $pack->material?->unit],
            'received_date' => $pack->received_date?->toDateString(),
            'opened_at' => $pack->opened_at?->toIso8601String(),
            'taken_at' => $pack->taken_at?->toIso8601String(),
            'finished_at' => $pack->finished_at?->toIso8601String(),
            'taken_by' => $pack->takenBy?->only(['id', 'name']),
            'can_take' => in_array($pack->status, [RawMaterialPack::STATUS_BARU, RawMaterialPack::STATUS_DIBUKA], true),
            'can_return' => $pack->status === RawMaterialPack::STATUS_DIAMBIL,
            'can_finish' => in_array($pack->status, [RawMaterialPack::STATUS_DIAMBIL, RawMaterialPack::STATUS_DIBUKA], true),
        ];

        if ($withEvents) {
            $data['events'] = $pack->events()->with('user:id,name')->limit(10)->get()->map(fn (RawMaterialPackEvent $e) => [
                'event' => $e->event,
                'label' => RawMaterialPackEvent::EVENT_LABELS[$e->event] ?? $e->event,
                'by' => $e->user?->name,
                'note' => $e->note,
                'at' => $e->created_at?->toIso8601String(),
            ])->all();
        }

        return $data;
    }
}
