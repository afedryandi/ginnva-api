<?php

namespace App\Models;

use App\Support\WindowFilmCut;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Satu potongan sisa (wasted) dari satu gulungan PPF. Bukan stok inventori dan tanpa nilai uang; lihat migrasi
 * 2026_12_01_000001 untuk alasan desainnya. Status: stored (tersimpan), used (dipakai lewat baris memo), discarded (dibuang).
 */
class ScrollCodeOffcut extends Model
{
    use LogsActivity;

    public const STORED = 'stored';

    public const USED = 'used';

    public const DISCARDED = 'discarded';

    protected $fillable = [
        'scroll_code_id',
        'store_id',
        'length_cm',
        'width_cm',
        'piece_no',
        'scroll_code_usage_id',
        'parent_offcut_id',
        'cut_layout',
        'origin_memo_id',
        'location',
        'notes',
        'status',
        'used_in_memo_item_id',
        'used_in_spk_id',
        'used_spk_number',
        'car_part',
        'used_at',
        'used_by',
        'discarded_at',
        'discarded_by',
        'discard_reason',
        'created_by',
    ];

    protected $casts = [
        'length_cm' => 'integer',
        'width_cm' => 'integer',
        'piece_no' => 'integer',
        'cut_layout' => 'array',
        'used_at' => 'datetime',
        'discarded_at' => 'datetime',
    ];

    public static function statusLabels(): array
    {
        return [
            self::STORED => 'Tersimpan',
            self::USED => 'Terpakai',
            self::DISCARDED => 'Dibuang',
        ];
    }

    /** Staf gudang (yang boleh mengubah Kode Gulungan) dan akses penuh yang mengelola potongan. */
    public static function canManage(?User $user): bool
    {
        return $user !== null && ($user->isFullAccess() || $user->hasModuleAction(\App\Filament\Resources\ScrollCodeResource::class, 'update', false));
    }

    public function scopeStored($query)
    {
        return $query->where('status', self::STORED);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_offcut_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_offcut_id');
    }

    public function usage(): BelongsTo
    {
        return $this->belongsTo(ScrollCodeUsage::class, 'scroll_code_usage_id');
    }

    public function hasSize(): bool
    {
        return $this->length_cm !== null && $this->width_cm !== null;
    }

    /** Kode yang ditulis di potongan fisiknya: kode roll asal + nomor potongan (sisa lama memakai id-nya). */
    public function code(): string
    {
        return ($this->scrollCode?->code ?? '—') . ' #' . ($this->piece_no ?? $this->id);
    }

    /** Susunan potongan asal sisa ini (untuk gambar): dari pemakaian roll atau dari sisa induknya. Null untuk sisa tanpa ukuran atau yang dicatat manual. */
    public function originLayout(): ?array
    {
        return $this->parent_offcut_id ? $this->parent?->cut_layout : $this->usage?->cut_layout;
    }

