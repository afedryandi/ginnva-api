<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingServiceType;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BookingController extends Controller
{
    /**
     * Customer tidak boleh menerima kolom internal: konfigurasi absensi/gaji
     * toko dan kolom akuntansi booking (2026-10-05). Daftar-hitam hanya di
     * jalur customer supaya API staff tidak berubah.
     */
    private function sanitize(Booking $booking): Booking
    {
        $booking->loadMissing('store');
        $booking->store?->makeHidden([
            'late_deduction_amount', 'late_tolerance_minutes', 'attendance_radius_meters',
            'install_capacity_per_day', 'detailing_slot_count', 'instalasi_qc_slot_count',
            'google_place_id',
        ]);

        // Lama dan tanggal selesai baru terlihat setelah SPK menetapkannya (keputusan 2026-12-01): angka awal hanya perkiraan internal pemblokir kalender.
        if (! $booking->isDurationKnownToCustomer()) {
            $booking->makeHidden(['duration_days', 'end_date', 'paused_dates']);
        }

        return $booking->makeHidden([
            'journal_entry_id', 'partner_id', 'amount_received', 'dpp_amount', 'ppn_amount',
        ]);
    }

    /**
     * GET /api/customer/bookings
     * Daftar booking milik customer yang login (我的预约).
     */
    public function index(Request $request)
    {
        $query = $request->user('customer')
            ->bookings()
            ->with(['store', 'pendingRescheduleRequest', 'latestDecidedRescheduleRequest', 'pendingCancellationRequest', 'latestDecidedCancellationRequest'])
            // Pesan staff yang belum dibaca customer (badge kartu booking).
            ->withCount(['messages as unread_count' => fn ($q) => $q->where('sender_type', 'admin')->whereNull('read_by_customer_at')])
            // Tombol "Lihat SPK" di kartu booking hanya muncul bila SPK-nya sudah dibuat (2026-11-27).
            ->withExists('spk as has_spk')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        // Segmen & paginasi (2026-10-06): ?segment=active (pending/confirmed) atau
        // history (selesai/batal) + ?page=. Tanpa parameter = daftar penuh
        // (kompatibel dengan versi app lama).
        if ($request->filled('segment')) {
            $request->segment === 'history'
                ? $query->whereIn('status', ['completed', 'cancelled'])
                : $query->whereIn('status', ['pending', 'confirmed']);
        }

        if ($request->filled('page') || $request->filled('segment')) {
            $page = $query->paginate(15);

            return response()->json([
                'success' => true,
                'data' => collect($page->items())->each(fn (Booking $b) => $this->sanitize($b))->values(),
                'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $query->get()->each(fn (Booking $b) => $this->sanitize($b)),
        ]);
    }

    /**
     * GET /api/customer/bookings/{id}/spk
     * Pelanggan boleh melihat SPK booking miliknya, hanya baca (keputusan pemilik 2026-11-27). Daftar putih kolom: yang tampil hanya
     * yang menjadi bukti kondisi dan pekerjaan di kendaraannya. Catatan internal SPK, nama installer, dan memo barang tidak ikut.
     */
    public function spk(Request $request, int $id)
    {
        $booking = $request->user('customer')->bookings()->where('id', $id)->first();

        if (! $booking) {
            abort(404);
        }

        $spk = $booking->spk()->with(['checklistItems', 'damageMarks', 'store:id,name'])->first();

        if (! $spk) {
            return response()->json(['success' => false, 'message' => 'SPK untuk booking ini belum dibuat.'], 404);
        }

        // Hanya butir yang dicentang: yang dikerjakan (pekerjaan, extra service) dan yang diterima toko (perlengkapan).
        $checked = fn (string $category) => $spk->checklistItems->where('category', $category)->where('is_checked', true)->pluck('label')->values();

        return response()->json([
            'success' => true,
            'data' => [
                'spk_number' => $spk->spk_number,
                'booking_number' => $booking->booking_number,
                'store_name' => $spk->store?->name,
                'checked_in_at' => $spk->checked_in_at?->toIso8601String(),
                'checked_out_at' => $spk->checked_out_at?->toIso8601String(),
                'vehicle' => [
                    'plate' => $spk->vehicle_plate,
                    // SPK lama menyimpan merek + model + varian di kolom merek; yang baru terpisah.
                    'brand' => $spk->vehicle_brand,
                    'model' => $spk->vehicle_model,
                    'variant' => $spk->vehicle_variant,
                    'year' => $spk->vehicle_year,
                    // "Jenis" = jenis bodi (sedan, SUV, MPV, jeep); "Tipe" tidak dipakai lagi.
                    'body_type' => \App\Models\Spk::VEHICLE_TYPE_LABELS[$spk->vehicle_type] ?? null,
                    'km' => $spk->vehicle_km,
                    'fuel' => \App\Models\Spk::FUEL_LEVEL_LABELS[$spk->fuel_level] ?? null,
                    'battery_note' => $spk->battery_note,
                ],
                'checklist' => [
                    'pekerjaan' => $checked('pekerjaan'),
                    'extra_service' => $checked('extra_service'),
                    'perlengkapan' => $checked('perlengkapan'),
                ],
                'damage_marks' => $spk->damageMarks->map(fn ($m) => [
                    'x_percent' => (float) $m->x_percent,
                    'y_percent' => (float) $m->y_percent,
                    'code' => $m->code,
                    'label' => \App\Models\Spk::DAMAGE_CODE_LABELS[$m->code] ?? $m->code,
                ])->values(),
                // Foto kondisi kendaraan saat diterima (empat sudut baku + foto kerusakan), hanya baca. Siapa yang memotret tidak dikirim.
                'intake_photos' => $this->intakePhotosFor($booking),
            ],
        ]);
    }

    /** @return array{angles: list<array<string, mixed>>, damages: list<array<string, mixed>>} */
    private function intakePhotosFor(\App\Models\Booking $booking): array
    {
        $photos = $booking->intakePhotos()->orderBy('id')->get();

        return [
            'angles' => collect(\App\Models\BookingIntakePhoto::ANGLES)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'photo_url' => $photos->firstWhere('angle', $key)?->url()])
                ->filter(fn (array $a) => $a['photo_url'] !== null)
                ->values()
                ->all(),
            'damages' => $photos->where('angle', \App\Models\BookingIntakePhoto::DAMAGE)
                ->map(fn ($p) => ['photo_url' => $p->url(), 'note' => $p->note])
                ->values()
                ->all(),
        ];
    }

    /**
     * POST /api/customer/bookings
     * Buat booking baru — wajib login (customer_id diambil dari token,
     * tidak dari input, supaya tidak bisa booking atas nama orang lain).
     */
    public function store(Request $request)
    {
        // Booking v2 (Fase 1 pengerjaan ulang booking, 2026-10-15): `services` (array kunci layanan) + `customer_vehicle_id`
        // (wajib). Payload lama (service_type + product_kaca_film/product_ppf, tanpa kendaraan) TETAP diterima supaya
        // aplikasi versi lama tidak rusak.
        $isV2 = $request->has('services');
        $serviceKeys = array_keys(BookingServiceType::FLAGS);

        $rules = [
            // Hanya toko aktif (2026-10-05).
            'store_id'       => 'required|exists:stores,id,is_active,1',
            'preferred_date' => 'required|date|after_or_equal:today',
            'preferred_time' => 'nullable|string|max:50',
        ];

        if ($isV2) {
            $rules += [
                'services'            => 'required|array|min:1|max:' . count($serviceKeys),
                'services.*'          => 'required|string|distinct|in:' . implode(',', $serviceKeys),
                'customer_vehicle_id' => 'required|integer',
                // Pilihan area PPF (opsional): Eksterior dan Interior boleh dua-duanya; hanya berarti bila layanan PPF dipilih.
                'ppf_exterior'        => 'sometimes|boolean',
                'ppf_interior'        => 'sometimes|boolean',
                'notes'               => 'nullable|string|max:2000',
                // Fase 5: persetujuan pemberitahuan privasi (UU PDP) wajib di booking v2.
                'privacy_consent'     => 'required|accepted',
            ];
        } else {
            $rules += [
                'service_type'      => 'required|string|max:255',
                'product_kaca_film' => 'sometimes|boolean',
                'product_ppf'       => 'sometimes|boolean',
                // 'Lainnya' wajib dijelaskan (diperbaiki 2026-10-02) -- tanpa
                // catatan staff tidak tahu jasa apa yang diminta.
                'notes'             => 'required_if:service_type,Lainnya|nullable|string|max:2000',
                'privacy_consent'   => 'sometimes|boolean',
            ];
        }

        $validator = Validator::make($request->all(), $rules, [
            'privacy_consent.accepted' => 'Setujui pemberitahuan privasi dulu untuk melanjutkan.',
            'privacy_consent.required' => 'Setujui pemberitahuan privasi dulu untuk melanjutkan.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $customer = $request->user('customer');
        $vehicle = null;
        $flags = [];

        if ($isV2) {
            $vehicle = $customer->vehicles()->where('id', $request->customer_vehicle_id)->first();

            if (! $vehicle) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kendaraan tidak ditemukan. Pilih atau tambahkan kendaraan dulu.',
                    'errors'  => ['customer_vehicle_id' => ['Kendaraan tidak ditemukan.']],
                ], 422);
            }

            // Urutan tetap (kaca film, PPF, detailing, premium wash) supaya service_type konsisten untuk cek duplikat.
            $selected = collect($serviceKeys)->filter(fn (string $key) => in_array($key, $request->input('services'), true))->values();

            // PPF sudah termasuk Detailing dan Premium Wash (2026-11-24): keduanya dibuang diam-diam bila ikut terkirim bersama PPF, supaya
            // tidak tercatat ganda (aplikasi sudah menyembunyikannya; ini menutup versi aplikasi lama dan permintaan langsung).
            if ($selected->contains('ppf')) {
                $selected = $selected->reject(fn (string $key) => in_array($key, ['detailing', 'premium_wash'], true))->values();
            }
            $serviceType = $selected->map(fn (string $key) => BookingServiceType::labelFor($key))->implode(', ');

            foreach (BookingServiceType::FLAGS as $key => $column) {
                $flags[$column] = $selected->contains($key);
            }

            $wantsPpf = $selected->contains('ppf');
            $flags['ppf_exterior'] = $wantsPpf && $request->boolean('ppf_exterior');
            $flags['ppf_interior'] = $wantsPpf && $request->boolean('ppf_interior');
        } else {
            $serviceType = $request->service_type;
            $flags = [
                'product_kaca_film' => $request->boolean('product_kaca_film'),
                'product_ppf'       => $request->boolean('product_ppf'),
            ];
        }

        // Mobile app sudah nonaktifkan tanggal di hari toko tutup/diblokir
        // (lihat jam operasional & /api/stores/{id}/blocked-dates), tapi
        // itu cuma UI — ditegakkan lagi di sini supaya hit langsung ke
        // endpoint ini (atau race condition tanggal baru diblokir setelah
        // picker dibuka, atau versi app lama) tidak bisa lolos booking.
        // isClosedOn() cek DUA sumber sekaligus: libur rutin mingguan
        // (opening_hours) dan tanggal yang di-block manual (BlockedDate).
        $store = Store::find($request->store_id);

        if ($store?->isClosedOn(Carbon::parse($request->preferred_date))) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal yang dipilih sedang tidak tersedia untuk toko ini. Pilih tanggal lain.',
                'errors'  => ['preferred_date' => ['Toko tutup/tanggal diblokir pada hari ini.']],
            ], 422);
        }

        // Pencegahan booking ganda (keputusan 2026-10-05): maksimal 3 booking
        // pending aktif per customer, dan tidak boleh duplikat persis (toko,
        // tanggal, layanan sama) dengan booking pending/confirmed miliknya.
        $customerId = $customer->id;

        if (Booking::where('customer_id', $customerId)->where('status', 'pending')->count() >= 3) {
            return response()->json([
                'success' => false,
                'message' => 'Sudah ada 3 booking yang menunggu konfirmasi. Tunggu toko mengonfirmasi atau batalkan salah satunya dulu.',
            ], 422);
        }

        $duplicate = Booking::where('customer_id', $customerId)
            ->where('store_id', $request->store_id)
            ->whereDate('preferred_date', $request->preferred_date)
            ->where('service_type', $serviceType)
            ->whereIn('status', ['pending', 'confirmed'])
            ->first();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => "Booking yang sama (#{$duplicate->booking_number}) sudah ada di toko dan tanggal ini.",
            ], 422);
        }

        // Tanggal yang kapasitasnya sudah penuh juga ditolak di server
        // (keputusan 2026-10-02) -- pemilih tanggal di app sudah
        // menonaktifkannya (/stores/{id}/full-dates), ini penjaga untuk
        // hit langsung/data basi. Hanya hari mulai yang dicek; pengecekan
        // seluruh durasi tetap saat staff mengonfirmasi.
        $preferred = Carbon::parse($request->preferred_date);

        if ($isV2 && Booking::flagsAreLightOnly($flags)) {
            // Layanan ringan saja (Fase 2): jam kedatangan WAJIB dan dihitung per slot jam, tidak memakan kapasitas harian berat.
            $problem = Booking::lightSlotProblem((int) $request->store_id, $preferred, $request->preferred_time);

            if ($problem) {
                return response()->json([
                    'success' => false,
                    'message' => $problem,
                    'errors'  => ['preferred_time' => [$problem]],
                ], 422);
            }
        } elseif (Booking::confirmedOverlapCount((int) $request->store_id, $preferred) >= Booking::capacityForDate((int) $request->store_id, $preferred)) {
            return response()->json([
                'success' => false,
                'message' => 'Kapasitas toko pada tanggal itu sudah penuh. Pilih tanggal lain.',
                'errors'  => ['preferred_date' => ['Tanggal penuh.']],
            ], 422);
        }

        $attributes = [
            'customer_id'    => $customerId,
            'store_id'       => $request->store_id,
            'service_type'   => $serviceType,
            'preferred_date' => $request->preferred_date,
            'preferred_time' => $request->preferred_time,
            'notes'          => $request->notes,
            'source'         => 'app',
            'status'         => 'pending',
        ] + $flags;

        if ($request->boolean('privacy_consent')) {
            $attributes += [
                'consent_at'      => now(),
                'consent_version' => \App\Models\AppSetting::privacyNotice()['version'],
            ];
        }

        if ($vehicle) {
            // Salinan data kendaraan saat booking dibuat: riwayat tidak berubah kalau kendaraan diubah/dihapus kemudian.
            $attributes += [
                'customer_vehicle_id' => $vehicle->id,
                'vehicle_plate'       => $vehicle->plate,
                'vehicle_brand'       => $vehicle->brand,
                'vehicle_model'       => $vehicle->model,
                'vehicle_variant'     => $vehicle->variant,
                'vehicle_color'       => $vehicle->color,
                'vehicle_year'        => $vehicle->year,
                'vehicle_size'        => $vehicle->size_category,
                'vehicle_power'       => $vehicle->vehicle_power,
            ];
        }

        $booking = Booking::create($attributes);

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil diajukan. Toko akan menghubungi untuk konfirmasi.',
            'data' => $this->sanitize($booking),
        ], 201);
    }

    /**
     * POST /api/customer/bookings/{id}/cancellation-request
     * Customer mengajukan pembatalan booking yang SUDAH dikonfirmasi (booking
     * pending dibatalkan langsung lewat cancel()). Alasan wajib; staff yang
     * memutuskan (keputusan 2026-10-05). Satu pengajuan menunggu per booking.
     */
    public function requestCancellation(Request $request, int $id)
    {
        $customer = $request->user('customer');
        $booking = $customer->bookings()->where('id', $id)->first();

        if (! $booking) {
            abort(404);
        }

        $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Alasan pembatalan wajib diisi.']);

        if ($booking->status !== 'confirmed') {
            abort(422, $booking->status === 'pending'
                ? 'Booking yang belum dikonfirmasi bisa langsung dibatalkan.'
                : 'Booking ini sudah selesai atau dibatalkan.');
        }

        if ($booking->preferred_date && $booking->preferred_date->lt(today())) {
            abort(422, 'Tanggal booking sudah lewat. Hubungi toko untuk tindak lanjut.');
        }

        $req = DB::transaction(function () use ($booking, $request, $customer) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'confirmed') {
                abort(422, 'Status booking sudah berubah, muat ulang halaman.');
            }

            if ($locked->cancellationRequests()->where('status', 'pending')->exists()) {
                abort(422, 'Sudah ada pengajuan pembatalan yang menunggu keputusan toko.');
            }

            return $locked->cancellationRequests()->create([
                'customer_id' => $customer->id,
                'reason'      => $request->reason,
                'status'      => 'pending',
            ]);
        });

        $storeId = $booking->store_id;
        $number = $booking->booking_number;
        $bookingId = $booking->id;
        try {
            app(\App\Services\StaffNotifier::class)->toStoreStaff(
                $storeId,
                'Pengajuan Pembatalan Booking',
                "Booking #{$number}: pelanggan mengajukan pembatalan. Alasan: {$request->reason}",
                ['type' => 'booking_cancellation_request', 'booking_id' => $bookingId, 'route' => "/staff/bookings/{$bookingId}"],
                \App\Filament\Resources\BookingResource::class,
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan pembatalan dikirim. Toko akan memberi keputusan.',
            'data'    => $req,
        ], 201);
    }

    /**
     * POST /api/customer/bookings/{id}/reschedule-request
     * Customer mengajukan ganti tanggal (booking pending/confirmed miliknya);
     * staff yang memutuskan (keputusan 2026-10-02). Satu pengajuan menunggu
     * per booking. Tanggal penuh/toko tutup ditolak di sini juga supaya
     * pengajuan tidak sia-sia.
     */
    public function requestReschedule(Request $request, int $id)
    {
        $customer = $request->user('customer');
        $booking = $customer->bookings()->where('id', $id)->first();

        if (! $booking) {
            abort(404);
        }

        $request->validate([
            'requested_date' => 'required|date|after_or_equal:today',
            'reason'         => 'nullable|string|max:500',
        ]);

        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            abort(422, 'Booking ini sudah selesai atau dibatalkan, jadwalnya tidak bisa diubah.');
        }

        if ($booking->preferred_date && $booking->preferred_date->lt(today())) {
            abort(422, 'Tanggal booking sudah lewat. Hubungi toko untuk tindak lanjut.');
        }

        if ($booking->hasWorkStarted()) {
            abort(422, 'Pengerjaan booking ini sudah dimulai, jadwalnya tidak bisa diubah lagi.');
        }

        $date = Carbon::parse($request->requested_date);

        if ($booking->preferred_date?->toDateString() === $date->toDateString()) {
            abort(422, 'Tanggal yang diajukan sama dengan jadwal sekarang.');
        }

        if ($booking->store?->isClosedOn($date)) {
            abort(422, 'Toko tutup/libur atau tanggal diblokir pada tanggal itu. Pilih tanggal lain.');
        }

        if ($booking->isLightOnly()) {
            // Layanan ringan: jam yang sama harus masih tersedia di tanggal baru (jam kosong pada data lama dilewati).
            $problem = Booking::lightSlotProblem((int) $booking->store_id, $date, $booking->preferred_time, $booking->id, false, false);

            if ($problem) {
                abort(422, $problem);
            }
        } elseif (Booking::confirmedOverlapCount((int) $booking->store_id, $date, $booking->id) >= Booking::capacityForDate((int) $booking->store_id, $date)) {
            abort(422, 'Kapasitas toko pada tanggal itu sudah penuh. Pilih tanggal lain.');
        }

        $req = DB::transaction(function () use ($booking, $request, $customer) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            // Status dicek ulang di dalam lock (booking bisa saja baru dibatalkan/
            // diselesaikan sejak pengecekan di atas).
            if (! in_array($locked->status, ['pending', 'confirmed'], true) || $locked->hasWorkStarted()) {
                abort(422, 'Status booking sudah berubah, muat ulang halaman.');
            }

            if ($locked->rescheduleRequests()->where('status', 'pending')->exists()) {
                abort(422, 'Sudah ada pengajuan jadwal ulang yang menunggu keputusan toko.');
            }

            // Pembatalan lebih "kuat": selama pengajuan batal menunggu, jadwal
            // ulang tidak diterima supaya dua pengajuan tidak bertabrakan.
            if ($locked->cancellationRequests()->where('status', 'pending')->exists()) {
                abort(422, 'Pengajuan pembatalan booking ini sedang menunggu keputusan toko.');
            }

            return $locked->rescheduleRequests()->create([
                'customer_id'    => $customer->id,
                'requested_date' => $request->requested_date,
                'reason'         => $request->input('reason'),
                'status'         => 'pending',
            ]);
        });

        try {
            app(\App\Services\StaffNotifier::class)->toStoreStaff(
                $booking->store_id,
                'Pengajuan Jadwal Ulang',
                "Booking #{$booking->booking_number}: pelanggan mengajukan jadwal ulang ke {$date->format('d M Y')}.",
                ['type' => 'booking_reschedule_request', 'booking_id' => $booking->id, 'route' => "/staff/bookings/{$booking->id}"],
                \App\Filament\Resources\BookingResource::class,
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan jadwal ulang dikirim. Toko akan memberi keputusan.',
            'data'    => $req,
        ], 201);
    }

    /**
     * POST /api/customer/bookings/{id}/cancel
     * Batalkan booking milik sendiri — SEBELUMNYA tidak ada sama sekali,
     * customer terpaksa hubungi toko manual untuk batal. Lihat audit
     * modul Booking 2026-08-27.
     *
     * SENGAJA dibatasi ke status 'pending' saja — booking yang sudah
     * 'confirmed' berarti toko sudah mengalokasikan slot kapasitas
     * instalasi untuk tanggal itu (lihat Booking::fullDatesInRange()),
     * jadi pembatalan sepihak dari customer di titik ini bisa
     * menyebabkan toko kehilangan info kenapa slot tiba-tiba kosong.
     * Untuk booking yang sudah confirmed, customer tetap diarahkan
     * menghubungi toko langsung (staff yang cancel lewat Filament/app).
     */
    public function cancel(Request $request, int $id)
    {
        $customer = $request->user('customer');
        $booking = $customer->bookings()->where('id', $id)->first();

        if (! $booking) {
            abort(404);
        }

        $request->validate(['reason' => 'nullable|string|max:500']);

        return DB::transaction(function () use ($booking, $request) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'pending') {
                abort(422, "Booking berstatus \"{$locked->status}\" tidak bisa dibatalkan sendiri. Hubungi toko langsung.");
            }

            $locked->cancelWith('customer', $locked->customer_id, $request->input('reason'));

            // Staff toko diberi tahu (diperbaiki 2026-10-02) -- sebelumnya
            // hanya customer yang menerima notifikasi perubahan status,
            // jadi staff tidak tahu slot yang kembali kosong.
            // Setelah commit (diperbaiki 2026-10-02) -- kalau refund DP di bawah
            // gagal dan transaksi rollback, staff tidak boleh sudah dapat push.
            $storeId = $locked->store_id;
            $bookingNumber = $locked->booking_number;
            $bookingId = $locked->id;
            DB::afterCommit(function () use ($storeId, $bookingNumber, $bookingId) {
                try {
                    app(\App\Services\StaffNotifier::class)->toStoreStaff(
                        $storeId,
                        'Booking Dibatalkan Pelanggan',
                        "Booking #{$bookingNumber} dibatalkan oleh pelanggan.",
                        ['type' => 'booking_cancelled_by_customer', 'booking_id' => $bookingId, 'route' => "/staff/bookings/{$bookingId}"],
                        \App\Filament\Resources\BookingResource::class,
                    );
                } catch (\Throwable $e) {
                    report($e);
                }
            });

            // Keputusan atasan 2026-09-19 (Topik 2, "Keputusan-PPN-DP-
            // Produk-Stok-Ginnva.docx"): DP dikembalikan PENUH kalau
            // booking dibatalkan -- no-op kalau tidak punya DP sama sekali.
            // userId null (bukan user Filament/staff) -- customer guard
            // terpisah, journal_entries.created_by nullable.
            app(\App\Services\DownPaymentService::class)
                ->refundAllOnCancellation($locked->id, null);

            return response()->json([
                'success' => true,
                'data'    => $this->sanitize($locked->fresh()),
                'message' => 'Booking dibatalkan.',
            ]);
        });
    }
}
