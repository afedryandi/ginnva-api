<?php

namespace App\Models;

use App\Models\Concerns\HasStoreScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Booking extends Model
{
    use LogsActivity;
    // Global Scope store-id (audit framework 2026-09-14, "Isolasi data
    // multi-tenant") — lihat App\Models\Scopes\StoreScope. Pola manual
    // yang sudah ada di BookingResource::getEloquentQuery() SENGAJA
    // DIBIARKAN (bukan dihapus) sebagai defense-in-depth; filter dari
    // scope ini no-op/redundan di sana, tapi jadi satu-satunya
    // proteksi untuk query LANGSUNG ke Booking:: di tempat lain
    // (widget/report/service) yang sebelumnya rawan lupa di-scope.
    use HasStoreScope;

    /**
     * Audit framework 2026-09-14, "Penanganan data pribadi (PII)
     * pelanggan" -- customer_name/phone_number di kolom asli SENGAJA
     * TETAP UTUH (kebutuhan bukti pajak/audit transaksi), tapi kalau
     * akun customer terkait sudah dihapus (customer_id ada tapi relasi
     * customer() tidak ketemu lagi karena soft-delete), tampilan di
     * Filament diganti generik. Dipakai BUKAN nama attribute asli,
     * supaya form/aksi lain yang baca customer_name/phone_number
     * langsung tidak ikut ketimpa string generik ini. Lihat pola sama
     * di Warranty::getDisplayCustomerNameAttribute().
     */
    public function getDisplayCustomerNameAttribute(): string
    {
        if ($this->customer_id && ! $this->customer) {
            return 'Pelanggan Terhapus';
        }

        return $this->customer_name ?? $this->customer?->name ?? $this->customer?->email ?? '—';
    }

    /**
     * Label jenis produk/jasa yang tercakup booking ini (semua flag yang menyala, mis. "Kaca Film + PPF + Detailing"),
     * null kalau tidak ada. Dipakai Detail Penjualan (tabel, Excel, PDF) -- sebelumnya hanya mengenali PPF & Kaca Film
     * sehingga booking Detailing/Premium Wash tampil "-" atau tidak lengkap.
     */
    public function salesProductLabel(): ?string
    {
        $parts = array_filter([
            $this->product_kaca_film ? 'Kaca Film' : null,
            $this->product_ppf ? 'PPF' : null,
            $this->product_detailing ? 'Detailing' : null,
            $this->product_premium_wash ? 'Premium Wash' : null,
        ]);

        return $parts ? implode(' + ', $parts) : null;
    }

    /**
     * Jumlah jenis produk/jasa yang tercakup (Kaca Film, PPF, Detailing, Premium Wash; masing-masing 1) --
     * definisi yang sama dengan "Produk Terjual" di Dashboard Penjualan. Dipakai Penjualan Per Periode.
     */
    public function salesProductCount(): int
    {
        return (int) (bool) $this->product_kaca_film
            + (int) (bool) $this->product_ppf
            + (int) (bool) $this->product_detailing
            + (int) (bool) $this->product_premium_wash;
    }

    public const PPF_SCOPE_FULL_BODY = 'full_body';

    public const PPF_SCOPE_PARTIAL = 'partial';

    public const PPF_AREA_EXTERIOR = 'exterior';

    public const PPF_AREA_INTERIOR = 'interior';

    /** Nilai turunan ppf_area bila Eksterior dan Interior dipilih bersamaan. */
    public const PPF_AREA_BOTH = 'exterior_interior';

    /** Bagian "Interior" di Produk per Bagian (varian produk untuk pemasangan interior). */
    public const PPF_INTERIOR_PART = 'Interior';

    /** Bagian kaca Window Film yang bisa dipilih. */
    public const WF_AREAS = ['Kaca Depan', 'Kaca Samping', 'Kaca Belakang', 'Sun Roof'];

    /** Pilihan bagian untuk varian PPF yang dipakai di seluruh bagian (booking boleh punya lebih dari satu varian produk). Kaca dipilih per bagian (WF_AREAS), tanpa "seluruh kaca". */
    public const PPF_ALL = 'Full Body';

    /**
     * Panel eksterior yang bisa dipilih untuk PPF Part (kunci => label). Seluruhnya bahasa Indonesia sejak 2026-11-27 (migrasi
     * 2026_12_28_000001 mengganti nama lama yang tersimpan di booking). Label disimpan apa adanya di kolom `position`, jadi jangan diubah
     * tanpa migrasi data.
     */
    public const PPF_PARTS = [
        'hood' => 'Kap Mesin',
        'front_bumper' => 'Bumper Depan',
        'rear_bumper' => 'Bumper Belakang',
        'left_front_fender' => 'Fender Depan Kiri',
        'right_front_fender' => 'Fender Depan Kanan',
        'left_side_skirt' => 'Side Skirt Kiri',
        'right_side_skirt' => 'Side Skirt Kanan',
        'roof' => 'Atap',
        'rear_liftgate' => 'Pintu Bagasi',
        'left_outside_mirror' => 'Spion Kiri',
        'right_outside_mirror' => 'Spion Kanan',
        'left_front_door' => 'Pintu Depan Kiri',
        'right_front_door' => 'Pintu Depan Kanan',
        'left_rear_door' => 'Pintu Belakang Kiri',
        'right_rear_door' => 'Pintu Belakang Kanan',
        'left_rear_fender' => 'Fender Belakang Kiri',
        'right_rear_fender' => 'Fender Belakang Kanan',
    ];

    /**
     * PPF Full Body: Detailing dan Premium Wash sudah termasuk (bonus). Keduanya tetap tercatat (flag, SPK, hitungan jenis
     * layanan) tapi tidak ditagih terpisah, tidak masuk pembagian pendapatan, dan tidak menambah komisi installer.
     */
    public function includesPpfBonus(): bool
    {
        // Bonus hanya untuk Full Body di bagian Eksterior (keputusan pemilik 2026-12-19); Interior tidak menambah bonus.
        return $this->ppf_scope === self::PPF_SCOPE_FULL_BODY && $this->ppfHasExterior();
    }

    /** Pemasangan PPF mencakup Eksterior. Booking lama yang belum menentukan area dianggap Eksterior (perilaku sebelum ada pilihan ganda). */
    public function ppfHasExterior(): bool
    {
        return (bool) $this->product_ppf && ((bool) $this->ppf_exterior || ! (bool) $this->ppf_interior);
    }

    public function ppfHasInterior(): bool
    {
        return (bool) $this->product_ppf && (bool) $this->ppf_interior;
    }

    /** "Eksterior", "Interior", atau "Eksterior & Interior"; null bila bukan booking PPF. */
    public function ppfAreaLabel(): ?string
    {
        if (! $this->product_ppf) {
            return null;
        }

        return match (true) {
            $this->ppfHasExterior() && $this->ppfHasInterior() => 'Eksterior & Interior',
            $this->ppfHasInterior() => 'Interior',
            default => 'Eksterior',
        };
    }

    /**
     * Lama pengerjaan bawaan (hari): PPF Eksterior 4 hari (perkiraan awal, diatur ulang setelah SPK), Interior saja 1 hari; Eksterior dan Interior
     * sekaligus mengikuti Eksterior (Interior tidak menambah hari kerja, 2026-11-24); selain PPF 1 hari. Yang belum menentukan area dihitung Eksterior. Staf tetap bisa mengubah angkanya.
     */
    public static function defaultDurationDays(bool $ppf, bool $exterior, bool $interior): int
    {
        if (! $ppf) {
            return self::DEFAULT_DURATION_DAYS_DEFAULT;
        }

        return ($exterior || ! $interior) ? self::DEFAULT_DURATION_DAYS_PPF : self::DEFAULT_DURATION_DAYS_PPF_INTERIOR;
    }

    public function getDisplayPhoneNumberAttribute(): string
    {
        if ($this->customer_id && ! $this->customer) {
            return '—';
        }

        return $this->phone_number ?? $this->customer?->phone_number ?? '—';
    }

    // Default lama pengerjaan (hari) per jenis produk kalau staff tidak
    // isi manual — dipakai getEffectiveDurationDaysAttribute() &
    // Booking::booted(). PPF butuh beberapa hari, Kaca Film biasanya
    // selesai 1 hari.
    // 2026-11-27: perkiraan awal PPF jadi 4 hari (tampil ke pelanggan sebagai "kurang lebih 4 hari"); lama sebenarnya ditentukan setelah SPK
    // (kondisi kendaraan baru diketahui), lewat BookingDurationService.
    public const DEFAULT_DURATION_DAYS_PPF     = 4;
    public const DEFAULT_DURATION_DAYS_DEFAULT = 1;
    // Pemasangan PPF Interior saja: 1 hari (bila Eksterior ikut dipilih, lamanya mengikuti Eksterior).
    public const DEFAULT_DURATION_DAYS_PPF_INTERIOR = 1;

    // Keputusan atasan 2026-09-19 (Topik 1, "Keputusan-PPN-DP-Produk-
    // Stok-Ginnva.docx"): harga customer SUDAH inclusive PPN 11%.
    public const PPN_RATE = 0.11;

    /** Kategori booking (rancangan 2026-12-14): Giveaway dan Maintenance tetap lewat alur biasa tetapi bukan penjualan. */
    public const CATEGORY_PENJUALAN = 'penjualan';

    public const CATEGORY_GIVEAWAY = 'giveaway';

    public const CATEGORY_MAINTENANCE = 'maintenance';

    public const CATEGORIES = [
        self::CATEGORY_PENJUALAN => 'Penjualan',
        self::CATEGORY_GIVEAWAY => 'Giveaway',
        self::CATEGORY_MAINTENANCE => 'Maintenance',
    ];

    public const PENDING_RESCHEDULE_BLOCKS_CONFIRM = 'Pelanggan mengajukan jadwal ulang yang belum diputuskan. Setujui atau tolak pengajuannya dulu, baru booking ini bisa dikonfirmasi.';

    /** Label kanal pembayaran (audit Majoo f3, "Breakdown Metode Pembayaran"). */
    public const PAYMENT_METHOD_LABELS = [
        'tunai' => 'Tunai',
        'transfer' => 'Transfer Bank',
        'qris' => 'QRIS',
        'edc' => 'EDC (Kartu Debit/Kredit)',
    ];

    protected $fillable = [
        'booking_number',
        'customer_id',
        'customer_name',
        'phone_number',
        'store_id',
        'service_type',
        'product_kaca_film',
        'product_ppf',
        // Cakupan PPF: full_body = sudah termasuk Detailing + Premium Wash (lihat includesPpfBonus()).
        'ppf_area',
        // Eksterior dan Interior boleh dipilih bersamaan; ppf_area diturunkan otomatis dari keduanya (lihat saving di booted()).
        'ppf_exterior',
        'ppf_interior',
        'ppf_scope',
        // Penanda booking mencakup jasa detailing (sendiri / tambahan).
        // Lihat migrasi 2026_09_10_000003.
        'product_detailing',
        // Penanda booking mencakup jasa Premium Wash (sendiri / tambahan)
        // -- pola sama persis product_detailing. Lihat migrasi
        // 2026_09_22_000002.
        'product_premium_wash',
        // Varian/SKU FilmProduct spesifik yang dipasang -- opsional,
        // diisi staff/teknisi (biasanya saat booking selesai) supaya
        // laporan "Produk Terlaris" bisa dihitung dari transaksi
        // sungguhan. Lihat migrasi 2026_09_08_000001.
        'film_product_id',
        // Ukuran kendaraan (S/M/L/XL/XXL, lihat PriceCalculator::VEHICLE_SIZES)
        // -- opsional, dipakai hitung harga acuan matriks utk validasi
        // harga acuan. Lihat migrasi
        // 2026_09_22_000012.
        'vehicle_size',
        'consent_at',
        'consent_version',
        'preferred_date',
        'preferred_time',
        'duration_days',
        // Hari penuh yang dilewati pekerjaan (perpanjangan disetujui store manager); hari itu tidak memakai kapasitas booking ini.
        'paused_dates',
        // Kapan SPK menetapkan lama pengerjaan; sebelum itu angka hari hanya perkiraan internal dan tidak ditampilkan ke pelanggan.
        'duration_set_at',
        'notes',
        'cancel_reason',
        'cancelled_by_type',
        'cancelled_by_id',
        'cancelled_at',
        // Tanggal pekerjaan selesai (Penjualan Fase 3): diisi otomatis saat status menjadi completed; dasar tanggal pengakuan pendapatan.
        'completed_at',
        'pending_reminder_sent_at',
        'pending_reminder_count',
        'source',
        'booking_category',
        'status',
        'current_stage',
        'secondary_stage',
        'next_service_reminder_at',
        'service_reminder_sent_at',
        'referral_code',
        'transaction_amount',
        // Rincian PPN (inclusive 11%) dari transaction_amount -- diisi
        // OTOMATIS oleh Booking::booted() 'saving', bukan diinput staff.
        // Tetap $fillable supaya seeder/test bisa override kalau perlu.
        'dpp_amount',
        'ppn_amount',
        'amount_received',
        // Kanal pembayaran (tunai/transfer/qris/edc) -- diisi saat Proses
        // Referral bareng nominal, opsional (nullable) supaya booking
        // lama tidak dipaksa punya nilai. Lihat migrasi
        // 2026_09_22_000009.
        'payment_method',
        'partner_id',
        'voucher_claim_id',
        // Gap ditutup 2026-09-26 (audit Voucher Promo) -- voucher_claim_id
        // di atas sudah ada sejak 2026-07-13 tapi tidak pernah dipakai;
        // voucher_discount = snapshot potongan (pola sama spend_promo_discount
        // di bawah). Lihat migrasi 2026_09_26_000002.
        'voucher_discount',
        // Invoice yang menjadi sumber nilai penjualan booking ini (Fase 3); kosong = nilai dari Catat Penjualan lama atau belum ada.
        'sale_invoice_id',
        // Serah terima dulu, bayar menyusul (Fase 4): invoice belum terbit saat unit diserahkan; Selesai tertahan sampai invoice terbit.
        'awaiting_invoice_at',
        'awaiting_invoice_reason',
        'awaiting_invoice_by',
        // Bagian B rancangan "Klaim Garansi & Maintenance PPF" (2026-10-01) --
        // booking yang dibuat dari pengajuan klaim garansi customer, lihat
        // migrasi add_warranty_claim_id_to_bookings_table.
        'warranty_claim_id',
        // Bagian C, "Klaim Garansi & Maintenance PPF" (2026-10-01) -- booking
        // kunjungan maintenance PPF, saling eksklusif dgn warranty_claim_id
        // (1 booking cuma pakai salah satu). Lihat WarrantyMaintenanceSchedule.
        'warranty_id',
        // Promo Per Total Pembelian (potongan flat, diterapkan manual).
        // transaction_amount disimpan NET; spend_promo_discount = snapshot
        // potongan. Lihat migrasi 2026_09_10_000014.
        'spend_promo_id',
        'spend_promo_discount',
        'journal_entry_id',
        // Tanggal penjualan (tanggal nominal transaksi diproses); sumber laporan penjualan, tidak bergantung pada jurnal. Migrasi 2026_11_23_000001.
        'sale_date',
        // Kendaraan (Fase 1 pengerjaan ulang booking, 2026-10-15): salinan data kendaraan saat booking dibuat.
        // `vehicle_size` (di atas) ikut diisi dari ukuran kendaraan. Lihat migrasi 2026_10_15_000002.
        'customer_vehicle_id',
        'vehicle_plate',
        'vehicle_brand',
        'vehicle_model',
        'vehicle_variant',
        'vehicle_color',
        'vehicle_year',
        // Jenis tenaga: bensin, listrik, hybrid (Fase 0 rombakan alur, 2026-11-27).
        'vehicle_power',
    ];

    // Kolom internal tidak ikut diserialisasi ke API (2026-10-03) -- customer
    // tidak perlu id staff yang membatalkan atau penanda reminder SLA.
    protected $hidden = [
        'cancelled_by_id',
        'cancelled_by_type',
        'pending_reminder_count',
        'pending_reminder_sent_at',
        'h1_reminder_sent_at',
        'h2_reminder_sent_at',
        'dayof_reminder_sent_at',
    ];

    protected $casts = [
        // 'date:Y-m-d' -- diserialisasi ke JSON sebagai tanggal polos, BUKAN
        // ISO UTC (2026-10-03): dengan APP_TIMEZONE Asia/Jakarta, tanggal 5
        // sebelumnya terkirim '2026-10-04T17:00:00Z' dan mobile membaca hari
        // yang salah (mis. label "(saat ini)").
        'preferred_date' => 'date:Y-m-d',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
        'sale_date' => 'date',
        'awaiting_invoice_at' => 'datetime',
        'ready_at' => 'datetime',
        'no_show_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'consent_at' => 'datetime',
        'pending_reminder_sent_at' => 'datetime',
        'transaction_amount' => 'decimal:2',
        'dpp_amount' => 'decimal:2',
        'ppn_amount' => 'decimal:2',
        'amount_received' => 'decimal:2',
        'product_kaca_film' => 'boolean',
        'product_ppf' => 'boolean',
        'ppf_exterior' => 'boolean',
        'ppf_interior' => 'boolean',
        'product_detailing' => 'boolean',
        'product_premium_wash' => 'boolean',
        'spend_promo_discount' => 'decimal:2',
        'duration_days' => 'integer',
        'paused_dates' => 'array',
        'duration_set_at' => 'datetime',
        'pending_reminder_count' => 'integer',
        'next_service_reminder_at' => 'date',
        'service_reminder_sent_at' => 'datetime',
    ];

    protected $appends = ['end_date'];

    /**
     * end_date diserialisasi sebagai tanggal polos Y-m-d (bukan ISO UTC) --
     * kelas bug yang sama dengan preferred_date.
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        if (($attributes['end_date'] ?? null) instanceof \DateTimeInterface) {
            $attributes['end_date'] = $attributes['end_date']->format('Y-m-d');
        }

        return $attributes;
    }

    /**
     * duration_days SELALU diisi Booking::booted() saat dibuat (lihat di
     * bawah), jadi accessor ini cuma jaring pengaman untuk row lama/edge
     * case — tidak boleh dipakai untuk query DB (query kapasitas pakai
     * kolom duration_days langsung, lihat confirmedOverlapCount()).
     */
    public function getEffectiveDurationDaysAttribute(): int
    {
        return $this->duration_days
            ?? self::defaultDurationDays((bool) $this->product_ppf, (bool) $this->ppf_exterior, (bool) $this->ppf_interior);
    }

    /**
     * Tanggal terakhir mobil ini dikerjakan (inklusif) — hari libur toko
     * DILEWATI, tidak dihitung sebagai hari kerja (mis. lama pengerjaan 3
     * hari mulai Jumat, Minggu toko libur, jadi selesainya Senin — bukan
     * Minggu). Dipakai buat cek tumpang tindih kapasitas slot per hari.
     */
    /** Plat dirapikan saat disimpan (huruf besar, spasi tunggal), sama dengan SPK dan Memo (VehicleFormat). */
    public function setVehiclePlateAttribute(?string $value): void
    {
        $this->attributes['vehicle_plate'] = \App\Support\VehicleFormat::normalizePlate($value);
    }

    /**
     * Pelanggan boleh melihat lama dan tanggal selesai? Hanya setelah SPK menetapkannya. Layanan ringan (Detailing, Premium Wash) berdurasi tetap
     * dan tidak melewati SPK, jadi tidak ditahan.
     */
    public function isDurationKnownToCustomer(): bool
    {
        return $this->duration_set_at !== null || $this->isLightOnly();
    }

    public function getEndDateAttribute(): ?Carbon
    {
        if (! $this->preferred_date) return null;

        return self::nthWorkingDay($this->store, $this->preferred_date->copy(), $this->effective_duration_days, $this->pausedDateList());
    }

    /** @return list<string> hari (Y-m-d) yang dilewati pekerjaan booking ini */
    public function pausedDateList(): array
    {
        return array_values(array_filter((array) $this->paused_dates));
    }

    /**
     * Majukan $startDate sampai hari kerja ke-$n (hari libur toko
     * dilewati, tidak dihitung) — $startDate SENDIRI dihitung hari ke-1
     * kalau toko buka di hari itu. $store null (mis. toko sudah
     * terhapus) diperlakukan seolah tidak pernah libur.
     *
     * Dibatasi maksimal 90 hari kalender ke depan — jaring pengaman kalau
     * data jam operasional toko salah isi (mis. ke-7 hari ditandai libur
     * semua), supaya tidak jadi infinite loop yang nge-hang request.
     */
    public static function nthWorkingDay(?Store $store, Carbon $startDate, int $n, array $skip = []): Carbon
    {
        $day = $startDate->copy();
        $count = 0;

        for ($i = 0; $i < 90; $i++) {
            // Hari libur toko dan hari yang dilewati (pekerjaan menunggu kapasitas) tidak dihitung sebagai hari kerja booking.
            if (! $store?->isClosedOn($day) && ! in_array($day->toDateString(), $skip, true)) {
                $count++;
                if ($count >= $n) {
                    return $day;
                }
            }

            $day->addDay();
        }

        throw new \RuntimeException("Toko \"{$store?->name}\" sepertinya tutup terus-menerus (>90 hari) — cek lagi Jam Operasional toko ini.");
    }

    /**
     * SAMA seperti workingDatesInRange(), tapi hari libur toko IKUT
     * disertakan (ditandai closed=true) — murni untuk TAMPILAN, supaya
     * staff tahu kenapa ada lompatan tanggal (mis. 08 → 10 karena 09
     * libur), bukan dikira sistem salah hitung. TIDAK dipakai untuk
     * validasi kapasitas (itu tetap lewat workingDatesInRange()/
     * fullDatesInRange() — kolom kapasitas cuma ada untuk hari kerja).
     *
     * Return ['complete' => bool, 'dates' => [['date' => Y-m-d, 'closed' => bool], ...]].
     * 'complete' false berarti kena batas 90 hari kalender sebelum
     * $durationDays hari kerja tercapai (data Jam Operasional toko
     * kemungkinan salah isi, mis. semua hari ditandai libur).
     */
    public static function calendarWalkWithClosedDays(int $storeId, Carbon $startDate, int $durationDays): array
    {
        $store = Store::find($storeId);
        $dates = [];
        $day = $startDate->copy();
        $counted = 0;
        $daysScanned = 0;

        while ($counted < $durationDays && $daysScanned < 90) {
            $daysScanned++;
            $closed = (bool) $store?->isClosedOn($day);

            $dates[] = ['date' => $day->toDateString(), 'closed' => $closed];

            if (! $closed) {
                $counted++;
            }

            $day->addDay();
        }

        return ['complete' => $counted >= $durationDays, 'dates' => $dates];
    }

    /**
     * Berapa booking berstatus 'confirmed' di toko ini yang jadwalnya
     * menyentuh tanggal $date (rentang preferred_date..end_date-nya
     * overlap $date, hari libur toko sudah dilewati saat hitung end_date
     * masing-masing) — dasar hitung sisa slot per hari. Cuma booking
     * 'confirmed' yang dihitung; 'pending' SENGAJA tidak diikutkan supaya
     * banyak customer boleh ajukan tanggal yang sama sebelum staff
     * triase & approve sampai maksimal kapasitas (mirip waiting list).
     *
     * Dibatasi preferred_date maksimal 45 hari sebelum $date (dilebihkan
     * dari 30 supaya tetap aman menampung hari libur yang memperpanjang
     * rentang booking lama) supaya tidak scan semua booking 'confirmed'
     * sepanjang sejarah toko.
     */
    public static function confirmedOverlapCount(int $storeId, Carbon $date, ?int $excludeBookingId = null, bool $includeLight = false): int
    {
        $store = Store::find($storeId);

        return static::query()
            ->where('store_id', $storeId)
            ->where('status', 'confirmed')
            // Kapasitas harian = layanan BERAT saja; booking layanan ringan memakai slot jam (lihat lightSlotUsage()).
            ->when(! $includeLight, fn ($q) => $q->heavy())
            ->when($excludeBookingId, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->whereDate('preferred_date', '<=', $date)
            ->whereDate('preferred_date', '>=', $date->copy()->subDays(45))
            ->get(['id', 'preferred_date', 'duration_days', 'paused_dates', 'product_ppf'])
            ->filter(fn (Booking $b) => ! in_array($date->toDateString(), $b->pausedDateList(), true) && self::nthWorkingDay(
                $store,
                $b->preferred_date->copy(),
                $b->duration_days ?? $b->effective_duration_days,
                $b->pausedDateList()
            )->greaterThanOrEqualTo($date))
            ->count();
    }

    /**
     * GAP DIPERBAIKI 2026-09-25 (audit Kalender Kapasitas) -- versi batch
     * confirmedOverlapCount() di atas, khusus untuk kebutuhan grid
     * kalender bulan penuh (App\Filament\Pages\CapacityCalendar). Method
     * di atas 1 query per tanggal -- kalau dipanggil dalam loop 35-42
     * hari (1 grid kalender), jadi 35-42 query terpisah tiap kali halaman
     * dibuka. Method ini SATU query untuk seluruh rentang, lalu hitung
     * overlap tiap tanggal di PHP (murah, cuma iterasi array, bukan query
     * DB lagi).
     *
     * @return array<string, int> [tanggal Y-m-d => jumlah booking confirmed yang overlap]
     */
    public static function confirmedOverlapCountsForRange(int $storeId, Carbon $rangeStart, Carbon $rangeEnd, ?int $excludeBookingId = null): array
    {
        $store = Store::find($storeId);

        $counts = [];
        $cursor = $rangeStart->copy();
        while ($cursor->lte($rangeEnd)) {
            $counts[$cursor->toDateString()] = 0;
            $cursor->addDay();
        }

        $bookings = static::query()
            ->where('store_id', $storeId)
            ->where('status', 'confirmed')
            ->heavy()
            ->when($excludeBookingId, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->whereDate('preferred_date', '<=', $rangeEnd)
            ->whereDate('preferred_date', '>=', $rangeStart->copy()->subDays(45))
            ->get(['id', 'preferred_date', 'duration_days', 'paused_dates', 'product_ppf']);

        foreach ($bookings as $booking) {
            $paused = $booking->pausedDateList();
            $bookingStart = $booking->preferred_date->copy();
            $bookingEnd = self::nthWorkingDay($store, $bookingStart->copy(), $booking->duration_days ?? $booking->effective_duration_days, $paused);

            $day = $bookingStart->greaterThan($rangeStart) ? $bookingStart->copy() : $rangeStart->copy();
            $last = $bookingEnd->lessThan($rangeEnd) ? $bookingEnd->copy() : $rangeEnd->copy();

            while ($day->lte($last)) {
                $key = $day->toDateString();
                if (array_key_exists($key, $counts) && ! in_array($key, $paused, true)) {
                    $counts[$key]++;
                }
                $day->addDay();
            }
        }

        return $counts;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Kapasitas berat vs ringan (Fase 2 pengerjaan ulang booking, 2026-10-16; keputusan pemilik 2026-10-15)
    //
    // - Layanan BERAT (kategori di Layanan Booking, mis. PPF/kaca film): kapasitas harian toko (confirmedOverlapCount).
    // - Layanan RINGAN (mis. detailing/premium wash): slot jam, kapasitas per slot (lightCapacityPerSlot). Booking yang hanya
    //   berisi layanan ringan TIDAK memakan kapasitas harian berat. Booking campuran (berat + ringan) dihitung sebagai berat.
    // - Booking tanpa penanda produk apa pun (mis. "Lainnya", data lama) dihitung berat (konservatif).
    // - Hanya booking 'confirmed' yang dihitung; 'pending' tidak mengunci slot (sama dengan kapasitas harian).
    // ------------------------------------------------------------------------------------------------------------

    /** Kondisi SQL "hanya layanan ringan": ada penanda ringan menyala DAN tidak ada penanda berat menyala. */
    private static function applyLightOnlyConditions($query): void
    {
        $light = BookingServiceType::flagColumnsFor(BookingServiceType::CATEGORY_LIGHT);
        $heavy = BookingServiceType::flagColumnsFor(BookingServiceType::CATEGORY_HEAVY);

        if (empty($light)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($q) use ($light) {
            foreach ($light as $column) {
                $q->orWhere($column, true);
            }
        });

        foreach ($heavy as $column) {
            $query->where($column, false);
        }
    }

    public function scopeLightOnly($query)
    {
        static::applyLightOnlyConditions($query);

        return $query;
    }

    /** Kebalikan scopeLightOnly: semua booking yang memakai kapasitas harian berat. */
    public function scopeHeavy($query)
    {
        return $query->whereNot(function ($q) {
            static::applyLightOnlyConditions($q);
        });
    }

    /** @param array<string, mixed> $flags kolom penanda produk (product_ppf, product_detailing, ...) => benar/salah */
    public static function flagsAreLightOnly(array $flags): bool
    {
        $anyLight = collect(BookingServiceType::flagColumnsFor(BookingServiceType::CATEGORY_LIGHT))->contains(fn (string $column) => ! empty($flags[$column]));
        $anyHeavy = collect(BookingServiceType::flagColumnsFor(BookingServiceType::CATEGORY_HEAVY))->contains(fn (string $column) => ! empty($flags[$column]));

        return $anyLight && ! $anyHeavy;
    }

    public function isLightOnly(): bool
    {
        return static::flagsAreLightOnly($this->only(array_values(BookingServiceType::FLAGS)));
    }

    /** @return array<int, string> slot jam kedatangan layanan ringan, mis. "09:00 - 11:00" */
    public static function lightSlots(): array
    {
        return array_values((array) config('booking.light_slots', []));
    }

    /**
     * Slot jam layanan ringan yang BERLAKU untuk satu toko pada satu tanggal: hanya yang seluruhnya berada di dalam jam buka
     * toko hari itu (toko yang tutup lebih awal atau buka lebih siang tidak menawarkan jam di luar jam bukanya). Bila toko belum
     * punya jam buka untuk hari itu, semua slot standar berlaku (perilaku sebelumnya).
     *
     * @return array<int, string>
     */
    public static function lightSlotsFor(int $storeId, Carbon $date): array
    {
        $store = Store::find($storeId);
        // Jam buka tersimpan sebagai "HH:MM" atau "HH:MM:SS"; dibandingkan sebagai "HH:MM".
        $open = $store?->openingTimeOn($date);
        $close = $store?->closingTimeOn($date);

        if (! $open || ! $close) {
            return static::lightSlots();
        }

        $open = substr($open, 0, 5);
        $close = substr($close, 0, 5);

        return array_values(array_filter(static::lightSlots(), function (string $slot) use ($open, $close) {
            if (! preg_match('/^(\d{2}:\d{2})\s*-\s*(\d{2}:\d{2})$/', $slot, $m)) {
                return true;
            }

            return $m[1] >= $open && $m[2] <= $close;
        }));
    }

    /** Berapa mobil layanan ringan yang bisa dikerjakan bersamaan di SATU slot jam toko ini. */
    public static function lightCapacityPerSlot(int $storeId): int
    {
        $own = (int) Store::whereKey($storeId)->value('light_capacity_per_slot');

        return $own > 0 ? $own : max(1, (int) config('booking.light_capacity_default', 2));
    }

    /**
     * Jumlah booking ringan 'confirmed' per slot jam pada satu tanggal.
     *
     * @return array<string, int> [slot => jumlah]
     */
    public static function lightSlotUsage(int $storeId, Carbon $date, ?int $excludeBookingId = null): array
    {
        return static::query()
            ->where('store_id', $storeId)
            ->where('status', 'confirmed')
            ->lightOnly()
            ->when($excludeBookingId, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->whereDate('preferred_date', $date)
            ->whereNotNull('preferred_time')
            ->selectRaw('preferred_time, COUNT(*) as aggregate')
            ->groupBy('preferred_time')
            ->pluck('aggregate', 'preferred_time')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * Ketersediaan tiap slot jam layanan ringan pada satu tanggal (toko tutup = semua slot tidak tersedia).
     *
     * @return array<int, array{slot: string, capacity: int, used: int, available: bool}>
     */
    public static function lightSlotAvailability(int $storeId, Carbon $date, ?int $excludeBookingId = null): array
    {
        $closed = (bool) Store::find($storeId)?->isClosedOn($date);
        $capacity = static::lightCapacityPerSlot($storeId);
        $usage = static::lightSlotUsage($storeId, $date, $excludeBookingId);

        return array_map(fn (string $slot) => [
            'slot' => $slot,
            'capacity' => $capacity,
            'used' => $usage[$slot] ?? 0,
            'available' => ! $closed && ($usage[$slot] ?? 0) < $capacity,
        ], static::lightSlotsFor($storeId, $date));
    }

    /**
     * Tanggal (Y-m-d) dalam rentang yang toko-nya BUKA tetapi SEMUA slot jam layanan ringan sudah penuh.
     *
     * @return array<int, string>
     */
    public static function lightFullDates(int $storeId, Carbon $start, Carbon $end): array
    {
        if (empty(static::lightSlots())) {
            return [];
        }

        $capacity = static::lightCapacityPerSlot($storeId);
        $store = Store::find($storeId);

        $rows = static::query()
            ->where('store_id', $storeId)
            ->where('status', 'confirmed')
            ->lightOnly()
            ->whereDate('preferred_date', '>=', $start)
            ->whereDate('preferred_date', '<=', $end)
            ->whereNotNull('preferred_time')
            ->selectRaw('preferred_date, preferred_time, COUNT(*) as aggregate')
            ->groupBy('preferred_date', 'preferred_time')
            ->get();

        $byDate = [];
        foreach ($rows as $row) {
            $byDate[Carbon::parse($row->preferred_date)->toDateString()][$row->preferred_time] = (int) $row->aggregate;
        }

        $full = [];
        foreach ($byDate as $date => $perSlot) {
            if ($store?->isClosedOn(Carbon::parse($date))) {
                continue;
            }

            $slots = static::lightSlotsFor($storeId, Carbon::parse($date));

            if (empty($slots)) {
                continue;
            }

            if (collect($slots)->every(fn (string $slot) => ($perSlot[$slot] ?? 0) >= $capacity)) {
                $full[] = $date;
            }
        }

        sort($full);

        return $full;
    }

    /**
     * Alasan slot jam layanan ringan TIDAK bisa dipakai pada tanggal itu, atau null kalau bisa.
     *
     * @param  bool  $lock         kunci baris toko (wajib di dalam DB::transaction() saat mengonfirmasi)
     * @param  bool  $requireSlot  true = jam wajib diisi (pembuatan booking oleh pelanggan); false = jam kosong dilewati
     *                             tanpa pengecekan (jalur staf, supaya booking lama tanpa jam tidak terblokir)
     */
    public static function lightSlotProblem(int $storeId, Carbon $date, ?string $slot, ?int $excludeBookingId = null, bool $lock = false, bool $requireSlot = true): ?string
    {
        if (blank($slot)) {
            return $requireSlot ? 'Pilih jam kedatangan untuk layanan ini.' : null;
        }

        if (! in_array($slot, static::lightSlots(), true)) {
            // Jalur staf memakai teks bebas di form admin: jam yang tidak dikenal tidak bisa dihitung, jadi dilewati.
            return $requireSlot ? 'Jam kedatangan tidak valid. Pilih salah satu jam yang tersedia.' : null;
        }

        if (Store::find($storeId)?->isClosedOn($date)) {
            return 'Toko tutup/libur atau tanggal diblokir pada tanggal itu. Pilih tanggal lain.';
        }

        if (! in_array($slot, static::lightSlotsFor($storeId, $date), true)) {
            return 'Jam itu di luar jam buka toko pada tanggal itu. Pilih jam lain.';
        }

        if ($lock) {
            Store::whereKey($storeId)->lockForUpdate()->first();
        }

        $used = static::lightSlotUsage($storeId, $date, $excludeBookingId)[$slot] ?? 0;

        if ($used >= static::lightCapacityPerSlot($storeId)) {
            return "Jam {$slot} pada tanggal itu sudah penuh. Pilih jam atau tanggal lain.";
        }

        return null;
    }

    /**
     * Daftar tanggal (Y-m-d) HARI KERJA saja (hari libur toko dilewati)
     * dalam rentang $durationDays hari kerja mulai $startDate di toko
     * $storeId — dasar untuk minta staff isi kapasitas PER TANGGAL (tim
     * instalasi bisa beda-beda tiap hari, mis. 1 tim masih ngerjain mobil
     * dari hari sebelumnya atau izin) dan untuk preview "Sisa Slot
     * Instalasi". Dipakai Filament (BookingResource) dan endpoint mobile
     * GET .../capacity-preview.
     */
    public static function workingDatesInRange(int $storeId, Carbon $startDate, int $durationDays, ?Store $store = null): array
    {
        // $store opsional: pemanggil yang memanggil berulang (loop tanggal)
        // meneruskannya supaya tidak query toko + hari libur tiap iterasi.
        $store ??= Store::find($storeId);
        $dates = [];
        $day = $startDate->copy();
        $daysScanned = 0;

        // Batas 90 hari kalender — jaring pengaman kalau data Jam
        // Operasional toko salah isi (mis. ke-7 hari ditandai libur).
        while (count($dates) < $durationDays && $daysScanned < 90) {
            $daysScanned++;

            if ($store?->isClosedOn($day)) {
                $day->addDay();
                continue;
            }

            $dates[] = $day->toDateString();
            $day->addDay();
        }

        if (count($dates) < $durationDays) {
            throw new \RuntimeException("Toko \"{$store?->name}\" sepertinya tutup terus-menerus (>90 hari) — cek lagi Jam Operasional toko ini.");
        }

        return $dates;
    }

    /**
     * Kapasitas instalasi 1 toko di 1 tanggal spesifik — SATU sumber
     * kebenaran (redesain 2026-09-25, diminta user langsung, audit
     * Booking Instalasi): override tersimpan (StoreCapacityOverride) kalau
     * ada, kalau tidak fallback ke Store::install_capacity_per_day.
     * SEBELUMNYA angka ini TIDAK PERNAH disimpan sama sekali — staff
     * mengetik ulang dari nol setiap kali approve booking yang menyentuh
     * tanggal itu (lewat Repeater 'capacities' di form Booking / payload
     * 'capacities' endpoint mobile /confirm), sehingga staff berbeda bisa
     * mengisi angka BERBEDA untuk tanggal yang SAMA tanpa sistem menegur
     * inkonsistensi. Sekarang kapasitas dikelola terpusat lewat kalender
     * (App\Filament\Pages\CapacityCalendar), booking tinggal membacanya.
     */
    public static function capacityForDate(int $storeId, Carbon $date): int
    {
        $override = StoreCapacityOverride::where('store_id', $storeId)
            ->whereDate('date', $date)
            ->first();

        if ($override) {
            return $override->capacity;
        }

        return max(1, (int) (Store::find($storeId)?->install_capacity_per_day ?: 3));
    }

    /**
     * Cek kapasitas SETIAP HARI KERJA dalam rentang $durationDays hari
     * kerja mulai $startDate di toko $storeId — dipakai sebelum booking
     * di-approve jadi 'confirmed' (BookingResource maupun endpoint mobile
     * /confirm) supaya tidak mungkin lolos approve kalau salah satu
     * harinya sudah penuh. Kapasitas tiap tanggal dibaca dari
     * capacityForDate() di atas — BUKAN lagi parameter yang diisi manual
     * staff tiap panggilan (lihat catatan lengkap di capacityForDate()).
     *
     * Return array tanggal (Y-m-d) yang SUDAH PENUH; array kosong =
     * seluruh rentang masih ada slot.
     */
    public static function fullDatesInRange(int $storeId, Carbon $startDate, int $durationDays, ?int $excludeBookingId = null): array
    {
        $fullDates = [];

        foreach (self::workingDatesInRange($storeId, $startDate, $durationDays) as $dateStr) {
            $day = Carbon::parse($dateStr);
            $capacity = self::capacityForDate($storeId, $day);

            if (self::confirmedOverlapCount($storeId, $day, $excludeBookingId) >= $capacity) {
                $fullDates[] = $dateStr;
            }
        }

        return $fullDates;
    }

    /**
     * Sama dengan fullDatesInRange(), tapi MENGUNCI baris toko dulu --
     * wajib dipanggil di DALAM DB::transaction() (diperbaiki 2026-10-02):
     * lock baris booking saja tidak melindungi hitungan kapasitas dari
     * dua konfirmasi booking BERBEDA yang bersamaan, keduanya sama-sama
     * lolos dan over-booking. Urutan lock selalu booking -> toko.
     */
    public static function fullDatesInRangeLocked(int $storeId, Carbon $startDate, int $durationDays, ?int $excludeBookingId = null): array
    {
        Store::whereKey($storeId)->lockForUpdate()->first();

        return self::fullDatesInRange($storeId, $startDate, $durationDays, $excludeBookingId);
    }

    /**
     * Booking dengan 2 produk (Kaca Film + PPF) punya progress PARALEL —
     * Kaca Film selalu di `current_stage` (kolom lama, jadi single-product
     * booking tidak perlu berubah sama sekali), PPF di `secondary_stage`
     * KHUSUS saat dua-duanya dipesan. Tahap bersama (qc/completed) selalu
     * balik ke `current_stage` apa pun kondisi produknya.
     */
    public static function stageColumnFor(bool $hasBothProducts, string $stage): string
    {
        $isPpfStage = array_key_exists($stage, BookingMessage::PRODUCT_STAGES['ppf']);

        if ($hasBothProducts && $isPpfStage) {
            return 'secondary_stage';
        }

        return 'current_stage';
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Kontak pemilik mobil: dari akun pelanggan, dan bila booking tidak punya akun (atau akunnya tanpa No. HP) dari isian di booking.
     * Null bila akunnya sudah dihapus: kontak orang yang minta akunnya dihapus tidak dipakai lagi.
     *
     * @return array{name: string, phone: string, email: string}|null
     */
    public function ownerContact(): ?array
    {
        $customer = $this->customer;

        if ($this->customer_id && ! $customer) {
            return null;
        }

        return [
            'name' => (string) ($customer?->name ?: $this->customer_name),
            'phone' => (string) ($customer?->phone_number ?: $this->phone_number),
            'email' => (string) $customer?->email,
        ];
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function customerVehicle()
    {
        return $this->belongsTo(CustomerVehicle::class);
    }

    /**
     * Bisa lebih dari 1 installer per booking (mis. tim instalasi berdua)
     * — dulu cuma 1 lewat kolom installer_user_id, sekarang pivot
     * many-to-many sama seperti watchers().
     */
    public function installers()
    {
        return $this->belongsToMany(User::class, 'booking_installers')->withPivot('can_chat')->withTimestamps();
    }

    /**
     * Peringatan (bukan blokir) bila booking BERAT terkonfirmasi ini membuat jumlah booking berat aktif di hari mulainya lebih banyak
     * daripada installer yang masuk kerja hari itu. null bila tidak ada kekurangan, booking bukan confirmed, atau layanan ringan.
     * Dipakai konfirmasi staf (API) dan form Booking di panel admin.
     */
    public function installerShortageWarning(): ?string
    {
        if ($this->status !== 'confirmed' || $this->isLightOnly() || ! $this->preferred_date) {
            return null;
        }

        $day = $this->preferred_date->copy();
        $crew = app(\App\Services\InstallerAvailabilityService::class)->forDate((int) $this->store_id, $day);
        $load = static::confirmedOverlapCount((int) $this->store_id, $day);

        if ($crew['total'] <= 0 || $load <= $crew['available']) {
            return null;
        }

        return "Peringatan: {$load} booking berat aktif pada tanggal ini, tapi hanya {$crew['available']} dari {$crew['total']} installer yang masuk kerja."
            . ($crew['unavailable'] ? ' Tidak masuk: ' . collect($crew['unavailable'])->map(fn ($u) => "{$u['name']} ({$u['reason']})")->implode(', ') . '.' : '');
    }

    /**
     * Peringatan (bukan blokir) bila layanan booking ini belum tercakup installer bertugas yang Mandiri menurut matriks keterampilan
     * (Karyawan Fase 4). Kosong bila matriks installer bertugas belum diisi.
     *
     * @return list<string>
     */
    public function installerSkillWarnings(): array
    {
        return app(\App\Services\InstallerSkillService::class)->warningsFor($this);
    }

    /** Foto penerimaan kendaraan (Fase 3C): 4 sudut baku + foto kerusakan. */
    public function intakePhotos()
    {
        return $this->hasMany(BookingIntakePhoto::class);
    }

    /** Izin pelanggan memakai foto pekerjaan untuk pemasaran (Marketing/Konten Fase 3); ada baris = pernah diberikan, cek isActive(). */
    public function photoConsent()
    {
        return $this->hasOne(MarketingConsent::class)->where('scope', MarketingConsent::SCOPE_JOB_PHOTOS);
    }

    /** Catatan serah terima unit (Fase 3B); satu per booking. */
    public function exitPermits()
    {
        return $this->hasMany(VehicleExitPermit::class);
    }

    /** Surat izin keluar boleh terbit setelah QC lulus (Siap Diambil, ready_at terisi) atau booking selesai; booking batal tidak pernah. */
    public function isReadyForExit(): bool
    {
        return $this->status !== 'cancelled' && ($this->status === 'completed' || $this->ready_at !== null);
    }

    public function handover()
    {
        return $this->hasOne(BookingHandover::class);
    }

    /** Tanda tangan serah terima BASAH wajib bila ada layanan berat (PPF/kaca film); layanan ringan opsional. */
    public function requiresWetSignature(): bool
    {
        return collect($this->serviceKeys())->contains(fn (string $key) => BookingServiceType::categoryFor($key) === BookingServiceType::CATEGORY_HEAVY);
    }

    /** Pemeriksaan Quality Check (Fase 3A), terbaru dulu. */
    public function qcResults()
    {
        return $this->hasMany(BookingQcResult::class)->orderByDesc('id');
    }

    /** Kunci layanan yang dipesan booking ini (kaca_film/ppf/detailing/premium_wash), urut mengikuti BookingServiceType::FLAGS. */
    public function serviceKeys(): array
    {
        return collect(BookingServiceType::FLAGS)->filter(fn (string $column) => (bool) $this->{$column})->keys()->values()->all();
    }

    /**
     * Direksi yang ditunjuk Store Manager untuk memantau booking ini secara
     * khusus — dipakai supaya notifikasi chat (push & email) tidak di-blast
     * ke SEMUA direksi, cukup ke yang memang ditugaskan (lihat
     * PushNotificationService::sendToBookingWatchers()).
     */
    public function watchers()
    {
        return $this->belongsToMany(User::class, 'booking_watchers')->withTimestamps();
    }

    public function messages()
    {
        return $this->hasMany(BookingMessage::class)->orderBy('created_at');
    }

    public function rescheduleRequests()
    {
        return $this->hasMany(BookingRescheduleRequest::class);
    }

    public function cancellationRequests()
    {
        return $this->hasMany(BookingCancellationRequest::class);
    }

    /** Pengajuan pembatalan customer (booking confirmed) yang menunggu keputusan staff. */
    public function pendingCancellationRequest()
    {
        return $this->hasOne(BookingCancellationRequest::class)->where('status', 'pending')->latestOfMany();
    }

    /** Keputusan terakhir atas pengajuan pembatalan (disetujui/ditolak). */
    public function latestDecidedCancellationRequest()
    {
        return $this->hasOne(BookingCancellationRequest::class)->where('status', '!=', 'pending')->latestOfMany();
    }

    /** Keputusan terakhir atas pengajuan jadwal ulang (disetujui/ditolak/ditutup). */
    public function latestDecidedRescheduleRequest()
    {
        return $this->hasOne(BookingRescheduleRequest::class)->where('status', '!=', 'pending')->latestOfMany();
    }

    /** Pengajuan ganti tanggal customer yang masih menunggu keputusan staff. */
    public function pendingRescheduleRequest()
    {
        return $this->hasOne(BookingRescheduleRequest::class)->where('status', 'pending')->latestOfMany();
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class);
    }

    public function voucherClaim()
    {
        return $this->belongsTo(VoucherClaim::class);
    }

    public function warrantyClaim()
    {
        return $this->belongsTo(WarrantyClaim::class);
    }

    public function warranty()
    {
        return $this->belongsTo(Warranty::class);
    }

    /**
     * Bagian C, "Klaim Garansi & Maintenance PPF" (2026-10-01) -- occurrence
     * jadwal maintenance yang booking ini penuhi (null kalau booking ini
     * bukan booking maintenance PPF, atau occurrence-nya sudah dihapus).
     */
    public function maintenanceSchedule()
    {
        return $this->hasOne(WarrantyMaintenanceSchedule::class);
    }

    /**
     * Varian/SKU FilmProduct UTAMA yang dipasang di booking ini --
     * opsional (nullable), lihat catatan di $fillable. TETAP field
     * tunggal (BUKAN diganti relasi hasMany) supaya 15+ file yang sudah
     * bergantung padanya (Master Resep, Invoice, Warranty, Laporan
     * Produk Terlaris, dst) tidak perlu diubah -- lihat filmProducts()
     * di bawah untuk produk TAMBAHAN per bagian kendaraan lain.
     */
    public function filmProduct()
    {
        // withTrashed() (audit Daftar Produk 2026-09-25, sejak FilmProduct
        // pakai SoftDeletes) -- booking lama tetap tampilkan nama produk
        // asli walau produknya sudah "dihapus" dari katalog aktif. Beda
        // dari Customer (PII, sengaja disembunyikan) -- data produk bukan
        // privasi, jadi tidak perlu placeholder generik.
        return $this->belongsTo(FilmProduct::class)->withTrashed();
    }

    /**
     * Produk TAMBAHAN per bagian kendaraan (keputusan atasan 2026-09-19,
     * Topik 3, "Keputusan-PPN-DP-Produk-Stok-Ginnva.docx") -- dicatat
     * staff toko saat booking dikonfirmasi, kalau booking ini genuinely
     * pakai lebih dari 1 varian produk (mis. kaca depan beda dari kaca
     * samping/belakang). Produk UTAMA tetap di film_product_id/
     * filmProduct() di atas -- ini cuma yang KEDUA dst. Lihat
     * BookingFilmProduct & migrasi create_booking_film_products_table.
     */
    public function filmProducts()
    {
        return $this->hasMany(BookingFilmProduct::class);
    }

    /**
     * Rincian harga per layanan (Penjualan Fase 1, 2026-11-10). Kosong untuk booking lama; pendapatan mereka tetap dibagi rata
     * antar jenis layanan (BookingRevenueSplitter).
     */
    /** Pembayaran yang diterima saat penjualan diproses (Penjualan Fase 2, 2026-11-11). Kosong untuk booking lama. */
    public function settlementPayments()
    {
        return $this->hasMany(BookingSettlementPayment::class)->orderBy('id');
    }

    public function saleLines()
    {
        return $this->hasMany(BookingSaleLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Invoice yang dibuat dari booking ini (referensi booking di Invoice). Satu booking boleh punya beberapa (mis. DP lalu pelunasan). */
    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Promo Per Total Pembelian yang diterapkan ke booking ini (opsional).
     * Lihat SpendPromo & migrasi 2026_09_10_000014.
     */
    public function spendPromo()
    {
        return $this->belongsTo(SpendPromo::class);
    }

    /**
     * Memo Barang (pengambilan/pengembalian bahan) yang terhubung ke
     * booking ini -- OPSIONAL, hasOne karena selalu 1 booking = 1 memo
     * (dikonfirmasi 2026-09-09, lihat migrasi
     * 2026_09_09_000001_add_booking_id_to_material_memos_table).
     * Dipakai section "Inventori Terpakai" di View Booking.
     */
    public function materialMemo()
    {
        return $this->hasOne(MaterialMemo::class);
    }

    /**
     * SPK (Surat Perintah Kerja) untuk booking ini -- 1 booking = 1 SPK
     * (booking_id unique, lihat migrasi create_spks_table).
     */
    public function spk()
    {
        return $this->hasOne(Spk::class);
    }

    /**
     * Riwayat refund booking ini -- BISA lebih dari 1 (refund parsial
     * bertahap), lihat RefundService & migrasi
     * 2026_09_09_000002_create_refunds_table.
     */
    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * Riwayat Uang Muka (DP) booking ini -- BISA lebih dari 1 (dibayar
     * bertahap), lihat DownPaymentService & migrasi
     * create_booking_down_payments_table (keputusan atasan 2026-09-19,
     * Topik 2).
     */
    public function downPayments()
    {
        return $this->hasMany(BookingDownPayment::class);
    }

    /**
     * Total DP yang sudah diterima DAN BELUM dikembalikan -- dipakai
     * tampilan (badge "DP: Rp X") & validasi ("tidak bisa refund lebih
     * dari yang belum di-refund"). BUKAN net dari transaction_amount
     * (DP itu Pendapatan Diterima Dimuka/liabilitas, terpisah total dari
     * pendapatan jasa).
     */
    public function getOutstandingDownPaymentAttribute(): float
    {
        // Sisa DP = amount - applied_amount (porsi yang sudah melunasi pembayaran
        // saat booking diposting tidak dihitung lagi).
        return (float) $this->downPayments()->whereNull('refunded_at')->sum(DB::raw('amount - applied_amount - refunded_amount'));
    }

    /**
     * Jurnal Pendapatan yang otomatis dibuat/diperbarui saat
     * transaction_amount diisi/diubah — lihat BookingPostingService.
     */
    public function journalEntry()
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Booking yang penjualannya sudah diproses ("Proses Referral") dan jatuh pada rentang tanggal ini. Sumber laporan penjualan.
     * Modul Keuangan menyala: tanggal jurnal pendapatannya (perilaku lama, termasuk koreksi tanggal di jurnal). Mati: sale_date di booking.
     */
    public function scopeSoldBetween($query, $from, $to)
    {
        $from = $from instanceof \DateTimeInterface ? $from->format('Y-m-d') : (string) $from;
        $to = $to instanceof \DateTimeInterface ? $to->format('Y-m-d') : (string) $to;

        // Hanya Penjualan (rancangan 2026-12-14): Giveaway dan Maintenance tetap berisi sale_date setelah selesai tetapi bukan penjualan.
        $query->penjualan();

        if (config('features.finance')) {
            return $query->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()->whereBetween('entry_date', [$from, $to]));
        }

        return $query->whereBetween('sale_date', [$from, $to]);
    }

    /** Sudah diproses penjualannya, tanpa batas tanggal. */
    public function scopeSold($query)
    {
        $query->penjualan();

        return config('features.finance')
            ? $query->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes())
            : $query->whereNotNull('sale_date');
    }

    /** Penjualan yang diproses SEBELUM tanggal ini (dipakai untuk membedakan pelanggan baru dan kembali). */
    public function scopeSoldBefore($query, $date)
    {
        $date = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (string) $date;
        $query->penjualan();

        return config('features.finance')
            ? $query->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()->where('entry_date', '<', $date))
            : $query->where('sale_date', '<', $date);
    }

    /** Penjualan booking ini sudah diproses lewat "Proses Referral" (jurnal bila modul Keuangan menyala, selain itu tanggal penjualan). */
    public function isSaleProcessed(): bool
    {
        return config('features.finance')
            ? $this->journal_entry_id !== null
            : $this->sale_date !== null;
    }

    /** Kebalikan sold(): penjualannya belum diproses. */
    public function scopeUnsold($query)
    {
        return config('features.finance')
            ? $query->whereDoesntHave('journalEntry')
            : $query->whereNull('sale_date');
    }

    /** Tanggal penjualan: tanggal jurnal bila modul Keuangan menyala, selain itu sale_date. */
    public function getSaleDayAttribute(): ?\Illuminate\Support\Carbon
    {
        return config('features.finance') && $this->journalEntry
            ? $this->journalEntry->entry_date
            : $this->sale_date;
    }

    /**
     * Perpindahan status yang sah (keputusan user 2026-10-02, audit alur
     * Booking): pending -> confirmed -> completed, dan batal dari pending
     * atau confirmed. completed & cancelled FINAL. Satu sumber kebenaran
     * -- dipakai guard di booted() (penjaga terakhir untuk semua jalur:
     * mobile, Filament, observer) dan pengecekan awal di tiap endpoint.
     */
    public const STATUS_TRANSITIONS = [
        'pending'   => ['confirmed', 'cancelled'],
        'confirmed' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    /**
     * Alasan pindah jadwal (sementara, tidak disimpan di kolom) -- diisi
     * BookingRescheduleService sebelum update supaya BookingObserver bisa
     * menyertakannya di push ke customer (2026-10-03).
     */
    public ?string $rescheduleReason = null;

    public static function canTransition(string $from, string $to): bool
    {
        return $from === $to || in_array($to, self::STATUS_TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Alasan booking BELUM boleh diselesaikan, atau null kalau boleh
     * (keputusan 2026-10-06): Quality Check wajib ditandai dulu -- tahap itu
     * sendiri hanya bisa ditandai kalau semua produk sudah sampai tahap
     * terakhirnya (lihat Staff\BookingMessageController).
     */
    public function completionBlocker(): ?string
    {
        if ($this->current_stage !== 'qc') {
            return 'Booking belum bisa diselesaikan: tandai tahap Quality Check dulu (semua produk harus sudah sampai tahap terakhir).';
        }

        // Fase 3B: bila diwajibkan (config booking.handover_required), serah terima harus sudah dicatat.
        if (config('booking.handover_required') && ! $this->handover()->exists()) {
            return 'Booking belum bisa diselesaikan: catat serah terima unit dulu.';
        }

        // Fase 4 rombakan alur: Checklist Selesai (SPK keluar, memo ditutup, invoice terbit) untuk booking baru.
        foreach ($this->completionChecklist() as $item) {
            if ($item['applicable'] && ! $item['done']) {
                return 'Booking belum bisa diselesaikan: ' . $item['blocker'];
            }
        }

        return null;
    }

    /** Checklist Selesai berlaku untuk booking yang dibuat pada atau sesudah tanggal FEATURE_COMPLETION_CHECKLIST_FROM (booking lama dibiarkan). */
    public function completionChecklistApplies(): bool
    {
        $from = config('features.completion_checklist_from');

        return $from && $this->created_at && $this->created_at->toDateString() >= $from;
    }

    /**
     * Checklist Selesai (Fase 4): SPK sudah keluar, memo bahan ditutup (bila ada bahan), invoice sudah terbit. Setiap butir: key, label, done, applicable,
     * dan blocker (kalimat yang menjelaskan apa yang menahan). Kosong bila checklist tidak berlaku untuk booking ini.
     *
     * @return list<array{key: string, label: string, done: bool, applicable: bool, blocker: string, detail: ?string}>
     */
    public function completionChecklist(): array
    {
        if (! $this->completionChecklistApplies()) {
            return [];
        }

        $spk = \App\Models\Spk::withoutGlobalScopes()->where('booking_id', $this->id)->first();

        $openMemos = \App\Models\MaterialMemo::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('booking_id', $this->id)->when($spk, fn ($inner) => $inner->orWhere('spk_id', $spk->id)))
            ->whereHas('items')
            ->get()
            ->reject(fn ($memo) => $memo->request_status === \App\Models\MaterialMemo::REQ_REJECTED || $memo->isHandoverLocked());

        $invoice = \App\Services\InvoiceSaleSync::sourceInvoice($this->id);
        $awaiting = $this->awaiting_invoice_at !== null;

        return [
            [
                'key' => 'spk',
                'label' => 'SPK sudah keluar',
                'done' => (bool) ($spk && $spk->checked_out_at),
                'applicable' => true,
                'blocker' => $spk ? 'SPK belum ditandai keluar (jam keluar kendaraan belum diisi).' : 'Lembar Penerimaan (SPK) belum dibuat.',
                'detail' => $spk?->spk_number,
            ],
            [
                'key' => 'memo',
                'label' => 'Memo bahan ditutup',
                'done' => $openMemos->isEmpty(),
                'applicable' => true,
                'blocker' => 'memo ' . $openMemos->pluck('memo_number')->implode(', ') . ' belum ditutup.',
                'detail' => $openMemos->isEmpty() ? null : $openMemos->pluck('memo_number')->implode(', '),
            ],
            [
                'key' => 'invoice',
                'label' => 'Invoice terbit',
                'done' => $invoice !== null,
                'applicable' => true,
                'blocker' => $awaiting
                    ? 'Menunggu invoice: unit sudah diserahkan, Selesai terbuka setelah spv finance menerbitkan invoice.'
                    : 'invoice belum terbit. Minta spv finance menerbitkannya.',
                'detail' => $invoice?->invoice_number,
            ],
        ];
    }

    /**
     * Urutan tahap (key) untuk satu kolom progres booking ini. current_stage:
     * track Kaca Film (atau PPF kalau cuma 1 produk) lalu tahap bersama;
     * secondary_stage: track PPF pada booking dua produk.
     */
    public function stageSequenceFor(string $column): array
    {
        $both = $this->product_kaca_film && $this->product_ppf;

        if ($column === 'secondary_stage') {
            return array_keys(BookingMessage::PRODUCT_STAGES['ppf']);
        }

        $sequence = [];
        if ($this->product_kaca_film) {
            $sequence = array_merge($sequence, array_keys(BookingMessage::PRODUCT_STAGES['kaca_film']));
        }
        if ($this->product_ppf && ! $both) {
            $sequence = array_merge($sequence, array_keys(BookingMessage::PRODUCT_STAGES['ppf']));
        }

        return array_merge($sequence, array_keys(BookingMessage::SHARED_STAGES));
    }

    /**
     * Prasyarat tahap Quality Check: semua produk yang dipesan sudah sampai
     * tahap terakhirnya. Null kalau boleh. Dipakai chat staff DAN koreksi tahap
     * supaya aturannya satu.
     */
    public function qualityCheckBlocker(): ?string
    {
        $kacaFilmLast = array_key_last(BookingMessage::PRODUCT_STAGES['kaca_film']);
        $ppfLast = array_key_last(BookingMessage::PRODUCT_STAGES['ppf']);
        $both = $this->product_kaca_film && $this->product_ppf;

        $kacaFilmDone = ! $this->product_kaca_film || $this->current_stage === $kacaFilmLast;
        $ppfDone = ! $this->product_ppf
            || ($both ? $this->secondary_stage === $ppfLast : $this->current_stage === $ppfLast);

        return ($kacaFilmDone && $ppfDone)
            ? null
            : 'Quality Check belum bisa ditandai — semua produk yang dipesan (Kaca Film/PPF) harus sama-sama sampai tahap terakhirnya dulu.';
    }

    /** Kabar Siap Diambil ke pelanggan, dan ke Spv Finance supaya invoice terbit sebelum serah terima. Terkirim setelah commit. */
    public function notifyReadyForPickup(): void
    {
        $customerId = (int) $this->customer_id;
        $bookingId = $this->id;
        $bookingNumber = $this->booking_number;

        DB::afterCommit(function () use ($customerId, $bookingId, $bookingNumber) {
            try {
                app(\App\Services\PushNotificationService::class)->sendToCustomer(
                    $customerId,
                    'Kendaraan Siap Diambil',
                    "Kendaraan (booking {$bookingNumber}) sudah lolos pemeriksaan akhir dan siap diambil.",
                    ['type' => 'booking_ready', 'booking_id' => $bookingId],
                );
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                $financeIds = User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('name', 'spv_finance'))->pluck('id');
                app(\App\Services\PushNotificationService::class)->sendToUsers($financeIds, 'QC lolos: terbitkan invoice', "Booking {$bookingNumber} lolos Quality Check. Invoice siap diterbitkan.", ['type' => 'invoice_ready', 'booking_id' => $bookingId]);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Pengerjaan sudah dimulai: tahap APA PUN sudah ditandai. Booking Kaca
     * Film + PPF menyimpan tahap PPF di secondary_stage, jadi cek
     * current_stage saja salah untuk yang dikerjakan dari PPF dulu.
     */
    public function hasWorkStarted(): bool
    {
        return filled($this->current_stage) || filled($this->secondary_stage);
    }

    /**
     * Label "dibatalkan oleh" untuk laporan: customer / nama staff / sistem.
     * $fallback dipakai booking lama (sebelum kolom cancelled_by_* ada).
     */
    public function cancelledByLabel(?string $fallback = null): string
    {
        return match ($this->cancelled_by_type) {
            'customer' => 'Pelanggan',
            'staff'    => User::whereKey($this->cancelled_by_id)->value('name') ?? 'Staff',
            'system'   => 'Sistem (otomatis)',
            default    => $fallback ?? 'Sistem (otomatis)',
        };
    }

    /**
     * Batalkan booking SEKALIGUS mencatat alasan terstruktur (siapa, kapan,
     * kenapa). $byType: 'customer' | 'staff' | 'system'. Dipanggil di dalam
     * transaction + lock oleh tiap jalur pembatalan.
     */
    public function cancelWith(string $byType, ?int $byId, ?string $reason): void
    {
        $this->update([
            'status'            => 'cancelled',
            'cancel_reason'     => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'cancelled_by_type' => $byType,
            'cancelled_by_id'   => $byId,
            'cancelled_at'      => now(),
        ]);
    }

    protected static function booted(): void
    {
        static::updating(function (Booking $booking) {
            if ($booking->isDirty('status')) {
                $from = (string) $booking->getOriginal('status');

                if (! static::canTransition($from, (string) $booking->status)) {
                    throw new \DomainException("Status booking tidak bisa diubah dari \"{$from}\" ke \"{$booking->status}\".");
                }

                // Konfirmasi mengunci tanggal di kalender toko, jadi pengajuan jadwal ulang dari pelanggan harus diputuskan dulu (berlaku untuk
                // semua jalur: aplikasi karyawan, panel, dan kode lain).
                if ($from === 'pending' && $booking->status === 'confirmed' && $booking->rescheduleRequests()->where('status', 'pending')->exists()) {
                    throw new \DomainException(self::PENDING_RESCHEDULE_BLOCKS_CONFIRM);
                }

                // Fase 5: waktu konfirmasi (dasar laporan SLA), terisi sekali.
                if ($booking->status === 'confirmed' && empty($booking->confirmed_at)) {
                    $booking->confirmed_at = now();
                }
            }
        });

        static::creating(function (Booking $booking) {
            if ($booking->status === 'confirmed' && empty($booking->confirmed_at)) {
                $booking->confirmed_at = now();
            }

            if (empty($booking->booking_number)) {
                $booking->booking_number = static::generateBookingNumber();
            }

            // duration_days SELALU diisi eksplisit di sini (bukan cuma
            // fallback di accessor) supaya query kapasitas
            // (confirmedOverlapCount) bisa langsung pakai kolomnya tanpa
            // perlu tahu product_ppf row lain satu-satu.
            if (empty($booking->duration_days)) {
                $booking->duration_days = self::defaultDurationDays((bool) $booking->product_ppf, (bool) $booking->ppf_exterior, (bool) $booking->ppf_interior);
            }
        });

        // Rincian PPN (Topik 1, "Keputusan-PPN-DP-Produk-Stok-Ginnva.docx"
        // 2026-09-19) -- OTOMATIS dihitung ulang tiap kali transaction_amount
        // diisi/diubah (create ATAU edit), tidak pernah diinput manual staff.
        // 'saving' (bukan cuma 'creating') supaya booking lama yang
        // transaction_amount-nya diedit setelah fitur ini aktif ikut dapat
        // rincian -- konsisten dengan keputusan "booking baru saja" (booking
        // lama yang TIDAK disentuh lagi tetap dpp_amount/ppn_amount null).
        // Tanggal selesai (Penjualan Fase 3): terisi sekali saat status menjadi completed lewat jalur mana pun (aplikasi staf, panel, aksi
        // lain); tidak ditimpa kalau sudah ada (mis. dikoreksi admin).
        static::saving(function (Booking $booking) {
            if ($booking->isDirty('status') && $booking->status === 'completed' && ! $booking->completed_at) {
                $booking->completed_at = now();
            }
        });

        // PPF Full Body: Detailing + Premium Wash otomatis ikut. Hanya saat cakupan baru dipilih, jadi booking lama tidak berubah.
        static::saving(function (Booking $booking) {
            if (! $booking->product_ppf) {
                $booking->ppf_area = $booking->ppf_scope = null;
                $booking->ppf_exterior = $booking->ppf_interior = false;

                return;
            }

            // Jalur lama yang hanya mengisi ppf_area (mis. data atau tes lama): turunkan dua penanda darinya.
            if (! $booking->ppf_exterior && ! $booking->ppf_interior && $booking->ppf_area && $booking->isDirty('ppf_area')) {
                $booking->ppf_exterior = in_array($booking->ppf_area, [self::PPF_AREA_EXTERIOR, self::PPF_AREA_BOTH], true);
                $booking->ppf_interior = in_array($booking->ppf_area, [self::PPF_AREA_INTERIOR, self::PPF_AREA_BOTH], true);
            }

            // ppf_area diturunkan dari dua penanda supaya pembaca lama tetap konsisten.
            $booking->ppf_area = match (true) {
                (bool) $booking->ppf_exterior && (bool) $booking->ppf_interior => self::PPF_AREA_BOTH,
                (bool) $booking->ppf_interior => self::PPF_AREA_INTERIOR,
                (bool) $booking->ppf_exterior => self::PPF_AREA_EXTERIOR,
                default => null,
            };

            // Interior saja hanya satu paket (tanpa Full Body/Part); cakupan dan daftar panel hanya untuk Eksterior.
            if ($booking->ppf_interior && ! $booking->ppf_exterior) {
                $booking->ppf_scope = null;
            }

            if ($booking->ppf_scope === self::PPF_SCOPE_FULL_BODY && $booking->isDirty('ppf_scope')) {
                $booking->product_detailing = true;
                $booking->product_premium_wash = true;
            }
        });

        // Jadwal mulai diganti: hari yang dilewati milik jadwal lama tidak berlaku lagi (dihitung ulang saat perlu diperpanjang).
        static::saving(function (Booking $booking) {
            if ($booking->exists && $booking->isDirty('preferred_date') && ! $booking->isDirty('paused_dates')) {
                $booking->paused_dates = null;
            }
        });

        static::saving(function (Booking $booking) {
            if (! $booking->isDirty('transaction_amount')) {
                return;
            }

            $booking->applyPpnBreakdown();
        });
    }

    /**
     * Hitung dpp_amount & ppn_amount dari transaction_amount saat ini,
     * asumsi harga SUDAH inclusive PPN 11% (DPP = Total / 1.11, PPN =
     * Total - DPP). transaction_amount kosong/0 -> kedua kolom di-null-kan
     * (bukan 0) supaya "belum ada transaksi" tetap beda dari "transaksi
     * Rp 0 dgn PPN Rp 0".
     */
    public function applyPpnBreakdown(): void
    {
        $total = (float) ($this->transaction_amount ?? 0);

        if ($total <= 0) {
            $this->dpp_amount = null;
            $this->ppn_amount = null;

            return;
        }

        $dpp = round($total / (1 + self::PPN_RATE), 2);

        $this->dpp_amount = $dpp;
        $this->ppn_amount = round($total - $dpp, 2);
    }

    protected static function generateBookingNumber(): string
    {
        do {
            $candidate = 'BKG-' . now()->format('Ym') . '-' . Str::upper(Str::random(4));
        } while (static::where('booking_number', $candidate)->exists());

        return $candidate;
    }

    /**
     * Alasan pindah jadwal ikut di log aktivitas OTOMATIS (satu entri per
     * perpindahan, 2026-10-03) -- bukan entri manual kedua.
     */
    public function tapActivity(\Spatie\Activitylog\Models\Activity $activity, string $eventName): void
    {
        if ($this->rescheduleReason) {
            $activity->properties = $activity->properties->put('reason', $this->rescheduleReason);
        }
    }

    /** Hanya booking yang benar-benar penjualan (bukan Giveaway/Maintenance); dipakai laporan penjualan, komisi, dan poin. */
    public function scopePenjualan($query)
    {
        return $query->where($query->getModel()->getTable() . '.booking_category', self::CATEGORY_PENJUALAN);
    }

    public function isPenjualan(): bool
    {
        return ($this->booking_category ?? self::CATEGORY_PENJUALAN) === self::CATEGORY_PENJUALAN;
    }

    public function getBookingCategoryLabelAttribute(): string
    {
        return $this->categoryLabel();
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->booking_category ?? self::CATEGORY_PENJUALAN] ?? ucfirst((string) $this->booking_category);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'booking_category', 'current_stage', 'secondary_stage', 'store_id', 'preferred_date', 'duration_days', 'notes', 'referral_code', 'transaction_amount', 'partner_id', 'voucher_claim_id', 'voucher_discount', 'next_service_reminder_at', 'warranty_claim_id', 'warranty_id', 'cancel_reason', 'cancelled_by_type', 'cancelled_at', 'no_show_at', 'completed_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('booking')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Booking #{$this->booking_number} dibuat",
                'updated' => "Booking #{$this->booking_number} diubah",
                'deleted' => "Booking #{$this->booking_number} dihapus",
                default   => "Booking #{$this->booking_number} — {$eventName}",
            });
    }
}