    public function scrollCode(): BelongsTo
    {
        return $this->belongsTo(ScrollCode::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function originMemo(): BelongsTo
    {
        return $this->belongsTo(MaterialMemo::class, 'origin_memo_id');
    }

    public function usedInMemoItem(): BelongsTo
    {
        return $this->belongsTo(MaterialMemoItem::class, 'used_in_memo_item_id');
    }

    public function usedInSpk(): BelongsTo
    {
        return $this->belongsTo(Spk::class, 'used_in_spk_id');
    }

    /**
     * Pakai potongan ini langsung untuk sebuah SPK (tanpa memo): pilih SPK dari daftar atau ketik nomornya, dan isi bagian mobil yang dikerjakan. Nomor yang
     * diketik dan cocok dengan SPK toko potongan ini ikut tertaut ke SPK itu. Potongan bukan stok dan tanpa nilai uang; status berubah ke Terpakai.
     *
     * @throws \InvalidArgumentException
     */
    public function markUsed(?int $spkId, ?string $spkNumber, string $carPart, int $userId): void
    {
        if ($this->hasSize()) {
            throw new \InvalidArgumentException('Sisa ini berukuran: isi ukuran potongan yang dipakai.');
        }

        $carPart = trim($carPart);

        if ($carPart === '') {
            throw new \InvalidArgumentException('Bagian mobil yang dikerjakan wajib diisi.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($spkId, $spkNumber, $carPart, $userId) {
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== self::STORED) {
                throw new \InvalidArgumentException('Potongan ini sudah tidak tersimpan (terpakai atau dibuang).');
            }

            $locked->update($locked->usedFields($spkId, $spkNumber, $carPart, $userId));

            $this->setRawAttributes($locked->getAttributes());
        });
    }

    /** Kolom "sudah dipakai": SPK dari pilihan daftar, atau nomor yang diketik dan cocok dengan SPK toko potongan ini. */
    private function usedFields(?int $spkId, ?string $spkNumber, string $carPart, int $userId): array
    {
        $spk = null;
        if ($spkId) {
            $spk = Spk::withoutGlobalScopes()->find($spkId);
        } elseif (filled($spkNumber)) {
            $spk = Spk::withoutGlobalScopes()
                ->where('spk_number', trim((string) $spkNumber))
                ->when($this->store_id, fn ($q) => $q->where('store_id', $this->store_id))
                ->first();
        }

        return [
            'status' => self::USED,
            'used_in_spk_id' => $spk?->id,
            'used_spk_number' => $spk?->spk_number ?? (filled($spkNumber) ? trim((string) $spkNumber) : null),
            'car_part' => $carPart,
            'used_at' => now(),
            'used_by' => $userId,
        ];
    }

    /**
     * Potong sisa berukuran ini: ia menjadi Terpakai dan sisa barunya disimpan. Sisa meter roll tidak berubah.
     *
     * @param  array<int, array{length_cm: int|string, width_cm: int|string}>  $pieces
     * @return \Illuminate\Support\Collection<int, self>  sisa baru
     *
     * @throws \InvalidArgumentException
     */
    public function cut(array $pieces, ?int $spkId, ?string $spkNumber, string $carPart, int $userId): \Illuminate\Support\Collection
    {
        $carPart = trim($carPart);

        if ($carPart === '') {
            throw new \InvalidArgumentException('Bagian mobil yang dikerjakan wajib diisi.');
        }

        if (! $this->hasSize()) {
            throw new \InvalidArgumentException('Sisa ini belum punya ukuran.');
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($pieces, $spkId, $spkNumber, $carPart, $userId) {
            // Urutan kunci sama dengan reverseUsage (roll dulu, lalu sisa) supaya tidak saling menunggu.
            $roll = ScrollCode::whereKey($this->scroll_code_id)->lockForUpdate()->firstOrFail();
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== self::STORED) {
                throw new \InvalidArgumentException('Potongan ini sudah tidak tersimpan (terpakai atau dibuang).');
            }

            $plan = WindowFilmCut::plan($pieces, $locked->length_cm, $locked->width_cm);
            $layout = $roll->storeLeftovers($plan, $userId, ['parent_offcut_id' => $locked->id]);
            $locked->update($locked->usedFields($spkId, $spkNumber, $carPart, $userId) + ['cut_layout' => $layout]);

            $this->setRawAttributes($locked->getAttributes());

            return static::where('parent_offcut_id', $locked->id)->orderBy('id')->get();
        });
    }

    /**
     * Batalkan pemakaian sisa berukuran yang salah input: sisa anaknya dihapus, sisa ini tersimpan lagi.
     *
     * @throws \InvalidArgumentException
     */
    public function reverseUse(): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () {
            ScrollCode::whereKey($this->scroll_code_id)->lockForUpdate()->firstOrFail();
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== self::USED || ! $locked->hasSize() || $locked->used_in_memo_item_id) {
                throw new \InvalidArgumentException('Pemakaian potongan ini tidak bisa dibatalkan dari sini.');
            }

            $children = $locked->children()->lockForUpdate()->get();
            if ($children->contains(fn (self $child) => $child->status !== self::STORED)) {
                throw new \InvalidArgumentException('Tidak bisa dibatalkan: ada sisa turunannya yang sudah dipakai atau dibuang.');
            }
            $children->each->delete();

            $locked->update(['status' => self::STORED, 'used_in_spk_id' => null, 'used_spk_number' => null, 'car_part' => null, 'used_at' => null, 'used_by' => null, 'cut_layout' => null]);

            $this->setRawAttributes($locked->getAttributes());
        });
    }

    /** Nama yang tampil di memo dan daftar: kode roll asal + nomor potongan. */
    public function label(): string
    {
        $size = $this->hasSize() ? " · {$this->length_cm} x {$this->width_cm} cm" : '';

        return "Potongan sisa {$this->code()}{$size}" . ($this->location ? " ({$this->location})" : '');
    }

    /**
     * Buang potongan yang masih tersimpan. Baris tidak dihapus: siapa, kapan, dan alasannya tersimpan.
     *
     * @throws \InvalidArgumentException
     */
    public function discard(string $reason, int $userId): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Alasan membuang potongan wajib diisi.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($reason, $userId) {
            $locked = static::where('id', $this->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== self::STORED) {
                throw new \InvalidArgumentException('Hanya potongan yang masih tersimpan yang bisa dibuang.');
            }

            $locked->update([
                'status' => self::DISCARDED,
                'discarded_at' => now(),
                'discarded_by' => $userId,
                'discard_reason' => trim($reason),
            ]);

            $this->setRawAttributes($locked->getAttributes());
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'location', 'notes', 'car_part', 'discard_reason'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('scroll_code_offcut')
            ->setDescriptionForEvent(fn (string $eventName) => match ($eventName) {
                'created' => "Potongan sisa #{$this->id} disimpan",
                'updated' => "Potongan sisa #{$this->id} diubah",
                'deleted' => "Potongan sisa #{$this->id} dihapus",
                default => "Potongan sisa #{$this->id} — {$eventName}",
            });
    }
}
