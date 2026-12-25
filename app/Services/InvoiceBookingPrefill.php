<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingSaleLine;
use App\Models\BookingServiceType;

/**
 * Isian awal form Invoice yang ditarik dari sebuah Booking: pelanggan, referensi booking, dan baris produk. Semuanya hanya isian awal;
 * staf tetap bebas mengubah apa pun sebelum menyimpan (harga di booking tidak otomatis menjadi tagihan, dan kolom harga yang belum
 * diketahui sengaja dikosongkan supaya diisi manual).
 *
 * Baris produk, urutan prioritas:
 *  1. Rincian Harga booking (Catat Penjualan) kalau ada: satu baris per rincian, lengkap dengan harga dan potongannya.
 *  2. Kalau belum ada: satu baris per jenis layanan booking. PPF dengan model/cakupan/panelnya, Window Film per bagian kaca,
 *     Detailing dan Premium Wash. Harga dikosongkan (diisi manual). Detailing dan Premium Wash dari paket PPF Full Body
 *     berharga Rp 0 dengan keterangan "Termasuk paket PPF Full Body".
 */
class InvoiceBookingPrefill
{
    /** @return array<string, mixed> */
    public static function dataFor(Booking $booking): array
    {
        $booking->loadMissing(['customer', 'store', 'filmProduct', 'filmProducts.filmProduct', 'saleLines.filmProduct', 'voucherClaim']);

        return [
            'store_id' => $booking->store_id,
            'booking_id' => $booking->id,
            'customer_id' => $booking->customer_id,
            'customer_name' => $booking->customer_name ?: $booking->customer?->name,
            'customer_phone' => $booking->phone_number ?: $booking->customer?->phone_number,
            'customer_email' => $booking->customer?->email,
            'vehicle_plate' => $booking->vehicle_plate,
            'vehicle_name' => \App\Support\VehicleFormat::name($booking->vehicle_brand, $booking->vehicle_model, $booking->vehicle_variant) ?: null,
            'billing_address' => $booking->customer?->address,
            'issue_date' => now()->toDateString(),
            // Dipakai saat booking selesai (poin referral, voucher, harga acuan per ukuran): kalau tidak ikut terisi, nilai di booking bisa hilang.
            'vehicle_size' => $booking->vehicle_size,
            'referral_code' => $booking->referral_code,
            'voucher_claim_id' => self::usableVoucherClaimId($booking),
            'items' => self::items($booking),
        ];
    }

