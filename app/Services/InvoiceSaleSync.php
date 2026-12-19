<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingSaleLine;
use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Menyalin invoice ke kolom penjualan booking saat booking SELESAI (Fase 3, pendekatan A, rancangan docs/superpowers/specs/2026-11-29-invoice-sale-sync-design.md).
 * Laporan penjualan, komisi, dan ekspor tetap membaca kolom booking yang sama; yang berubah hanya asal nilainya: invoice, bukan Catat Penjualan.
 *
 * Syarat: booking berstatus selesai, ada invoice aktif yang sudah diterbitkan (Belum Lunas atau Lunas), dan nilai
 * penjualan booking belum berasal dari Catat Penjualan lama. Aman diulang: baris diganti, voucher dan poin tidak diberikan dua kali.
 * Kegagalan voucher atau poin dilaporkan sebagai pesan dan tidak pernah membatalkan penyelesaian booking.
 */
class InvoiceSaleSync
{
    /**
     * Invoice aktif yang menjadi sumber penjualan sebuah booking (diterbitkan, bukan void), atau null.
     */
    public static function sourceInvoice(int $bookingId): ?Invoice
    {
        return Invoice::withoutGlobalScopes()
            ->where('booking_id', $bookingId)
            ->whereIn('status', ['unpaid', 'paid'])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<string> pesan untuk ditampilkan (kosong bila tidak ada yang perlu dilaporkan)
     */
    public function sync(Booking $booking): array
    {
        $messages = [];
        $voucherClaimId = null;

        $synced = DB::transaction(function () use ($booking, &$messages, &$voucherClaimId) {
            $locked = Booking::withoutGlobalScopes()->whereKey($booking->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'completed') {
                return false;
            }

            $invoice = self::sourceInvoice($locked->id);

            if (! $invoice) {
                return false;
            }

            $invoice = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->first();

            // Nilai yang sudah diisi lewat Catat Penjualan lama tidak ditimpa.
            if ($locked->sale_invoice_id === null && (float) ($locked->transaction_amount ?? 0) > 0) {
                return false;
            }

            $invoice->load(['items', 'payments']);
            $received = round((float) $invoice->payments->sum('amount'), 2);
            $method = $invoice->payments->groupBy('method')->map(fn ($rows) => (float) $rows->sum('amount'))->sortDesc()->keys()->first();

            // Voucher: lepas klaim lama bila diganti, lalu tandai klaim invoice terpakai. Gagal = pesan, nilai penjualan tetap tersalin.
            // Giveaway dan Maintenance (rancangan 2026-12-14) tidak memakai voucher, tidak punya baris penjualan, dan tidak memberi poin.
            $penjualan = $locked->isPenjualan();
            $claimId = $penjualan ? $invoice->voucher_claim_id : null;
            if ($locked->voucher_claim_id && (int) $locked->voucher_claim_id !== (int) $claimId) {
                app(VoucherService::class)->releaseFromBooking((int) $locked->voucher_claim_id);
            }

            $voucherDiscount = null;
            if ($claimId) {
                try {
                    $voucherDiscount = app(VoucherService::class)->applyToBooking((int) $claimId, $locked);
                } catch (RuntimeException $e) {
                    $messages[] = 'Voucher: ' . $e->getMessage();
                    $claimId = null;
                }
            }

            $locked->update([
                'transaction_amount' => round((float) $invoice->total, 2),
                'amount_received' => $received,
                'payment_method' => $method,
                'referral_code' => $invoice->referral_code ?: $locked->referral_code,
                'voucher_claim_id' => $claimId,
                'voucher_discount' => $claimId ? $voucherDiscount : null,
                'vehicle_size' => $invoice->vehicle_size ?: $locked->vehicle_size,
                'sale_invoice_id' => $invoice->id,
            ]);

            $rows = $penjualan ? $this->saleLineRows($locked, $invoice) : [];
            app(BookingSaleLineService::class)->replace($locked, $rows);

            app(BookingPostingService::class)->sync($locked->refresh());

            $voucherClaimId = $claimId;

            return true;
        });

        if (! $synced) {
            return $messages;
        }

        // Poin referral: partner (kode referral) dan bonus ajak teman; idempotent, kegagalan menjadi pesan.
        $fresh = Booking::withoutGlobalScopes()->find($booking->id);
        $points = app(ReferralPointService::class);

        if (! $fresh->isPenjualan()) {
            return $messages;
        }

        if ($fresh->referral_code) {
            try {
                $partner = $points->awardForBooking($fresh);
                if ($partner) {
                    $messages[] = "Poin diberikan ke partner {$partner->business_name}.";
                }
            } catch (RuntimeException $e) {
                $messages[] = 'Partner: ' . $e->getMessage();
            }
        }

        try {
            $referrer = $points->awardForCustomerReferral($fresh);
            if ($referrer) {
                $messages[] = "Bonus ajak teman diberikan ke {$referrer->name}.";
            }
        } catch (RuntimeException $e) {
            $messages[] = 'Ajak Teman: ' . $e->getMessage();
        }

        foreach ($messages as $message) {
            if (str_starts_with($message, 'Voucher:') || str_starts_with($message, 'Partner:') || str_starts_with($message, 'Ajak Teman:')) {
                activity('invoice')->performedOn($fresh)->log('Sinkron penjualan dari invoice: ' . $message);
            }
        }

        return $messages;
    }

    /**
     * Invoice dibatalkan sesudah tersinkron: nilai penjualan dikosongkan dan voucher dilepas. Poin yang sudah diberikan TIDAK dicabut otomatis;
     * kejadian dicatat di Riwayat Aktivitas supaya ditangani manual.
     */
    public function unsync(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $booking = $invoice->booking_id ? Booking::withoutGlobalScopes()->whereKey($invoice->booking_id)->lockForUpdate()->first() : null;

            if (! $booking || (int) $booking->sale_invoice_id !== (int) $invoice->id) {
                return;
            }

            if ($booking->voucher_claim_id) {
                app(VoucherService::class)->releaseFromBooking((int) $booking->voucher_claim_id);
            }

            $booking->update([
                'transaction_amount' => null,
                'amount_received' => null,
                'payment_method' => null,
                'referral_code' => null,
                'voucher_claim_id' => null,
                'voucher_discount' => null,
                'sale_invoice_id' => null,
            ]);

            app(BookingSaleLineService::class)->replace($booking, []);
            app(BookingPostingService::class)->sync($booking->refresh());

            activity('invoice')->performedOn($booking)->log('Invoice ' . $invoice->invoice_number . ' dibatalkan: nilai penjualan dikosongkan dan voucher dilepas. Poin referral yang sudah diberikan tidak dicabut otomatis, tangani manual bila perlu.');
        });
    }

    /**
     * Baris rincian penjualan dari baris invoice: kuantitas, harga, potongan baris (persen menjadi rupiah), produk, dan jenis layanan. Baris tanpa jenis
     * layanan memakai satu-satunya jenis layanan booking; booking dengan beberapa jenis melewati baris itu (invoice sudah mewajibkannya saat terbit).
     *
     * @return list<array<string, mixed>>
     */
    private function saleLineRows(Booking $booking, Invoice $invoice): array
    {
        $types = $booking->serviceKeys();
        $only = count($types) === 1 ? $types[0] : null;
        $rows = [];

        foreach ($invoice->items as $item) {
            $type = $item->service_type ?: $only;

            if (! $type || ! isset(BookingSaleLine::SERVICE_TYPES[$type])) {
                continue;
            }

            $gross = round((float) $item->quantity * (float) $item->price, 2);

            $rows[] = [
                'service_type' => $type,
                'film_product_id' => $item->film_product_id ? (int) $item->film_product_id : null,
                'position' => null,
                'description' => $item->name ? mb_substr((string) $item->name, 0, 160) : null,
                'quantity' => round((float) $item->quantity, 2),
                'unit_price' => round((float) $item->price, 2),
                'discount_amount' => round($gross * (float) $item->discount_percent / 100, 2),
            ];
        }

        return $rows;
    }
}
