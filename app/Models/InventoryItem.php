<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class InventoryItem extends Model
{
    use LogsActivity;

    protected $fillable = [
        'code',
        'name',
        'category',
        'received_date',
        'scroll_code_id',
        'status',
        'notes',
        'created_by',
        'stock_batch_id',
    ];

    protected $casts = [
        'received_date' => 'date',
    ];

    public function stockBatch(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(StockBatch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class)->latest();
    }

    /**
     * Opsional — hanya terisi kalau barangnya PPF/window film dan sudah
     * dikaitkan ke kode gulungan tertentu (lihat ScrollCode::inventoryItem()
     * untuk sisi baliknya).
     */
    public function scrollCode(): BelongsTo
    {
        return $this->belongsTo(ScrollCode::class);
    }

    /**
     * Riwayat "Catat Pemakaian" (meter) dari kode gulungan terkait barang
     * ini — ditampilkan di InventoryItemResource supaya staff yang kerja
     * dari Produk PPF/WF tidak perlu pindah ke menu Kode Gulungan untuk
     * lihat riwayatnya. hasManyThrough() TIDAK bisa dipakai apa adanya di
     * sini karena arah relasinya kebalik dari asumsi normalnya (biasanya
     * "through" yang punya FK ke parent, di sini PARENT (InventoryItem)
     * yang punya FK ke "through" lewat kolom scroll_code_id) — makanya
     * firstKey/localKey ditukar posisi dari default.
     */
    public function scrollCodeUsages(): HasManyThrough
    {
        return $this->hasManyThrough(
            ScrollCodeUsage::class,
            ScrollCode::class,
            'id',              // firstKey: kolom di scroll_codes yang dicocokkan ke localKey
            'scroll_code_id',  // secondKey: FK di scroll_code_usages yang mengarah ke scroll_codes
            'scroll_code_id',  // localKey: kolom di inventory_items yang mengarah ke scroll_codes.id
            'id'               // secondLocalKey: primary key scroll_codes
        );
    }

    /**
     * Aturan mengaitkan barang ke kode gulungan (audit Produk PPF/WF, 2026-11-02): status gulungan harus sejalan dengan status barang.
     * Barang "Ada Stok" (di gudang) hanya boleh dikaitkan ke gulungan yang BELUM dialokasikan; barang "Sudah Keluar" hanya ke gulungan
     * yang SUDAH dialokasikan ke toko; gulungan yang sudah Terpakai tidak boleh dikaitkan; satu gulungan satu barang. Tanpa ini, barang
     * baru "Ada Stok" bisa dikaitkan ke gulungan toko lain, dan Catat Masuk berikutnya diam-diam mengosongkan alokasinya. Gulungan yang
     * sudah dikaitkan sebelumnya (data lama) tidak diperiksa ulang selama tidak diganti.
     *
     * @return string|null pesan masalah, atau null bila boleh
     */
    public static function scrollCodeLinkProblem(?int $scrollCodeId, string $itemStatus, ?int $currentScrollCodeId = null, ?int $itemId = null): ?string
    {
        if ($scrollCodeId === null || $scrollCodeId === $currentScrollCodeId) {
            return null;
        }

        $roll = ScrollCode::find($scrollCodeId);

        if (! $roll) {
            return 'Kode gulungan tidak ditemukan.';
        }

        if (self::where('scroll_code_id', $roll->id)->when($itemId, fn ($q) => $q->where('id', '!=', $itemId))->exists()) {
            return "Kode gulungan {$roll->code} sudah dikaitkan ke barang lain.";
        }

        if ($roll->status === 'used') {
            return "Kode gulungan {$roll->code} sudah ditandai habis (Terpakai), jadi tidak bisa dikaitkan ke barang.";
        }

        if ($itemStatus === 'in_stock' && $roll->status !== 'unallocated') {
            return "Kode gulungan {$roll->code} sudah keluar dari gudang. Barang berstatus Ada Stok hanya bisa dikaitkan ke gulungan yang masih di gudang.";
        }

        if ($itemStatus === 'out' && $roll->status !== 'allocated') {
            return "Barang ini sudah keluar dari gudang, jadi gulungannya juga harus sudah keluar; kode gulungan {$roll->code} masih di gudang.";
        }

        return null;
    }

    /**
     * Kode unik untuk 1 unit fisik (kardus/gulungan) — dikodekan ke QR
     * yang ditempel ke barang. Format acak (bukan sequential) supaya
     * orang tidak bisa menebak-nebak kode kardus lain hanya dari 1 kode
     * yang terlihat.
     */
    public static function generateCode(): string
    {
        do {
            $code = 'INV-' . strtoupper(Str::random(8));
        } while (self::where('code', $code)->exists());

        return $code;
    }

    /**
     * Arah yang boleh dicatat sekarang untuk roll ini: 'out' (masih di gudang) atau 'in' (sudah keluar). Null bila gulungannya sudah habis atau
     * terjual: tidak bisa keluar maupun masuk lagi.
     */
    public function movementDirection(): ?string
    {
        if (in_array($this->scrollCode?->status, ['used', 'sold'], true)) {
            return null;
        }

        return $this->status === 'in_stock' ? 'out' : 'in';
    }

    /**
     * Catat 1 kejadian keluar/masuk sekaligus update status — dipakai
     * dari endpoint scan mobile app. Karena 1 kardus = 1 unit, tidak ada
     * kuantitas untuk dihitung — cuma perlu jaga supaya tidak bisa
     * "masuk" barang yang statusnya memang sudah di gudang (in_stock),
     * atau "keluar" barang yang memang sudah keluar (out). Dibungkus
     * transaction + row lock supaya 2 staff yang scan barang sama nyaris
     * bersamaan tidak saling menimpa.
     *
     * @throws \InvalidArgumentException kalau transisi status tidak masuk akal
     *         (mis. "catat masuk" untuk barang yang sudah in_stock).
     *
     * @param int|null $actorStoreId Toko akun yang mencatat (dasar pembatasan Riwayat Keluar/Masuk per toko).
     * @param int|null $storeId Toko tujuan — cuma dipakai kalau barangnya
     *        punya kode gulungan terkait DAN $type === 'out'. Untuk staff
     *        biasa ini SELALU toko staff itu sendiri (lihat
     *        StaffInventoryController::storeMovement()), jadi tidak perlu
     *        dipilih manual — cuma full-access yang isi ini manual karena
     *        tidak terikat 1 toko.
     */
    public function recordMovement(string $type, ?int $userId, ?string $note = null, ?int $storeId = null, ?int $actorStoreId = null): InventoryMovement
    {
        return DB::transaction(function () use ($type, $userId, $note, $storeId, $actorStoreId) {
            $item = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($item->scroll_code_id && ScrollCode::whereKey($item->scroll_code_id)->value('status') === 'sold') {
                throw new \InvalidArgumentException('Gulungan ini sudah terjual.');
            }

            if ($type === 'in' && $item->status === 'in_stock') {
                throw new \InvalidArgumentException('Barang ini sudah tercatat ada di gudang (in_stock).');
            }
            if ($type === 'out' && $item->status === 'out') {
                throw new \InvalidArgumentException('Barang ini sudah tercatat keluar sebelumnya.');
            }

            $item->update(['status' => $type === 'in' ? 'in_stock' : 'out']);

            // Barang PPF/window film yang punya kode gulungan terkait:
            // status DAN toko kodenya ikut sinkron otomatis, supaya menu
            // Kode Gulungan tidak perlu diurus manual terpisah lagi untuk
            // kasus per-barang (tetap dipakai buat pra-alokasi massal).
            // "used" tidak pernah ditimpa di sini — itu cuma berubah lewat
            // pemakaian warranty sungguhan / tombol "Tandai Habis".
            if ($item->scroll_code_id) {
                $scrollCode = ScrollCode::find($item->scroll_code_id);

                if ($scrollCode?->status === 'unallocated' && $type === 'out') {
                    $scrollCode->update(['status' => 'allocated', 'allocated_at' => now(), 'store_id' => $storeId]);
                } elseif ($scrollCode?->status === 'allocated' && $type === 'in') {
                    $scrollCode->update(['status' => 'unallocated', 'allocated_at' => null, 'store_id' => null]);
                }
            }

            $movement = $item->movements()->create([
                'type' => $type,
                'note' => $note,
                // Cuma relevan untuk 'out' ("ke toko mana") — 'in' berarti
                // balik ke gudang pusat, tidak terikat 1 toko tertentu.
                'destination_store_id' => $type === 'out' ? $storeId : null,
                // Toko akun yang mencatat, untuk semua jenis (Masuk tidak punya toko tujuan).
                'store_id' => $actorStoreId,
                'user_id' => $userId,
            ]);

            $this->setRawAttributes($item->getAttributes());

            return $movement;
        });
    }

    /**
     * Koreksi resmi kalau staff salah scan/salah pilih tipe (mis. maksud
     * hati "keluar" ke toko A tapi kepencet "masuk", atau salah scan
     * barang) — SEBELUMNYA satu-satunya jalan cuma catat movement
     * kebalikannya secara manual, yang menyisakan riwayat 2 baris (1
     * salah + 1 pembetulan) tanpa keterangan bahwa salah satunya adalah
     * kesalahan. Ini membatalkan movement TERAKHIR (dan HANYA kalau itu
     * benar-benar yang terbaru — sama pola dengan ScrollCode::reverseUsage())
     * lalu mengembalikan status barang ke sebelumnya, TERBATAS full-access
     * karena mengubah riwayat yang idealnya permanen.
     *
     * @throws \InvalidArgumentException kalau movement ini bukan yang
     *         terbaru, atau movement-nya berhubungan dengan sinkronisasi
     *         status ScrollCode yang sudah berubah lagi sejak itu.
     */
    public function reverseLastMovement(InventoryMovement $movement, ?int $userId, ?string $reason = null): void
    {
        if (trim((string) $reason) === '') {
            throw new \InvalidArgumentException('Isi alasan pembatalan.');
        }

        if ($movement->inventory_item_id !== $this->id) {
            throw new \InvalidArgumentException('Baris riwayat ini bukan milik barang ini.');
        }

        DB::transaction(function () use ($movement, $userId, $reason) {
            $item = self::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($item->scroll_code_id && ScrollCode::whereKey($item->scroll_code_id)->value('status') === 'sold') {
                throw new \InvalidArgumentException('Gulungan ini sudah terjual. Void invoicenya dulu.');
            }

            $movement = InventoryMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();
            if ($movement->reversed_at !== null) {
                throw new \InvalidArgumentException('Pencatatan ini sudah dibatalkan.');
            }

            // Hanya pergerakan yang masih berlaku yang dihitung "lebih baru": yang sudah dibatalkan dan baris Koreksi tidak.
            $isLatest = ! $item->movements()->where('id', '>', $movement->id)->whereNull('reversed_at')->where('type', '!=', 'correction')->exists();
            if (! $isLatest) {
                throw new \InvalidArgumentException('Cuma bisa membatalkan riwayat paling terakhir — sudah ada kejadian lain setelah ini.');
            }

            // Kembalikan status ke KEBALIKAN dari movement yang dibatalkan
            // ('in' yang dibatalkan berarti balik ke 'out', dst).
            $item->update(['status' => $movement->type === 'in' ? 'out' : 'in_stock']);

            if ($item->scroll_code_id) {
                $scrollCode = ScrollCode::where('id', $item->scroll_code_id)->lockForUpdate()->first();

                if ($scrollCode?->status === 'allocated' && $movement->type === 'out') {
                    $scrollCode->update(['status' => 'unallocated', 'allocated_at' => null, 'store_id' => null]);
                } elseif ($scrollCode?->status === 'unallocated' && $movement->type === 'in') {
                    // Movement 'in' tidak menyimpan toko -- toko dikembalikan dari pencatatan 'out' sebelumnya.
                    $previousStoreId = $item->movements()->where('type', 'out')->whereNull('reversed_at')->where('id', '<', $movement->id)->orderByDesc('id')->value('destination_store_id');
                    $scrollCode->update(['status' => 'allocated', 'allocated_at' => now(), 'store_id' => $previousStoreId]);
                }
            }

            // Baris asli disimpan (siapa/kapan/ke mana tetap terlihat), hanya ditandai dibatalkan.
            $movement->update(['reversed_at' => now(), 'reversed_by' => $userId, 'reversed_reason' => $reason]);

            $actor = $userId ? User::find($userId) : null;
            $item->movements()->create([
                'type' => 'correction',
                'note' => 'Koreksi: membatalkan pencatatan "' . ($movement->type === 'in' ? 'Masuk' : 'Keluar') . '" ('
                    . ($movement->created_at?->format('d M Y H:i') ?? '-') . '). Alasan: ' . $reason,
                'store_id' => $actor?->store_id,
                'user_id' => $userId,
            ]);

            $this->setRawAttributes($item->getAttributes());
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'category', 'received_date', 'status', 'scroll_code_id', 'notes'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('inventory_item')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Barang inventaris \"{$this->name}\" ({$this->code}) didaftarkan",
                'updated' => "Barang inventaris \"{$this->name}\" ({$this->code}) diubah",
                'deleted' => "Barang inventaris \"{$this->name}\" ({$this->code}) dihapus",
                default => "Barang inventaris \"{$this->name}\" — {$eventName}",
            });
    }
}