<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Mail\BookingWatcherAssignedMail;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingCancellationService;
use App\Services\BookingRescheduleService;
use App\Services\ServiceReminderService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class BookingController extends Controller
{
    /**
     * Bidang booking yang dikirim ke installer (audit tampilan installer, 2026-11-02). Installer hanya mengerjakan di lapangan, jadi
     * tidak menerima telepon pelanggan, nominal dan pembayaran, referral, voucher, partner, persetujuan, maupun data pembatalan.
     * Sebelumnya seluruh model Booking ikut terkirim dan hanya aplikasi yang memilih apa yang ditampilkan.
     */
    private const INSTALLER_DETAIL_FIELDS = [
        'id', 'booking_number', 'status', 'current_stage', 'secondary_stage', 'service_type',
        'product_kaca_film', 'product_ppf', 'ppf_area', 'ppf_exterior', 'ppf_interior', 'ppf_scope', 'product_detailing', 'product_premium_wash',
        'preferred_date', 'preferred_time', 'duration_days', 'end_date',
        'vehicle_size', 'vehicle_plate', 'vehicle_brand', 'vehicle_model', 'vehicle_variant', 'vehicle_color',
        'customer_name', 'notes',
    ];

    private const INSTALLER_LIST_FIELDS = [
        'id', 'booking_number', 'status', 'current_stage', 'service_type', 'preferred_date', 'duration_days', 'end_date',
        'vehicle_plate', 'vehicle_brand', 'vehicle_model', 'customer_name',
    ];

    /** Akun yang peran utamanya installer: mereka yang memakai tampilan installer di aplikasi (sama dengan staff.role di aplikasi). */
    private function isInstallerOnly(User $user): bool
    {
        return $user->primaryRoleName() === 'installer';
    }

    /**
     * Pelanggan yang ditampilkan: akunnya, atau kalau booking dibuat manual (tanpa akun) nama dan No. HP yang diisi di booking.
     * Akun yang sudah dihapus tidak digantikan data lama.
     *
     * @return ?array{id: ?int, name: string, phone_number: ?string}
     */
    private function customerContact(Booking $booking): ?array
    {
        if ($booking->customer) {
            return ['id' => $booking->customer->id, 'name' => $booking->customer->name, 'phone_number' => $booking->customer->phone_number];
        }

        return $booking->customer_id === null && filled($booking->customer_name)
            ? ['id' => null, 'name' => $booking->customer_name, 'phone_number' => $booking->phone_number]
            : null;
    }

    /** Bentuk ringkas satu booking untuk installer; $detail menambah produk, tim, dan SPK. */
    private function installerPayload(Booking $booking, bool $detail): array
    {
        $data = Arr::only($booking->toArray(), $detail ? self::INSTALLER_DETAIL_FIELDS : self::INSTALLER_LIST_FIELDS);

        // Nama pelanggan tanpa kontak; toko hanya nama.
        $customer = $this->customerContact($booking);
        $data['customer'] = $customer ? ['id' => $customer['id'], 'name' => $customer['name']] : null;
        $data['store'] = $booking->store ? ['id' => $booking->store->id, 'name' => $booking->store->name] : null;

        if (! $detail) {
            return $data;
        }

        $data['installers'] = $booking->installers->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'can_chat' => (bool) $i->pivot?->can_chat])->values()->all();
        $data['spk'] = $booking->spk ? ['id' => $booking->spk->id] : null;
        $data['film_product'] = $booking->filmProduct ? ['sku' => $booking->filmProduct->sku, 'name' => $booking->filmProduct->name] : null;
        $data['film_products'] = $booking->filmProducts->map(fn ($p) => [
            'position' => $p->position,
            'film_product' => $p->filmProduct ? ['sku' => $p->filmProduct->sku, 'name' => $p->filmProduct->name] : null,
        ])->values()->all();

        return $data;
    }

    /**
     * GET /api/staff/bookings
     * Scoping per role:
     * - super_admin/direksi          : semua booking, semua toko.
     * - store_manager (& role divisi
     *   lain yang punya store_id)     : booking toko sendiri saja — sama
     *                                   persis scoping BookingResource di
     *                                   Filament, supaya datanya konsisten.
     * - installer (Tim Instalasi)    : HANYA booking yang dirinya termasuk
     *                                   salah satu installer yang di-assign
     *                                   (bisa lebih dari 1 installer per
     *                                   booking), bukan seluruh booking toko.
     */
    public function index(Request $request)
    {
        $user = $request->user('api');

        if ($user->hasRole('partner')) {
            abort(403, 'Partner tidak punya akses ke booking toko.');
        }

        // without_spk: picker booking untuk membuat SPK -- staf SPK tanpa menu Booking tetap boleh.
        abort_unless($user->hasBookingAccess() || $request->boolean('without_spk'), 403, 'Akun ini tidak punya akses menu Booking.');

        $query = Booking::query()->with(['customer:id,name,phone_number', 'store:id,name', 'pendingRescheduleRequest', 'pendingCancellationRequest'])
            // Jumlah pesan customer yang belum dibaca staff (badge daftar).
            ->withCount(['messages as unread_count' => fn ($q) => $q->where('sender_type', 'customer')
                ->where('legacy_read', false)
                ->whereDoesntHave('reads', fn ($r) => $r->where('user_id', $user->id))])
            ->orderByDesc('preferred_date');

        // Pencarian (nomor booking, nama/telepon customer) & filter tanggal
        // (diminta 2026-10-02). date=today|week.
        $installerOnly = $this->isInstallerOnly($user);

        if ($request->filled('q')) {
            $term = '%' . addcslashes(trim($request->q), '%_\\') . '%';
            // Installer tidak mencari lewat nomor telepon (kontak pelanggan bukan datanya).
            $query->where(fn ($q) => $installerOnly
                ? $q->where('booking_number', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $term))
                : $q->where('booking_number', 'like', $term)
                    ->orWhere('customer_name', 'like', $term)
                    ->orWhere('phone_number', 'like', $term)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $term)->orWhere('phone_number', 'like', $term)));
        }
        // Urutan stabil antar halaman (2026-10-03): tiebreaker id; antrean
        // 'pending' diurutkan dari yang PALING LAMA menunggu (triase SLA).
        if ($request->status === 'pending') {
            $query->reorder('created_at', 'asc')->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }

        // Booking confirmed lewat tanggal & belum dikerjakan (deep-link pengingat
        // harian; sama dengan filter "Lewat tanggal" di Filament).
        if ($request->boolean('overdue')) {
            $query->where('status', 'confirmed')
                ->whereDate('preferred_date', '<', today())
                ->whereNull('current_stage')
                ->whereNull('secondary_stage');
        }

        // Pekerjaan multi-hari yang sedang berjalan ikut masuk (2026-10-03):
        // rentang preferred_date .. preferred_date + (duration_days - 1)
        // beririsan dengan hari/minggu ini (hari libur toko tidak dihitung,
        // jadi sedikit longgar -- lebih baik tampil daripada terlewat).
        if ($request->date === 'today' || $request->date === 'week') {
            $from = today()->toDateString();
            $to = ($request->date === 'today' ? today() : today()->addDays(6))->toDateString();
            $query->whereDate('preferred_date', '<=', $to)
                ->whereRaw('DATE_ADD(preferred_date, INTERVAL (COALESCE(duration_days, 1) - 1) DAY) >= ?', [$from]);
        }

        if ($user->hasRole('installer')) {
            $query->whereHas('installers', fn ($q) => $q->where('users.id', $user->id));
        } elseif (! $user->isFullAccess()) {
            $query->where('store_id', $user->store_id);
        }

        // 'progress' = gabungan pending+confirmed (belum selesai), supaya
        // mobile app bisa kasih filter sederhana "Progress" vs "Selesai"
        // tanpa perlu tahu detail status internalnya satu-satu.
        if ($request->status === 'progress') {
            $query->whereIn('status', ['pending', 'confirmed']);
        } elseif ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Dipakai mobile app buat picker booking saat bikin SPK baru --
        // cuma booking yang belum punya SPK sama sekali (lihat
        // Booking::spk(), 1 booking = 1 SPK).
        if ($request->boolean('without_spk')) {
            $query->doesntHave('spk');
        }

        $bookings = $query->paginate(20);

        return response()->json([
            'success' => true,
            // cancelled_by_type disembunyikan global ($hidden); staff perlu melihatnya. Installer hanya menerima bidang kerja.
            'data'    => $installerOnly
                ? collect($bookings->items())->map(fn (Booking $b) => $this->installerPayload($b, false))->all()
                : collect($bookings->items())->each->makeVisible('cancelled_by_type')->each->append('booking_category_label')->all(),
            'meta'    => [
                'current_page' => $bookings->currentPage(),
                'last_page'    => $bookings->lastPage(),
                'total'        => $bookings->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user('api');

        if ($user->hasRole('partner')) {
            abort(403, 'Partner tidak punya akses ke booking toko.');
        }

        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        $booking = Booking::with([
            'customer:id,name,phone_number',
            // install_capacity_per_day diikutkan supaya mobile app bisa
            // pre-fill default kapasitas saat approve (lihat modal
            // "Konfirmasi Booking" — nilainya tetap bisa diedit staff).
            'store:id,name,install_capacity_per_day',
            'installers:id,name',
            'watchers:id,name',
            // Gap UX diperbaiki 2026-09-25 (audit SPK) — SEBELUMNYA relasi
            // ini tidak diikutkan sama sekali, mobile tidak tahu booking
            // ini sudah punya SPK atau belum tanpa buka menu SPK terpisah
            // & cari manual (Filament sudah 1-klik lewat ini di
            // ViewBooking/EditBooking, mobile belum). Cuma id yang
            // dibutuhkan (dipakai buat rute "Lihat SPK").
            'spk:id,booking_id',
            'pendingRescheduleRequest',
            'pendingCancellationRequest',
            'filmProduct:id,sku,name',
            'filmProducts.filmProduct:id,sku,name',
        ])->findOrFail($id);

        if ($user->hasRole('installer')) {
            if (! $booking->installers->contains('id', $user->id)) {
                abort(403, 'Booking ini tidak ditugaskan ke akun ini.');
            }
        } elseif (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
            abort(403, 'Akun ini tidak punya akses ke booking toko lain.');
        }

        if ($this->isInstallerOnly($user)) {
            return response()->json(['success' => true, 'data' => $this->installerPayload($booking, true)]);
        }

        // Izin chat per installer (dipakai sheet Assignment di aplikasi).
        $booking->installers->each(fn ($i) => $i->setAttribute('can_chat', (bool) $i->pivot?->can_chat));

        $data = $booking->makeVisible('cancelled_by_type')->append('booking_category_label')->toArray();
        $data['customer'] = $this->customerContact($booking);

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * GET /api/staff/bookings/capacity-overview?days=14
     *
     * Ringkasan kapasitas instalasi N hari ke depan (default 14, maks 30)
     * untuk toko staff yang login — TIDAK terikat 1 booking tertentu,
     * beda dari capacityPreview() di bawah yang perlu {id} booking dulu.
     * Dibuat supaya staff bisa lihat toko sedang padat di tanggal mana
     * SEBELUM membuka booking pending tertentu dan memutuskan mau
     * approve tanggal berapa — sebelumnya sinyal kapasitas baru muncul
     * sebagai validasi SETELAH staff menekan "Konfirmasi", bukan sebagai
     * overview di awal (audit modul Booking Instalasi 2026-09-25, gap
     * "standar enterprise" — Filament sudah punya ini secara implisit
     * lewat ->defaultGroup('preferred_date') di tabel, mobile belum).
     *
     * Full-access (super_admin/direksi) WAJIB kirim ?store_id= — mereka
     * tidak terikat 1 toko, dan mobile app belum punya picker toko untuk
     * kasus ini (tidak dirender di UI staff full-access untuk saat ini,
     * endpoint tetap benar/lengkap kalau suatu saat dipakai).
     */
    public function capacityOverview(Request $request)
    {
        $user = $request->user('api');

        if ($user->hasRole('partner')) {
            abort(403, 'Partner tidak punya akses ke booking toko.');
        }

        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        $storeId = $user->isFullAccess() ? $request->integer('store_id') : $user->store_id;

        if (! $storeId) {
            abort(422, 'Toko tidak diketahui — sertakan store_id.');
        }

        $store = \App\Models\Store::find($storeId);

        if (! $store) {
            abort(404, 'Toko tidak ditemukan.');
        }

        $request->validate([
            'days' => 'sometimes|integer|min:1|max:30',
        ]);

        $days = $request->filled('days') ? (int) $request->days : 14;

        $today = \Illuminate\Support\Carbon::today();
        $dates = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $today->copy()->addDays($i);

            if ($store->isClosedOn($day)) {
                $dates[] = ['date' => $day->toDateString(), 'closed' => true];

                continue;
            }

            // 'pending' juga dihitung terpisah di sini (used cuma
            // 'confirmed', SAMA seperti confirmedOverlapCount()) — supaya
            // staff bisa lihat ada berapa lead yang MASIH minta tanggal
            // ini (belum tentu kepakai semua, bisa saja hangus/pindah
            // tanggal saat triase), bukan disamakan dengan slot yang
            // sudah pasti terpakai.
            $used = Booking::confirmedOverlapCount($storeId, $day);
            $pending = Booking::where('store_id', $storeId)
                ->where('status', 'pending')
                ->whereDate('preferred_date', $day)
                ->count();

            $dates[] = [
                'date'             => $day->toDateString(),
                'closed'           => false,
                'used'             => $used,
                // Redesain 2026-09-25 — dibaca dari capacityForDate() (ikut
                // StoreCapacityOverride kalau ada), bukan langsung
                // install_capacity_per_day mentah lagi, supaya override
                // yang diatur lewat Kalender Kapasitas ikut tercermin di
                // strip mobile ini.
                'default_capacity' => Booking::capacityForDate($storeId, $day),
                'pending_count'    => $pending,
                // Fase 2: 'used'/'default_capacity' di atas = kapasitas HARIAN layanan berat (PPF/kaca film).
                // Layanan ringan (detailing/premium wash) dihitung per slot jam di sini.
                'light_slots'      => Booking::lightSlotAvailability($storeId, $day),
                'installers'       => collect(app(\App\Services\InstallerAvailabilityService::class)->forDate($storeId, $day))->only(['total', 'available'])->all(),
            ];
        }

        return response()->json(['success' => true, 'data' => $dates]);
    }

    /**
     * GET /api/staff/bookings/{id}/materials
     * "Bahan terpakai" satu booking (Fase 2 rombakan alur, 2026-11-28): memo barang (bahan baku dan barang habis pakai) dan pemakaian roll PPF/WF
     * ditampilkan di satu tempat. Keduanya tetap dua jalur terpisah; ini hanya tampilan gabungan, terikat ke booking (memo lewat booking atau
     * SPK-nya, roll lewat SPK atau booking).
     */
    public function materials(Request $request, int $id)
    {
        $user = $request->user('api');

        abort_if($user->hasRole('partner'), 403, 'Partner tidak punya akses ke booking toko.');
        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        $booking = Booking::with(['installers:id', 'spk:id,booking_id'])->findOrFail($id);

        if ($user->hasRole('installer')) {
            abort_unless($booking->installers->contains('id', $user->id), 403, 'Booking ini tidak ditugaskan ke akun ini.');
        } elseif (! $user->isFullAccess()) {
            abort_unless($booking->store_id === $user->store_id, 403, 'Akun ini tidak punya akses ke booking toko lain.');
        }

        $spkId = $booking->spk?->id;

        $memos = \App\Models\MaterialMemo::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('booking_id', $booking->id)->when($spkId, fn ($inner) => $inner->orWhere('spk_id', $spkId)))
            ->with('items')
            ->orderBy('id')
            ->get()
            ->map(fn ($memo) => [
                'id' => $memo->id,
                'memo_number' => $memo->memo_number,
                'status' => $memo->flow === \App\Models\MaterialMemo::FLOW_REQUEST
                    ? (\App\Models\MaterialMemo::REQUEST_STATUS_LABELS[$memo->request_status] ?? $memo->request_status)
                    : 'Langsung',
                'items' => $memo->items->map(fn ($item) => [
                    'name' => $item->item_name,
                    'unit' => $item->unit,
                    'qty_taken' => (float) $item->qty_taken,
                    'qty_used' => $item->qty_used === null ? null : (float) $item->qty_used,
                    'meters_used' => $item->meters_used === null ? null : (float) $item->meters_used,
                    'car_part' => $item->car_part,
                ])->values()->all(),
            ])->values()->all();

        $usages = \App\Models\ScrollCodeUsage::query()
            ->where(fn ($q) => $q->where('booking_id', $booking->id)->when($spkId, fn ($inner) => $inner->orWhere('spk_id', $spkId)))
            ->with(['scrollCode:id,code,film_product_id', 'scrollCode.filmProduct:id,sku,name', 'user:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn ($usage) => [
                'id' => $usage->id,
                'roll_code' => $usage->scrollCode?->code,
                'product' => $usage->scrollCode?->filmProduct ? "{$usage->scrollCode->filmProduct->sku} — {$usage->scrollCode->filmProduct->name}" : null,
                'meters' => (float) $usage->meters,
                'note' => $usage->note,
                'by' => $usage->user?->name,
            ])->values()->all();

        return response()->json(['success' => true, 'data' => [
            'memos' => $memos,
            'roll_usages' => $usages,
            'roll_meters_total' => round(collect($usages)->sum('meters'), 2),
        ]]);
    }

    /**
     * GET /api/staff/bookings/{id}/capacity-preview?duration_days=3
     *
     * Daftar tanggal (TERMASUK hari libur, ditandai closed=true) untuk
     * rentang lama pengerjaan tertentu — hari libur cuma ditampilkan
     * sebagai konteks (kenapa ada lompatan tanggal), tidak ikut divalidasi
     * kapasitas. Tanggal kerja disertai berapa slot sudah terpakai
     * (booking 'confirmed' lain) dan kapasitas tanggal itu (redesain
     * 2026-09-25: dari Booking::capacityForDate(), BUKAN lagi 1 angka
     * default polos) — MURNI informasi buat staff sebelum tap "Konfirmasi",
     * tidak ada input kapasitas lagi di sisi klien (lihat catatan lengkap
     * di confirm() & Booking::capacityForDate()).
     */
    public function capacityPreview(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        $request->validate([
            'duration_days' => 'sometimes|integer|min:1|max:14',
        ]);

        $durationDays = $request->filled('duration_days')
            ? (int) $request->duration_days
            : ($booking->duration_days ?? $booking->effective_duration_days);

        $walk = Booking::calendarWalkWithClosedDays($booking->store_id, $booking->preferred_date->copy(), $durationDays);

        $isLight = $booking->isLightOnly();

        $dates = collect($walk['dates'])->map(function (array $row) use ($booking, $isLight) {
            if ($row['closed']) {
                return ['date' => $row['date'], 'closed' => true];
            }

            $day = \Illuminate\Support\Carbon::parse($row['date']);

            return [
                'date'             => $row['date'],
                'closed'           => false,
                'used'             => Booking::confirmedOverlapCount($booking->store_id, $day, $booking->id),
                'default_capacity' => Booking::capacityForDate($booking->store_id, $day),
                'light_slots'      => $isLight ? Booking::lightSlotAvailability($booking->store_id, $day, $booking->id) : null,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data'    => $dates,
            'meta'    => ['complete' => $walk['complete']],
        ]);
    }

    /** Hanya staf toko yang punya menu Booking boleh membuat booking; installer dan partner tidak. */
    private function assertCanCreateBooking(User $user): void
    {
        abort_unless($user->canAccessStaffArea() && $user->hasBookingMenu() && ! $user->hasRole('partner') && ! $this->isInstallerOnly($user), 403, 'Akun ini tidak bisa membuat booking.');
    }

    /**
     * GET /api/staff/bookings/returning-customers?q=
     * Pelanggan lama untuk mengisi form Buat Booking: pencarian dan isinya sama dengan "Pelanggan lama" di panel (ReturningCustomerLookup).
     */
    public function returningCustomers(Request $request)
    {
        $user = $request->user('api');

        $this->assertCanCreateBooking($user);

        $rows = \App\Support\ReturningCustomerLookup::search((string) $request->query('q', ''), $user->isFullAccess() ? null : (int) $user->store_id);

        return response()->json([
            'success' => true,
            'data' => array_map(fn (array $row) => ['label' => \App\Support\ReturningCustomerLookup::label($row)] + \Illuminate\Support\Arr::except($row, ['last_at']), $rows),
        ]);
    }

    /**
     * GET /api/staff/bookings/film-product-options?services[]=ppf&ppf_exterior=1&ppf_interior=0&ppf_scope=partial
     * Bagian kendaraan yang boleh diberi produk (sama dengan "Produk per Bagian" di panel, lewat BookingResource::partOptions) dan daftar
     * produk aktif per jenisnya, untuk form Buat Booking di aplikasi. Bagian bergantung pada layanan, cakupan PPF, dan Eksterior/Interior.
     */
    public function filmProductOptions(Request $request)
    {
        $this->assertCanCreateBooking($request->user('api'));

        $serviceKeys = array_keys(\App\Models\BookingServiceType::FLAGS);
        $services = array_values(array_intersect((array) $request->query('services', []), $serviceKeys));
        $wantsPpf = in_array('ppf', $services, true);
        $interior = $wantsPpf && $request->boolean('ppf_interior');
        $exterior = $wantsPpf && ($request->boolean('ppf_exterior') || ! $interior);
        $scope = $exterior ? $request->query('ppf_scope') : null;

        $parts = [];
        foreach (\App\Filament\Resources\BookingResource::partOptions($services, $scope, $exterior, $interior) as $group => $labels) {
            foreach (array_values($labels) as $label) {
                $parts[] = ['position' => $label, 'group' => $group, 'product_type' => \App\Filament\Resources\BookingResource::productTypeForPart($label)];
            }
        }

        $products = \App\Models\FilmProduct::query()->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'product_type'])
            ->groupBy('product_type')
            ->map(fn ($rows) => $rows->map(fn ($p) => ['id' => $p->id, 'label' => "{$p->sku} — {$p->name}"])->values());

        return response()->json(['success' => true, 'data' => ['parts' => $parts, 'products' => (object) $products->all()]]);
    }

    /**
     * POST /api/staff/bookings
     * Staf membuat booking untuk pelanggan yang datang atau menghubungi langsung (walk-in atau WhatsApp), tanpa akun aplikasi
     * (2026-11-27, permintaan pemilik; sebelumnya hanya lewat panel). Aturannya sama dengan panel (CreateBooking) dan jalur pelanggan: tanggal
     * tidak boleh lampau, toko harus buka, dan bila langsung dikonfirmasi kapasitas (layanan berat) atau slot jam (layanan ringan) dicek di
     * bawah kunci toko. Pelanggan tidak ditautkan ke akun (sama seperti booking manual di panel). Produk per bagian diisi kemudian di panel.
     *
     * Body: source (walk_in|whatsapp), customer_name, phone_number, services[], ppf_exterior/ppf_interior/ppf_scope (bila PPF), preferred_date,
     * preferred_time (wajib untuk layanan ringan yang langsung dikonfirmasi), kendaraan (opsional), notes, confirm (bawaan true), store_id (akses penuh).
     */
    public function store(Request $request)
    {
        $user = $request->user('api');

        $this->assertCanCreateBooking($user);

        $serviceKeys = array_keys(\App\Models\BookingServiceType::FLAGS);

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'source' => 'required|in:walk_in,whatsapp',
            // Kategori (Penjualan, Giveaway, Maintenance); hanya peran berwenang yang boleh selain Penjualan (dicek di bawah).
            'booking_category' => 'sometimes|nullable|in:' . implode(',', array_keys(Booking::CATEGORIES)),
            'store_id' => [$user->isFullAccess() ? 'required' : 'nullable', 'exists:stores,id,is_active,1'],
            'customer_name' => 'required|string|max:255',
            'phone_number' => 'required|string|max:50',
            'services' => 'required|array|min:1|max:' . count($serviceKeys),
            'services.*' => 'required|string|distinct|in:' . implode(',', $serviceKeys),
            'ppf_exterior' => 'sometimes|boolean',
            'ppf_interior' => 'sometimes|boolean',
            'ppf_scope' => 'nullable|in:' . Booking::PPF_SCOPE_FULL_BODY . ',' . Booking::PPF_SCOPE_PARTIAL,
            'preferred_date' => 'required|date|after_or_equal:today',
            'preferred_time' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:2000',
            'confirm' => 'sometimes|boolean',
            // Produk per bagian (opsional), sama dengan "Produk per Bagian" di panel. Produk pertama menjadi produk utama booking.
            'film_products' => 'sometimes|array|max:20',
            'film_products.*.position' => 'required|string|max:120',
            'film_products.*.film_product_id' => 'required|integer',
            // Kendaraan: opsional, istilah dan batas sama dengan SPK dan Memo (VehicleFormat).
            'vehicle_plate' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_PLATE,
            'vehicle_brand' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_BRAND,
            'vehicle_model' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_MODEL,
            'vehicle_variant' => 'nullable|string|max:' . \App\Support\VehicleFormat::MAX_VARIANT,
            'vehicle_color' => 'nullable|string|max:40',
            'vehicle_year' => 'nullable|' . \App\Support\VehicleFormat::yearRule(),
            'vehicle_size' => 'nullable|in:' . implode(',', \App\Models\CustomerVehicle::SIZES),
            'vehicle_power' => 'nullable|' . \App\Support\VehicleFormat::powerRule(),
        ]);

        $validator->after(function ($v) use ($request) {
            $plate = $request->input('vehicle_plate');

            if (filled($plate) && ! \App\Models\CustomerVehicle::isValidPlate(\App\Models\CustomerVehicle::normalizePlate((string) $plate))) {
                $v->errors()->add('vehicle_plate', 'Format plat nomor tidak valid. Contoh: B 1234 ABC.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Data yang dikirim tidak valid.', 'errors' => $validator->errors()], 422);
        }

        $category = $request->input('booking_category') ?: Booking::CATEGORY_PENJUALAN;

        if ($category !== Booking::CATEGORY_PENJUALAN && ! $user->canSetBookingCategory()) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak bisa memilih kategori Giveaway atau Maintenance.'], 403);
        }

        $storeId = $user->isFullAccess() ? (int) $request->input('store_id') : (int) $user->store_id;
        $store = $storeId ? \App\Models\Store::find($storeId) : null;

        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Akun ini tidak terikat ke toko, jadi booking tidak bisa dibuat.'], 422);
        }

        $date = Carbon::parse($request->input('preferred_date'))->startOfDay();

        if ($store->isClosedOn($date)) {
            return response()->json(['success' => false, 'message' => 'Toko tutup di tanggal itu (libur mingguan atau tanggal diblokir). Pilih tanggal lain.', 'errors' => ['preferred_date' => ['Toko tutup.']]], 422);
        }

        // Layanan: urutan tetap supaya service_type konsisten. PPF Full Body (Eksterior) otomatis menyertakan Detailing dan Premium Wash, seperti di panel.
        $selected = collect($serviceKeys)->filter(fn (string $key) => in_array($key, $request->input('services'), true))->values();
        $wantsPpf = $selected->contains('ppf');
        $exterior = $wantsPpf && ($request->boolean('ppf_exterior') || ! $request->boolean('ppf_interior'));
        $interior = $wantsPpf && $request->boolean('ppf_interior');
        $scope = $wantsPpf && $exterior ? $request->input('ppf_scope') : null;

        if ($scope === Booking::PPF_SCOPE_FULL_BODY) {
            $selected = collect($serviceKeys)->filter(fn (string $key) => $selected->contains($key) || in_array($key, ['detailing', 'premium_wash'], true))->values();
        }

        $flags = [];
        foreach (\App\Models\BookingServiceType::FLAGS as $key => $column) {
            $flags[$column] = $selected->contains($key);
        }
        $flags['ppf_exterior'] = $exterior;
        $flags['ppf_interior'] = $interior;

        // Produk per bagian: bagian harus sesuai layanan yang dipilih, tidak dobel, dan produknya aktif dan sejenis dengan bagiannya.
        $filmRows = collect($request->input('film_products', []))->values();

        if ($filmRows->isNotEmpty()) {
            $allowed = collect(\App\Filament\Resources\BookingResource::partOptions($request->input('services'), $scope, $exterior, $interior))->flatten()->all();

            if ($filmRows->pluck('position')->duplicates()->isNotEmpty()) {
                return response()->json(['success' => false, 'message' => 'Satu bagian hanya boleh punya satu produk.', 'errors' => ['film_products' => ['Bagian dobel.']]], 422);
            }

            if (\App\Filament\Resources\BookingResource::fullBodyRowMissing($scope, $filmRows->pluck('position'))) {
                return response()->json(['success' => false, 'message' => \App\Filament\Resources\BookingResource::FULL_BODY_ROW_REQUIRED, 'errors' => ['film_products' => ['Baris Full Body belum diisi.']]], 422);
            }

            $products = \App\Models\FilmProduct::whereIn('id', $filmRows->pluck('film_product_id'))->where('is_active', true)->get()->keyBy('id');

            foreach ($filmRows as $row) {
                $product = $products->get((int) $row['film_product_id']);

                if (! in_array($row['position'], $allowed, true)) {
                    return response()->json(['success' => false, 'message' => 'Bagian "' . $row['position'] . '" tidak sesuai dengan layanan yang dipilih.', 'errors' => ['film_products' => ['Bagian tidak sesuai.']]], 422);
                }

                if (! $product) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan atau sudah nonaktif.', 'errors' => ['film_products' => ['Produk tidak valid.']]], 422);
                }

                if ($product->product_type !== \App\Filament\Resources\BookingResource::productTypeForPart($row['position'])) {
                    return response()->json(['success' => false, 'message' => 'Produk ' . $product->name . ' bukan untuk bagian "' . $row['position'] . '".', 'errors' => ['film_products' => ['Jenis produk tidak cocok.']]], 422);
                }
            }
        }

        $serviceType = $selected->map(fn (string $key) => \App\Models\BookingServiceType::labelFor($key))->implode(', ');
        $lightOnly = Booking::flagsAreLightOnly($flags);
        $confirm = $request->boolean('confirm', true);

        // Booking yang sama (nomor telepon, toko, tanggal, layanan) yang masih aktif tidak dibuat dua kali.
        $duplicate = Booking::where('phone_number', $request->input('phone_number'))
            ->where('store_id', $storeId)
            ->whereDate('preferred_date', $date->toDateString())
            ->where('service_type', $serviceType)
            ->whereIn('status', ['pending', 'confirmed'])
            ->first();

        if ($duplicate) {
            return response()->json(['success' => false, 'message' => "Booking yang sama (#{$duplicate->booking_number}) sudah ada di toko dan tanggal ini."], 422);
        }

        $attributes = [
            'source' => $request->input('source'),
            'booking_category' => $category,
            'status' => $confirm ? 'confirmed' : 'pending',
            'customer_name' => trim($request->input('customer_name')),
            'phone_number' => trim($request->input('phone_number')),
            'store_id' => $storeId,
            'service_type' => $serviceType,
            'preferred_date' => $date->toDateString(),
            'preferred_time' => $request->input('preferred_time'),
            'ppf_scope' => $scope,
            'notes' => $request->input('notes'),
            'vehicle_plate' => filled($request->input('vehicle_plate'))
                ? \App\Models\CustomerVehicle::formatPlate(\App\Models\CustomerVehicle::normalizePlate((string) $request->input('vehicle_plate')))
                : null,
            'vehicle_brand' => $request->input('vehicle_brand'),
            'vehicle_model' => $request->input('vehicle_model'),
            'vehicle_variant' => $request->input('vehicle_variant'),
            'vehicle_color' => $request->input('vehicle_color'),
            'vehicle_year' => $request->input('vehicle_year'),
            'vehicle_size' => $request->input('vehicle_size'),
            'vehicle_power' => $request->input('vehicle_power'),
        ] + $flags;

        $booking = DB::transaction(function () use ($attributes, $confirm, $lightOnly, $storeId, $date, $request, $filmRows) {
            if ($confirm) {
                // Langsung dikonfirmasi: kapasitas atau slot jam dicek di bawah kunci toko, sama dengan panel dan konfirmasi di aplikasi.
                if ($lightOnly) {
                    $problem = Booking::lightSlotProblem($storeId, $date, $request->input('preferred_time'), null, true, true);

                    if ($problem) {
                        abort(response()->json(['success' => false, 'message' => $problem, 'errors' => ['preferred_time' => [$problem]]], 422));
                    }
                } else {
                    $durationDays = Booking::defaultDurationDays((bool) $attributes['product_ppf'], (bool) $attributes['ppf_exterior'], (bool) $attributes['ppf_interior']);
                    $full = Booking::fullDatesInRangeLocked($storeId, $date, $durationDays);

                    if (! empty($full)) {
                        abort(response()->json([
                            'success' => false,
                            'message' => 'Kapasitas toko penuh di tanggal: ' . implode(', ', $full) . '. Pilih tanggal lain, atau simpan sebagai belum dikonfirmasi.',
                            'errors' => ['preferred_date' => ['Tanggal penuh.']],
                        ], 422));
                    }
                }
            }

            $created = Booking::create($attributes);

            foreach ($filmRows as $row) {
                $created->filmProducts()->create(['position' => $row['position'], 'film_product_id' => (int) $row['film_product_id']]);
            }

            // Produk pertama menjadi produk utama booking (laporan, Memo Barang, penjualan), sama dengan panel.
            \App\Filament\Resources\BookingResource::syncMainProduct($created);

            return $created;
        });

        return response()->json([
            'success' => true,
            'message' => $confirm ? 'Booking dibuat dan dikonfirmasi.' : 'Booking dibuat, menunggu konfirmasi.',
            'data' => ['id' => $booking->id, 'booking_number' => $booking->booking_number, 'status' => $booking->status],
        ], 201);
    }

    /**
     * POST /api/staff/bookings/{id}/confirm
     *
     * Approve booking dari 'pending' ke 'confirmed' langsung dari mobile
     * app — sebelumnya cuma bisa lewat Filament (BookingResource), store
     * manager sekarang bisa approve on the spot dari HP. Dicek kapasitas
     * slot instalasi toko dulu (Booking::fullDatesInRange()) — SAMA PERSIS
     * seperti pengecekan di Filament (CreateBooking/EditBooking) — supaya
     * jalur mobile ini tidak jadi celah buat lolos over-booking tim
     * instalasi. Installer & partner tidak boleh approve, sama seperti
     * assignment (lihat authorizeManage()).
     *
     * Redesain 2026-09-25 — TIDAK ADA LAGI payload 'capacities' yang wajib
     * dikirim klien: kapasitas sekarang dibaca otomatis dari
     * Booking::capacityForDate() (satu sumber kebenaran, dikelola lewat
     * Kalender Kapasitas), bukan lagi diketik ulang staff tiap approve —
     * sebelumnya staff bisa isi angka berbeda-beda untuk tanggal yang
     * sama tanpa sistem menegur.
     */
    public function confirm(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        $request->validate([
            // Staff boleh sesuaikan lama pengerjaan saat approve (mis. tahu
            // dari konsultasi customer ternyata butuh lebih/kurang dari
            // default) — sama seperti field "Lama Pengerjaan" di Filament.
            'duration_days' => 'sometimes|integer|min:1|max:14',
        ]);

        return DB::transaction(function () use ($booking, $request) {
            // Lock row booking-nya — dua staff dobel-tap "Konfirmasi"
            // nyaris bersamaan (mis. sinyal lemah, tap ulang karena
            // dikira gagal) tidak boleh dua-duanya lolos cek status
            // 'pending' sebelum salah satu commit.
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'pending') {
                abort(422, "Booking ini sudah berstatus \"{$locked->status}\", tidak bisa dikonfirmasi lagi.");
            }

            // Pengajuan jadwal ulang dari pelanggan harus diputuskan dulu: konfirmasi mengunci tanggal di kalender toko, jadi harus memakai tanggal final.
            if ($locked->rescheduleRequests()->where('status', 'pending')->exists()) {
                abort(422, Booking::PENDING_RESCHEDULE_BLOCKS_CONFIRM);
            }

            // Tanggal yang sudah lewat tidak boleh dikonfirmasi (diperbaiki
            // 2026-10-02) -- booking pending lama bisa tertinggal dan
            // dikonfirmasi seolah masih valid.
            if ($locked->preferred_date->copy()->startOfDay()->lt(today())) {
                abort(422, 'Tanggal booking ini sudah lewat. Ubah jadwalnya dulu (tombol "Ubah Jadwal"), atau batalkan booking ini.');
            }

            $durationDays = $request->filled('duration_days')
                ? (int) $request->duration_days
                : $locked->duration_days;

            // Kunci baris toko SEBELUM menghitung kapasitas (diperbaiki
            // 2026-10-02) -- lock di booking di atas cuma melindungi booking
            // ini sendiri; dua staff mengonfirmasi 2 booking BERBEDA di
            // tanggal yang sisa 1 slot sama-sama membaca hitungan yang
            // belum saling melihat dan sama-sama lolos (over-booking).
            // Urutan lock selalu booking -> toko di semua jalur.
            \App\Models\Store::whereKey($locked->store_id)->lockForUpdate()->first();

            if ($locked->isLightOnly()) {
                // Layanan ringan (Fase 2): cek slot jam, bukan kapasitas harian berat (jam kosong pada data lama dilewati).
                $problem = Booking::lightSlotProblem((int) $locked->store_id, $locked->preferred_date->copy(), $locked->preferred_time, $locked->id, true, false);

                if ($problem) {
                    abort(422, $problem);
                }
            } else {
                $fullDates = Booking::fullDatesInRange(
                    $locked->store_id,
                    $locked->preferred_date->copy(),
                    $durationDays,
                    excludeBookingId: $locked->id,
                );

                if (! empty($fullDates)) {
                    abort(422, 'Kapasitas instalasi toko sudah penuh di tanggal: ' . implode(', ', $fullDates) . '. Pilih tanggal lain, sesuaikan kapasitas lewat Kalender Kapasitas, atau selesaikan/batalkan booking lain yang bentrok dulu.');
                }
            }

            $locked->update([
                'status'        => 'confirmed',
                'duration_days' => $durationDays,
            ]);

            // Peringatan ketersediaan installer (hanya informasi, tidak memblokir): booking berat aktif pada hari mulai
            // lebih banyak daripada installer yang masuk kerja hari itu.
            $warnings = [];

            try {
                if ($warning = $locked->installerShortageWarning()) {
                    $warnings[] = $warning;
                }

                foreach ($locked->installerSkillWarnings() as $skillWarning) {
                    $warnings[] = $skillWarning;
                }
            } catch (\Throwable $e) {
                // Peringatan hanya tambahan: kegagalan menghitungnya tidak boleh menggagalkan konfirmasi yang sudah tersimpan.
                report($e);
            }

            return response()->json([
                'success'  => true,
                'data'     => $locked->fresh(),
                'message'  => 'Booking dikonfirmasi.',
                'warnings' => $warnings,
            ]);
        });
    }

    /**
     * POST /api/staff/bookings/{id}/cancel
     *
     * Batalkan booking dari mobile app — sebelumnya cuma bisa lewat
     * Filament, staff toko harus buka admin panel dari browser buat
     * urusan operasional yang sebenarnya sering terjadi (customer minta
     * reschedule total, salah input). Bisa dari status 'pending' maupun
     * 'confirmed' — booking 'confirmed' yang dibatalkan otomatis melepas
     * slot kapasitasnya (Booking::confirmedOverlapCount() cuma hitung
     * status 'confirmed', jadi begitu status berubah slot langsung
     * kebuka lagi tanpa perlu proses tambahan). Installer & partner
     * tidak boleh, sama seperti assignment (lihat authorizeManage()).
     *
     * Otorisasi "Void" (audit Majoo vs Ginnva, "Toggle Void sbg
     * permission terpisah") -- keputusan user 2026-09-22: cuma
     * store_manager & full-access (super_admin/direksi) yang boleh
     * membatalkan booking, staff toko biasa TIDAK -- sama gate yang
     * dipasang di BookingResource::quickCancel() versi Filament, supaya
     * staff tidak bisa akali batasan itu lewat mobile app. SENGAJA
     * dicek terpisah dari authorizeManage() (bukan diketatkan di sana)
     * karena method itu dipakai bersama utk assignment yang memang
     * masih boleh diakses staff biasa.
     */
    public function cancel(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! $user->isFullAccess() && ! $user->isStoreManager()) {
            abort(403, 'Cuma Store Manager atau akses penuh yang bisa membatalkan booking.');
        }

        // Alasan wajib untuk booking yang sudah confirmed (keputusan
        // 2026-10-02) -- slot & kemungkinan DP sudah terlibat.
        $request->validate([
            'reason' => [$booking->status === 'confirmed' ? 'required' : 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Alasan pembatalan wajib diisi untuk booking yang sudah dikonfirmasi.']);

        return DB::transaction(function () use ($booking, $request, $user) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if (in_array($locked->status, ['completed', 'cancelled'], true)) {
                abort(422, "Booking ini sudah berstatus \"{$locked->status}\", tidak bisa dibatalkan.");
            }

            $locked->cancelWith('staff', $user->id, $request->input('reason'));

            // Keputusan atasan 2026-09-19 (Topik 2, "Keputusan-PPN-DP-
            // Produk-Stok-Ginnva.docx"): DP dikembalikan PENUH kalau
            // booking dibatalkan -- no-op kalau tidak punya DP sama sekali.
            app(\App\Services\DownPaymentService::class)
                ->refundAllOnCancellation($locked->id, $user->id);

            return response()->json([
                'success' => true,
                'data'    => $locked->fresh(),
                'message' => 'Booking dibatalkan.',
            ]);
        });
    }

    /**
     * POST /api/staff/bookings/{id}/no-show  (Fase 3C pengerjaan ulang booking, 2026-10-19)
     *
     * Pelanggan terkonfirmasi tidak datang. Dicatat sebagai pembatalan (status 'cancelled': slot kapasitas langsung terlepas,
     * DP dikembalikan penuh lewat alur batal yang sudah ada) dengan penanda no_show_at supaya laporan bisa menghitung tingkat
     * tidak-datang. Hanya Store Manager / akses penuh (sama seperti membatalkan), hanya booking confirmed yang tanggalnya
     * hari ini atau sudah lewat, dan belum ada pengerjaan yang dimulai (pelanggan yang datang bukan no-show).
     */
    public function noShow(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! $user->isFullAccess() && ! $user->isStoreManager()) {
            abort(403, 'Cuma Store Manager atau akses penuh yang bisa menandai pelanggan tidak datang.');
        }

        return DB::transaction(function () use ($booking, $user) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'confirmed') {
                abort(422, 'Hanya booking yang sudah dikonfirmasi yang bisa ditandai tidak datang.');
            }

            if ($locked->preferred_date->copy()->startOfDay()->gt(today())) {
                abort(422, 'Tanggal booking belum tiba, jadi belum bisa ditandai tidak datang.');
            }

            if ($locked->hasWorkStarted()) {
                abort(422, 'Pengerjaan sudah dimulai, jadi booking ini tidak bisa ditandai tidak datang.');
            }

            $locked->cancelWith('staff', $user->id, 'Pelanggan tidak datang (no-show)');
            $locked->forceFill(['no_show_at' => now()])->saveQuietly();

            app(\App\Services\DownPaymentService::class)
                ->refundAllOnCancellation($locked->id, $user->id);

            return response()->json([
                'success' => true,
                'data'    => $locked->fresh(),
                'message' => 'Booking ditandai pelanggan tidak datang dan dibatalkan.',
            ]);
        });
    }

    /**
     * POST /api/staff/bookings/{id}/complete
     *
     * Ditandai staff toko saat customer selesai bayar di toko — MURNI
     * penanda status, tidak ada input apa pun lagi (tidak nominal
     * transaksi, kode referral, maupun voucher). Nominal transaksi & kode
     * referral partner sekarang diisi bareng lewat aksi "Proses Referral"
     * di Filament (BookingResource) saat memang dibutuhkan, dan voucher
     * fisik di-assign staff lewat VoucherResource — keduanya lepas total
     * dari penyelesaian booking di mobile app.
     */
    public function complete(Request $request, int $id)
    {
        $user = $request->user('api');

        if ($user->hasRole('partner') || $user->hasRole('installer')) {
            abort(403, 'Akun ini tidak punya akses untuk menyelesaikan booking.');
        }

        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        $booking = Booking::findOrFail($id);

        if (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
            abort(403, 'Akun ini tidak punya akses ke booking toko lain.');
        }

        // Guard + lock (diperbaiki 2026-10-02) -- sebelumnya booking
        // 'cancelled' bisa di-"selesai"-kan dan endpoint bisa dipanggil
        // ulang. Simetris dengan cancel() di atas.
        return DB::transaction(function () use ($booking) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            // Hanya confirmed -> completed (keputusan 2026-10-02): booking
            // pending belum pernah lolos cek kapasitas.
            if ($locked->status !== 'confirmed') {
                abort(422, $locked->status === 'pending'
                    ? 'Konfirmasi booking dulu sebelum menandainya selesai.'
                    : "Booking ini sudah berstatus \"{$locked->status}\", tidak bisa diselesaikan.");
            }

            if ($blocker = $locked->completionBlocker()) {
                abort(422, $blocker);
            }

            $locked->update([
                'status'             => 'completed',
                'current_stage'      => 'completed',
            ]);

            return response()->json([
                'success' => true,
                'data'    => $locked->fresh(),
                'message' => 'Booking selesai.',
            ]);
        });
    }

    /**
     * POST /api/staff/bookings/{id}/stage-correction
     * Koreksi tahap yang salah ditandai (keputusan 2026-10-06): hanya Store
     * Manager/akses penuh, booking confirmed, alasan wajib. Menulis kolom langsung
     * (urutan maju-saja tidak berlaku), tercatat di log aktivitas, TIDAK
     * mengirim push ke customer.
     */
    public function correctStage(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! $user->isFullAccess() && ! $user->isStoreManager()) {
            abort(403, 'Cuma Store Manager atau akses penuh yang bisa mengoreksi tahap.');
        }

        $data = $request->validate([
            'stage'  => 'required|string',
            'reason' => 'required|string|max:500',
        ], ['reason.required' => 'Alasan koreksi wajib diisi.']);

        return DB::transaction(function () use ($booking, $data, $user) {
            $locked = Booking::where('id', $booking->id)->lockForUpdate()->first();

            if ($locked->status !== 'confirmed') {
                abort(422, 'Tahap hanya bisa dikoreksi pada booking yang sedang dikerjakan (confirmed).');
            }

            $stage = $data['stage'];
            $both = $locked->product_kaca_film && $locked->product_ppf;

            $reset = in_array($stage, ['reset_main', 'reset_secondary'], true);

            if ($reset) {
                // "Belum mulai": kosongkan track (booking salah tandai bisa kembali
                // dijadwal ulang & tidak ikut dianggap sudah dikerjakan).
                if ($stage === 'reset_secondary' && ! $both) {
                    abort(422, 'Track PPF terpisah hanya ada pada booking Kaca Film + PPF.');
                }
                $column = $stage === 'reset_main' ? 'current_stage' : 'secondary_stage';
                $target = null;
            } else {
                if ($stage === 'completed' || ! in_array($stage, $locked->stageSequenceFor(Booking::stageColumnFor($both, $stage)), true)) {
                    abort(422, 'Tahap tidak valid untuk booking ini.');
                }
                $column = Booking::stageColumnFor($both, $stage);
                $target = $stage;

                // Koreksi ke QC wajib prasyarat yang sama dengan chat.
                if ($stage === 'qc' && ($qcBlocker = $locked->qualityCheckBlocker())) {
                    abort(422, $qcBlocker);
                }
            }

            // Satu entri log (otomatis, LogsActivity) + alasan lewat tapActivity --
            // tidak ada entri manual kedua yang menggandakan transisi di laporan.
            $locked->rescheduleReason = $data['reason'];
            $locked->update([$column => $target]);

            return response()->json([
                'success' => true,
                'data'    => $locked->fresh(),
                'message' => 'Tahap dikoreksi.',
            ]);
        });
    }

    /**
     * POST /api/staff/bookings/{id}/cancellation-request/{requestId}/approve
     * Hanya Store Manager / akses penuh (sama dengan pembatalan langsung).
     */
    public function approveCancellation(Request $request, int $id, int $requestId, BookingCancellationService $service)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! $user->isFullAccess() && ! $user->isStoreManager()) {
            abort(403, 'Cuma Store Manager atau akses penuh yang bisa menyetujui pembatalan booking.');
        }

        $req = $booking->cancellationRequests()->findOrFail($requestId);
        $request->validate(['note' => 'nullable|string|max:500']);

        try {
            $updated = $service->approve($req, $user->id, $request->input('note'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'data' => $updated, 'message' => 'Pembatalan disetujui, booking dibatalkan.']);
    }

    /** POST /api/staff/bookings/{id}/cancellation-request/{requestId}/reject */
    public function rejectCancellation(Request $request, int $id, int $requestId, BookingCancellationService $service)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! $user->isFullAccess() && ! $user->isStoreManager()) {
            abort(403, 'Cuma Store Manager atau akses penuh yang bisa memutuskan pembatalan booking.');
        }

        $req = $booking->cancellationRequests()->findOrFail($requestId);
        $request->validate(['note' => 'required|string|max:500'], ['note.required' => 'Alasan penolakan wajib diisi.']);

        try {
            $service->reject($req, $user->id, $request->note);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Pengajuan pembatalan ditolak.']);
    }

    /**
     * PUT /api/staff/bookings/{id}/reschedule
     * Staff mengganti tanggal booking langsung (pending/confirmed) --
     * keputusan 2026-10-02. Aturan kapasitas/toko tutup ada di
     * BookingRescheduleService; customer diberi tahu lewat push.
     */
    public function reschedule(Request $request, int $id, BookingRescheduleService $service)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        // Alasan WAJIB untuk booking confirmed (keputusan 2026-10-03), dikirim
        // ke customer & dicatat di log -- simetris dengan pembatalan confirmed.
        $request->validate([
            'preferred_date' => 'required|date',
            'reason'         => [$booking->status === 'confirmed' ? 'required' : 'nullable', 'string', 'max:500'],
        ], ['reason.required' => 'Alasan pindah jadwal wajib diisi untuk booking yang sudah dikonfirmasi.']);

        try {
            $updated = $service->apply($booking, Carbon::parse($request->preferred_date), $user->id, null, $request->input('reason'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'data' => $updated, 'message' => 'Jadwal booking diubah.']);
    }

    /** POST /api/staff/bookings/{id}/reschedule-request/{requestId}/approve */
    public function approveReschedule(Request $request, int $id, int $requestId, BookingRescheduleService $service)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));
        $req = $booking->rescheduleRequests()->findOrFail($requestId);

        $request->validate(['note' => 'nullable|string|max:500']);

        try {
            $updated = $service->approve($req, $user->id, $request->input('note'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'data' => $updated, 'message' => 'Pengajuan jadwal ulang disetujui.']);
    }

    /** POST /api/staff/bookings/{id}/reschedule-request/{requestId}/reject */
    public function rejectReschedule(Request $request, int $id, int $requestId, BookingRescheduleService $service)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));
        $req = $booking->rescheduleRequests()->findOrFail($requestId);

        // Alasan wajib -- dikirim ke customer (sama dengan mobile & Filament).
        $request->validate(['note' => 'required|string|max:500'], ['note.required' => 'Alasan penolakan wajib diisi.']);

        try {
            $service->reject($req, $user->id, $request->input('note'));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Pengajuan jadwal ulang ditolak.']);
    }

    /**
     * POST /api/staff/bookings/{id}/maintenance-reminder
     *
     * Trigger manual — store manager/direksi kirim pengingat
     * maintenance/servis berkala ke customer (WhatsApp+Push+Email) kapan
     * saja, biasanya begitu instalasi PPF/Kaca Film selesai, tanpa perlu
     * menunggu tanggal `next_service_reminder_at` terjadwal. Installer &
     * partner tidak boleh mengirim — sama seperti aturan complete().
     */
    public function sendMaintenanceReminder(Request $request, int $id, ServiceReminderService $reminders)
    {
        $user = $request->user('api');

        if ($user->hasRole('partner') || $user->hasRole('installer')) {
            abort(403, 'Akun ini tidak punya akses untuk mengirim pengingat maintenance.');
        }

        $booking = Booking::with(['customer', 'store'])->findOrFail($id);

        if (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
            abort(403, 'Akun ini tidak punya akses ke booking toko lain.');
        }

        if (! $booking->customer_id && ! $booking->phone_number) {
            abort(422, 'Booking ini tidak punya kontak pelanggan untuk dikirimi pengingat.');
        }

        $results = $reminders->sendFor($booking, force: true);

        $sentChannels = array_keys(array_filter($results));

        return response()->json([
            'success' => true,
            'data'    => ['channels_sent' => $sentChannels],
            'message' => $sentChannels
                ? 'Pengingat maintenance terkirim lewat: ' . implode(', ', $sentChannels) . '.'
                : 'Pengingat gagal terkirim di semua kanal — periksa kontak pelanggan & konfigurasi WhatsApp.',
        ]);
    }

    /**
     * GET /api/staff/bookings/{id}/assignable-staff
     * Daftar installer toko terkait (buat assign teknisi) + semua direksi
     * perusahaan (buat assign pemantau chat) — dipakai untuk isi picker di
     * mobile app.
     */
    public function assignableStaff(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        // Installer yang statusnya 'pending_review'/'inactive' di roster
        // Teknisi tidak ikut ditampilkan sebagai pilihan — SAMA PERSIS
        // dengan gating di BookingResource (Filament), supaya jalur mobile
        // ini tidak jadi celah buat menugaskan installer yang belum lulus
        // review/nonaktif. Installer TANPA baris Technician sama sekali
        // tetap muncul apa adanya (roster ini optional). Lihat audit
        // modul Teknisi 2026-08-27.
        $installers = User::where('store_id', $booking->store_id)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['installer', 'installer_leader']))
            ->with('technician:id,user_id,level,status')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->reject(fn (User $u) => $u->technician
                && in_array($u->technician->status, ['pending_review', 'inactive'], true))
            ->map(fn (User $u) => [
                'id'    => $u->id,
                'name'  => $u->name,
                'level' => $u->technician?->level,
            ])
            ->values();

        $direksi = User::whereHas('roles', fn ($q) => $q->where('name', 'direksi'))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'success' => true,
            'data'    => [
                'installers' => $installers,
                'direksi'    => $direksi,
            ],
        ]);
    }

    /**
     * PUT /api/staff/bookings/{id}/installers
     * Sync (bukan append) daftar installer booking ini — boleh lebih dari 1
     * (mis. tim instalasi berdua untuk mobil besar).
     */
    public function assignInstallers(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            abort(422, 'Penugasan installer hanya bisa diubah pada booking yang masih berjalan.');
        }

        $request->validate([
            'installer_user_ids'   => 'present|array',
            'installer_user_ids.*' => 'integer|exists:users,id',
            // Subset installer yang boleh ikut chat booking ini. Tidak dikirim = izin yang sudah ada dipertahankan.
            'chat_installer_user_ids'   => 'nullable|array',
            'chat_installer_user_ids.*' => 'integer',
        ]);

        // Dedupe dulu — kalau tidak, ID yang sama terkirim 2x (mis. widget
        // multi-select di mobile yang tidak sengaja kirim duplikat) bikin
        // count($installerIds) lebih besar dari hasil whereIn() (yang
        // otomatis unik), jadi validasi di bawah gagal 422 padahal
        // payload-nya sebenarnya valid.
        $installerIds = array_values(array_unique($request->installer_user_ids));

        // Sebelumnya cuma dicek store+role — installer yang statusnya
        // 'pending_review'/'inactive' di roster Teknisi tetap lolos kalau
        // ID-nya dikirim langsung ke endpoint ini (mem-bypass picker
        // mobile yang sudah menyembunyikannya). Ditegakkan lagi di sini,
        // sama seperti assignableStaff(). Lihat audit modul Teknisi
        // 2026-08-27.
        $validCount = User::whereIn('id', $installerIds)
            ->where('store_id', $booking->store_id)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['installer', 'installer_leader']))
            ->whereDoesntHave('technician', fn ($q) => $q->whereIn('status', ['pending_review', 'inactive']))
            ->count();

        if ($validCount !== count($installerIds)) {
            abort(422, 'Semua installer harus berasal dari toko ini dan berstatus aktif di roster Installer.');
        }

        // Dibungkus transaction + row-lock — SEBELUMNYA dua request paralel
        // sync installer (mis. dobel-tap di app dengan sinyal lemah) bisa
        // saling override tanpa urutan yang pasti, dan baca `$existingIds`
        // sebelum lock bisa jadi stale sehingga activity log mencatat
        // "old" yang sudah tidak akurat lagi. Lihat audit modul Booking
        // 2026-08-27.
        DB::transaction(function () use ($booking, $installerIds, $user, $request) {
            Booking::where('id', $booking->id)->lockForUpdate()->first();

            $existingIds = $booking->installers()->pluck('users.id')->all();

            // Izin chat: bila daftar dikirim, ikuti daftar itu (hanya untuk installer yang ditugaskan); bila tidak, pertahankan.
            $previousChat = $booking->installers()->wherePivot('can_chat', true)->pluck('users.id')->all();
            $chatIds = $request->has('chat_installer_user_ids')
                ? array_values(array_intersect($installerIds, array_map('intval', (array) $request->input('chat_installer_user_ids'))))
                : array_values(array_intersect($installerIds, $previousChat));

            $booking->installers()->sync(collect($installerIds)->mapWithKeys(fn ($id) => [$id => ['can_chat' => in_array($id, $chatIds, true)]])->all());

            // Installer yang BARU ditugaskan diberi push (diperbaiki
            // 2026-10-02) -- sebelumnya penugasan hanya tercatat di log.
            $added = array_values(array_diff($installerIds, $existingIds));
            if (! empty($added)) {
                $bookingNumber = $booking->booking_number;
                $bookingId = $booking->id;
                // Setelah commit (2026-10-03) -- tidak memegang lock saat HTTP push.
                DB::afterCommit(function () use ($added, $bookingNumber, $bookingId) {
                    try {
                        app(\App\Services\StaffNotifier::class)->toUsers(
                            $added,
                            'Penugasan Instalasi Baru',
                            "Ditugaskan di booking #{$bookingNumber}.",
                            ['type' => 'booking_assigned', 'booking_id' => $bookingId, 'route' => "/staff/bookings/{$bookingId}"],
                        );
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }

            // Installer yang DICOPOT juga diberi tahu supaya tidak datang sia-sia.
            $removed = array_values(array_diff($existingIds, $installerIds));
            if (! empty($removed)) {
                $removedNumber = $booking->booking_number;
                DB::afterCommit(function () use ($removed, $removedNumber) {
                    try {
                        app(\App\Services\StaffNotifier::class)->toUsers(
                            $removed,
                            'Penugasan Dicabut',
                            "Penugasan di booking #{$removedNumber} dicabut.",
                            ['type' => 'booking_unassigned', 'route' => '/staff/bookings'],
                        );
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }

            // Pivot many-to-many tidak tertangkap LogsActivity — dicatat
            // manual, sama seperti assignWatchers().
            $existingSorted = collect($existingIds)->sort()->values()->all();
            $newSorted = collect($installerIds)->sort()->values()->all();
            if ($existingSorted !== $newSorted) {
                activity('booking')
                    ->causedBy($user)
                    ->performedOn($booking)
                    ->withProperties([
                        'old'        => ['installer_ids' => $existingIds],
                        'attributes' => ['installer_ids' => $installerIds],
                    ])
                    ->log("Installer booking #{$booking->booking_number} diubah");
            }
        });

        // Peringatan lunak (keputusan 2026-10-06): installer yang jadwalnya
        // bertumpuk dengan booking aktif lain. Penugasan tetap berhasil.
        $fresh = $booking->fresh(['installers']);
        $start = $fresh->preferred_date?->toDateString();
        $end = $fresh->end_date?->toDateString() ?? $start;
        $warnings = [];

        if ($start) {
            foreach ($fresh->installers as $installer) {
                $clashes = Booking::where('id', '!=', $fresh->id)
                    ->whereIn('status', ['pending', 'confirmed'])
                    ->whereHas('installers', fn ($q) => $q->where('users.id', $installer->id))
                    ->whereDate('preferred_date', '<=', $end)
                    ->whereRaw('DATE_ADD(preferred_date, INTERVAL (COALESCE(duration_days, 1) - 1) DAY) >= ?', [$start])
                    ->get(['id', 'booking_number', 'preferred_date']);

                if ($clashes->isNotEmpty()) {
                    $warnings[] = "{$installer->name} juga ditugaskan di " . $clashes->pluck('booking_number')->implode(', ') . ' pada tanggal yang bertumpuk.';
                }
            }
        }

        return response()->json(['success' => true, 'data' => $fresh, 'warnings' => $warnings]);
    }

    /**
     * PUT /api/staff/bookings/{id}/watchers
     * Sync (bukan append) daftar direksi pemantau booking ini. Direksi yang
     * BARU ditambahkan dikirimi email pemberitahuan.
     */
    public function assignWatchers(Request $request, int $id)
    {
        $user = $request->user('api');
        $booking = $this->authorizeManage($user, Booking::findOrFail($id));

        $request->validate([
            'watcher_user_ids'   => 'present|array',
            'watcher_user_ids.*' => 'integer|exists:users,id',
        ]);

        $watcherIds = $request->watcher_user_ids;

        $validCount = User::whereIn('id', $watcherIds)
            ->whereHas('roles', fn ($q) => $q->where('name', 'direksi'))
            ->count();

        if ($validCount !== count($watcherIds)) {
            abort(422, 'Semua pemantau harus berasal dari akun Direksi.');
        }

        // Dibungkus transaction + row-lock — sama alasan dengan
        // assignInstallers() di atas. $newIds dihitung DI DALAM transaction
        // supaya tidak stale kalau ada request paralel yang lolos duluan.
        // Lihat audit modul Booking 2026-08-27.
        $newIds = DB::transaction(function () use ($booking, $watcherIds, $user) {
            Booking::where('id', $booking->id)->lockForUpdate()->first();

            $existingIds = $booking->watchers()->pluck('users.id')->all();
            $newIds = array_diff($watcherIds, $existingIds);

            $booking->watchers()->sync($watcherIds);

            // Pivot many-to-many tidak tertangkap LogsActivity (yang cuma
            // melacak kolom langsung di tabel booking) — dicatat manual.
            // Dibandingkan dengan sort() dulu supaya urutan beda tidak
            // dianggap perubahan kalau isinya sama persis.
            $existingSorted = collect($existingIds)->sort()->values()->all();
            $newSorted = collect($watcherIds)->sort()->values()->all();
            if ($existingSorted !== $newSorted) {
                activity('booking')
                    ->causedBy($user)
                    ->performedOn($booking)
                    ->withProperties([
                        'old'        => ['watcher_ids' => $existingIds],
                        'attributes' => ['watcher_ids' => $watcherIds],
                    ])
                    ->log("Pemantau (direksi) booking #{$booking->booking_number} diubah");
            }

            return $newIds;
        });

        if (! empty($newIds)) {
            $newWatchers = User::whereIn('id', $newIds)->get(['id', 'name', 'email']);
            foreach ($newWatchers as $watcher) {
                if (! $watcher->email) continue;

                // Assignment-nya SUDAH tersimpan di atas (sync + activity
                // log) — kegagalan kirim email (mis. domain email watcher
                // tidak valid) tidak boleh bikin seluruh request gagal
                // (500) padahal assignment-nya sendiri berhasil.
                try {
                    Mail::to($watcher->email)->send(new BookingWatcherAssignedMail($booking, $user->name));
                } catch (\Exception $e) {
                    Log::error('Gagal mengirim email pemberitahuan watcher booking', [
                        'booking_id' => $booking->id,
                        'watcher_id' => $watcher->id,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }
        }

        return response()->json(['success' => true, 'data' => $booking->fresh(['watchers'])]);
    }

    private function authorizeManage($user, Booking $booking): Booking
    {
        if ($user->hasRole('installer') || $user->hasRole('partner')) {
            abort(403, 'Akun ini tidak bisa mengatur assignment booking.');
        }

        abort_unless($user->hasBookingAccess(), 403, 'Akun ini tidak punya akses menu Booking.');

        if (! $user->isFullAccess() && $booking->store_id !== $user->store_id) {
            abort(403, 'Akun ini tidak punya akses ke booking toko lain.');
        }

        return $booking;
    }
}
