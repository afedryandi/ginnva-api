<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Satu-satunya jalur resmi create/update Invoice + item-itemnya (2026-09-15,
 * analog "Daftar Invoice" Majoo). V1 murni dokumen tagihan/cetak --
 * SENGAJA TIDAK posting ke Jurnal Umum (beda dari Booking/Proses
 * Referral), dan TIDAK ada perhitungan pajak/PPN sama sekali (masih
 * menunggu keputusan bisnis, lihat migrasi create_invoices_table).
 */
class InvoiceService
{
    /**
     * @param  array{store_id:int, booking_id:?int, customer_id:?int, customer_name:string, customer_phone:?string, customer_email:?string, billing_address:?string, shipping_address:?string, issue_date:string, due_date:?string, notes:?string, terms_conditions:?string, shipping_cost:?float, other_cost:?float, transaction_discount_type:?string, transaction_discount_value:?float}  $data
     * @param  array<int, array{film_product_id:?int, name:string, quantity:float, unit:string, price:float, discount_percent:?float, note:?string}>  $items
     *
     * @throws RuntimeException kalau tidak ada item sama sekali.
     */
    /**
     * BUG DIPERBAIKI 2026-09-25 (audit Invoice) -- SEBELUMNYA tidak ada
     * penanganan sama sekali untuk tabrakan invoice_number (unique di
     * DB, lihat migrasi create_invoices_table). Race dua invoice dibuat
     * nyaris bersamaan untuk toko & hari yang sama (mis. double-tap
     * tombol simpan) bisa lolos dari do-while(exists()) di
     * generateNumberForStore() kalau jendela race-nya sangat sempit --
     * QueryException mentah (raw 500) keluar ke staff tanpa pesan yang
     * jelas. Sekarang dibungkus sama pola dengan SpkService::create()
     * (diperbaiki lebih dulu sesi ini).
     */
    public function create(array $data, array $items, ?int $createdBy, string $status = 'unpaid'): Invoice
    {
        if (empty($items)) {
            throw new RuntimeException('Invoice harus punya minimal 1 baris produk.');
        }

        if (! empty($data['voucher_claim_id'])) {
            $data['voucher_discount'] = $this->voucherDiscountFor(new Invoice($data), $data['voucher_claim_id']);
        }

        try {
            return DB::transaction(function () use ($data, $items, $createdBy, $status) {
                $invoiceNumber = Invoice::generateNumberForStore($data['store_id']);

                $invoice = Invoice::create(array_merge($data, [
                    'invoice_number' => $invoiceNumber,
                    'created_by' => $createdBy,
                    'status' => $status,
                ]));

                foreach ($items as $item) {
                    $item = $this->normalizeDiscount($item);
                    $lineTotal = $this->lineTotal($item);
                    $invoice->items()->create(array_merge($item, ['total' => $lineTotal]));
                }

                $this->recalculateTotals($invoice);
                $this->assertRollLines($invoice);

                if ($status !== 'draft') {
                    app(RollSaleService::class)->sell($invoice);
                }

                return $invoice->fresh('items');
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('Invoice tidak bisa disimpan — kemungkinan nomor invoice bentrok dengan yang baru saja dibuat staff lain. Coba simpan lagi.');
            }

            throw $e;
        }
    }

    /**
     * @throws RuntimeException kalau invoice sudah paid/void (tidak
     *         boleh diubah lagi, sama filosofi dengan JournalEntry
     *         posted -- koreksi harus lewat void + invoice baru, bukan
     *         edit diam-diam).
     */
    public function update(Invoice $invoice, array $data, array $items): Invoice
    {
        if (! $invoice->isEditable()) {
            throw new RuntimeException('Invoice yang sudah Lunas/Void tidak bisa diedit lagi.');
        }

        if (empty($items)) {
            throw new RuntimeException('Invoice harus punya minimal 1 baris produk.');
        }

        // Voucher dipilih dari klaim milik pelanggan booking; nominal potongan dibaca dari klaim, tidak pernah diketik bebas.
        if (array_key_exists('voucher_claim_id', $data)) {
            $data['voucher_discount'] = $this->voucherDiscountFor($invoice, $data['voucher_claim_id'] ?: null);
            $data['voucher_claim_id'] = $data['voucher_claim_id'] ?: null;
        }

        return DB::transaction(function () use ($invoice, $data, $items) {
            $invoice->update($data);

            $before = $invoice->items()->orderBy('id')->get();
            $beforeLines = $before->map(fn ($i) => self::describeItem($i->toArray()))->all();
            $beforeTotal = (float) $before->sum('total');

            $rollsBefore = $before->pluck('scroll_code_id')->filter()->sort()->values()->all();
            $rollsAfter = collect($items)->pluck('scroll_code_id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();

            if (in_array($invoice->status, ['unpaid', 'paid'], true) && $rollsBefore !== $rollsAfter) {
                throw new RuntimeException('Roll pada invoice yang sudah terbit tidak bisa ditambah, diganti, atau dihapus. Void invoice ini lalu buat yang baru.');
            }

            $invoice->items()->delete();

            foreach ($items as $item) {
                $item = $this->normalizeDiscount($item);
                    $lineTotal = $this->lineTotal($item);
                $invoice->items()->create(array_merge($item, ['total' => $lineTotal]));
            }

            // Histori Aktivitas Fase 3: item diganti lewat hapus massal, jadi dicatat satu entri per penggantian pada invoice-nya.
            \App\Support\LineReplacementLog::record(
                $invoice,
                'invoice_item',
                'Item invoice',
                $beforeLines,
                array_map(fn (array $item) => self::describeItem($item + ['total' => $this->lineTotal($item)]), $items),
                $beforeTotal,
                (float) array_sum(array_map(fn (array $item) => $this->lineTotal($item), $items))
            );

            $this->recalculateTotals($invoice);
            $this->assertRollLines($invoice);

            // Total bisa turun sampai sebesar yang sudah dibayar: status ikut diperiksa ulang.
            if ($invoice->status === 'unpaid' && (float) $invoice->amount_paid > 0 && (float) $invoice->amount_paid >= (float) $invoice->total - 0.01) {
                $invoice->update(['status' => 'paid']);
            }

            $this->resyncSale($invoice);

            return $invoice->fresh('items');
        });
    }

    /** Teks satu item untuk Histori Aktivitas: "Nama: 2 buah x Rp 500.000 - diskon 10% = Rp 900.000". */
    private static function describeItem(array $item): string
    {
        return ($item['name'] ?? '-') . ': ' . \App\Support\LineReplacementLog::number($item['quantity'] ?? 0) . ' ' . ($item['unit'] ?? '') . ' x ' . \App\Support\LineReplacementLog::money($item['price'] ?? 0)
            . (($item['discount_type'] ?? 'percent') === 'rp'
                ? ((float) ($item['discount_amount'] ?? 0) > 0 ? ' - diskon ' . \App\Support\LineReplacementLog::money($item['discount_amount']) : '')
                : ((float) ($item['discount_percent'] ?? 0) > 0 ? ' - diskon ' . \App\Support\LineReplacementLog::number($item['discount_percent']) . '%' : ''))
            . ' = ' . \App\Support\LineReplacementLog::money($item['total'] ?? 0);
    }

    public function markPaid(Invoice $invoice): void
    {
        if (! in_array($invoice->status, ['unpaid', 'draft'], true)) {
            throw new RuntimeException('Invoice ini tidak dalam status yang bisa ditandai Lunas.');
        }

        $invoice->update(['status' => 'paid', 'amount_paid' => $invoice->total]);
    }

    /**
     * GAP DIPERBAIKI 2026-09-25 (audit Invoice) -- SEBELUMNYA satu-satunya
     * aksi pembayaran adalah markPaid() (langsung set amount_paid = total
     * penuh), padahal skema data (amount_paid, remainingAmount()) sudah
     * mengisyaratkan dukungan pembayaran bertahap/DP -- tidak ada aksi
     * apa pun buat mencatat cicilan. $amount di sini SELALU DITAMBAHKAN
     * ke amount_paid yang sudah ada (bukan menimpa), supaya beberapa kali
     * catat pembayaran terus terakumulasi dengan benar. Status naik ke
     * 'paid' OTOMATIS begitu amount_paid >= total (dibulatkan 2 desimal
     * supaya sisa recehan pembulatan tidak bikin status nyangkut di
     * 'unpaid' selamanya).
     */
    /**
     * Pembayaran sebagai baris (Fase 3, 2026-11-28): Uang Muka atau Pelunasan dengan metode, nominal, dan tanggal. Invoice dikunci
     * (lockForUpdate) di dalam transaksi dan sisa tagihan dihitung dari data terkunci, supaya dua pembayaran bersamaan tidak melewati sisa.
     * amount_paid menjadi jumlah baris pembayaran; status menjadi Lunas bila sisanya nol.
     *
     * @throws RuntimeException pesan siap tampil.
     */
    public function addPayment(Invoice $invoice, string $type, string $method, float $amount, ?string $paidAt = null, ?string $notes = null, ?int $createdBy = null): InvoicePayment
    {
        if (! array_key_exists($type, InvoicePayment::TYPES)) {
            throw new RuntimeException('Jenis pembayaran harus Uang Muka atau Pelunasan.');
        }

        if (! array_key_exists($method, \App\Models\Booking::PAYMENT_METHOD_LABELS)) {
            throw new RuntimeException('Metode pembayaran tidak dikenal.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Nominal pembayaran harus lebih dari 0.');
        }

        $payment = DB::transaction(function () use ($invoice, $type, $method, $amount, $paidAt, $notes, $createdBy) {
            $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['unpaid', 'draft'], true)) {
                throw new RuntimeException('Invoice ini tidak dalam status yang bisa dicatat pembayarannya.');
            }

            $paid = round((float) InvoicePayment::where('invoice_id', $locked->id)->sum('amount'), 2);

            if (round($paid + $amount, 2) > round((float) $locked->total, 2) + 0.01) {
                throw new RuntimeException('Nominal pembayaran melebihi sisa tagihan (Rp' . number_format(max(0, (float) $locked->total - $paid), 0, ',', '.') . ').');
            }

            $payment = $locked->payments()->create([
                'type' => $type,
                'method' => $method,
                'amount' => round($amount, 2),
                'paid_at' => $paidAt ?: now()->toDateString(),
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $newPaid = round($paid + $amount, 2);
            $locked->update([
                'amount_paid' => $newPaid,
                'status' => $newPaid >= (float) $locked->total - 0.01 && (float) $locked->total > 0 ? 'paid' : $locked->status,
            ]);

            return $payment;
        });

        $this->resyncSale($invoice);

        return $payment;
    }

    /** Potongan voucher (Rp) dari klaim yang dipilih untuk invoice ini. Klaim harus aktif, belum kedaluwarsa, dan milik pelanggan booking. */
    private function voucherDiscountFor(Invoice $invoice, $claimId): float
    {
        if (! $claimId) {
            return 0.0;
        }

        $claim = \App\Models\VoucherClaim::with('voucher:id,discount_amount')->find($claimId);

        if (! $claim) {
            throw new RuntimeException('Voucher tidak ditemukan.');
        }

        // Klaim yang sudah menempel di booking invoice ini (mis. sesudah selesai) boleh tetap dipilih.
        $onThisBooking = $invoice->booking_id && (int) $claim->booking_id === (int) $invoice->booking_id;

        if ($claim->status !== 'active' && ! $onThisBooking) {
            throw new RuntimeException("Voucher {$claim->code} sudah dipakai di transaksi lain.");
        }

        if (! $onThisBooking && $claim->isExpired()) {
            throw new RuntimeException("Voucher {$claim->code} sudah kedaluwarsa.");
        }

        if ($claim->customer_id && $invoice->customer_id && (int) $claim->customer_id !== (int) $invoice->customer_id) {
            throw new RuntimeException("Voucher {$claim->code} milik pelanggan lain.");
        }

        return $claim->faceValue();
    }

    /** Salin ulang nilai penjualan bila booking invoice ini sudah selesai dan invoice-nya sumber penjualan (atau baru diterbitkan). */
    public function resyncSale(Invoice $invoice): void
    {
        if (! $invoice->booking_id || ! in_array($invoice->fresh()?->status, ['unpaid', 'paid'], true)) {
            return;
        }

        $booking = \App\Models\Booking::withoutGlobalScopes()->find($invoice->booking_id);

        if ($booking && $booking->status === 'completed') {
            app(InvoiceSaleSync::class)->sync($booking);
        }
    }

    /** Draf menjadi Belum Lunas (diterbitkan). Total harus sudah terisi: harga diisi manual dulu. */
    public function issue(Invoice $invoice): Invoice
    {
        $issued = DB::transaction(function () use ($invoice) {
            $locked = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw new RuntimeException('Hanya invoice berstatus Draf yang bisa diterbitkan.');
            }

            $booking = $locked->booking_id ? \App\Models\Booking::withoutGlobalScopes()->find($locked->booking_id) : null;

            // Giveaway dan Maintenance (rancangan 2026-12-14): invoice tetap terbit sebagai dokumen berlabel FREE, jadi total justru wajib Rp 0.
            if ($booking && ! $booking->isPenjualan()) {
                if ((float) $locked->total > 0) {
                    throw new RuntimeException('Booking ' . $booking->categoryLabel() . ' harus berharga Rp 0: kosongkan harga di baris invoice, atau ubah kategori booking ke Penjualan.');
                }
            } elseif ((float) $locked->total <= 0) {
                throw new RuntimeException('Isi harga dulu: total invoice masih Rp 0.');
            }

            // Booking dengan lebih dari satu jenis layanan: setiap baris wajib punya jenis layanan (dasar pembagian pendapatan).
            if ($booking && count($booking->serviceKeys()) > 1 && $locked->items()->whereNull('service_type')->exists()) {
                throw new RuntimeException('Booking ini punya lebih dari satu jenis layanan: pilih jenis layanan di setiap baris invoice dulu.');
            }

            $paid = round((float) InvoicePayment::where('invoice_id', $locked->id)->sum('amount'), 2);
            $locked->update(['status' => $paid >= (float) $locked->total - 0.01 ? 'paid' : 'unpaid', 'issue_date' => now()->toDateString()]);

            return $locked->fresh();
        });

        $this->resyncSale($issued);
        $this->notifyAwaitingInvoice($issued);

        return $issued;
    }

    /** Booking yang menunggu invoice (serah terima dulu): store manager toko itu diberi tahu bahwa Selesai sudah terbuka. */
    private function notifyAwaitingInvoice(Invoice $invoice): void
    {
        $booking = $invoice->booking_id ? \App\Models\Booking::withoutGlobalScopes()->find($invoice->booking_id) : null;

        if (! $booking || $booking->awaiting_invoice_at === null || $booking->status !== 'confirmed') {
            return;
        }

        try {
            $ids = \App\Models\User::where('is_active', true)->where('store_id', $booking->store_id)->role('store_manager')->pluck('id');
            app(StaffNotifier::class)->toUsers($ids, 'Invoice terbit: booking bisa diselesaikan', "Booking {$booking->booking_number} sudah punya invoice. Selesai sudah terbuka.", ['type' => 'invoice_issued', 'booking_id' => $booking->id]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Invoice draf otomatis saat booking dikonfirmasi (Fase 3). Isi awal dari InvoiceBookingPrefill; harga sengaja kosong (dihitung di Accurate 5 dan
     * diisi manual). Sudah ada invoice aktif (bukan void) = tidak dibuat lagi.
     */
    public function createDraftForBooking(\App\Models\Booking $booking): ?Invoice
    {
        if (Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->where('status', '!=', 'void')->exists()) {
            return null;
        }

        $data = InvoiceBookingPrefill::dataFor($booking);
        $items = $data['items'];
        unset($data['items']);

        if ($items === []) {
            return null;
        }

        // Kolom harga di baris invoice tidak boleh kosong: harga yang belum diketahui disimpan Rp 0 dan diisi manual sebelum terbit.
        $items = array_map(fn (array $item) => array_merge($item, ['price' => $booking->isPenjualan() ? ($item['price'] ?? 0) : 0, 'quantity' => $item['quantity'] ?? 1, 'unit' => $item['unit'] ?? 'Unit', 'discount_percent' => $item['discount_percent'] ?? 0]), $items);

        return $this->create($data, $items, null, 'draft');
    }

    public function recordPayment(Invoice $invoice, float $amount): void
    {
        if (! in_array($invoice->status, ['unpaid', 'draft'], true)) {
            throw new RuntimeException('Invoice ini tidak dalam status yang bisa dicatat pembayarannya.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Nominal pembayaran harus lebih dari 0.');
        }

        $newAmountPaid = round((float) $invoice->amount_paid + $amount, 2);

        if ($newAmountPaid > (float) $invoice->total + 0.01) {
            throw new RuntimeException('Nominal pembayaran melebihi sisa tagihan (' . 'Rp' . number_format($invoice->remainingAmount(), 0, ',', '.') . ').');
        }

        $invoice->update([
            'amount_paid' => $newAmountPaid,
            'status' => $newAmountPaid >= (float) $invoice->total - 0.01 ? 'paid' : 'unpaid',
        ]);
    }

    public function void(Invoice $invoice): void
    {
        if ($invoice->status === 'void') {
            throw new RuntimeException('Invoice ini sudah Void.');
        }

        $wasSource = $invoice->booking_id && in_array($invoice->status, ['unpaid', 'paid'], true);

        $invoice->update(['status' => 'void']);

        if ($wasSource) {
            app(InvoiceSaleSync::class)->unsync($invoice->fresh());
        }
    }

    /**
     * Booking dibatalkan: semua invoice aktif booking itu di-Void (draf, Belum Lunas, maupun Lunas). Pembayaran yang sudah tercatat
     * ditandai "dikembalikan" di catatannya, sebagai pengingat bahwa uangnya harus dikembalikan ke pelanggan (pembukuannya di Accurate).
     * Aman diulang: invoice yang sudah Void dilewati. Dipanggil dari BookingObserver; kegagalan di sana tidak menggagalkan pembatalan.
     *
     * @return int jumlah invoice yang di-Void
     */
    public function voidForCancelledBooking(int $bookingId): int
    {
        return DB::transaction(function () use ($bookingId) {
            $invoices = Invoice::withoutGlobalScopes()
                ->where('booking_id', $bookingId)
                ->where('status', '!=', 'void')
                ->lockForUpdate()
                ->get();

            foreach ($invoices as $invoice) {
                $invoice->payments()->get()->each(function (InvoicePayment $payment) {
                    $note = 'Dikembalikan ke pelanggan karena booking dibatalkan.';
                    $payment->update(['notes' => trim(($payment->notes ? $payment->notes . ' ' : '') . $note)]);
                });

                $this->void($invoice);
            }

            return $invoices->count();
        });
    }

    private function assertRollLines(Invoice $invoice): void
    {
        if ($invoice->booking_id && $invoice->items()->whereNotNull('scroll_code_id')->exists()) {
            throw new RuntimeException('Jual roll hanya untuk invoice tanpa booking.');
        }
    }

    private function lineTotal(array $item): float
    {
        return round((float) $item['quantity'] * (float) $item['price'] - \App\Models\InvoiceItem::discountRupiah($item), 2);
    }

    /** Hanya satu jenis diskon yang tersimpan per baris. */
    private function normalizeDiscount(array $item): array
    {
        $rp = ($item['discount_type'] ?? 'percent') === 'rp';

        return array_merge($item, [
            'discount_type' => $rp ? 'rp' : 'percent',
            'discount_percent' => $rp ? 0 : (float) ($item['discount_percent'] ?? 0),
            'discount_amount' => $rp ? \App\Models\InvoiceItem::discountRupiah($item) : 0,
        ]);
    }

    private function recalculateTotals(Invoice $invoice): void
    {
        // load() (bukan loadMissing): relasi items yang sudah ter-load sebelumnya
        // (mis. dari create()/fresh('items')) basi setelah baris diganti, dan
        // subtotal akan dihitung dari baris LAMA.
        $invoice->load('items');

        $subtotal = (float) $invoice->items->sum('total');

        $transactionDiscount = match ($invoice->transaction_discount_type) {
            'percent' => round($subtotal * (float) $invoice->transaction_discount_value / 100, 2),
            'rp' => (float) $invoice->transaction_discount_value,
            default => 0.0,
        };

        // Rupiah penuh: diskon persen bisa menghasilkan sen yang tidak terlihat di layar dan tidak bisa dibayar.
        $total = max(0, round(
            $subtotal - $transactionDiscount - (float) $invoice->voucher_discount + (float) $invoice->shipping_cost + (float) $invoice->other_cost
        ));

        $invoice->update([
            'subtotal' => $subtotal,
            'total' => $total,
        ]);
    }
}
