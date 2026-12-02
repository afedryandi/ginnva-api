<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;

/**
 * Pencatatan penjualan lewat aplikasi staf sudah dihentikan: nilai penjualan booking kini berasal dari invoice
 * (docs/RANCANGAN_BOOKING_INVOICE_DP.md). Rute dipertahankan hanya supaya aplikasi versi lama mendapat pesan yang jelas (410),
 * bukan error 404 yang membingungkan.
 */
class BookingSaleController extends Controller
{
    private const MESSAGE = 'Penjualan kini mengikuti invoice booking dan dikelola spv finance di panel. Pencatatan lewat aplikasi sudah tidak tersedia.';

    public function show(int $id)
    {
        abort(410, self::MESSAGE);
    }

    public function store(int $id)
    {
        abort(410, self::MESSAGE);
    }
}
