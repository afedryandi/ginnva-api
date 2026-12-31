<?php

namespace App\Models;

use App\Models\Concerns\Acknowledgeable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class RawMaterial extends Model
{
    use LogsActivity;
    use Acknowledgeable;

    /** Nama kemasan bahan berkelipatan; kosong berarti botol. */
    public function packageLabel(): string
    {
        return filled($this->package_label) ? trim((string) $this->package_label) : 'botol';
    }

    /** Keterangan di bawah isian jumlah memo untuk bahan berkelipatan: jumlah kemasan, isi murni, dan campuran air. Null kalau tidak berkelipatan. */
    public function amountHelp(float|int|string|null $qty): ?string
    {
        $size = (float) $this->withdrawal_multiple;

        if ($size <= 0) {
            return null;
        }

        $number = fn (float $n) => \App\Support\LineReplacementLog::number($n);
        $amounts = function (float $bottles) use ($size, $number): string {
            $pure = $number($bottles * $size) . ' ' . $this->unit;

            return (float) $this->diluted_volume > 0
                ? "{$pure} murni · " . $number($bottles * (float) $this->diluted_volume) . " {$this->unit} campuran air"
                : $pure;
        };

        if ((float) $qty <= 0) {
            return "Isi dalam {$this->unit}, kelipatan " . $number($size) . ' (1 ' . $this->packageLabel() . ' = ' . $amounts(1) . ').';
        }

        $bottles = (float) $qty / $size;

        return '= ' . $number($bottles) . ' ' . $this->packageLabel() . ' · ' . $amounts($bottles);
    }

    protected $fillable = [
        'name',
        'code',
        'category',
        'received_date',
        'unit',
        // Konversi satuan beli → satuan dasar (audit Majoo f38) --
        // opsional, murni pembantu input di "Catat Stok". `unit` &
        // `current_stock` TETAP selalu dalam satuan dasar (ml/gram/dst),
        // tidak pernah dalam purchase_unit. Lihat migrasi
        // 2026_09_22_000014.
        'purchase_unit',
        'purchase_conversion_factor',
        'current_stock',
        'reorder_point',
        'withdrawal_multiple',
        'diluted_volume',
        'package_label',
        'is_non_stock',
        // Bahan pakai bersama (kemasan tidak dibagi, mis. tabung 400 ml): dicatat per siklus kemasan, tidak dinilai per booking.
        'is_shared_pack',
        'adjustment_note_threshold',
        'preferred_supplier_id',
        'unit_cost',
        'expiry_date',
        'notes',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'current_stock' => 'decimal:2',
        'reorder_point' => 'decimal:2',
        'withdrawal_multiple' => 'decimal:2',
        'diluted_volume' => 'decimal:2',
        'is_non_stock' => 'boolean',
        'is_shared_pack' => 'boolean',
        'adjustment_note_threshold' => 'decimal:2',
        'unit_cost'     => 'decimal:2',
        'purchase_conversion_factor' => 'decimal:4',
        'received_date' => 'date',
        'expiry_date'   => 'date',
        'reviewed_at'   => 'datetime',
        'is_active'     => 'boolean',
    ];

    /**
     * Konversi input "Catat Stok Masuk" dari satuan BELI ke satuan
     * DASAR (unit/current_stock) -- audit Majoo f38. Dipakai HANYA saat
     * staff pilih "Input dalam Satuan Beli" di form Catat Stok; movement
     * yang tersimpan SELALU dalam satuan dasar seperti biasa, tidak ada
     * kolom baru di raw_material_movements.
     *
     * @return array{quantity: float, unitCost: ?float} quantity dalam
     *         satuan dasar, unitCost per satuan dasar (null kalau
     *         $purchaseTotalCost tidak diisi).
     */
    public function convertPurchaseToBaseUnit(float $purchaseQuantity, ?float $purchaseTotalCost): array
    {
        $factor = (float) ($this->purchase_conversion_factor ?? 1);
        $quantity = $purchaseQuantity * $factor;

        return [
            'quantity' => $quantity,
            'unitCost' => ($purchaseTotalCost !== null && $quantity > 0) ? $purchaseTotalCost / $quantity : null,
        ];
    }

    /**
     * "Mati" = punya stok tapi TIDAK ADA pergerakan (masuk/keluar/opname)
     * dalam 60 hari terakhir — updated_at dipakai sebagai proksi waktu
     * pergerakan terakhir karena recordMovement()/adjustStock() SELALU
     * ikut update() baris material ini (current_stock berubah). Ambang 60
     * hari dipilih sebagai default wajar untuk bahan baku consumable —
     * sesuaikan lewat konstanta ini kalau kebutuhan bisnisnya beda.
     */
    public const DEAD_STOCK_DAYS = 60;

    /** Batch yang masih ada stoknya kedaluwarsa SESUDAH ditinjau: kondisinya memburuk karena waktu, jadi baris dibuka kembali. */
    protected static function reopenedReviewConditions($query): void
    {
        $query->orWhereHas('batches', fn ($b) => $b->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', today()->toDateString())
            ->whereRaw('raw_material_batches.expiry_date > DATE(raw_materials.reviewed_at)'));
    }

    protected function reviewReopened(): bool
    {
        if ($this->reviewed_at === null) {
            return false;
        }

        return $this->batches()
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', today()->toDateString())
            ->whereDate('expiry_date', '>', $this->reviewed_at->toDateString())
            ->exists();
    }

    /**
     * Tidak bergerak = ada stok tapi tidak ada pergerakan (masuk/keluar/opname/koreksi) dalam DEAD_STOCK_DAYS hari. Dihitung dari
     * riwayat pergerakan, BUKAN updated_at: mengganti nama, kategori, atau harga bahan ikut memperbarui updated_at dan dulu
     * membuat bahan yang sebenarnya mengendap tampak "baru bergerak". Bahan tanpa riwayat dihitung sejak tanggal dibuat.
     */
    /** Bahan yang masih dipakai: bahan nonaktif tidak muncul di pemilih dan peringatan (stok dan riwayatnya tetap ada). */
    protected static function booted(): void
    {
        static::saving(function (self $material) {
            // Saklar Non Stok hanya untuk bahan tanpa stok dan tanpa riwayat: stok lama tidak boleh menggantung tanpa dipantau.
            if (! $material->is_non_stock || ! ($material->isDirty('is_non_stock') || $material->isDirty('current_stock') || $material->isDirty('is_shared_pack'))) {
                return;
            }

            if ($material->is_shared_pack || abs((float) $material->current_stock) > 0.001 || ($material->exists && $material->movements()->exists())) {
                throw new \InvalidArgumentException("{$material->name} tidak bisa dijadikan Non Stok: sudah punya stok atau riwayat, atau Bahan Pakai Bersama.");
            }
        });
    }

    /** Bahan yang stoknya dipantau (bukan Non Stok). */
    public function scopeStocked($query)
    {
        return $query->where('raw_materials.is_non_stock', false);
    }

    private function assertStocked(): void
    {
        if ($this->is_non_stock) {
            throw new \InvalidArgumentException("{$this->name} adalah bahan Non Stok, stoknya tidak dicatat.");
        }
    }

    public function scopeActive($query)
    {
        return $query->where('raw_materials.is_active', true);
    }

    public function scopeDeadStock($query)
    {
        $cutoff = now()->subDays(self::DEAD_STOCK_DAYS);

        return $query->where('raw_materials.current_stock', '>', 0)
            ->where('raw_materials.created_at', '<', $cutoff)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('raw_material_movements')
                ->whereColumn('raw_material_movements.raw_material_id', 'raw_materials.id')
                ->where('raw_material_movements.created_at', '>=', $cutoff));
    }

    /**
     * Opname dengan hasil hitung $actual wajib disertai catatan bila selisihnya dari stok sistem lebih besar dari
     * adjustment_note_threshold bahan ini (satuan bahan itu). Ambang kosong = aturan mati. Dicek di pintu masuk (panel dan API);
     * adjustStock() sendiri tidak memaksa catatan karena juga dipakai Stok Terbuang, yang menulis catatannya sendiri.
     */
    public function adjustmentNeedsNote(float $actual): bool
    {
        return $this->adjustment_note_threshold !== null
            && abs($actual - (float) $this->current_stock) > (float) $this->adjustment_note_threshold + 1e-9;
    }

    public function isDeadStock(): bool
    {
        if ($this->is_non_stock || (float) $this->current_stock <= 0) {
            return false;
        }

        $cutoff = now()->subDays(self::DEAD_STOCK_DAYS);
        $lastMovement = $this->movements()->reorder()->max('created_at');
        $lastActivity = $lastMovement ? \Illuminate\Support\Carbon::parse($lastMovement) : ($this->created_at ?? $this->updated_at);

        return $lastActivity !== null && $lastActivity->lt($cutoff);
    }

    public function preferredSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'preferred_supplier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(RawMaterialMovement::class)->latest();
    }

    /**
     * Diurut received_date lalu id — urutan ini JUGA yang dipakai
     * consumeBatchesFifo() untuk menentukan batch mana dihabiskan duluan.
     */
    /**
     * Nilai stok bahan baku: sisa stok dinilai dari harga beli tiap BATCH (konsumsi memakai urutan FIFO, jadi kalau jumlah
     * batch lebih besar dari stok, yang dianggap sudah terpakai adalah batch TERTUA). Batch tanpa harga dan stok yang tidak
     * tercatat di batch mana pun (mis. stok lama sebelum pelacakan batch) dinilai dengan harga terakhir bahan ini.
     */
    public function stockValue(): float
    {
        return $this->valuation()[0];
    }

    /** True kalau ada bagian stok yang tidak bisa dinilai karena tidak ada harga (batch tanpa harga DAN bahan tanpa harga terakhir). */
    public function hasUnpricedStock(): bool
    {
        return $this->valuation()[1];
    }

    /** @return array{0: float, 1: bool} [nilai stok, ada bagian tanpa harga] */
    private function valuation(): array
    {
        $remaining = max(0.0, (float) $this->current_stock);
        $value = 0.0;
        $unpriced = false;

        foreach ($this->batches->reverse() as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (float) $batch->quantity);
            if ($take <= 0) {
                continue;
            }

            $cost = $batch->unit_cost ?? $this->unit_cost;
            $unpriced = $unpriced || $cost === null;
            $value += $take * (float) ($cost ?? 0);
            $remaining -= $take;
        }

        if ($remaining > 0) {
            $unpriced = $unpriced || $this->unit_cost === null;
            $value += $remaining * (float) ($this->unit_cost ?? 0);
        }

        return [$value, $unpriced];
    }

    /** Kemasan bernomor (label QR) khusus Bahan Pakai Bersama. */
    public function packs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RawMaterialPack::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(RawMaterialBatch::class)->orderBy('received_date')->orderBy('id');
    }

    public function isLowStock(): bool
    {
        return ! $this->is_non_stock && $this->reorder_point !== null && $this->current_stock <= $this->reorder_point;
    }

    /**
     * Kolom expiry_date di TABEL INI cuma snapshot sekali waktu daftar
     * bahan (dipakai sebagai default batch PERTAMA di CreateRawMaterial,
     * lihat catatan di sana) — begitu ada batch ke-2 dst dengan tanggal
     * kedaluwarsa beda-beda, kolom ini TIDAK pernah ikut sinkron. Status
     * kedaluwarsa yang sebenarnya harus dihitung dari batch yang MASIH
     * ADA stoknya (quantity > 0), diambil yang paling awal kedaluwarsa —
     * itu yang PALING MENDESAK dan yang seharusnya menentukan status
     * bahan ini secara keseluruhan (badge, filter, dashboard), BUKAN
     * kolom statis di baris material. SEBELUMNYA isNearExpiry()/
     * isExpired() baca $this->expiry_date langsung — bisa bilang "aman"
     * padahal ada batch yang sudah lewat kedaluwarsa (atau sebaliknya).
     */
    public function earliestActiveExpiryDate(): ?\Illuminate\Support\Carbon
    {
        // Relasi batches sudah dimuat (mis. daftar di panel): hitung dari memori, tanpa query per baris.
        $date = $this->relationLoaded('batches')
            ? $this->batches
                ->filter(fn ($batch) => (float) $batch->quantity > 0 && $batch->expiry_date !== null)
                ->min('expiry_date')
            : $this->batches()
                ->where('quantity', '>', 0)
                ->whereNotNull('expiry_date')
                ->min('expiry_date');

        return $date ? \Illuminate\Support\Carbon::parse($date) : null;
    }

    /**
     * "Mendekati" = kedaluwarsa dalam 30 hari ke depan atau sudah lewat —
     * dipakai buat badge peringatan, bukan pemblokiran (staff tetap bisa
     * pakai/keluarkan barangnya, sistem cuma mengingatkan).
     */
    public function isNearExpiry(): bool
    {
        $date = $this->earliestActiveExpiryDate();

        return $date !== null && $date->lte(now()->addDays(30));
    }

    public function isExpired(): bool
    {
        $date = $this->earliestActiveExpiryDate();

        return $date !== null && $date->isPast();
    }

    /**
     * Pesan bila jumlah pengambilan bukan kelipatan yang ditetapkan untuk bahan ini; null bila boleh. Kelipatan kosong = bebas.
     * Hanya berlaku untuk pengambilan (memo dan Catat Stok Keluar); pengembalian, opname, dan stok terbuang tidak dicek.
     */
    /** Satuan takaran: angkanya bukan jumlah kemasan. */
    public const MEASURE_UNITS = ['ml', 'l', 'liter', 'gram', 'gr', 'g', 'kg', 'cc', 'meter', 'm'];

    public function isMeasureUnit(): bool
    {
        return in_array(strtolower(trim((string) $this->unit)), self::MEASURE_UNITS, true);
    }

    /**
     * Isi satu kemasan bahan pakai bersama dalam satuan dasar: Kelipatan Pengambilan, atau 1 untuk satuan hitungan (pcs, tabung).
     * Null = satuan takaran tanpa isi per kemasan: jumlah kemasan tidak bisa dihitung, jadi tidak ditebak (keputusan 2026-12-31).
     */
    public function packSize(): ?float
    {
        $multiple = (float) ($this->withdrawal_multiple ?? 0);

        if ($multiple > 0) {
            return $multiple;
        }

        return $this->isMeasureUnit() ? null : 1.0;
    }

    /** Jumlah kemasan utuh dalam sekian satuan dasar. */
    public function packCount(float $quantity): int
    {
        $size = $this->packSize();

        return $size === null ? 0 : max(0, (int) floor($quantity / $size + 1e-9));
    }

    public function withdrawalMultipleProblem(float $quantity): ?string
    {
        $multiple = (float) ($this->withdrawal_multiple ?? 0);

        if ($multiple <= 0) {
            return null;
        }

        $ratio = $quantity / $multiple;

        if (abs($ratio - round($ratio)) < 1e-6 && round($ratio) >= 1) {
            return null;
        }

        $fmt = fn (float $n) => rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');

        return "{$this->name} hanya bisa diambil dalam kelipatan {$fmt($multiple)} {$this->unit} (contoh: {$fmt($multiple)}, {$fmt($multiple * 2)}, {$fmt($multiple * 3)}).";
    }

    /**
     * Menolak pengambilan yang bukan kelipatan. Akses penuh boleh keluar dari kelipatan dengan catatan alasan ($note terisi);
     * $allowFullAccessWithoutNote untuk koreksi yang sudah tercatat di riwayat aktivitas.
     *
     * @throws \InvalidArgumentException
     */
    public function assertWithdrawalMultiple(float $quantity, ?int $userId, ?string $note = null, bool $allowFullAccessWithoutNote = false): void
    {
        $problem = $this->withdrawalMultipleProblem($quantity);

        if ($problem === null) {
            return;
        }

        $user = $userId ? \App\Models\User::find($userId) : null;

        if ($user?->isFullAccess()) {
            if ($allowFullAccessWithoutNote || trim((string) $note) !== '') {
                return;
            }

            throw new \InvalidArgumentException($problem . ' Untuk mengambil di luar kelipatan, isi catatan alasan.');
        }

        throw new \InvalidArgumentException($problem);
    }

    /**
     * Catat 1 kejadian masuk/keluar SEKALIGUS update current_stock —
     * berbeda dari InventoryItem::recordMovement() yang cuma toggle
     * status, di sini quantity-nya harus dijumlah/dikurangkan. Dibungkus
     * transaction + row lock supaya 2 staff yang input barengan tidak
     * saling menimpa saldo.
     *
     * Setiap "masuk" JUGA bikin 1 batch baru (1 kejadian Catat Stok = 1
     * batch, TIDAK dipecah lagi per botol/wadah — sempat begitu, tapi
     * kerumitannya tidak sepadan) — supaya beberapa batch bahan yang sama
     * bisa dilacak terpisah kalau tanggal masuk/kedaluwarsanya beda-beda.
     * Setiap "keluar" mengonsumsi batch FIFO (received_date paling lama
     * duluan) lewat consumeBatchesFifo() — current_stock TETAP jadi
     * sumber kebenaran utama untuk validasi & tampilan, batch cuma
     * pelacakan tambahan.
     *
     * @param  int|null  $storeId  Penanda cabang (Topik 4, Fase 1,
     *         2026-09-19) -- OPSIONAL, murni tag "cabang mana yang
     *         melakukan kejadian ini", TIDAK memecah current_stock (masih
     *         1 angka nasional). Dibiarkan null kalau tidak relevan
     *         (mis. stok awal/import Excel yang company-wide).
     *
     * @throws \InvalidArgumentException kalau stok keluar melebihi stok yang tersedia.
     */
    public function recordMovement(string $type, float $quantity, ?int $userId, ?string $note = null, ?string $receivedDate = null, ?string $expiryDate = null, ?float $unitCost = null, ?int $storeId = null, ?string $sourceType = null, ?int $sourceId = null, ?int $supplierId = null, ?string $invoiceNumber = null, ?int $stockBatchId = null): RawMaterialMovement
    {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Jumlah harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($type, $quantity, $userId, $note, $receivedDate, $expiryDate, $unitCost, $storeId, $sourceType, $sourceId, $supplierId, $invoiceNumber, $stockBatchId) {
            $material = self::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $material->assertStocked();

            // Catat Stok Keluar manual (bukan memo, stok terbuang, atau opname) harus kelipatan.
            if ($type === 'out' && $sourceType === null) {
                $material->assertWithdrawalMultiple($quantity, $userId, $note);
            }

            if ($type === 'out' && $material->current_stock < $quantity) {
                throw new \InvalidArgumentException("Stok tidak cukup — sisa stok saat ini {$material->current_stock} {$material->unit}.");
            }

            if ($type === 'in') {
                // Setiap stok masuk membuka satu Batch Penerimaan (nomor otomatis); pemasok dan faktur opsional.
                // $stockBatchId: pakai batch yang sudah dibuka pemanggil (mis. satu import Excel = satu batch untuk semua baris).
                $stockBatch = $stockBatchId
                    ? StockBatch::findOrFail($stockBatchId)
                    : StockBatch::open(StockBatch::TYPE_RAW_MATERIAL, [
                        'received_date' => $receivedDate,
                        'supplier_id' => $supplierId,
                        'invoice_number' => $invoiceNumber,
                        'created_by' => $userId,
                    ]);

                $receivedBatch = $material->batches()->create([
                    'stock_batch_id' => $stockBatch->id,
                    'quantity' => $quantity,
                    // Opsional per batch — supaya valuasi stok bisa dihitung
                    // dari harga beli batch itu SENDIRI, bukan cuma 1 harga
                    // rata-rata di raw_materials.unit_cost. Kalau kosong,
                    // dipakai harga terakhir yang tersimpan di material
                    // sebagai perkiraan (dan sinkron balik di bawah).
                    'unit_cost' => $unitCost ?? $material->unit_cost,
                    'received_date' => $receivedDate ?? now()->toDateString(),
                    'expiry_date' => $expiryDate,
                    'created_by' => $userId,
                ]);

                // Bahan pakai bersama yang diterima (bukan retur memo atau penyesuaian opname): tiap kemasan dibuatkan nomor untuk label QR.
                if ($material->is_shared_pack && $sourceType === null) {
                    app(\App\Services\RawMaterialPackService::class)->createForReceipt($material, $quantity, $receivedBatch->id, $storeId, $userId, $receivedDate);
                }

                // "Harga terakhir" di material ikut diperbarui kalau admin
                // isi harga baru saat Catat Stok — dipakai sebagai default
                // saran harga untuk batch berikutnya.
                if ($unitCost !== null && $unitCost !== (float) $material->unit_cost) {
                    $material->update(['unit_cost' => $unitCost]);
                }
            } else {
                $allocations = static::consumeBatchesFifo($material, $quantity)['allocations'];
            }

            $material->update([
                'current_stock' => $type === 'in'
                    ? $material->current_stock + $quantity
                    : $material->current_stock - $quantity,
            ]);

            $movement = $material->movements()->create([
                'type' => $type,
                'quantity' => $quantity,
                // Cuma relevan untuk 'in' — salinan harga batch yang baru
                // dibuat, supaya riwayat pergerakan bisa tampilkan harga
                // langsung tanpa perlu buka tab Batch terpisah.
                'unit_cost' => $type === 'in' ? ($unitCost ?? $material->unit_cost) : null,
                'note' => $note,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'batch_allocations' => $type === 'out' && ! empty($allocations) ? $allocations : null,
                'user_id' => $userId,
                'store_id' => $storeId,
            ]);

            // Bahan pakai bersama: jumlah kemasan bernomor di gudang disamakan dengan stok (kecuali gerakan memo, yang ditangani per kemasan).
            if ($material->is_shared_pack && $sourceType !== 'memo') {
                app(\App\Services\RawMaterialPackService::class)->reconcile($material, $userId);
            }

            $this->setRawAttributes($material->getAttributes());

            return $movement;
        });
    }

    /**
     * Pengembalian lewat memo: bahan masuk lagi ke batch asalnya (batch yang tadi terpakai untuk memo ini, yang terakhir terpakai
     * dipulihkan duluan), TANPA membuka Batch Penerimaan baru. Sisa yang tidak bisa dipetakan (pergerakan lama tanpa catatan batch, atau
     * batch asalnya sudah terhapus) ditambahkan ke batch terlama yang masih ada; bila bahan tidak punya batch sama sekali, dibuat satu
     * batch tanpa Batch Penerimaan supaya stok dan batch tetap sama.
     */
    public function returnToOriginalBatches(float $quantity, ?int $userId, ?string $note, ?int $storeId, int $memoId): RawMaterialMovement
    {
        if ($quantity <= 0) {
            throw new \InvalidArgumentException('Jumlah harus lebih besar dari 0.');
        }

        return DB::transaction(function () use ($quantity, $userId, $note, $storeId, $memoId) {
            $material = self::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $remaining = $quantity;
            $restored = [];

            $drawn = RawMaterialMovement::query()
                ->where('raw_material_id', $material->id)
                ->where('type', 'out')
                ->where('source_type', 'memo')
                ->where('source_id', $memoId)
                ->whereNotNull('batch_allocations')
                ->orderByDesc('id')
                ->get();

            foreach ($drawn as $movement) {
                foreach (array_reverse($movement->batch_allocations ?? []) as $allocation) {
                    if ($remaining <= 0) {
                        break 2;
                    }

                    $batch = $material->batches()->whereKey($allocation['batch_id'] ?? 0)->lockForUpdate()->first();

                    if (! $batch) {
                        continue;
                    }

                    $give = min((float) ($allocation['qty'] ?? 0), $remaining);

                    if ($give <= 0) {
                        continue;
                    }

                    $batch->increment('quantity', $give);
                    $remaining = round($remaining - $give, 2);
                    $restored[] = ['batch_id' => $batch->id, 'qty' => $give];
                }
            }

            if ($remaining > 0) {
                $fallback = $material->batches()->orderBy('received_date')->orderBy('id')->lockForUpdate()->first();

                if ($fallback) {
                    $fallback->increment('quantity', $remaining);
                } else {
                    $fallback = $material->batches()->create([
                        'quantity' => $remaining,
                        'unit_cost' => $material->unit_cost,
                        'received_date' => now()->toDateString(),
                        'created_by' => $userId,
                    ]);
                }

                $restored[] = ['batch_id' => $fallback->id, 'qty' => $remaining];
            }

            $material->update(['current_stock' => $material->current_stock + $quantity]);

            $movement = $material->movements()->create([
                'type' => 'in',
                'quantity' => $quantity,
                'unit_cost' => $material->unit_cost,
                'note' => $note,
                'source_type' => 'memo',
                'source_id' => $memoId,
                'user_id' => $userId,
                'store_id' => $storeId,
            ]);

            $this->setRawAttributes($material->getAttributes());

            return $movement;
        });
    }

    /**
     * Kurangi batch tertua duluan sampai $quantity terpenuhi. Kalau total
     * quantity di semua batch < $quantity (mis. data lama sebelum fitur
     * batch ada, atau sudah pernah "Sesuaikan Stok" tanpa batch matching)
     * — sisa yang tidak tertutup batch DIBIARKAN, current_stock (bukan
     * jumlah batch) yang tetap jadi sumber kebenaran utama.
     */
    private static function consumeBatchesFifo(self $material, float $quantity, bool $expiredFirst = false): array
    {
        $remaining = $quantity;
        $consumed = 0.0;
        $cost = 0.0;
        $allocations = [];

        $batches = $material->batches()->where('quantity', '>', 0)->lockForUpdate()->get();

        // Stok Terbuang karena kedaluwarsa mengurangi batch yang sudah lewat masa pakainya lebih dulu (paling dulu kedaluwarsa),
        // baru sisanya menurut FIFO biasa -- bukan batch bagus yang kebetulan lebih lama masuknya.
        if ($expiredFirst) {
            $today = now()->toDateString();
            $expired = $batches->filter(fn ($b) => $b->expiry_date !== null && $b->expiry_date->toDateString() < $today)->sortBy(fn ($b) => $b->expiry_date->toDateString());
            $batches = $expired->concat($batches->reject(fn ($b) => $expired->contains('id', $b->id)))->values();
        }

        foreach ($batches as $batch) {
            if ($remaining <= 0) break;

            $take = min((float) $batch->quantity, $remaining);
            $batch->decrement('quantity', $take);
            $remaining = round($remaining - $take, 2);
            $consumed += $take;
            $cost += $take * (float) ($batch->unit_cost ?? $material->unit_cost ?? 0);
            $allocations[] = ['batch_id' => $batch->id, 'qty' => $take];
        }

        return ['quantity' => $consumed, 'cost' => $cost, 'allocations' => $allocations];
    }
    /**
     * Stock opname — staff input hasil hitung fisik SEBENARNYA, sistem
     * yang menghitung selisihnya sendiri dan mencatatnya sebagai 1
     * movement bertipe 'adjustment' (quantity BOLEH negatif, beda dari
     * 'in'/'out' yang selalu positif) — supaya current_stock tidak
     * pernah diam-diam ditimpa tanpa jejak, sekecil apa pun selisihnya.
     *
     * Return null (tidak ada movement dibuat) kalau hasil hitung sama
     * persis dengan sistem — tidak perlu bikin baris riwayat kosong.
     */
    public function adjustStock(float $actualQuantity, ?int $userId, ?string $note = null, ?int $storeId = null, ?string $sourceType = null, bool $expiredFirst = false): ?RawMaterialMovement
    {
        return DB::transaction(function () use ($actualQuantity, $userId, $note, $storeId, $sourceType, $expiredFirst) {
            $material = self::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $material->assertStocked();
            $rawDelta = $actualQuantity - (float) $material->current_stock;

            // Selisih < 0.01 dianggap sama. Dicek SEBELUM dibulatkan: round(0.005, 2)
            // = 0.01 sehingga selisih setengah sen sebelumnya malah tercatat
            // (epsilon menjaga selisih 0.01 yang sah tidak ikut terbuang).
            if (abs($rawDelta) + 1e-9 < 0.01) {
                return null;
            }

            $delta = round($rawDelta, 2);

            if ($delta > 0) {
                // Ketemu stok lebih dari catatan sistem — dicatat sebagai
                // batch baru "tidak diketahui asalnya" (tanggal masuk hari
                // ini, tanpa kedaluwarsa) supaya tetap ikut FIFO ke depannya.
                $material->batches()->create([
                    'quantity' => $delta,
                    'received_date' => now()->toDateString(),
                    'expiry_date' => null,
                    'is_adjustment' => true,
                    'created_by' => $userId,
                ]);
            } else {
                $consumption = static::consumeBatchesFifo($material, abs($delta), $expiredFirst);
                // Harga satuan rata-rata batch yang benar-benar dikurangi (dasar nilai kerugian Stok Terbuang).
                $consumedUnitCost = $consumption['quantity'] > 0 && $consumption['cost'] > 0 ? round($consumption['cost'] / $consumption['quantity'], 2) : null;
            }

            $material->update(['current_stock' => $actualQuantity]);

            $movement = $material->movements()->create([
                'type' => 'adjustment',
                'quantity' => $delta,
                'unit_cost' => $consumedUnitCost ?? null,
                'note' => $note,
                'source_type' => $sourceType,
                'user_id' => $userId,
                'store_id' => $storeId,
            ]);

            // Opname atau barang terbuang pada bahan pakai bersama: kemasan bernomor di gudang disamakan dengan stok barunya.
            if ($material->is_shared_pack) {
                app(\App\Services\RawMaterialPackService::class)->reconcile($material, $userId);
            }

            $this->setRawAttributes($material->getAttributes());

            return $movement;
        });
    }

    /**
     * Pembatalan kejadian PALING TERAKHIR — sama fitur dengan
     * ConsumableItem::reverseLastMovement()/InventoryItem, ditambahkan
     * di audit 2026-09-14 (RawMaterial sebelumnya satu-satunya yang
     * tidak punya ini, inkonsisten). BEDA dari ConsumableItem karena
     * bahan baku pakai batch FIFO:
     * - type 'in': batch yang dibuat movement ini ikut DIHAPUS PRESISI —
     *   aman karena guard di Resource menjamin ini movement TERAKHIR
     *   untuk bahan ini, jadi batch yang baru dibuatnya pasti batch
     *   TERBARU (belum ada 'in'/'adjustment naik' lain setelahnya yang
     *   bisa bikin batch baru lagi).
     * - type 'out'/'adjustment': batch TIDAK disentuh sama sekali —
     *   sistem tidak menyimpan batch mana & berapa yang dikonsumsi FIFO
     *   per kejadian, jadi mengembalikannya presisi ke batch asal tidak
     *   mungkin tanpa data tambahan. Cuma current_stock yang dikoreksi
     *   (sama seperti pola ConsumableItem, yang memang tidak punya
     *   batch sama sekali). Staff perlu tahu ini — lihat modalDescription
     *   di RawMaterialMovementResource.
     */
    public function reverseLastMovement(RawMaterialMovement $movement, ?int $userId, ?string $reason = null): void
    {
        if ($movement->raw_material_id !== $this->id) {
            throw new \InvalidArgumentException('Baris riwayat ini bukan milik bahan ini.');
        }

        if (trim((string) $reason) === '') {
            throw new \InvalidArgumentException('Isi alasan pembatalan.');
        }

        // Pergerakan dari Memo, penerimaan Permohonan, atau Stok Terbuang dibatalkan lewat dokumennya; membatalkannya di sini membuat
        // stok berubah sementara dokumen sumbernya tidak.
        if ($movement->source_type !== null) {
            throw new \InvalidArgumentException('Pergerakan ini berasal dari ' . RawMaterialMovement::sourceLabel($movement->source_type) . '. Batalkan lewat dokumen sumbernya supaya stok dan dokumen tetap sinkron.');
        }

        DB::transaction(function () use ($movement, $userId, $reason) {
            $material = self::where('id', $this->id)->lockForUpdate()->firstOrFail();
            $locked = RawMaterialMovement::withoutGlobalScope('effective')->whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($locked->reversed_at !== null) {
                throw new \InvalidArgumentException('Pencatatan ini sudah dibatalkan.');
            }

            // Pergerakan yang sudah dibatalkan disembunyikan scope 'effective', jadi hanya yang masih berlaku yang dihitung "lebih baru".
            $isLatest = ! $material->movements()->where('id', '>', $locked->id)->where('type', '!=', 'correction')->exists();
            if (! $isLatest) {
                throw new \InvalidArgumentException('Cuma bisa membatalkan riwayat paling terakhir — sudah ada kejadian lain setelah ini.');
            }

            $quantity = (float) $locked->quantity;

            $reversedStock = match ($locked->type) {
                'in' => (float) $material->current_stock - $quantity,
                'out' => (float) $material->current_stock + $quantity,
                'adjustment' => (float) $material->current_stock - $quantity,
                default => (float) $material->current_stock,
            };

            if ($locked->type === 'in' || ($locked->type === 'adjustment' && $quantity > 0)) {
                // Batch yang dibuat pergerakan ini ikut dihapus: batch terbaru dari jenis yang sama (bukan batch pemulihan). Bila batch itu
                // sudah sempat terpakai sebagian (mis. Keluar sesudahnya sudah dibatalkan dan dipulihkan sebagai batch lain), sisanya
                // diambil dari batch lain secara FIFO supaya jumlah batch tetap sama dengan stok.
                $batch = $material->batches()->reorder('id', 'desc')
                    ->where('is_restoration', false)
                    ->where('is_adjustment', $locked->type === 'adjustment')
                    ->first();

                $remaining = $quantity;
                if ($batch) {
                    $remaining = round($quantity - (float) $batch->quantity, 2);
                    $batch->delete();
                }

                if ($remaining > 0) {
                    static::consumeBatchesFifo($material, $remaining);
                }
            } else {
                // Keluar atau opname turun: sistem tidak menyimpan batch mana yang terpakai, jadi jumlahnya dipulihkan sebagai batch
                // "tidak diketahui asalnya" (tanpa kedaluwarsa, tanggal masuk hari ini) -- total batch tetap sama dengan stok.
                $restored = abs($quantity);
                if ($restored > 0) {
                    $material->batches()->create([
                        'quantity' => $restored,
                        'unit_cost' => $material->unit_cost,
                        'received_date' => now()->toDateString(),
                        'expiry_date' => null,
                        'is_adjustment' => true,
                        'is_restoration' => true,
                        'created_by' => $userId,
                    ]);
                }
            }

            $material->update(['current_stock' => max(0, $reversedStock)]);

            // Baris asli disimpan (siapa/kapan/berapa tetap terlihat), hanya ditandai dibatalkan dan tersembunyi dari laporan.
            $locked->update(['reversed_at' => now(), 'reversed_by' => $userId, 'reversed_reason' => $reason]);

            $material->movements()->create([
                'type' => 'correction',
                'quantity' => 0,
                'note' => 'Koreksi: membatalkan pencatatan "' . match ($locked->type) {
                    'in' => 'Masuk',
                    'out' => 'Keluar',
                    'adjustment' => 'Penyesuaian (Opname)',
                    default => $locked->type,
                } . '" (' . number_format($quantity, 2) . ', ' . ($locked->created_at?->format('d M Y H:i') ?? '-') . '). Alasan: ' . $reason,
                'user_id' => $userId,
                // Koreksi mewarisi penanda cabang movement yang dibatalkan.
                'store_id' => $locked->store_id,
            ]);

            $this->setRawAttributes($material->getAttributes());
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'code', 'category', 'is_active', 'is_non_stock', 'received_date', 'unit', 'purchase_unit', 'purchase_conversion_factor', 'current_stock', 'reorder_point', 'package_label', 'adjustment_note_threshold', 'unit_cost', 'expiry_date', 'notes'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('raw_material')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Bahan baku \"{$this->name}\" didaftarkan",
                'updated' => "Bahan baku \"{$this->name}\" diubah",
                'deleted' => "Bahan baku \"{$this->name}\" dihapus",
                default => "Bahan baku \"{$this->name}\" — {$eventName}",
            });
    }
}