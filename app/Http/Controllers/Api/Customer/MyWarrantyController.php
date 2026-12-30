<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Store;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MyWarrantyController extends Controller
{
    /**
     * GET /api/customer/warranties
     * Daftar warranty milik customer yang login (我的质保).
     */
    public function index(Request $request)
    {
        // withCount('activeMaintenanceVisits') (bug N+1 diperbaiki
        // 2026-09-26, audit ulang Garansi; disesuaikan lagi begitu gap
        // "koreksi kunjungan salah catat" ditambahkan supaya kunjungan
        // yang dibatalkan staff tidak ikut terhitung sebagai kuota
        // terpakai) -- SEBELUMNYA transformSummary() akses
        // maintenance_used/maintenance_remaining tanpa ini, jadi
        // Warranty::getMaintenanceUsedAttribute() jatuh ke fallback query
        // count() TERPISAH per baris (1 query tambahan per warranty
        // ber-kuota). show() di bawah sudah benar eager-load relasinya.
        $warranties = $request->user('customer')
            ->warranties()
            ->withCount('activeMaintenanceVisits')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $warranties->map(fn (Warranty $w) => $this->transformSummary($w)),
        ]);
    }

    /**
     * GET /api/customer/warranties/{id}
     * Detail warranty milik customer yang login.
     */
    public function show(Request $request, int $id)
    {
        // Eager-load 'store' (untuk CTA hubungi toko) & 'claims' (riwayat
        // klaim after-sales) — SEBELUMNYA respons ini cuma model mentah,
        // customer tidak pernah bisa lihat riwayat klaimnya sendiri
        // walau datanya sudah ada (staff isi lewat Filament), dan tidak
        // ada cara untuk tahu kontak toko buat mengajukan klaim baru.
        // Lihat audit modul Garansi 2026-08-27.
        $warranty = $request->user('customer')
            ->warranties()
            ->with([
                'store:id,name,phone',
                'claims' => fn ($q) => $q->orderByDesc('created_at'),
                'maintenanceVisits',
                // Bagian C, "Klaim Garansi & Maintenance PPF" (2026-10-01).
                'activeMaintenanceSchedule',
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->transformDetail($warranty),
        ]);
    }

    /**
     * POST /api/customer/warranties/{id}/claims
     * Bagian B rancangan "Klaim Garansi & Maintenance PPF" (2026-10-01) --
     * SEBELUMNYA tidak ada jalur in-app sama sekali untuk mengajukan klaim
     * (cuma CTA WhatsApp manual, lihat warranty-detail.tsx). Submit klaim
     * di sini LANGSUNG membuat WarrantyClaim + Booking (status 'pending')
     * terhubung lewat warranty_claim_id -- booking ini otomatis ikut
     * dihitung sistem kapasitas yang sudah ada (Booking::fullDatesInRange()),
     * baru benar-benar memakan slot setelah staff confirm, sama persis pola
     * booking biasa (BookingController::store()).
     */
    public function storeClaim(Request $request, int $id)
    {
        $warranty = $request->user('customer')->warranties()->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'category'       => 'required|string|in:worry_free_wrap,product_warranty,other',
            'description'    => 'nullable|string|max:2000',
            'preferred_date' => 'required|date|after_or_equal:today',
            'preferred_time' => 'nullable|string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        if (! $warranty->store_id) {
            return response()->json([
                'success' => false,
                'message' => 'Garansi ini tidak terhubung ke toko mana pun, klaim tidak bisa diajukan lewat app. Hubungi tim kami langsung.',
            ], 422);
        }

        // Bug diperbaiki 2026-10-01 (audit Bagian B) -- SEBELUMNYA status
        // 'active' cuma dicek di mobile (CTA di warranty-detail.tsx), tidak
        // ditegakkan di server. Hit langsung ke endpoint ini bisa mengajukan
        // klaim untuk garansi yang sudah expired/ditolak review/dicabut.
        if ($warranty->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Garansi ini belum/tidak lagi aktif, klaim tidak bisa diajukan.',
            ], 422);
        }

        // Sama pola validasi dengan BookingController::store() -- tegakkan
        // lagi di server, UI mobile cuma nonaktifkan tanggal tutup/blokir
        // secara visual.
        $store = Store::find($warranty->store_id);

        if ($store?->isClosedOn(Carbon::parse($request->preferred_date))) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal yang dipilih sedang tidak tersedia untuk toko ini. Pilih tanggal lain.',
                'errors'  => ['preferred_date' => ['Toko tutup/tanggal diblokir pada hari ini.']],
            ], 422);
        }

        $booking = DB::transaction(function () use ($warranty, $request, $store) {
            $claim = WarrantyClaim::create([
                'warranty_id' => $warranty->id,
                'category'    => $request->category,
                'description' => $request->description,
                'status'      => 'pending',
            ]);

            return Booking::create([
                'customer_id'       => $request->user('customer')->id,
                'store_id'          => $store->id,
                'service_type'      => 'Klaim Garansi',
                'preferred_date'    => $request->preferred_date,
                'preferred_time'    => $request->preferred_time,
                'notes'             => $request->description,
                'warranty_claim_id' => $claim->id,
                'source'            => 'app',
                'status'            => 'pending',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Klaim garansi diajukan. Toko akan menghubungi untuk konfirmasi jadwal.',
            'data'    => [
                'claim_number' => $booking->warrantyClaim->claim_number,
                'booking'      => $booking,
            ],
        ], 201);
    }

    /**
     * Whitelist field yang dikirim ke customer sendiri — SEBELUMNYA model
     * mentah (Warranty::create()-style array) dikembalikan apa adanya.
     * Risikonya rendah (sudah scoped ke akun sendiri via
     * $customer->warranties()), tapi kalau ada field sensitif baru
     * ditambahkan ke $fillable nanti, field itu otomatis ikut ter-expose
     * tanpa sengaja. Whitelist eksplisit sama seperti
     * WarrantyController::check(). Lihat audit modul Garansi 2026-08-27.
     */
    private function transformSummary(Warranty $w): array
    {
        return [
            'id'                => $w->id,
            'warranty_code'     => $w->warranty_code,
            'customer_name'     => $w->customer_name,
            'car_type'          => $w->car_type,
            'car_plate'         => $w->car_plate,
            'product_series'    => $w->product_series,
            'product_category'  => $w->product_category,
            'dealer_name'       => $w->dealer_name,
            // ->format('Y-m-d') WAJIB, bukan pass Carbon instance mentah
            // -- default JSON serialization Carbon konversi lewat UTC
            // berdasarkan APP_TIMEZONE server, menggeser tanggal MURNI
            // (bukan datetime) ini mundur 1 hari kalau timezone server
            // bukan UTC. Dikonfirmasi lewat testing manual: Filament
            // tampil benar (render server-side, tidak lewat JSON), mobile
            // app (baca dari sini) tampil mundur 1 hari. Sama pola dengan
            // fix di WarrantyController::check(). Ditemukan & diperbaiki
            // 2026-08-31.
            'installation_date' => optional($w->installation_date)->format('Y-m-d'),
            'expiry_date'       => optional($w->expiry_date)->format('Y-m-d'),
            'status'            => $w->status,
            'remaining_days'    => $w->remaining_days,
            'review_status'     => $w->review_status,
            // Fitur "Kuota Maintenance" (2026-09-25) -- null kalau garansi
            // ini memang tidak ditawarkan maintenance (lihat
            // Warranty::getMaintenanceRemainingAttribute()).
            'maintenance_quota'     => $w->maintenance_quota,
            'maintenance_used'      => $w->maintenance_quota !== null ? $w->maintenance_used : null,
            'maintenance_remaining' => $w->maintenance_remaining,
        ];
    }

    private function transformDetail(Warranty $w): array
    {
        return array_merge($this->transformSummary($w), [
            'rejection_reason'              => $w->rejection_reason,
            'installation_position'         => $w->installation_position,
            'installation_position_detail'  => $w->installation_position_detail,
            'roll_number'                   => $w->roll_number,
            'roll_number_2'                 => $w->roll_number_2,
            'roll_number_front'             => $w->roll_number_front,
            'roll_number_side_rear'         => $w->roll_number_side_rear,
            'roll_number_sunroof'           => $w->roll_number_sunroof,
            'film_model_front'              => $w->film_model_front,
            'film_model_side_rear'          => $w->film_model_side_rear,
            'film_model_sunroof'            => $w->film_model_sunroof,
            'store'                         => $w->store ? [
                // 'id' ditambah 2026-10-01 (Bagian B, "Klaim Garansi &
                // Maintenance PPF") -- warranty-claim.tsx butuh ini untuk
                // fetch jam operasional/tanggal diblokir toko.
                'id'    => $w->store->id,
                'name'  => $w->store->name,
                'phone' => $w->store->phone,
            ] : null,
            'claims'                        => $w->claims->map(fn ($c) => [
                'claim_number'      => $c->claim_number,
                'category'          => $c->category,
                'description'       => $c->description,
                'status'            => $c->status,
                'rejection_reason'  => $c->rejection_reason,
                'created_at'        => $c->created_at,
            ]),
            // Fitur "Kuota Maintenance" (2026-09-25) -- kunjungan yang
            // dibatalkan staff (koreksi salah catat, 2026-09-26) SENGAJA
            // difilter dari sini, customer tidak perlu tahu detail koreksi
            // internal staff, cukup lihat kuota tersisanya sudah benar.
            'maintenance_visits'            => $w->maintenanceVisits
                ->whereNull('cancelled_at')
                ->map(fn ($v) => [
                    'visited_at' => optional($v->visited_at)->format('Y-m-d'),
                    'note'       => $v->note,
                ])
                ->values(),
            // Bagian C, "Klaim Garansi & Maintenance PPF" (2026-10-01) --
            // occurrence jadwal yang SEDANG aktif (null kalau belum pernah
            // diaktifkan staff, atau kuota sudah habis tanpa occurrence
            // tersisa). 'Tolak' cuma relevan kalau statusnya sudah
            // confirmation_sent (push sudah terkirim) -- 'pending' murni
            // menunggu tanggal masuk window reminder, belum perlu aksi apa pun.
            'maintenance_schedule'          => $w->activeMaintenanceSchedule ? [
                'id'             => $w->activeMaintenanceSchedule->id,
                'sequence'       => $w->activeMaintenanceSchedule->sequence,
                'scheduled_date' => $w->activeMaintenanceSchedule->scheduled_date->format('Y-m-d'),
                'status'         => $w->activeMaintenanceSchedule->status,
                // Masa toleransi 30 hari; lewat dari ini customer wajib memilih tanggal baru (2026-10-09).
                'valid_until'    => $w->activeMaintenanceSchedule->validUntil()->format('Y-m-d'),
                'expired'        => $w->activeMaintenanceSchedule->validUntil()->lt(today()),
                'store_id'       => $w->store_id,
            ] : null,
            // Gap ditutup 2026-10-01 (audit Maintenance PPF, sisi mobile) --
            // dipakai mobile untuk membedakan "siklus otomatis memang belum
            // pernah diaktifkan staff" (null) vs "sudah diaktifkan tapi
            // sekarang sudah selesai/berhenti, tidak ada occurrence aktif
            // tersisa" (terisi tapi maintenance_schedule null) -- tanpa ini
            // mobile tidak bisa tampilkan pesan yang tepat untuk kasus
            // kedua, cuma diam-diam hilang tanpa penjelasan.
            'maintenance_interval_months'   => $w->maintenance_interval_months,
        ]);
    }
}
