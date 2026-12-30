<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $fillable = [
        'invoice_id',
        'film_product_id',
        'scroll_code_id',
        'service_type',
        'name',
        'quantity',
        'unit',
        'price',
        'discount_type',
        'discount_percent',
        'discount_amount',
        'total',
        'note',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
    ];

    /** Potongan baris dalam rupiah, dari persen atau nominal. Nominal berlaku untuk total baris (harga × jumlah), tidak per satuan. */
    public static function discountRupiah(array $line): float
    {
        $gross = (float) ($line['quantity'] ?? 0) * (float) ($line['price'] ?? 0);

        if (($line['discount_type'] ?? 'percent') === 'rp') {
            return round(min(max((float) ($line['discount_amount'] ?? 0), 0), max($gross, 0)), 2);
        }

        return round($gross * (float) ($line['discount_percent'] ?? 0) / 100, 2);
    }

    public function discountRupiahValue(): float
    {
        return self::discountRupiah($this->only(['quantity', 'price', 'discount_type', 'discount_percent', 'discount_amount']));
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function scrollCode(): BelongsTo
    {
        return $this->belongsTo(ScrollCode::class);
    }

    public function filmProduct(): BelongsTo
    {
        // withTrashed() (audit Daftar Produk 2026-09-25) -- lihat catatan
        // di Booking::filmProduct().
        return $this->belongsTo(FilmProduct::class)->withTrashed();
    }
}
