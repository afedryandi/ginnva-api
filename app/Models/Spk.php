<?php

namespace App\Models;

use App\Models\Concerns\HasStoreScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Digitalisasi form kertas "Surat Perintah Kerja" (SPK) -- 2026-09-16,
 * V1 murni dokumen isi + cetak PDF (analog pola Invoice), lihat
 * migrasi create_spks_table untuk alasan lengkap & keterbatasan.
 *
 * KEPUTUSAN DIDOKUMENTASIKAN EKSPLISIT 2026-09-25 (audit SPK, sebelumnya
 * cuma tersirat dari scope migrasi, tidak pernah ditulis sebagai
 * keputusan produk): SPK SENGAJA tidak sinkron ke Booking::status sama
 * sekali -- checked_out_at terisi ("kendaraan keluar") TIDAK mengubah
 * status booking terkait (mis. tidak otomatis jadi 'completed'), dan
 * sebaliknya. Keduanya independen: Booking::status mewakili siklus
 * hidup JADWAL/kapasitas (pending/confirmed/completed/cancelled, lihat
 * Booking::fullDatesInRange()), sedangkan Spk mewakili dokumen kerja
 * FISIK per kunjungan (checklist, kondisi kendaraan, jam masuk/keluar).
 * Staff tetap menyelesaikan Booking secara terpisah lewat "Proses
 * Referral" (lihat BookingPostingService) -- SPK selesai bukan sinyal
 * bahwa pendapatan sudah tercatat.
 */
class Spk extends Model
{
    use LogsActivity;
    use HasStoreScope;

    public const VEHICLE_TYPE_LABELS = [
        'sedan' => 'Sedan',
        'suv' => 'SUV',
        'mpv' => 'MPV',
        'jeep' => 'Jeep',
    ];

    public const FUEL_LEVEL_LABELS = [
        'e' => 'E',
        'quarter' => '1/4',
        'half' => '1/2',
        'three_quarter' => '3/4',
        'f' => 'F',
    ];

    public const DAMAGE_CODE_LABELS = [
        'C' => 'Cat Luka/Belang (Stone Chip, Repaint)',
        'B' => 'Baret Dalam',
        'P' => 'Penyok',
        'G' => 'Kaca Baret/Retak',
        'M' => 'Komponen Hilang',
        'OS' => 'Over Spray',
    ];

    /**
     * Daftar checklist bawaan form kertas asli -- dipakai
     * SpkService::create() buat mengisi awal tiap kategori supaya
     * staff tinggal centang, bukan ngetik ulang tiap kali. Tetap bisa
     * ditambah/dihapus manual lewat Repeater (lihat SpkResource).
     * Premium Wash ditambahkan 2026-10-26 (layanan itu belum ada saat form kertas dibuat); SPK yang sudah ada tidak berubah.
     */
    public const DEFAULT_CHECKLIST = [
        'pekerjaan' => ['Full Detailing', 'Premium Wash', 'PPF', 'Kaca Film'],
        'extra_service' => ['Watermark Remover', 'Exterior Detailing', 'Interior Detailing', 'Engine Detailing', 'Glass Cleaning', 'Wheel Cleaning'],
        'perlengkapan' => ['STNK', 'Ban Serep', 'Dongkrak + Tuas', 'Perkakas (Kunci Pas)', 'Karpet dalam', 'Headunit/Sound System', 'Karpet Bagasi', 'Tutup Velg'],
    ];

    /**
     * Isi notifikasi "kendaraan keluar". SPK dan status booking sengaja berdiri sendiri (lihat catatan di atas), jadi bila booking masih
     * berstatus dikonfirmasi, staf diingatkan untuk menyelesaikan dan memprosesnya (Proses Referral), karena pendapatan baru tercatat di sana.
     */
    public function checkoutNotice(): string
    {
        $text = "SPK #{$this->spk_number} untuk {$this->customer_name} sudah ditandai kendaraan keluar.";

        if ($this->booking && $this->booking->status === 'confirmed') {
            $text .= " Booking {$this->booking->booking_number} masih berstatus Dikonfirmasi: selesaikan dan proses bookingnya.";
        }

        return $text;
    }

    /**
     * SPK kaca film arsitektur (gedung/rumah). Belum ada sistem khususnya: penandanya butir Uraian Pekerjaan tambahan yang dicentang dan memuat kata
     * "arsitektur". Lembar cetaknya tanpa bagian kendaraan (2026-12-24).
     */
    public function isArchitectural(): bool
    {
        return $this->checklistItems->contains(fn ($item) => $item->category === 'pekerjaan' && $item->is_checked && str_contains(mb_strtolower((string) $item->label), 'arsitektur'));
    }

