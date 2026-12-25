<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ConsumableItem;
use App\Models\InstallFailureRequest;
use App\Models\Invoice;
use App\Models\MaterialMemo;
use App\Models\RawMaterial;
use App\Models\ScrollCodeUsage;
use App\Models\Spk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Laporan bulanan satu file (Fase 5 rombakan alur, rancangan docs/RANCANGAN_ULANG_ALUR_BOOKING_SPK_MEMO.md bagian 6): tiga sheet dengan kunci No Booking.
 * Pekerjaan (satu baris per booking), Bahan (satu baris per barang atau pemakaian roll), dan Pembayaran (satu baris per pembayaran invoice).
 *
 * Acuan bulan: tanggal selesai (bawaan) atau tanggal masuk (jam masuk SPK); kedua tanggal selalu tampil di tiap baris. Hanya booking berstatus Selesai.
 * Nilai bahan memakai aturan yang sama dengan HPP booking (BookingCogsService): roll = harga beli per meter x meter, bahan baku dan barang habis pakai =
 * harga satuan x jumlah terpakai (atau diambil bila belum diisi). Barang tanpa harga tampil kosong dan ditandai.
 */
class MonthlyJobReportService
{
    public const BASIS_COMPLETED = 'selesai';
    public const BASIS_CHECKIN = 'masuk';

