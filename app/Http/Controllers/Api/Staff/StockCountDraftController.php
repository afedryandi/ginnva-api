<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\StockCountDraft;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Draf hitung stok di server: staf menyimpan hitungan yang belum selesai lalu melanjutkannya nanti, bahkan dari HP lain. Draf hanya milik
 * akun pembuatnya (tidak ada akses lintas akun), satu per jenis hitungan, dan tidak mengubah stok.
 */
class StockCountDraftController extends Controller
{
    private const MAX_ROWS = 500;

    private function allowed(User $user, string $kind): bool
    {
        return match ($kind) {
            'materials' => $user->hasMaterialAccess(),
            'consumables' => $user->hasConsumableAccess(),
            'rolls' => $user->hasPpfWfAccess(),
            default => false,
        };
    }

    private function kind(Request $request): ?string
    {
        $kind = (string) $request->input('kind', $request->query('kind'));

        return in_array($kind, StockCountDraft::KINDS, true) ? $kind : null;
    }

    private function deny(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'Jenis hitungan tidak valid atau akun ini tidak punya aksesnya.'], 403);
    }

    public function show(Request $request)
    {
        $user = $request->user('api');
        $kind = $this->kind($request);

        if (! $kind || ! $this->allowed($user, $kind)) {
            return $this->deny();
        }

        $draft = StockCountDraft::where('user_id', $user->id)->where('kind', $kind)->first();

        return response()->json([
            'success' => true,
            'data' => $draft ? [
                'kind' => $draft->kind,
                'store_id' => $draft->store_id,
                'rows' => $draft->rows,
                'saved_at' => $draft->updated_at?->toIso8601String(),
            ] : null,
        ]);
    }

    public function save(Request $request)
    {
        $user = $request->user('api');
        $kind = $this->kind($request);

        if (! $kind || ! $this->allowed($user, $kind)) {
            return $this->deny();
        }

        $validator = Validator::make($request->all(), [
            'store_id' => ['nullable', 'integer'],
            'rows' => ['required', 'array', 'min:1', 'max:' . self::MAX_ROWS],
            'rows.*.id' => ['required', 'integer'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.unit' => ['nullable', 'string', 'max:30'],
            'rows.*.counted' => ['nullable', 'string', 'max:30'],
            'rows.*.note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $rows = collect($request->input('rows'))->map(fn ($r) => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'unit' => (string) ($r['unit'] ?? ''),
            'counted' => (string) ($r['counted'] ?? ''),
            'note' => (string) ($r['note'] ?? ''),
        ])->values()->all();

        $draft = StockCountDraft::updateOrCreate(
            ['user_id' => $user->id, 'kind' => $kind],
            ['store_id' => $request->input('store_id'), 'rows' => $rows],
        );
        // updateOrCreate tidak menyentuh updated_at bila isinya sama; sentuh agar "disimpan pada" selalu waktu terbaru.
        $draft->touch();

        return response()->json([
            'success' => true,
            'message' => 'Draf hitung disimpan.',
            'data' => ['saved_at' => $draft->updated_at?->toIso8601String()],
        ]);
    }

    public function destroy(Request $request)
    {
        $user = $request->user('api');
        $kind = $this->kind($request);

        if (! $kind || ! $this->allowed($user, $kind)) {
            return $this->deny();
        }

        StockCountDraft::where('user_id', $user->id)->where('kind', $kind)->delete();

        return response()->json(['success' => true]);
    }
}
