<?php

namespace App\Models;

use App\Support\WindowFilmCut;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ScrollCode extends Model
{
    use LogsActivity;

    protected $fillable = [
        'code',
        'film_product_id',
        'store_id',
        'status',
        'usage_count',
        'max_usage',
        'total_length_meters',
        'remaining_length_meters',
        'length_adjustment_meters',
        'purchase_cost',
        'allocated_at',
        'used_at',
        'warranty_code',
        'stock_batch_id',
        'sold_from_status',
    ];

    protected $casts = [
        'total_length_meters'     => 'decimal:2',
        'remaining_length_meters' => 'decimal:2',
        'length_adjustment_meters' => 'decimal:2',
        'purchase_cost'           => 'decimal:2',
        'allocated_at'            => 'datetime',
        'used_at'                 => 'datetime',
    ];

    /**
     * Harga per meter, diturunkan dari purchase_cost/total_length_meters
     * -- null kalau salah satu belum diisi (audit Majoo f7, "Kolom Laba
     * Kotor"). BUKAN disimpan sebagai kolom sendiri supaya tidak bisa
     * drift dari 2 sumber (purchase_cost & total_length_meters) yang
     * masing-masing bisa diedit terpisah lewat "Edit Panjang & Harga".
     */
    public function stockBatch(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(StockBatch::class);
    }

    public function costPerMeter(): ?float
    {
        if ($this->purchase_cost === null || $this->total_length_meters === null || (float) $this->total_length_meters <= 0) {
            return null;
        }

        return (float) $this->purchase_cost / (float) $this->total_length_meters;
    }

    /**
     * Alasan gulungan ini tidak boleh dihapus lewat panel (audit Kode Gulungan, 2026-11-02): menghapusnya menghilangkan riwayat pemakaian dan
     * mutasi (cascade), melepas tautan barang (diset null), dan membuat nomor garansi yang merujuk kodenya tanpa asal. Kosong berarti aman.
     * Perintah scroll-codes:delete sengaja tidak memakainya (alat bersih-bersih data uji yang meminta konfirmasi eksplisit).
     *
     * @return array<int, string>
     */
    public function deleteBlockers(): array
    {
        $reasons = [];

        if (($usages = $this->usages()->count()) > 0) {
            $reasons[] = "{$usages} riwayat pemakaian";
        }

        if (($warranties = $this->warranties()->count()) > 0) {
            $reasons[] = "{$warranties} garansi";
        }

        if (($transfers = $this->transfers()->count()) > 0) {
            $reasons[] = "{$transfers} riwayat mutasi";
        }

        if ($item = $this->inventoryItem()->first(['id', 'code'])) {
            $reasons[] = "terkait barang {$item->code}";
        }

        if (($offcuts = $this->offcuts()->count()) > 0) {
            $reasons[] = "{$offcuts} potongan sisa";
        }

        if (($lines = InvoiceItem::where('scroll_code_id', $this->id)->count()) > 0) {
            $reasons[] = "{$lines} baris invoice";
        }

        return $reasons;
    }

    /** Berapa hari roll yang sudah habis masih bisa dipilih di garansi (garansi dibuat sesudah pemasangan). */
    public const WARRANTY_GRACE_DAYS = 30;

    /**
     * Pilihan roll di form garansi: roll yang sudah keluar, roll yang habis belum lewat masa tenggang (kecuali kapasitas pasangnya sudah
     * penuh), dan roll yang sudah tercatat di garansi itu ($keep). Roll di gudang dan roll terjual tidak ikut.
     */
    public function scopeSelectableForWarranty(\Illuminate\Database\Eloquent\Builder $query, ?string $keep = null): void
    {
        $query->where(fn ($q) => $q
            ->where('status', 'allocated')
            ->orWhere(fn ($used) => $used
                ->where('status', 'used')
                ->where('used_at', '>=', now()->subDays(self::WARRANTY_GRACE_DAYS))
                ->where(fn ($capacity) => $capacity->whereNull('max_usage')->orWhereColumn('usage_count', '<', 'max_usage')))
            ->orWhere('code', $keep));
    }

    public function warrantyOptionLabel(): string
    {
        return $this->status === 'used' ? "{$this->code} (habis)" : $this->code;
    }

    /** Roll utuh yang boleh dijual: belum habis atau terjual, belum pernah dipakai, tanpa sisa potongan dan garansi. */
    public function scopeSellable(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->whereIn('status', ['unallocated', 'allocated'])
            ->where('usage_count', 0)
            ->where(fn ($q) => $q->whereNull('remaining_length_meters')->orWhereColumn('remaining_length_meters', '>=', 'total_length_meters'))
            ->whereDoesntHave('usages')
            ->whereDoesntHave('offcuts')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('warranties')->where(fn ($w) => $w
                ->whereColumn('warranties.roll_number', 'scroll_codes.code')
                ->orWhereColumn('warranties.roll_number_2', 'scroll_codes.code')
                ->orWhereColumn('warranties.roll_number_front', 'scroll_codes.code')
                ->orWhereColumn('warranties.roll_number_side_rear', 'scroll_codes.code')
                ->orWhereColumn('warranties.roll_number_sunroof', 'scroll_codes.code')));
    }

    /** Alasan roll ini tidak bisa dijual, atau null bila masih utuh. */
    public function sellProblem(): ?string
    {
        if ($this->status === 'sold') {
            return "Roll {$this->code} sudah terjual di invoice lain.";
        }

        return self::query()->sellable()->whereKey($this->getKey())->exists()
            ? null
            : "Roll {$this->code} sudah tidak utuh (pernah dipakai, punya sisa potongan, atau garansi), jadi tidak bisa dijual.";
    }

    public function offcuts()
    {
        return $this->hasMany(ScrollCodeOffcut::class);
    }

    /**
     * Simpan potongan sisa (wasted) dari gulungan ini: satu baris per potongan, ukurannya opsional (kaca film). Bukan stok inventori dan tanpa nilai uang.
     *
     * @return \Illuminate\Support\Collection<int, ScrollCodeOffcut>
     *
     * @throws \InvalidArgumentException
     */
    public function storeOffcuts(int $count, ?string $location, ?string $notes, ?int $userId, ?int $originMemoId = null, ?int $lengthCm = null, ?int $widthCm = null): \Illuminate\Support\Collection
    {
        if (($lengthCm === null) !== ($widthCm === null)) {
            throw new \InvalidArgumentException('Isi panjang dan lebar potongan, atau kosongkan keduanya.');
        }

        if ($lengthCm !== null && ($lengthCm < 1 || $lengthCm > 3000 || $widthCm < 1 || $widthCm > WindowFilmCut::ROLL_WIDTH_CM)) {
            throw new \InvalidArgumentException('Ukuran potongan tidak wajar: panjang sampai 3000 cm, lebar sampai ' . WindowFilmCut::ROLL_WIDTH_CM . ' cm.');
        }

        if ($count < 1 || $count > 50) {
            throw new \InvalidArgumentException('Jumlah potongan harus antara 1 dan 50.');
        }

        return DB::transaction(function () use ($count, $location, $notes, $userId, $originMemoId, $lengthCm, $widthCm) {
            if (self::whereKey($this->id)->lockForUpdate()->firstOrFail()->status === 'sold') {
                throw new \InvalidArgumentException('Gulungan ini sudah terjual.');
            }

            return collect(range(1, $count))->map(fn () => $this->offcuts()->create([
                'store_id' => $this->store_id,
                'length_cm' => $lengthCm,
                'width_cm' => $widthCm,
                'piece_no' => $this->nextPieceNo(),
                'origin_memo_id' => $originMemoId,
                'location' => $location !== null && trim($location) !== '' ? trim($location) : null,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'status' => ScrollCodeOffcut::STORED,
                'created_by' => $userId,
            ]));
        });
    }

    /** Nomor potongan berikutnya pada roll ini; melewati id sisa lama (tanpa nomor) supaya kodenya tidak kembar. Panggil saat baris roll terkunci. */
    public function nextPieceNo(): int
    {
        $next = (int) $this->offcuts()->max('piece_no') + 1;

        while ($this->offcuts()->whereNull('piece_no')->whereKey($next)->exists()) {
            $next++;
        }

        return $next;
    }

    public function isWindowFilm(): bool
    {
        return $this->filmProduct?->product_type === 'window_film';
    }

    /**
     * Catat pemakaian roll kaca film sebagai ukuran potongan: meter berkurang sebesar potongan terpanjang, sisanya disimpan berukuran dan berkode.
     *
     * @param  array<int, array{length_cm: int|string, width_cm: int|string}>  $pieces
     *
     * @throws \InvalidArgumentException
     */
    public function recordCut(array $pieces, ?int $userId = null, ?string $note = null, ?int $bookingId = null, ?int $spkId = null, ?string $spkNumber = null, ?int $failureRequestId = null): ScrollCodeUsage
    {
        if (! $this->isWindowFilm()) {
            throw new \InvalidArgumentException('Ukuran potongan hanya untuk roll kaca film.');
        }

        $plan = WindowFilmCut::plan($pieces, null, WindowFilmCut::ROLL_WIDTH_CM);

        return DB::transaction(function () use ($plan, $userId, $note, $bookingId, $spkId, $spkNumber, $failureRequestId) {
            $usage = $this->recordUsage(round($plan['length_cm'] / 100, 2), $userId, $note, $bookingId, $spkId, $spkNumber, $failureRequestId);
            $usage->update(['cut_layout' => $this->storeLeftovers($plan, $userId, ['scroll_code_usage_id' => $usage->id])]);

            return $usage;
        });
    }

    /**
     * Simpan sisa dari hitungan potongan dan kembalikan susunannya lengkap dengan id dan kode tiap sisa (untuk gambar).
     *
     * @param  array<string, mixed>  $plan  hasil WindowFilmCut::plan()
     * @param  array<string, int>  $origin  asal sisa: scroll_code_usage_id atau parent_offcut_id
     * @return array<string, mixed>
     */
    public function storeLeftovers(array $plan, ?int $userId, array $origin): array
    {
        foreach ($plan['leftovers'] as $index => $rect) {
            $offcut = $this->offcuts()->create($origin + [
                'store_id' => $this->store_id,
                'length_cm' => $rect['length_cm'],
                'width_cm' => $rect['width_cm'],
                'piece_no' => $this->nextPieceNo(),
                'status' => ScrollCodeOffcut::STORED,
                'created_by' => $userId,
            ]);
            $offcut->setRelation('scrollCode', $this);
            $plan['leftovers'][$index] += ['offcut_id' => $offcut->id, 'code' => $offcut->code()];
        }

        return $plan;
    }

    /**
     * Sisa panjang yang seharusnya: total dikurangi riwayat pemakaian, ditambah koreksi manual admin. Null bila total belum diisi. Dipakai
     * "Cek Rekonsiliasi".
     */
    public function expectedRemainingLength(): ?float
    {
        if ($this->total_length_meters === null) {
            return null;
        }

        return round((float) $this->total_length_meters - (float) $this->usages()->sum('meters') + (float) $this->length_adjustment_meters, 2);
    }

    /**
     * Koreksi manual Total dan Sisa Panjang oleh admin. Selisih antara sisa yang diisi dan sisa menurut riwayat pemakaian disimpan sebagai
     * length_adjustment_meters, jadi rekonsiliasi tetap bersih tanpa baris pemakaian palsu (yang akan mencemari laporan meter terpakai).
     */
    public function correctLength(?float $total, ?float $remaining): void
    {
        DB::transaction(function () use ($total, $remaining) {
            $roll = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            $adjustment = $total !== null && $remaining !== null
                ? round($remaining - ($total - (float) $roll->usages()->sum('meters')), 2)
                : 0.0;

            $roll->update([
                'total_length_meters' => $total,
                'remaining_length_meters' => $remaining,
                'length_adjustment_meters' => $adjustment,
            ]);

            $this->setRawAttributes($roll->getAttributes());
        });
    }

    public function filmProduct()
    {
        // withTrashed() (audit Daftar Produk 2026-09-25) -- riwayat/
        // traceability roll garansi tetap tampilkan nama produk asli
        // walau produknya sudah dihapus dari katalog aktif.
        return $this->belongsTo(FilmProduct::class)->withTrashed();
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Sisi balik InventoryItem::scrollCode() — unit fisik gudang (kardus/
     * gulungan) yang dikaitkan ke kode ini, kalau sudah pernah didaftarkan
     * lewat menu Barang.
     */
    public function inventoryItem()
    {
        return $this->hasOne(InventoryItem::class);
    }

    /**
     * 1 kode gulungan sekarang bisa dipakai >1 warranty (PPF maupun
     * Window Film, sejak tidak lagi single-use otomatis) — kolom
     * warranty_code di tabel ini cuma menyimpan 1 nilai (warranty
     * TERAKHIR yang memakainya, gampang ketimpa), jadi TIDAK bisa
     * diandalkan untuk menampilkan semua pemakai. Query langsung ke
     * tabel warranties lewat 5 kolom roll_number* untuk dapat daftar
     * lengkapnya.
     */
    public function warranties()
    {
        return \App\Models\Warranty::query()
            ->where('roll_number', $this->code)
            ->orWhere('roll_number_2', $this->code)
            ->orWhere('roll_number_front', $this->code)
            ->orWhere('roll_number_side_rear', $this->code)
            ->orWhere('roll_number_sunroof', $this->code);
    }

    /**
     * Riwayat tiap kejadian "Catat Pemakaian" — beda dari usage_count
     * (cuma angka kumulatif tanpa jejak per kejadian/catatan).
     */
    public function usages()
    {
        return $this->hasMany(ScrollCodeUsage::class)->with(['booking:id,booking_number,customer_name', 'spk:id,spk_number,customer_name'])->latest();
    }

    /**
     * Catat pemakaian sekian meter dari gulungan ini — dipanggil dari
     * Filament (ScrollCodeResource/InventoryItemResource) maupun app
     * mobile (staff scan barang, "Catat Pemakaian"). usage_count ikut
     * naik (dipakai gabungan dengan hitungan mobil di WarrantyObserver),
     * dan status otomatis 'used' begitu sisa mencapai 0 — TIDAK perlu
     * "Tandai Habis" manual lagi kalau total_length_meters diisi. Setiap
     * pemakaian JUGA dicatat sebagai 1 baris riwayat (scroll_code_usages)
     * lengkap dengan catatan opsional, supaya bisa dilihat lagi nanti
     * dipakai untuk apa/mobil mana.
     *
     * @throws \InvalidArgumentException kalau meter yang diminta melebihi sisa,
     *         atau gulungan ini belum punya total_length_meters (tidak bisa
     *         dilacak per meter).
     */
    public function recordUsage(float $meters, ?int $userId = null, ?string $note = null, ?int $bookingId = null, ?int $spkId = null, ?string $spkNumber = null, ?int $failureRequestId = null): ScrollCodeUsage
    {
        if ($meters <= 0) {
            throw new \InvalidArgumentException('Jumlah meter harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($meters, $userId, $note, $bookingId, $spkId, $spkNumber, $failureRequestId) {
            $scrollCode = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($scrollCode->status === 'sold') {
                throw new \InvalidArgumentException('Gulungan ini sudah terjual.');
            }

            if ($scrollCode->remaining_length_meters === null) {
                throw new \InvalidArgumentException('Gulungan ini belum punya data Total Panjang — isi dulu lewat menu Kode Gulungan atau Produk PPF/WF.');
            }

            if ($meters > (float) $scrollCode->remaining_length_meters) {
                // Framing "tidak cukup — sisa X" disamakan dengan
                // RawMaterial::recordMovement()/ConsumableItem::recordMovement()
                // untuk validasi kuantitas kurang yang setara.
                throw new \InvalidArgumentException("Meter tidak cukup — sisa panjang gulungan cuma {$scrollCode->remaining_length_meters} meter.");
            }

            $remaining = round((float) $scrollCode->remaining_length_meters - $meters, 2);

            $scrollCode->update([
                'remaining_length_meters' => $remaining,
                'usage_count' => $scrollCode->usage_count + 1,
                'status' => $remaining <= 0 ? 'used' : $scrollCode->status,
                'used_at' => $remaining <= 0 ? now() : $scrollCode->used_at,
            ]);

            // SPK terkait (pilihan dari daftar, atau nomor yang diketik). Nomor yang cocok dengan SPK toko gulungan ini ikut tertaut ke SPK itu; booking-nya
            // menjadi booking pemakaian bila belum dipilih sendiri (penelusuran dan syarat SPK selesai tetap lewat booking).
            $spk = null;
            if ($spkId) {
                $spk = Spk::withoutGlobalScopes()->find($spkId);
            } elseif (filled($spkNumber)) {
                $spk = Spk::withoutGlobalScopes()
                    ->where('spk_number', trim((string) $spkNumber))
                    ->when($scrollCode->store_id, fn ($q) => $q->where('store_id', $scrollCode->store_id))
                    ->first();
            }

            // Pengambilan bahan gagal pasang (Fase 2c): pengajuan yang disetujui diperiksa dan ditandai diambil di transaksi yang sama; booking dan SPK
            // pemakaian mengikuti pengajuan.
            $failure = null;
            if ($failureRequestId) {
                $failure = app(\App\Services\InstallFailureService::class)->claimForUsage(
                    $failureRequestId,
                    (string) $scrollCode->filmProduct?->product_type,
                    $bookingId ?? $spk?->booking_id,
                );
                $spk = $failure->spk_id ? Spk::withoutGlobalScopes()->find($failure->spk_id) : $spk;
            }

            $usage = $scrollCode->usages()->create([
                'meters' => $meters,
                'note' => $note,
                'user_id' => $userId,
                'booking_id' => $failure?->booking_id ?? $bookingId ?? $spk?->booking_id,
                'spk_id' => $spk?->id,
                'spk_number' => $spk?->spk_number ?? (filled($spkNumber) ? trim((string) $spkNumber) : null),
                'install_failure_request_id' => $failure?->id,
            ]);

            $this->setRawAttributes($scrollCode->getAttributes());

            return $usage;
        });
    }

    /**
     * Batalkan/koreksi 1 baris "Catat Pemakaian" yang salah input di
     * lapangan (mis. staff terburu-buru salah ketik meter) — mengembalikan
     * meternya ke remaining_length_meters, mengurangi usage_count, lalu
     * menghapus baris riwayatnya. HANYA dibuka lewat admin (full-access),
     * bukan staff biasa — koreksi stok fisik harus lewat 1 pintu yang bisa
     * dipertanggungjawabkan, dicatat di activity log (lihat LogsActivity di
     * atas) sebagai perubahan pada ScrollCode ini.
     *
     * Status yang sudah 'used' cuma dibuka balik ke 'allocated' kalau baris
     * yang dibatalkan ini TERBUKTI baris pemakaian TERAKHIR (id tertinggi)
     * — sama pola dengan MaterialMemoStockService::isLatestUsage(), supaya
     * tidak salah membuka balik gulungan yang sebenarnya sudah habis oleh
     * pemakaian lain yang lebih baru.
     */
    public function reverseUsage(ScrollCodeUsage $usage): void
    {
        if ($usage->scroll_code_id !== $this->id) {
            throw new \InvalidArgumentException('Baris riwayat ini bukan milik kode gulungan ini.');
        }

        DB::transaction(function () use ($usage) {
            $scrollCode = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            $isLatest = ! $scrollCode->usages()->where('id', '>', $usage->id)->exists();

            // Sisa berukuran dari pemakaian ini ikut hilang; kalau sudah ada yang dipakai atau dibuang, potongan fisiknya tidak bisa disatukan lagi.
            $leftovers = ScrollCodeOffcut::where('scroll_code_usage_id', $usage->id)->lockForUpdate()->get();
            if ($leftovers->contains(fn (ScrollCodeOffcut $o) => $o->status !== ScrollCodeOffcut::STORED)) {
                throw new \InvalidArgumentException('Pemakaian ini tidak bisa dibatalkan: ada sisa potongannya yang sudah dipakai atau dibuang.');
            }
            $leftovers->each->delete();

            $restored = round((float) $scrollCode->remaining_length_meters + (float) $usage->meters, 2);

            $scrollCode->update([
                'remaining_length_meters' => $restored,
                'usage_count' => max(0, $scrollCode->usage_count - 1),
                'status' => ($scrollCode->status === 'used' && $isLatest) ? 'allocated' : $scrollCode->status,
                'used_at' => ($scrollCode->status === 'used' && $isLatest) ? null : $scrollCode->used_at,
            ]);

            $usage->delete();

            $this->setRawAttributes($scrollCode->getAttributes());
        });
    }

    /**
     * Riwayat "Mutasi Roll Film antar cabang" -- keputusan atasan
     * 2026-09-19 (Topik 4, Fase 1). Lihat ScrollCodeTransfer & migrasi
     * create_scroll_code_transfers_table.
     */
    public function transfers()
    {
        return $this->hasMany(ScrollCodeTransfer::class)->latest();
    }

    /**
     * Pindahkan kepemilikan gulungan ini ke store lain + catat 1 baris
     * riwayat mutasi -- pola SAMA PERSIS dengan Asset transfer
     * (AssetResource::transfer action), disederhanakan (tanpa
     * assigned_to/kondisi fisik, cuma store + alasan) karena frekuensi
     * mutasi bahan dikonfirmasi jarang (per bulan/lebih jarang).
     *
     * Cuma kode berstatus 'allocated' yang boleh dimutasi -- 'used' sudah
     * terpasang fisik di kendaraan (tidak ada yang bisa dipindah),
     * 'unallocated' pakai jalur "Alokasi ke Toko" (bulk action yang
     * sudah ada), bukan mutasi.
     *
     * @throws \InvalidArgumentException kalau status bukan 'allocated',
     *         atau tujuan sama dengan toko asal.
     */
    public function transferTo(int $toStoreId, ?string $reason, ?int $userId): ScrollCodeTransfer
    {
        return DB::transaction(function () use ($toStoreId, $reason, $userId) {
            $scrollCode = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($scrollCode->status !== 'allocated') {
                throw new \InvalidArgumentException('Cuma kode gulungan berstatus "Dialokasi" yang bisa dimutasi -- kode "Belum Dialokasi" pakai Alokasi ke Toko, kode "Terpakai" sudah terpasang fisik.');
            }

            if ((int) $scrollCode->store_id === $toStoreId) {
                throw new \InvalidArgumentException('Toko tujuan sama dengan toko asal.');
            }

            $transfer = ScrollCodeTransfer::create([
                'scroll_code_id' => $scrollCode->id,
                'from_store_id' => $scrollCode->store_id,
                'to_store_id' => $toStoreId,
                'reason' => $reason,
                'performed_by' => $userId,
            ]);

            $scrollCode->update(['store_id' => $toStoreId]);

            $this->setRawAttributes($scrollCode->getAttributes());

            return $transfer;
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'store_id', 'total_length_meters', 'remaining_length_meters', 'length_adjustment_meters', 'max_usage', 'purchase_cost'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('scroll_code')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Kode gulungan \"{$this->code}\" didaftarkan",
                'updated' => "Kode gulungan \"{$this->code}\" diubah",
                'deleted' => "Kode gulungan \"{$this->code}\" dihapus",
                default => "Kode gulungan \"{$this->code}\" — {$eventName}",
            });
    }
}