    /**
     * @return array{pekerjaan: list<array<string, mixed>>, bahan: list<array<string, mixed>>, pembayaran: list<array<string, mixed>>, ringkasan: array<string, float|int>}
     */
    public function build(Carbon $from, Carbon $to, string $basis = self::BASIS_COMPLETED, ?int $storeId = null): array
    {
        $bookings = $this->bookings($from->copy()->startOfDay(), $to->copy()->endOfDay(), $basis, $storeId);
        $ids = $bookings->pluck('id')->all();

        $spks = Spk::withoutGlobalScopes()->whereIn('booking_id', $ids)->get()->keyBy('booking_id');
        $memosByBooking = $this->memosFor($ids, $spks);
        $invoices = Invoice::withoutGlobalScopes()->whereIn('booking_id', $ids)->where('status', '!=', 'void')->with(['payments', 'items'])->orderBy('id')->get()->groupBy('booking_id')
            ->map(fn (Collection $rows) => $rows->whereIn('status', ['unpaid', 'paid'])->last() ?? $rows->last());
        $cogs = $ids ? app(BookingCogsService::class)->forBookings($ids) : [];
        $shares = app(SharedMaterialCycleService::class)->sharesForBookings($ids);

        $bahan = $this->bahanRows($bookings, $memosByBooking);
        $bahanByBooking = collect($bahan)->groupBy('_booking_id');

        $pekerjaan = [];
        $pembayaran = [];

        foreach ($bookings as $booking) {
            $spk = $spks->get($booking->id);
            $memos = $memosByBooking->get($booking->id, collect());
            $invoice = $invoices->get($booking->id);
            $items = $bahanByBooking->get($booking->id, collect());
            $missing = (bool) ($cogs[$booking->id]['hasMissingCost'] ?? false);
            $share = $shares[$booking->id] ?? ['share' => 0.0, 'open' => false, 'missing_cost' => false];

            $dp = $invoice ? (float) $invoice->payments->where('type', 'dp')->sum('amount') : null;
            $settlement = $invoice ? (float) $invoice->payments->where('type', 'settlement')->sum('amount') : null;
            $published = $invoice && in_array($invoice->status, ['unpaid', 'paid'], true);
            $notes = array_filter([
                $published ? null : ($booking->awaiting_invoice_at ? 'Menunggu invoice' : 'Invoice belum terbit'),
                $missing ? 'Harga bahan belum lengkap' : null,
                $share['open'] ? 'Kemasan bahan bersama belum habis (biayanya belum dibagi)' : null,
            ]);

            $pekerjaan[] = [
                'No Booking' => $booking->booking_number,
                'Toko' => $booking->store?->name,
                'Sumber' => $booking->source,
                'Status' => $booking->status,
                'Pelanggan' => $booking->customer_name ?: $booking->customer?->name,
                'Telepon' => $booking->phone_number ?: $booking->customer?->phone_number,
                'Plat' => $booking->vehicle_plate,
                'Merek' => $booking->vehicle_brand,
                'Model' => $booking->vehicle_model,
                'Varian' => $booking->vehicle_variant,
                'Tahun' => $booking->vehicle_year,
                'Warna' => $booking->vehicle_color,
                'Ukuran' => $booking->vehicle_size,
                'Jenis' => $booking->vehicle_power,
                'Layanan' => $booking->service_type,
                'Produk' => $booking->filmProducts->map(fn ($p) => trim(($p->position ? $p->position . ': ' : '') . ($p->filmProduct?->name ?? '')))->filter()->implode('; ') ?: $booking->filmProduct?->name,
                'Installer' => $booking->installers->pluck('name')->implode(', '),
                'Tanggal Booking' => $booking->preferred_date?->toDateString(),
                'Tanggal Masuk' => $spk?->checked_in_at?->toDateTimeString(),
                'Tanggal Selesai' => $booking->completed_at?->toDateTimeString(),
                'Durasi Rencana (hari)' => $booking->duration_days,
                'Durasi Aktual (jam)' => ($spk?->checked_in_at && $spk?->checked_out_at) ? round($spk->checked_in_at->diffInMinutes($spk->checked_out_at) / 60, 1) : null,
                'No SPK' => $spk?->spk_number,
                'Jenis Bodi' => $spk?->vehicle_type,
                'KM Masuk' => $spk?->vehicle_km,
                'BBM / Battery' => $spk ? trim(implode(' / ', array_filter([$spk->fuel_level, $spk->battery_note]))) ?: null : null,
                'No Memo' => $memos->pluck('memo_number')->implode(', ') ?: null,
                'Status Memo' => $memos->map(fn ($m) => $m->isHandoverLocked() ? 'Ditutup' : 'Terbuka')->unique()->implode(', ') ?: null,
                'Jumlah Item Bahan' => $items->count(),
                'Alokasi Bahan Bersama' => round((float) $share['share'], 2),
                'Nilai Bahan' => round((float) $items->sum(fn ($row) => (float) ($row['Nilai'] ?? 0)) + (float) $share['share'], 2),
                'No Invoice' => $published ? $invoice->invoice_number : null,
                'Harga Akhir' => $published ? round((float) $invoice->total, 2) : null,
                // Diskon = semua potongan: baris, transaksi, dan voucher (harga kotor semua baris + biaya lain - total tagihan).
                'Diskon' => $published ? round(max(0, (float) $invoice->items->sum(fn ($i) => (float) $i->quantity * (float) $i->price) + (float) $invoice->shipping_cost + (float) $invoice->other_cost - (float) $invoice->total), 2) : null,
                'Uang Muka' => $published ? $dp : null,
                'Pelunasan' => $published ? $settlement : null,
                'Sisa Tagihan' => $published ? $invoice->remainingAmount() : null,
                'Metode' => $published ? $invoice->payments->groupBy('method')->map(fn ($rows) => (float) $rows->sum('amount'))->sortDesc()->keys()->first() : null,
                'Keterangan' => implode('; ', $notes) ?: null,
            ];

            if ($invoice) {
                foreach ($invoice->payments as $payment) {
                    $pembayaran[] = [
                        'No Booking' => $booking->booking_number,
                        'No Invoice' => $invoice->invoice_number,
                        'Jenis' => \App\Models\InvoicePayment::TYPES[$payment->type] ?? $payment->type,
                        'Metode' => Booking::PAYMENT_METHOD_LABELS[$payment->method] ?? $payment->method,
                        'Nominal' => round((float) $payment->amount, 2),
                        'Tanggal' => $payment->paid_at?->toDateString(),
                    ];
                }
            }
        }

        $bahanClean = array_map(fn (array $row) => array_diff_key($row, ['_booking_id' => true]), $bahan);

        return [
            'pekerjaan' => $pekerjaan,
            'bahan' => $bahanClean,
            'pembayaran' => $pembayaran,
            'bahan_bersama' => $this->cycleRows($from->copy()->startOfDay(), $to->copy()->endOfDay(), $storeId),
            'ringkasan' => [
                'booking' => count($pekerjaan),
                'nilai_bahan' => round((float) collect($pekerjaan)->sum('Nilai Bahan'), 2),
                'penjualan' => round((float) collect($pekerjaan)->sum(fn ($r) => (float) ($r['Harga Akhir'] ?? 0)), 2),
                'tanpa_invoice' => collect($pekerjaan)->filter(fn ($r) => $r['No Invoice'] === null)->count(),
            ],
        ];
    }

