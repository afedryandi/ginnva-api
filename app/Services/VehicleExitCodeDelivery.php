<?php

namespace App\Services;

use App\Mail\VehicleExitCodeMail;
use App\Models\DeviceToken;
use App\Models\VehicleExitPermit;
use Illuminate\Support\Facades\Mail;

/**
 * Mengirim kode izin keluar ke PEMILIK mobil (bukan ke kasir atau pengambil): push ke aplikasi dan email bila ada; bila keduanya tidak ada,
 * menyiapkan tautan WhatsApp manual untuk kasir (selalu, bila No. HP valid, supaya pelanggan cepat diberi tahu; tautan ini satu-satunya jalur bila push dan email tidak ada). Kode tidak pernah dicatat ke log atau riwayat aktivitas.
 */
class VehicleExitCodeDelivery
{
    /** @return array{channels: string[], whatsapp_url: ?string} */
    public function send(VehicleExitPermit $permit, string $code): array
    {
        $permit->loadMissing('booking.customer');
        $customer = $permit->booking?->customer;
        $owner = $permit->booking?->ownerContact();
        $plate = (string) ($permit->booking?->vehicle_plate ?? '');
        $channels = [];

        if (! $owner) {
            return ['channels' => [], 'whatsapp_url' => null];
        }

        // Selalu disimpan di kotak notifikasi aplikasi pelanggan; push hanya terkirim bila ada token perangkat, dan hanya itu yang dihitung jalur.
        try {
            // Tanpa akun pelanggan tidak ada kotak notifikasi aplikasi.
            $customer && app(PushNotificationService::class)->sendToCustomer(
                $customer->id,
                'Kode izin keluar mobil',
                "Kode untuk mengambil mobil {$plate}: {$code}. Berikan hanya ke {$permit->pickup_name}. Berlaku sampai " . $permit->expires_at->format('d/m H:i') . '.',
                ['type' => 'vehicle_exit_code', 'permit_number' => $permit->permit_number],
            );

            if ($customer && DeviceToken::where('customer_id', $customer->id)->exists()) {
                $channels[] = 'push';
            }
        } catch (\Throwable $e) {
            report($e);
        }

        if (filled($owner['email'])) {
            try {
                Mail::to($owner['email'])->send(new VehicleExitCodeMail($permit, $code));
                $channels[] = 'email';
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['channels' => $channels, 'whatsapp_url' => $this->whatsappUrl($permit, $code, $owner['phone'], $plate)];
    }

    private function whatsappUrl(VehicleExitPermit $permit, string $code, ?string $phone, string $plate): ?string
    {
        $number = WhatsAppService::normalizePhoneNumber((string) $phone);

        if ($number === '') {
            return null;
        }

        $text = "Halo, mobil {$plate} sudah selesai dikerjakan di Ginnva. "
            . "Kode izin keluar: {$code}. Berikan kode ini hanya kepada {$permit->pickup_name} ({$permit->relationLabel()}) yang akan mengambil mobil. "
            . 'Berlaku sampai ' . $permit->expires_at->format('d/m/Y H:i') . '. '
            . 'Surat: ' . $permit->pdfUrl();

        return 'https://wa.me/' . $number . '?text=' . rawurlencode($text);
    }
}
