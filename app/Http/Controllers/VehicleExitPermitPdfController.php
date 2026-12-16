<?php

namespace App\Http\Controllers;

use App\Models\VehicleExitPermit;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * PDF surat izin keluar kendaraan lewat tautan bertanda tangan (rancangan 2026-12-15). Surat tidak memuat kode izin.
 */
class VehicleExitPermitPdfController extends Controller
{
    public function __invoke(string $permit)
    {
        $record = VehicleExitPermit::where('permit_number', $permit)->with('booking.customer', 'booking.store', 'issuer:id,name')->firstOrFail();

        return Pdf::loadView('pdf.vehicle_exit_permit', ['permit' => $record])
            ->setPaper('a5', 'portrait')
            ->stream($record->permit_number . '.pdf');
    }
}