    /**
     * Siklus kemasan bahan pakai bersama yang berjalan pada rentang laporan (dibuka sebelum akhir rentang dan belum ditutup sebelum awal rentang): satu baris
     * per kemasan, dengan jumlah booking yang dilayani dan biaya per booking (kosong sampai kemasan habis). Siklus tanpa booking = kemasan habis tanpa
     * tercatat dipakai di pekerjaan mana pun, ditandai di Keterangan.
     *
     * @return list<array<string, mixed>>
     */
    private function cycleRows(Carbon $from, Carbon $to, ?int $storeId): array
    {
        return \App\Models\SharedMaterialCycle::query()
            ->with(['material:id,name,unit', 'store:id,name', 'memoItem.memo:id,memo_number'])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->where('opened_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $from))
            ->orderBy('opened_at')
            ->get()
            ->map(function ($cycle) {
                $count = $cycle->bookingCount();

                return [
                    'Toko' => $cycle->store?->name,
                    'Bahan' => $cycle->material?->name,
                    'No Memo' => $cycle->memoItem?->memo?->memo_number,
                    'Dibuka' => $cycle->opened_at?->toDateTimeString(),
                    'Ditutup' => $cycle->closed_at?->toDateTimeString(),
                    'Jumlah Kemasan (satuan dasar)' => (float) $cycle->quantity,
                    'Satuan' => $cycle->material?->unit,
                    'Biaya Kemasan' => $cycle->total_cost === null ? null : (float) $cycle->total_cost,
                    'Jumlah Booking Dilayani' => $count,
                    'Biaya per Booking' => $cycle->costPerBooking(),
                    'Status' => $cycle->isOpen() ? 'Masih dipakai' : 'Habis',
                    'Keterangan' => $cycle->total_cost === null ? 'Harga bahan belum diisi' : (! $cycle->isOpen() && $count === 0 ? 'Habis tanpa tercatat dipakai di booking mana pun' : null),
                ];
            })
            ->all();
    }

    /** @return Collection<int, Booking> */
    private function bookings(Carbon $from, Carbon $to, string $basis, ?int $storeId): Collection
    {
        $query = Booking::withoutGlobalScopes()
            ->where('status', 'completed')
            ->with(['store:id,name', 'customer:id,name,phone_number', 'installers:id,name', 'filmProducts.filmProduct:id,name', 'filmProduct:id,name'])
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->orderBy('completed_at');

        if ($basis === self::BASIS_CHECKIN) {
            $query->whereIn('id', Spk::withoutGlobalScopes()->whereBetween('checked_in_at', [$from, $to])->select('booking_id'));
        } else {
            $query->whereBetween('completed_at', [$from, $to]);
        }

        return $query->get();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, MaterialMemo>> memo per booking (lewat booking_id atau SPK-nya)
     */
    private function memosFor(array $ids, Collection $spks): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $spkToBooking = $spks->mapWithKeys(fn ($spk) => [$spk->id => $spk->booking_id]);

        $memos = MaterialMemo::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('booking_id', $ids)->orWhereIn('spk_id', $spkToBooking->keys()))
            ->with('items')
            ->orderBy('id')
            ->get();

        return $memos->groupBy(fn ($memo) => $memo->booking_id ?: $spkToBooking->get($memo->spk_id));
    }

