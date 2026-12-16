<?php

namespace App\Mail;

use App\Models\VehicleExitPermit;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Kode izin keluar kendaraan untuk pemilik mobil (rancangan 2026-12-15).
 */
class VehicleExitCodeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public VehicleExitPermit $permit, public string $code)
    {
    }

    public function build()
    {
        return $this->subject('Kode izin keluar mobil ' . ($this->permit->booking?->vehicle_plate ?? ''))
            ->view('emails.vehicle_exit_code')
            ->with(['permit' => $this->permit, 'code' => $this->code, 'pdfUrl' => $this->permit->pdfUrl()]);
    }
}
