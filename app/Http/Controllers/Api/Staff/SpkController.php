<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Spk;
use App\Models\User;
use App\Services\BookingDurationService;
use App\Services\SpkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * API SPK untuk mobile app (diminta user 2026-09-16) -- supaya staff
 * bisa isi SPK langsung dari HP saat inspeksi kendaraan di lapangan,
 * bukan cuma lewat Filament di kantor. Semua tulis-menulis tetap lewat
 * SpkService yang sama dengan Filament (lihat SpkResource), jadi 2
 * pintu masuk (web admin & mobile) selalu konsisten.
 */
class SpkController extends Controller
{
    /**
     * Installer DIBUKA 2026-09-25 (audit SPK, keputusan user langsung:
     * "baca + isi, tidak bisa hapus/pindah booking") -- SEBELUMNYA
     * diblokir total (403) sama seperti partner, padahal SPK justru
     * dibuat untuk "isi form inspeksi kendaraan langsung dari HP di
     * lapangan" (lihat docblock class ini), pekerjaan yang secara fisik
     * dilakukan installer. Tidak ada endpoint hapus SPK sama sekali di
     * controller mobile ini (hapus cuma ada lewat Filament DeleteAction,
     * installer tidak akses Filament), dan booking_id sudah terkunci
     * untuk SEMUA role (lihat unset($rules['booking_id']) di update()) --
     * jadi cukup buka authorize() di sini, scoping "cuma SPK booking yang
     * ditugaskan ke installer itu" ditegakkan per-method lewat
     * canAccessAsInstaller() (index/show/update/updateDamageMarks) &
     * pengecekan eksplisit di store().
     */
    private function authorize(Request $request): bool
    {
        $user = $request->user('api');

        if (! $user || $user->hasRole('partner')) {
            return false;
        }

        // Akses menu SPK (keputusan 2026-10-06, konsisten dengan Booking): staf
        // non-installer wajib punya menu SPK; installer dikecualikan karena
        // mengisi SPK adalah bagian pekerjaannya (scoping ke booking miliknya
        // tetap ditegakkan per-method).
        return $user->hasSpkAccess();
    }

    /**
     * GET /api/staff/spks
     */
    public function index(Request $request)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $user = $request->user('api');

        $query = Spk::query()->with(['booking:id,booking_number', 'store:id,name', 'damageMarks', 'installers:id,name'])
            ->orderByDesc('created_at');