    /**
     * Satu baris per barang memo dan per pemakaian roll. Kunci tersembunyi _booking_id dipakai untuk pengelompokan dan dibuang sebelum keluar.
     *
     * @param  Collection<int, Booking>  $bookings
     * @return list<array<string, mixed>>
     */
    private function bahanRows(Collection $bookings, Collection $memosByBooking): array
    {
        $rows = [];
        $numbers = $bookings->pluck('booking_number', 'id');

        $rawIds = [];
        $consumableIds = [];
        foreach ($memosByBooking as $memos) {
            foreach ($memos as $memo) {
                foreach ($memo->items as $item) {
                    if ($item->item_type === 'raw_material') {
                        $rawIds[] = $item->item_id;
                    } elseif ($item->item_type === 'consumable_item') {
                        $consumableIds[] = $item->item_id;
                    }
                }
            }
        }
        $rawCosts = $rawIds ? RawMaterial::whereIn('id', array_unique($rawIds))->pluck('unit_cost', 'id') : collect();
        $sharedIds = $rawIds ? RawMaterial::whereIn('id', array_unique($rawIds))->where('is_shared_pack', true)->pluck('id')->all() : [];
        $consumableCosts = $consumableIds ? ConsumableItem::whereIn('id', array_unique($consumableIds))->pluck('unit_cost', 'id') : collect();

        foreach ($memosByBooking as $bookingId => $memos) {
            if (! $numbers->has($bookingId)) {
                continue;
            }

            foreach ($memos as $memo) {
                foreach ($memo->items as $item) {
                    $type = match ($item->item_type) {
                        'raw_material' => 'Bahan Baku',
                        'consumable_item' => 'Barang Habis Pakai',
                        default => 'Lainnya',
                    };
                    $qty = (float) ($item->qty_used ?? $item->qty_taken ?? 0);
                    $shared = $item->item_type === 'raw_material' && in_array($item->item_id, $sharedIds, true);
                    $unitCost = ($shared || ! $item->countsForCost()) ? null : match ($item->item_type) {
                        'raw_material' => $rawCosts[$item->item_id] ?? null,
                        'consumable_item' => $consumableCosts[$item->item_id] ?? null,
                        default => null,
                    };

                    $rows[] = [
                        '_booking_id' => $bookingId,
                        'No Booking' => $numbers[$bookingId],
                        'No Memo' => $memo->memo_number,
                        'Jenis' => $type,
                        'Nama' => $item->item_name,
                        'Bagian' => $item->car_part,
                        'Diambil' => (float) $item->qty_taken,
                        'Dikembalikan' => (float) $item->qty_returned,
                        'Terpakai' => $item->qty_used === null ? null : (float) $item->qty_used,
                        'Meter' => $item->meters_used === null ? null : (float) $item->meters_used,
                        'Satuan' => $item->unit,
                        'Harga Satuan' => $unitCost === null ? null : round((float) $unitCost, 2),
                        'Nilai' => ($unitCost === null || $qty <= 0) ? null : round($qty * (float) $unitCost, 2),
                        'Keterangan' => $shared ? 'Bahan bersama: biaya dibagi per siklus kemasan' : ($unitCost === null && $qty > 0 ? ($item->countsForCost() ? 'Harga belum diisi' : 'Non Stok: tidak dihitung biaya') : null),
                    ];
                }
            }
        }

        $usages = ScrollCodeUsage::query()
            ->whereIn('booking_id', $bookings->pluck('id'))
            ->with(['scrollCode:id,code,total_length_meters,purchase_cost,film_product_id', 'scrollCode.filmProduct:id,sku,name', 'installFailure.responsible:id,name'])
            ->orderBy('id')
            ->get();

        foreach ($usages as $usage) {
            $perMeter = $usage->scrollCode?->costPerMeter();
            $failure = $usage->installFailure;

            $rows[] = [
                '_booking_id' => $usage->booking_id,
                'No Booking' => $numbers[$usage->booking_id] ?? null,
                'No Memo' => null,
                'Jenis' => $failure ? 'Roll (Gagal Pasang)' : 'Roll PPF/WF',
                'Nama' => trim(($usage->scrollCode?->code ?? 'Roll') . ($usage->scrollCode?->filmProduct ? ' · ' . $usage->scrollCode->filmProduct->name : '')),
                'Bagian' => $failure?->part,
                'Diambil' => null,
                'Dikembalikan' => null,
                'Terpakai' => null,
                'Meter' => (float) $usage->meters,
                'Satuan' => 'meter',
                'Harga Satuan' => $perMeter === null ? null : round($perMeter, 2),
                'Nilai' => $perMeter === null ? null : round((float) $usage->meters * $perMeter, 2),
                'Keterangan' => $failure ? 'Bahan terbuang, penanggung jawab ' . ($failure->responsible?->name ?? '-') : ($perMeter === null ? 'Harga roll belum diisi' : null),
            ];
        }

        return $rows;
    }
}
