<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris pembayaran invoice: Uang Muka (dp) atau Pelunasan (settlement). */
class InvoicePayment extends Model
{
    public const TYPES = ['dp' => 'Uang Muka', 'settlement' => 'Pelunasan'];

    protected $fillable = ['invoice_id', 'type', 'method', 'amount', 'paid_at', 'notes', 'created_by'];

    protected $casts = ['amount' => 'decimal:2', 'paid_at' => 'date'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