        // Installer HANYA lihat SPK dari booking yang dirinya ditugaskan
        // sebagai installer, SPK manual yang ia buat, dan SPK manual yang
        // menugaskannya -- bukan seluruh SPK tokonya (beda dari
        // store_manager dkk.), sama pola scoping dengan
        // BookingController::index() untuk role ini.
        if ($user->hasRole('installer')) {
            $query->where(fn ($q) => $q->where('created_by', $user->id)
                ->orWhereHas('installers', fn ($i) => $i->where('users.id', $user->id))
                ->orWhereHas('booking.installers', fn ($i) => $i->where('users.id', $user->id)));
        } elseif (! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        $spks = $query->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $spks->items(),
            'meta' => [
                'current_page' => $spks->currentPage(),
                'last_page' => $spks->lastPage(),
                'total' => $spks->total(),
            ],
        ]);
    }

    /**
     * GET /api/staff/spks/checklist-template
     * Dipanggil mobile app pas buka form buat SPK BARU, supaya
     * daftar checklist bawaan (Spk::DEFAULT_CHECKLIST) tidak perlu
     * di-hardcode ulang di sisi mobile.
     */
    public function checklistTemplate(Request $request)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => Spk::DEFAULT_CHECKLIST,
        ]);
    }

    /**
     * GET /api/staff/spks/{id}
     */
    public function show(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        // booking.installers: penugasan installer mengikuti booking, jadi detail SPK menampilkannya (SPK manual tanpa booking memakai installers milik SPK).
        $spk = Spk::with(['checklistItems', 'damageMarks', 'booking:id,booking_number', 'booking.installers:id,name', 'store:id,name', 'installers:id,name', 'materialMemos:id,spk_id,memo_number,flow,request_status'])->find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        return response()->json(['success' => true, 'data' => $spk, 'duration' => $this->durationInfo($spk), 'vehicle' => $this->vehicleInfo($spk), 'services' => $this->servicesInfo($request, $spk), 'roll_usages' => $this->rollUsagesInfo($spk)]);
    }

    /** Pemakaian gulungan PPF/WF yang tertaut ke SPK ini (hanya baca; dicatat lewat menu Produk PPF/WF). @return array{items: list<array<string, mixed>>, total_meters: float} */
    private function rollUsagesInfo(Spk $spk): array
    {
        $items = $spk->rollUsages()->map(fn ($u) => [
            'id' => $u->id,
            'roll_code' => $u->scrollCode?->code,
            'product' => $u->scrollCode?->filmProduct ? "{$u->scrollCode->filmProduct->sku} — {$u->scrollCode->filmProduct->name}" : null,
            'meters' => (float) $u->meters,
            'note' => $u->note,
            'by' => $u->user?->name,
            'at' => $u->created_at?->toIso8601String(),
        ])->values()->all();

        return ['items' => $items, 'total_meters' => round(array_sum(array_column($items, 'meters')), 2)];
    }

    /** Layanan yang boleh ditambahkan dari SPK saat pelanggan menambah pekerjaan di toko (PPF tidak ikut: butuh pilihan Eksterior/Interior dan cakupan). */
    private const ADDABLE_SERVICES = ['kaca_film', 'detailing', 'premium_wash'];

    /** Menambah layanan menyangkut harga dan jadwal, jadi hanya akses penuh dan store manager. */
    private function mayAddServices(Request $request): bool
    {
        $user = $request->user('api');

        return $user->isFullAccess() || $user->isStoreManager();
    }

    /** @return array{current: list<array<string, string>>, addable: list<array<string, string>>, can_add: bool}|null */
    private function servicesInfo(Request $request, Spk $spk): ?array
    {
        $booking = $spk->booking_id ? Booking::find($spk->booking_id) : null;

        if (! $booking) {
            return null;
        }

        $label = fn (string $key) => ['key' => $key, 'label' => \App\Models\BookingServiceType::labelFor($key)];
        $present = $booking->serviceKeys();
        $may = $booking->status === 'confirmed' && $this->mayAddServices($request);
        $addable = $may ? collect(self::ADDABLE_SERVICES)->reject(fn (string $key) => in_array($key, $present, true))->map($label)->values()->all() : [];

        return [
            'current' => array_map($label, $present),
            'addable' => $addable,
            'can_add' => $addable !== [],
        ];
    }

    /**
     * POST /api/staff/spks/{id}/services
     * Pelanggan menambah layanan saat datang ke toko (mis. booking PPF jadi PPF + Kaca Film). Layanan ditulis ke booking (sumber data); Uraian Pekerjaan
     * SPK ikut menyesuaikan, dan baris invoice draf bertambah (harga Rp 0, diisi manual). Hanya menambah, hanya saat booking dikerjakan. Lama pengerjaan
     * dan kapasitas tidak diubah otomatis: respons memuat peringatan, staf menetapkan ulang lewat Tetapkan Lama Pengerjaan.
     */
    public function addServices(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::with('booking')->find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        if (! $this->mayAddServices($request)) {
            return response()->json(['success' => false, 'message' => 'Menambah layanan hanya untuk store manager atau akses penuh.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'services' => 'required|array|min:1',
            'services.*' => 'required|string|in:' . implode(',', self::ADDABLE_SERVICES),
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Pilih layanan yang ditambahkan.', 'errors' => $validator->errors()], 422);
        }

        $requested = array_values(array_unique($request->input('services')));
        $warnings = [];
        $invoiceNote = null;

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($spk, $request, $requested, &$warnings, &$invoiceNote) {
                $booking = Booking::whereKey($spk->booking_id)->lockForUpdate()->first();

                if (! $booking) {
                    throw new \RuntimeException('SPK ini tidak terikat booking.');
                }

                if ($booking->status !== 'confirmed') {
                    throw new \RuntimeException('Layanan hanya bisa ditambahkan selama booking dikerjakan.');
                }

                $new = array_values(array_diff($requested, $booking->serviceKeys()));

                if ($new === []) {
                    throw new \RuntimeException('Layanan itu sudah ada di booking ini.');
                }

                $wasLightOnly = $booking->isLightOnly();
                $flags = [];

                foreach ($new as $key) {
                    $flags[\App\Models\BookingServiceType::FLAGS[$key]] = true;
                }

                $booking->update($flags);
                $booking->update(['service_type' => \App\Filament\Resources\BookingResource::serviceTypeLabel($booking->fresh()->serviceKeys())]);
                $booking = $booking->fresh();

                activity()->performedOn($booking)->causedBy($request->user('api'))
                    ->withProperties(['layanan_ditambahkan' => $new, 'dari' => 'SPK'])
                    ->log('Layanan ditambahkan dari SPK: ' . implode(', ', array_map(fn ($k) => \App\Models\BookingServiceType::labelFor($k), $new)));

                // Uraian Pekerjaan SPK mengikuti layanan booking.
                app(\App\Services\SpkService::class)->syncWorkItemsFromBooking($spk->fresh());

                // Invoice draf: tambah baris baru (harga Rp 0) tanpa menyentuh harga yang sudah diisi. Invoice yang sudah terbit tidak diubah.
                $invoice = \App\Models\Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->where('status', '!=', 'void')->orderByDesc('id')->first();

                if ($invoice && $invoice->status === 'draft') {
                    $existing = $invoice->items()->orderBy('id')->get()->map(fn ($i) => [
                        'film_product_id' => $i->film_product_id, 'service_type' => $i->service_type, 'name' => $i->name,
                        'quantity' => $i->quantity, 'unit' => $i->unit, 'price' => $i->price, 'discount_type' => $i->discount_type, 'discount_percent' => $i->discount_percent, 'discount_amount' => $i->discount_amount, 'note' => $i->note,
                    ])->all();

                    app(\App\Services\InvoiceService::class)->update($invoice, [], array_merge($existing, \App\Services\InvoiceBookingPrefill::itemsForServices($booking, $new)));
                    $invoiceNote = 'Baris layanan baru sudah ditambahkan ke invoice draf dengan harga Rp 0. Isi harganya.';
                } elseif ($invoice) {
                    $invoiceNote = 'Invoice sudah terbit dan tidak diubah otomatis. Sesuaikan lewat invoice.';
                }

                if (in_array('kaca_film', $new, true)) {
                    $warnings[] = 'Kaca Film menambah pekerjaan. Periksa Lama Pengerjaan dan tetapkan ulang bila perlu.';
                }

                // Booking yang tadinya hanya layanan ringan kini memakai kapasitas harian toko.
                if ($wasLightOnly && ! $booking->isLightOnly()
                    && Booking::confirmedOverlapCount((int) $booking->store_id, $booking->preferred_date->copy(), $booking->id) >= Booking::capacityForDate((int) $booking->store_id, $booking->preferred_date->copy())) {
                    $warnings[] = 'Kapasitas toko pada ' . $booking->preferred_date->toDateString() . ' sudah penuh; booking ini kini dihitung sebagai pekerjaan berat.';
                }
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Layanan ditambahkan ke booking.',
            'warnings' => $warnings,
            'invoice_note' => $invoiceNote,
        ]);
    }

    /**
     * Lama pengerjaan booking yang terikat SPK ini (null untuk SPK manual tanpa booking). can_change: boleh diubah dari SPK
     * (booking PPF/Kaca Film yang masih pending/confirmed).
     */
    private function durationInfo(Spk $spk): ?array
    {
        $booking = $spk->booking_id ? Booking::find($spk->booking_id) : null;

        if (! $booking) {
            return null;
        }

        return [
            'days' => (int) $booking->effective_duration_days,
            // Sudah ditetapkan dari SPK? Sebelum itu pelanggan belum melihat angka hari; menetapkan boleh tanpa mengubah angkanya.
            'confirmed' => $booking->duration_set_at !== null,
            'start_date' => $booking->preferred_date?->toDateString(),
            'end_date' => $booking->end_date?->toDateString(),
            'can_change' => in_array($booking->status, ['pending', 'confirmed'], true) && ! $booking->isLightOnly() && ! request()->user('api')?->isBookingSpkReadOnly(),
            'min' => 1,
            'max' => BookingDurationService::MAX_DAYS,
        ];
    }

    /**
     * Jenis tenaga kendaraan (dari booking) menentukan kolom yang tampil: BBM untuk bensin, Battery untuk listrik, keduanya untuk hybrid atau bila
     * belum diketahui. locked = kolom SPK yang dibaca dari booking, tampil baca-saja di layar.
     */
    private function vehicleInfo(Spk $spk): array
    {
        return $this->vehicleInfoFor(\App\Services\BookingMirror::bookingFor($spk->booking_id ? (int) $spk->booking_id : null));
    }

    private function vehicleInfoFor(?Booking $booking): array
    {
        $power = $booking?->vehicle_power;

        return [
            'power' => $power,
            'power_label' => \App\Support\VehicleFormat::POWERS[$power] ?? null,
            'shows_fuel' => \App\Support\VehicleFormat::showsFuel($power),
            'shows_battery' => \App\Support\VehicleFormat::showsBattery($power),
            'locked' => \App\Services\BookingMirror::lockedSpkFields($booking),
        ];
    }

    /**
     * PUT /api/staff/spks/{id}/duration
     * Tetapkan atau ubah lama pengerjaan booking setelah kondisi kendaraan diperiksa (keputusan 2026-11-27; penetapan pertama 2026-12-01, boleh
     * dengan angka yang sama dan itulah saat pelanggan mulai melihatnya). Boleh oleh siapa pun yang bisa
     * membuka SPK ini, termasuk installer; pelanggan diberi tahu lewat push. Aturan & cek kapasitas di BookingDurationService.
     */
    public function updateDuration(Request $request, int $id, BookingDurationService $service)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $data = $request->validate([
            'duration_days' => ['required', 'integer', 'min:1', 'max:' . BookingDurationService::MAX_DAYS],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $booking = $spk->booking_id ? Booking::find($spk->booking_id) : null;

        if (! $booking) {
            return response()->json(['success' => false, 'message' => 'SPK ini belum terikat ke booking, jadi tidak ada lama pengerjaan yang bisa diatur.'], 422);
        }

        $wasSet = $booking->duration_set_at !== null;

        try {
            $service->change($booking, (int) $data['duration_days'], $data['reason'] ?? null);
        } catch (\App\Services\DurationNeedsApproval) {
            // Hari tambahan penuh: dilewati dengan persetujuan store manager (store manager dan akses penuh langsung berlaku).
            try {
                $result = app(\App\Services\BookingDurationExtensionService::class)->extend($booking, (int) $data['duration_days'], $request->user('api'), $data['reason'] ?? null);
            } catch (RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $extension = $result['request'];
            $proposal = ['id' => $extension->id, 'proposed_end_date' => $extension->proposed_end_date->toDateString(), 'paused_dates' => (array) $extension->paused_dates];

            if ($result['status'] === 'applied') {
                return response()->json([
                    'success' => true,
                    'message' => 'Lama pengerjaan diperpanjang melewati hari penuh (' . implode(', ', $proposal['paused_dates']) . '). Pelanggan diberi tahu.',
                    'duration' => $this->durationInfo($spk->fresh()),
                    'proposal' => $proposal,
                ]);
            }

            return response()->json([
                'success' => true,
                'status' => 'proposed',
                'message' => 'Hari ' . implode(', ', $proposal['paused_dates']) . ' sudah penuh. Usulan perpanjangan (selesai sekitar ' . $proposal['proposed_end_date'] . ') dikirim ke store manager untuk disetujui.',
                'duration' => $this->durationInfo($spk),
                'proposal' => $proposal,
            ], 202);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $wasSet ? 'Lama pengerjaan diubah. Pelanggan diberi tahu.' : 'Lama pengerjaan ditetapkan. Pelanggan diberi tahu.',
            'duration' => $this->durationInfo($spk),
        ]);
    }

    /**
     * GET /api/staff/spks/prefill-from-booking?booking_id=
     * Isian awal form SPK dari booking, sama dengan yang ditarik form SPK di panel (SpkService::prefillFromBooking): pelanggan, kendaraan
     * (plat, merek/model, tahun, VIN), catatan booking, dan butir Uraian Pekerjaan sesuai layanan yang dipesan. Aksesnya sama dengan
     * membuat SPK untuk booking itu: installer hanya booking yang ditugaskan padanya, staf lain hanya booking tokonya.
     */
    public function prefillFromBooking(Request $request)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $user = $request->user('api');
        $booking = Booking::with('installers')->find((int) $request->query('booking_id'));

        if (! $booking) {
            return response()->json(['success' => false, 'message' => 'Booking tidak ditemukan.'], 404);
        }

        if ($user->hasRole('installer')) {
            if (! $booking->installers->contains('id', $user->id)) {
                return response()->json(['success' => false, 'message' => 'Booking ini tidak ditugaskan ke akun ini.'], 403);
            }
        } elseif (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
            return response()->json(['success' => false, 'message' => 'Booking ini milik toko lain.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'fields' => (object) SpkService::prefillFromBooking($booking),
                'work_items' => SpkService::workItemLabels($booking),
                'vehicle' => $this->vehicleInfoFor($booking),
            ],
        ]);
    }

    /**
     * POST /api/staff/spks
     */
    public function store(Request $request)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $user = $request->user('api');

        // SPK baru dibuat installer (untuk booking yang ditugaskan padanya), leader installer, dan atasannya (2026-11-17).
        // Staf lain tetap bisa melihat / melengkapi SPK sesuai aksesnya.
        if (! $user->canCreateSpk()) {
            return response()->json(['success' => false, 'message' => 'Hanya installer, leader installer, dan atasannya (store manager, direksi) yang bisa membuat SPK baru.'], 403);
        }

        // Rombakan alur (Fase 0): bila diwajibkan, SPK baru harus dibuat dari booking (SPK manual tidak ada lagi).
        if (config('features.booking_required_for_spk_memo') && ! $request->filled('booking_id')) {
            return response()->json(['success' => false, 'message' => 'SPK harus dibuat dari booking. Buat booking dulu kalau belum ada.'], 422);
        }

        // Nama pelanggan wajib. Untuk SPK dari booking, nama yang kosong dilengkapi dari booking (nama di booking atau akun pelanggannya), supaya
        // klien yang gagal membaca nama (mis. booking buatan staf tanpa akun pelanggan) tidak membuat SPK ditolak.
        if ($request->filled('booking_id') && blank($request->input('customer_name'))) {
            $source = Booking::find((int) $request->input('booking_id'));

            if ($source) {
                $request->merge(['customer_name' => SpkService::prefillFromBooking($source)['customer_name'] ?? null]);
            }
        }

        // Nomor SPK selalu otomatis (nomor manual dihapus 2026-11-28, keputusan pemilik).
        $validator = Validator::make($request->all(), $this->validationRules());

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $installerIds = null;

        if ($request->filled('booking_id')) {
            $booking = Booking::with('installers')->find($request->booking_id);

            if (! $booking || $booking->status !== 'confirmed') {
                return response()->json(['success' => false, 'message' => 'Booking tidak valid atau belum dikonfirmasi.'], 422);
            }

            if ($user->hasRole('installer')) {
                if (! $booking->installers->contains('id', $user->id)) {
                    return response()->json(['success' => false, 'message' => 'Booking ini tidak ditugaskan ke akun ini.'], 403);
                }
            } elseif (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
                return response()->json(['success' => false, 'message' => 'Booking ini milik toko lain.'], 403);
            }

            $bookingId = $booking->id;
            $storeId = $booking->store_id;
        } else {
            // SPK manual (tanpa booking, 2026-11-17): toko akun pembuat; akses penuh tanpa toko wajib memilih store_id.
            $bookingId = null;
            $storeId = $user->isFullAccess() && $request->filled('store_id') ? (int) $request->input('store_id') : $user->store_id;

            if (! $storeId) {
                return response()->json(['success' => false, 'message' => 'Pilih toko untuk SPK ini.'], 422);
            }

            if ($request->has('installer_ids')) {
                $installerIds = $this->validInstallerIds((array) $request->input('installer_ids'), (int) $storeId);

                if ($installerIds === null) {
                    return response()->json(['success' => false, 'message' => 'Semua installer harus berasal dari toko SPK ini dan berstatus aktif.'], 422);
                }
            }
        }

        $data = $this->extractSpkData($request);
        $data['booking_id'] = $bookingId;

        // Lembar Penerimaan (Fase 1 rombakan alur): jam masuk terisi otomatis saat mobil diterima, tidak diketik.
        if ($bookingId !== null && blank($data['checked_in_at'] ?? null)) {
            $data['checked_in_at'] = now();
        }
        $data['store_id'] = $storeId;

        if ($installerIds !== null) {
            $data['installer_ids'] = $installerIds;
        }

        try {
            $spk = app(SpkService::class)->create(
                $data,
                $request->input('checklist_items', []),
                $user->id,
                $request->has('damage_marks') ? $request->input('damage_marks', []) : null
            );
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'SPK berhasil disimpan.',
            'data' => $spk,
        ], 201);
    }

    /**
     * PUT /api/staff/spks/{id}
     */
    public function update(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $rules = $this->validationRules();

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $this->extractSpkData($request);

        // booking_id: SPK manual boleh ditautkan ke booking SEKALI (belakangan); SPK yang sudah terikat tidak bisa dipindah.
        if ($request->filled('booking_id')) {
            if ($spk->booking_id !== null) {
                if ((int) $request->booking_id !== (int) $spk->booking_id) {
                    return response()->json(['success' => false, 'message' => 'SPK ini sudah terikat ke booking dan tidak bisa dipindah.'], 422);
                }
            } else {
                $booking = Booking::with('installers')->find($request->booking_id);
                $user = $request->user('api');

                if (! $booking || $booking->status !== 'confirmed') {
                    return response()->json(['success' => false, 'message' => 'Booking tidak valid atau belum dikonfirmasi.'], 422);
                }

                if ($booking->store_id !== $spk->store_id) {
                    return response()->json(['success' => false, 'message' => 'Booking ini milik toko lain.'], 422);
                }

                if ($user->hasRole('installer') && ! $booking->installers->contains('id', $user->id)) {
                    return response()->json(['success' => false, 'message' => 'Booking ini tidak ditugaskan ke akun ini.'], 403);
                }

                if (Spk::where('booking_id', $booking->id)->exists()) {
                    return response()->json(['success' => false, 'message' => 'Booking ini sudah punya SPK.'], 422);
                }

                $data['booking_id'] = $booking->id;
            }
        }

        // Installer SPK manual (hanya selama belum terikat booking; setelah itu installer booking yang berlaku).
        if ($spk->booking_id === null && $request->has('installer_ids')) {
            $installerIds = $this->validInstallerIds((array) $request->input('installer_ids'), (int) $spk->store_id);

            if ($installerIds === null) {
                return response()->json(['success' => false, 'message' => 'Semua installer harus berasal dari toko SPK ini dan berstatus aktif.'], 422);
            }

            $data['installer_ids'] = $installerIds;
        }

        try {
            $spk = app(SpkService::class)->update(
                $spk,
                $data,
                $request->input('checklist_items', []),
                $request->has('damage_marks') ? $request->input('damage_marks', []) : null
            );
        } catch (RuntimeException $e) {
            // Ditambahkan bareng gate tracks_batch (f28, 2026-09-24) --
            // SEBELUMNYA update() di sini tidak pernah bisa melempar
            // RuntimeException (SpkService::update() cuma bisa gagal
            // lewat store()/create() dulu), jadi try/catch ini memang
            // belum ada. Tanpa ini, staff yang coba selesaikan SPK lewat
            // app mobile tanpa Catat Pemakaian dulu akan dapat 500 error
            // mentah, bukan pesan yang jelas.
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'SPK berhasil diperbarui.',
            'data' => $spk,
        ]);
    }

    /**
     * PUT /api/staff/spks/{id}/damage-marks
     * Endpoint terpisah buat halaman "Kondisi Kendaraan" tersendiri di
     * mobile app (diminta user 2026-09-16: inspeksi kendaraan dibuka
     * sebagai halaman baru, bukan bagian dari form SPK utama) -- cuma
     * terima & simpan damage_marks, TIDAK butuh field SPK lain sama
     * sekali (beda dari update() yang mewajibkan customer_name dkk.).
     */
    public function updateDamageMarks(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'damage_marks' => 'present|array',
            'damage_marks.*.x_percent' => 'required|numeric|min:0|max:100',
            'damage_marks.*.y_percent' => 'required|numeric|min:0|max:100',
            'damage_marks.*.code' => 'required|in:C,B,P,G,M,OS',
            'damage_marks.*.note' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Data yang dikirim tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $spk = app(SpkService::class)->updateDamageMarksOnly($spk, $request->input('damage_marks', []));

        return response()->json([
            'success' => true,
            'message' => 'Kondisi kendaraan berhasil disimpan.',
            'data' => $spk,
        ]);
    }

    /**
     * Konteks Produk per Bagian untuk sebuah SPK: layanan, Eksterior/Interior, dan cakupan PPF dibaca dari booking (isi sekali di booking).
     *
     * @return array{0: array<int,string>, 1: bool, 2: bool, 3: ?string}  [services, exterior, interior, scope]
     */
    private function filmPartsContext(Booking $booking): array
    {
        $services = $booking->serviceKeys();
        $wantsPpf = in_array('ppf', $services, true);
        $interior = $wantsPpf && $booking->ppfHasInterior();
        $exterior = $wantsPpf && $booking->ppfHasExterior();
        $scope = $exterior ? $booking->ppf_scope : null;

        return [$services, $exterior, $interior, $scope];
    }

    /**
     * GET /api/staff/spks/{id}/film-parts
     * Daftar panel yang boleh diberi produk dan produk aktifnya, ditambah isian yang sudah ada. Daftar panel Part diisi di SPK (Lembar
     * Penerimaan), karena panelnya baru jelas setelah mobil diperiksa (2026-11-28); datanya tetap di booking_film_products.
     */
    public function filmParts(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::with('booking.filmProducts')->find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $booking = $spk->booking;

        if (! $booking) {
            return response()->json(['success' => true, 'data' => ['applicable' => false, 'editable' => false, 'parts' => [], 'products' => (object) [], 'rows' => []]]);
        }

        [$services, $exterior, $interior, $scope] = $this->filmPartsContext($booking);

        $parts = [];
        foreach (\App\Filament\Resources\BookingResource::partOptions($services, $scope, $exterior, $interior) as $group => $labels) {
            foreach (array_values($labels) as $label) {
                $parts[] = ['position' => $label, 'group' => $group, 'product_type' => \App\Filament\Resources\BookingResource::productTypeForPart($label)];
            }
        }

        $products = \App\Models\FilmProduct::query()->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'product_type'])
            ->groupBy('product_type')
            ->map(fn ($rows) => $rows->map(fn ($p) => ['id' => $p->id, 'label' => "{$p->sku} — {$p->name}"])->values());

        return response()->json(['success' => true, 'data' => [
            'applicable' => $parts !== [],
            'editable' => $booking->status === 'confirmed' && ! $request->user('api')?->isBookingSpkReadOnly(),
            'scope' => $scope,
            // Booking dari aplikasi pelanggan tidak punya cakupan PPF: staf menetapkannya di sini (Full Body atau Part).
            'can_set_scope' => $this->canSetPpfScope($booking) && ! $request->user('api')?->isBookingSpkReadOnly(),
            'parts' => $parts,
            'products' => (object) $products->all(),
            'rows' => $booking->filmProducts->map(fn ($p) => ['position' => $p->position, 'film_product_id' => $p->film_product_id])->values(),
        ]]);
    }

    /** Cakupan PPF boleh ditetapkan dari SPK hanya bila booking sedang dikerjakan, punya PPF Eksterior, dan cakupannya belum pernah dipilih. */
    private function canSetPpfScope(Booking $booking): bool
    {
        return $booking->status === 'confirmed'
            && in_array('ppf', $booking->serviceKeys(), true)
            && $booking->ppfHasExterior()
            && blank($booking->ppf_scope);
    }

    /**
     * PUT /api/staff/spks/{id}/ppf-scope
     * Menetapkan cakupan PPF (full_body atau partial) untuk booking yang belum punya, mis. booking dari aplikasi pelanggan yang tidak memilihnya.
     * Full Body otomatis menambahkan Detailing + Premium Wash ke booking (aturan model yang sama dengan form Booking). Cakupan yang sudah terisi
     * tidak diganti dari sini; itu urusan akses penuh di panel.
     */
    public function updatePpfScope(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::with('booking')->find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'ppf_scope' => 'required|in:' . Booking::PPF_SCOPE_FULL_BODY . ',' . Booking::PPF_SCOPE_PARTIAL,
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Pilih Full Body atau Part.', 'errors' => $validator->errors()], 422);
        }

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($spk, $request) {
            $booking = Booking::whereKey($spk->booking_id)->lockForUpdate()->first();

            if (! $booking) {
                return 'SPK ini tidak terikat booking.';
            }

            if (! $this->canSetPpfScope($booking)) {
                return 'Cakupan PPF tidak bisa ditetapkan dari SPK: booking harus sedang dikerjakan, punya PPF Eksterior, dan belum punya cakupan.';
            }

            $booking->update(['ppf_scope' => $request->input('ppf_scope')]);

            activity()->performedOn($booking)->causedBy($request->user('api'))
                ->withProperties(['ppf_scope' => $request->input('ppf_scope'), 'dari' => 'SPK'])
                ->log('Cakupan PPF ditetapkan dari SPK');

            return null;
        });

        if ($result !== null) {
            return response()->json(['success' => false, 'message' => $result], 422);
        }

        return response()->json(['success' => true, 'message' => 'Cakupan PPF disimpan.']);
    }

    /**
     * PUT /api/staff/spks/{id}/film-products
     * Mengganti seluruh Produk per Bagian booking dari SPK. Aturan sama dengan Buat Booking: bagian harus sesuai layanan dan cakupan, tidak
     * dobel, produk aktif dan sejenis dengan bagiannya. Hanya selama booking dikerjakan (terkonfirmasi).
     */
    public function updateFilmProducts(Request $request, int $id)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $spk = Spk::with('booking')->find($id);

        if (! $spk || ! $this->canAccess($request, $spk)) {
            return response()->json(['success' => false, 'message' => 'SPK tidak ditemukan.'], 404);
        }

        $booking = $spk->booking;

        if (! $booking) {
            return response()->json(['success' => false, 'message' => 'SPK ini tidak terikat booking.'], 422);
        }

        if ($booking->status !== 'confirmed') {
            return response()->json(['success' => false, 'message' => 'Produk per bagian hanya bisa diubah selama booking dikerjakan.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'film_products' => 'present|array|max:20',
            'film_products.*.position' => 'required|string|max:120',
            'film_products.*.film_product_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        $rows = collect($request->input('film_products'))->values();
        [$services, $exterior, $interior, $scope] = $this->filmPartsContext($booking);
        $allowed = collect(\App\Filament\Resources\BookingResource::partOptions($services, $scope, $exterior, $interior))->flatten()->all();

        if ($rows->pluck('position')->duplicates()->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Satu bagian hanya boleh punya satu produk.'], 422);
        }

        if (\App\Filament\Resources\BookingResource::fullBodyRowMissing($scope, $rows->pluck('position'))) {
            return response()->json(['success' => false, 'message' => \App\Filament\Resources\BookingResource::FULL_BODY_ROW_REQUIRED], 422);
        }

        $products = \App\Models\FilmProduct::whereIn('id', $rows->pluck('film_product_id'))->where('is_active', true)->get()->keyBy('id');

        foreach ($rows as $row) {
            $product = $products->get((int) $row['film_product_id']);

            if (! in_array($row['position'], $allowed, true)) {
                return response()->json(['success' => false, 'message' => 'Bagian "' . $row['position'] . '" tidak sesuai dengan layanan booking ini.'], 422);
            }

            if (! $product) {
                return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau sudah nonaktif.'], 422);
            }

            if ($product->product_type !== \App\Filament\Resources\BookingResource::productTypeForPart($row['position'])) {
                return response()->json(['success' => false, 'message' => 'Produk ' . $product->name . ' bukan untuk bagian "' . $row['position'] . '".'], 422);
            }
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($booking, $rows) {
            $booking->filmProducts()->delete();

            foreach ($rows as $row) {
                $booking->filmProducts()->create(['position' => $row['position'], 'film_product_id' => (int) $row['film_product_id']]);
            }

            \App\Filament\Resources\BookingResource::syncMainProduct($booking->fresh());
        });

        return response()->json(['success' => true, 'message' => 'Produk per bagian disimpan.']);
    }

    private function canAccess(Request $request, Spk $spk): bool
    {
        $user = $request->user('api');

        if ($user->hasRole('installer')) {
            return $spk->isAccessibleToInstaller($user);
        }

        return $user->isFullAccess() || $spk->store_id === $user->store_id;
    }

    /**
     * GET /api/staff/spks/assignable-installers?store_id=
     * Pilihan installer untuk SPK manual: installer aktif di toko akun ini (akses penuh boleh memilih toko lewat store_id).
     */
    public function assignableInstallers(Request $request)
    {
        if (! $this->authorize($request)) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak punya akses ke SPK.'], 403);
        }

        $user = $request->user('api');
        $storeId = $user->isFullAccess() && $request->filled('store_id') ? (int) $request->input('store_id') : $user->store_id;

        $installers = User::where('store_id', $storeId)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['installer', 'installer_leader']))
            ->whereDoesntHave('technician', fn ($q) => $q->whereIn('status', ['pending_review', 'inactive']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['success' => true, 'data' => $installers]);
    }

    /**
     * Installer SPK manual harus berasal dari toko SPK dan berstatus aktif di roster (sama dengan penugasan installer booking).
     * Mengembalikan daftar id unik, atau null kalau ada yang tidak valid.
     *
     * @return list<int>|null
     */
    private function validInstallerIds(array $ids, int $storeId): ?array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $valid = User::whereIn('id', $ids)
            ->where('store_id', $storeId)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['installer', 'installer_leader']))
            ->whereDoesntHave('technician', fn ($q) => $q->whereIn('status', ['pending_review', 'inactive']))
            ->count();

        return $valid === count($ids) ? $ids : null;
    }

    private function validationRules(): array
    {
        return [
            'booking_id' => 'nullable|integer|exists:bookings,id',
            'store_id' => 'nullable|integer|exists:stores,id',
            'installer_ids' => 'nullable|array',
            'installer_ids.*' => 'integer|exists:users,id',
            'customer_name' => 'required|string|max:255',
            'phone_number' => 'nullable|string|max:30',
            'address' => 'nullable|string',
            // Batas dan aturan tahun sama dengan Booking dan Memo (VehicleFormat).
            'vehicle_plate' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_PLATE,
            'vehicle_vin' => 'nullable|string|max:50',
            'vehicle_brand' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_BRAND,
            'vehicle_model' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_MODEL,
            'vehicle_variant' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_VARIANT,
            'vehicle_year' => 'nullable|' . \App\Support\VehicleFormat::yearRule(),
            'vehicle_type' => 'nullable|in:sedan,suv,mpv,jeep',
            'vehicle_km' => 'nullable|integer|min:0',
            'fuel_level' => 'nullable|in:e,quarter,half,three_quarter,f',
            'battery_note' => 'nullable|string|max:100',
            'checked_in_at' => 'nullable|date',
            'checked_out_at' => 'nullable|date',
            'notes' => 'nullable|string',
            'checklist_items' => 'nullable|array',
            'checklist_items.*.category' => 'required_with:checklist_items|in:pekerjaan,extra_service,perlengkapan',
            'checklist_items.*.label' => 'required_with:checklist_items|string|max:255',
            'checklist_items.*.is_checked' => 'nullable|boolean',
            'damage_marks' => 'nullable|array',
            'damage_marks.*.x_percent' => 'required_with:damage_marks|numeric|min:0|max:100',
            'damage_marks.*.y_percent' => 'required_with:damage_marks|numeric|min:0|max:100',
            'damage_marks.*.code' => 'required_with:damage_marks|in:C,B,P,G,M,OS',
            'damage_marks.*.note' => 'nullable|string|max:255',
        ];
    }

    private function extractSpkData(Request $request): array
    {
        $data = $request->only([
            'customer_name',
            'phone_number',
            'address',
            'vehicle_plate',
            'vehicle_vin',
            'vehicle_brand',
            'vehicle_model',
            'vehicle_variant',
            'vehicle_year',
            'vehicle_type',
            'vehicle_km',
            'fuel_level',
            'battery_note',
            'checked_in_at',
            'checked_out_at',
            'notes',
        ]);

        // Aplikasi mengirim jam dalam UTC (akhiran Z); disimpan sebagai jam aplikasi (Asia/Jakarta), bukan angka UTC apa adanya.
        foreach (['checked_in_at', 'checked_out_at'] as $key) {
            if (filled($data[$key] ?? null)) {
                $data[$key] = \Illuminate\Support\Carbon::parse($data[$key])->setTimezone(config('app.timezone'));
            }
        }

        return $data;
    }
}
