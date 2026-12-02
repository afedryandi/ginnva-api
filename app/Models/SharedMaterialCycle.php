<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Satu siklus kemasan bahan pakai bersama: dari kemasan diambil lewat memo sampai kemasan berikutnya diambil (lihat SharedMaterialCycleService).
 * Biaya per booking baru ada setelah siklus ditutup: biaya siklus dibagi jumlah booking yang dilayani.
 */
class SharedMaterialCycle extends Model
{
    protected $fillable = ['store_id', 'raw_material_id', 'material_memo_item_id', 'quantity', 'unit_cost', 'total_cost', 'opened_at', 'closed_at'];

    protected $casts = ['quantity' => 'decimal:2', 'unit_cost' => 'decimal:4', 'total_cost' => 'decimal:2', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];

    public function material(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'raw_material_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function memoItem(): BelongsTo
    {
        return $this->belongsTo(MaterialMemoItem::class, 'material_memo_item_id');
    }

    public function bookings(): BelongsToMany
    {
        return $this->belongsToMany(Booking::class, 'shared_material_cycle_bookings')->withoutGlobalScopes()->withPivot('marked_by')->withTimestamps();
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    public function bookingCount(): int
    {
        return (int) \Illuminate\Support\Facades\DB::table('shared_material_cycle_bookings')->where('shared_material_cycle_id', $this->id)->count();
    }

    /** Biaya per booking: hanya untuk siklus yang sudah ditutup, punya biaya, dan melayani minimal satu booking; selain itu null. */
    public function costPerBooking(): ?float
    {
        $count = $this->bookingCount();

        if ($this->isOpen() || $this->total_cost === null || $count === 0) {
            return null;
        }

        return round((float) $this->total_cost / $count, 2);
    }
}