    /** Voucher di booking ikut terisi hanya kalau masih bisa dipakai (aktif dan belum kedaluwarsa, atau sudah menempel di booking ini). */
    private static function usableVoucherClaimId(Booking $booking): ?int
    {
        $claim = $booking->voucherClaim;

        if (! $claim) {
            return null;
        }

        $onThisBooking = (int) $claim->booking_id === (int) $booking->id;

        if ($onThisBooking || ($claim->status === 'active' && ! $claim->isExpired())) {
            return (int) $claim->id;
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function items(Booking $booking): array
    {
        $fromSale = self::itemsFromSaleLines($booking);

        return $fromSale !== [] ? $fromSale : self::itemsFromServices($booking);
    }

    /**
     * Baris invoice hanya untuk layanan tertentu (mis. layanan yang ditambahkan dari SPK). Harga dikosongkan (Rp 0) untuk diisi manual.
     *
     * @param  list<string>  $keys  kunci layanan (kaca_film, detailing, premium_wash, ppf)
     * @return list<array<string, mixed>>
     */
    public static function itemsForServices(Booking $booking, array $keys): array
    {
        $booking->loadMissing(['filmProduct', 'filmProducts.filmProduct']);
        $items = [];

        foreach ($keys as $key) {
            $label = BookingServiceType::labelFor($key);

            $new = match ($key) {
                'ppf' => self::ppfItems($booking, $label),
                'kaca_film' => self::windowFilmItems($booking, $label),
                default => [self::line($label, null, null, null, $key)],
            };

            $items = array_merge($items, $new);
        }

        return array_map(fn (array $item) => array_merge($item, ['price' => $item['price'] ?? 0]), $items);
    }

    /** @return list<array<string, mixed>> */
    private static function itemsFromSaleLines(Booking $booking): array
    {
        $items = [];

        foreach ($booking->saleLines as $line) {
            $gross = (float) $line->quantity * (float) $line->unit_price;
            $label = BookingSaleLine::SERVICE_TYPES[$line->service_type] ?? $line->service_type;
            $name = trim($label . ($line->filmProduct ? ' — ' . $line->filmProduct->name : '') . ($line->position ? ' (' . $line->position . ')' : ''));

            $items[] = [
                'film_product_id' => $line->film_product_id,
                'service_type' => $line->service_type,
                'name' => $name,
                'quantity' => (float) $line->quantity,
                'unit' => 'Unit',
                'price' => (float) $line->unit_price,
                'discount_percent' => $gross > 0 ? round((float) $line->discount_amount / $gross * 100, 2) : 0,
                'note' => $line->description,
            ];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function itemsFromServices(Booking $booking): array
    {
        $items = [];
        $bonus = $booking->includesPpfBonus();

        foreach (BookingServiceType::FLAGS as $key => $column) {
            if (! $booking->{$column}) {
                continue;
            }

            $label = BookingServiceType::labelFor($key);

            if ($key === 'ppf') {
                $items = array_merge($items, self::ppfItems($booking, $label));
            } elseif ($key === 'kaca_film') {
                $items = array_merge($items, self::windowFilmItems($booking, $label));
            } elseif ($bonus) {
                // Detailing dan Premium Wash paket Full Body: tercatat di invoice tapi tidak ditagih terpisah.
                $items[] = self::line($label, null, 0.0, 'Termasuk paket PPF Full Body', $key);
            } else {
                $items[] = self::line($label, null, null, null, $key);
            }
        }

        if ($items === []) {
            $items[] = self::line($booking->service_type ?: 'Jasa', $booking->film_product_id, null, null);
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private static function ppfItems(Booking $booking, string $label): array
    {
        $area = $booking->product_ppf && ($booking->ppf_exterior || $booking->ppf_interior || $booking->ppf_area) ? $booking->ppfAreaLabel() : null;
        $scope = match ($booking->ppf_scope) {
            Booking::PPF_SCOPE_FULL_BODY => 'Full Body',
            Booking::PPF_SCOPE_PARTIAL => 'Part',
            default => null,
        };
        $title = trim($label . ($area ? ' ' . $area : '') . ($scope ? ' — ' . $scope : ''));

        $parts = $booking->filmProducts
            ->filter(fn ($row) => in_array($row->position, [...Booking::PPF_PARTS, Booking::PPF_ALL], true))
            ->values();

        // Full Body dijual sebagai satu paket: satu baris, produk tambahan dan panelnya ditulis di keterangan.
        $whole = $parts->where('position', Booking::PPF_ALL)->sortBy('id')->values();

        if ($booking->ppf_scope === Booking::PPF_SCOPE_FULL_BODY && $whole->isNotEmpty()) {
            $note = collect([$whole->map(fn ($row) => $row->filmProduct?->name)->filter()->unique()->implode(', ')])
                ->merge($parts->where('position', '!=', Booking::PPF_ALL)->sortBy('id')->groupBy('film_product_id')
                    ->map(fn ($rows) => $rows->pluck('position')->implode(', ') . ': ' . $rows->first()->filmProduct?->name)->values())
                ->filter()->implode('; ');

            return [self::line($title, $whole->first()->film_product_id, null, $note ?: null, 'ppf')];
        }

        // Panel satu per satu (PPF Part): satu baris per panel.
        if ($parts->isNotEmpty()) {
            return $parts->map(fn ($row) => self::line(
                $title . ' — ' . $row->position,
                $row->film_product_id,
                null,
                $row->filmProduct?->name,
                'ppf',
            ))->all();
        }

        return [self::line($title, $booking->film_product_id, null, $booking->filmProduct?->name, 'ppf')];
    }

    /** @return list<array<string, mixed>> */
    private static function windowFilmItems(Booking $booking, string $label): array
    {
        $areas = $booking->filmProducts
            ->filter(fn ($row) => in_array($row->position, Booking::WF_AREAS, true))
            ->values();

        if ($areas->isNotEmpty()) {
            return $areas->map(fn ($row) => self::line(
                $label . ' — ' . $row->position,
                $row->film_product_id,
                null,
                $row->filmProduct?->name,
                'kaca_film',
            ))->all();
        }

        return [self::line($label, $booking->film_product_id, null, $booking->filmProduct?->name, 'kaca_film')];
    }

    /** @return array<string, mixed> */
    private static function line(string $name, ?int $filmProductId, ?float $price, ?string $note, ?string $serviceType = null): array
    {
        return [
            'film_product_id' => $filmProductId,
            'service_type' => $serviceType,
            'name' => $name,
            'quantity' => 1,
            'unit' => 'Unit',
            'price' => $price,
            'discount_percent' => 0,
            'note' => $note,
        ];
    }
}