    protected $fillable = [
        'spk_number',
        'store_id',
        'booking_id',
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
        'created_by',
    ];

    protected $casts = [
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
        'vehicle_km' => 'integer',
    ];

    /** Plat dirapikan saat disimpan (huruf besar, spasi tunggal), sama dengan Booking dan Memo (VehicleFormat). */
    public function setVehiclePlateAttribute(?string $value): void
    {
        $this->attributes['vehicle_plate'] = \App\Support\VehicleFormat::normalizePlate($value);
    }

    /** "Toyota Avanza 1.5 G": merek, model, dan varian untuk tampilan. SPK lama menyimpan semuanya di kolom merek, jadi tetap tampil utuh. */
    public function getVehicleNameAttribute(): string
    {
        return \App\Support\VehicleFormat::name($this->vehicle_brand, $this->vehicle_model, $this->vehicle_variant);
    }

    protected static function booted(): void
    {
        // Pelanggan dan kendaraan dibaca dari booking (BookingMirror): nilai dari booking menimpa isian yang dikirim.
        static::saving(fn (self $spk) => \App\Services\BookingMirror::applyToSpk($spk));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Installer yang mengerjakan SPK manual (tanpa booking). SPK berbooking memakai installer booking-nya. */
    public function installers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'spk_installers')->withTimestamps();
    }

    /** Installer yang berhak melihat / melengkapi SPK ini: installer booking-nya, installer yang ditugaskan, atau pembuatnya. */
    public function isAccessibleToInstaller(User $user): bool
    {
        return $this->created_by === $user->id
            || $this->installers()->where('users.id', $user->id)->exists()
            || ($this->booking_id !== null && $this->booking()->first()?->installers()->where('users.id', $user->id)->exists() === true);
    }

    /** Memo Barang yang dibuat dari SPK ini (alur Booking -> SPK -> Memo). */
    public function materialMemos(): HasMany
    {
        return $this->hasMany(MaterialMemo::class);
    }

    /**
     * Pemakaian gulungan PPF/WF untuk SPK ini (hanya baca): yang dicatat dengan SPK-nya, ditambah yang dicatat ke booking yang sama.
     * Mencatat pemakaian tetap lewat menu Produk PPF/WF (Kode Gulungan, Catat Pemakaian).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ScrollCodeUsage>
     */
    public function rollUsages(): \Illuminate\Database\Eloquent\Collection
    {
        return ScrollCodeUsage::query()
            ->where(fn ($q) => $q->where('spk_id', $this->id)->when($this->booking_id, fn ($inner) => $inner->orWhere('booking_id', $this->booking_id)))
            ->with(['scrollCode:id,code,film_product_id', 'scrollCode.filmProduct:id,sku,name', 'user:id,name'])
            ->orderBy('id')
            ->get();
    }

    public function checklistItems(): HasMany
    {
        return $this->hasMany(SpkChecklistItem::class)->orderBy('sort_order');
    }

    public function damageMarks(): HasMany
    {
        return $this->hasMany(SpkDamageMark::class);
    }

    /**
     * Dipakai KHUSUS di PDF (resources/views/pdf/spk.blade.php) -- DomPDF
     * tidak bisa diandalkan buat "position: absolute" di dalam sel
     * tabel (titik overlay CSS terbukti meleset/keluar border, lihat
     * screenshot user 2026-09-16). Solusinya titik-titik digambar
     * LANGSUNG ke bitmap-nya pakai GD (bukan overlay HTML/CSS), jadi
     * hasilnya cuma 1 <img> normal yang pasti tetap di dalam sel
     * tabel apa pun. Filament & mobile app TETAP pakai overlay
     * HTML/CSS biasa (rendernya di browser sungguhan, bukan DomPDF,
     * jadi position:absolute di situ aman-aman saja).
     */
    public function damageDiagramDataUri(): string
    {
        $path = public_path('images/spk-car-diagram.png');

        if (! is_file($path) || ! function_exists('imagecreatefrompng')) {
            return '';
        }

        $codeColors = [
            'C' => [239, 68, 68],
            'B' => [249, 115, 22],
            'P' => [234, 179, 8],
            'G' => [59, 130, 246],
            'M' => [139, 92, 246],
            'OS' => [34, 197, 94],
        ];

        $image = imagecreatefrompng($path);
        imagesavealpha($image, true);
        $width = imagesx($image);
        $height = imagesy($image);
        // (diminta user 2026-09-16 -- percobaan sebelumnya 0.04 kebesaran).
        $radius = (int) round(min($width, $height) * 0.03);

        // TTF bawaan paket dompdf/dompdf (SELALU ada di server mana pun
        // barryvdh/laravel-dompdf ter-install, tidak perlu font
        // terpisah) -- dipakai supaya ukuran huruf bisa diatur bebas
        // (font bawaan GD/imagestring mentok di 15px, kekecilan kalau
        // gambar 1120px ini di-downscale jadi ~250px di halaman cetak).
        $fontPath = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $useTtf = is_file($fontPath);
        $fontSize = (int) round($radius * 0.7);

        foreach ($this->damageMarks as $mark) {
            [$r, $g, $b] = $codeColors[$mark->code] ?? [102, 102, 102];
            $x = (int) round(((float) $mark->x_percent / 100) * $width);
            $y = (int) round(((float) $mark->y_percent / 100) * $height);

            $white = imagecolorallocate($image, 255, 255, 255);
            $fill = imagecolorallocate($image, $r, $g, $b);

            imagefilledellipse($image, $x, $y, ($radius + 3) * 2, ($radius + 3) * 2, $white);
            imagefilledellipse($image, $x, $y, $radius * 2, $radius * 2, $fill);

            if ($useTtf) {
                // Centering yang benar HARUS ikut memperhitungkan offset
                // bbox[0]/bbox[1] (bukan cuma lebar/tinggi-nya) --
                // sebelumnya cuma dikurangi textWidth/2 & ditambah
                // textHeight/2 dari titik (x,y) tanpa koreksi offset ini,
                // hasilnya huruf kelihatan "miring"/tidak center persis
                // (keluhan user 2026-09-16).
                $bbox = imagettfbbox($fontSize, 0, $fontPath, $mark->code);
                $textWidth = $bbox[2] - $bbox[0];
                $textHeight = $bbox[1] - $bbox[7];
                $textX = (int) round($x - $textWidth / 2 - $bbox[0]);
                $textY = (int) round($y + $textHeight / 2 - $bbox[1]);
                imagettftext($image, $fontSize, 0, $textX, $textY, $white, $fontPath, $mark->code);
            } else {
                // Fallback kalau path dompdf berubah/tidak ketemu --
                // font bawaan GD, lebih kecil tapi tetap ada label.
                $font = 5;
                $textWidth = imagefontwidth($font) * strlen($mark->code);
                $textHeight = imagefontheight($font);
                imagestring($image, $font, (int) ($x - $textWidth / 2), (int) ($y - $textHeight / 2), $mark->code, $white);
            }
        }

        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,' . base64_encode($bytes);
    }

    /**
     * GAP DIPERBAIKI 2026-09-25 (audit SPK) -- SEBELUMNYA murni
     * count()+1 (sama pola dengan Invoice::generateNumberForStore()),
     * beda dari Booking::generateBookingNumber()/Quotation::
     * generateQuotationNumber() yang sudah pakai do-while(...exists())
     * di codebase ini sendiri. count()+1 rawan tabrakan kalau 2 SPK
     * dibuat nyaris bersamaan untuk toko & hari yang sama (dua-duanya
     * baca count() yang sama SEBELUM salah satu commit) -- transaction
     * DB saja TIDAK cukup mencegah ini tanpa locking eksplisit. Sekarang
     * pakai do-while(exists()) supaya kalau kandidat nomor sudah
     * terpakai (baris lain sempat commit duluan), otomatis coba nomor
     * berikutnya alih-alih diam-diam mengulang nomor yang sama --
     * dipasangkan dengan jaring pengaman terakhir di SpkService::create()
     * (catch QueryException) untuk race yang sangat sempit yang tetap
     * lolos dari loop ini.
     */
    public static function generateNumberForStore(int $storeId): string
    {
        $prefix = 'SPK/' . $storeId . '/' . now()->format('ymd') . '/';
        $sequence = self::where('spk_number', 'like', $prefix . '%')->count() + 1;

        do {
            $candidate = $prefix . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $sequence++;
        } while (self::where('spk_number', $candidate)->exists());

        return $candidate;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['checked_in_at', 'checked_out_at', 'notes'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('spk');
    }
}
