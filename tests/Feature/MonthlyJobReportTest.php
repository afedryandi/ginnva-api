<?php

namespace Tests\Feature;

use App\Exports\MonthlyJobReportExport;
use App\Filament\Pages\MonthlyJobReport;
use App\Models\Booking;
use App\Models\ConsumableItem;
use App\Models\Customer;
use App\Models\FilmProduct;
use App\Models\InstallFailureRequest;
use App\Models\MaterialMemo;
use App\Models\RawMaterial;
use App\Models\ScrollCode;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingCogsService;
use App\Services\InvoiceService;
use App\Services\MonthlyJobReportService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 5 rombakan alur (2026-11-29): laporan bulanan satu file, tiga sheet dengan kunci No Booking. Acuan tanggal selesai (atau tanggal masuk), nilai bahan
 * sama dengan HPP booking, bahan terbuang akibat gagal pasang tampil terpisah.
 */
class MonthlyJobReportTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['features.finance' => false]);
        foreach (['super_admin', 'installer', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->creator = User::create(['name' => 'Pembuat', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
    }

    private function completedBooking(string $completedAt, ?Store $store = null): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $booking = Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => ($store ?? $this->store)->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => '2026-10-28', 'duration_days' => 4,
            'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890', 'vehicle_plate' => 'B 1234 ABC',
        ]);
        $booking->forceFill(['status' => 'completed', 'completed_at' => $completedAt])->saveQuietly();

        return $booking->fresh();
    }

    private function spk(Booking $booking, string $in, string $out): Spk
    {
        return Spk::create(['spk_number' => 'SPK-' . uniqid(), 'booking_id' => $booking->id, 'store_id' => $booking->store_id, 'customer_name' => 'Budi', 'checked_in_at' => $in, 'checked_out_at' => $out, 'vehicle_km' => 12000]);
    }

    private function memoWithItems(Booking $booking): MaterialMemo
    {
        $glue = RawMaterial::create(['name' => 'Lem Test', 'code' => 'RM-' . uniqid(), 'category' => 'chemical', 'unit' => 'liter', 'current_stock' => 10, 'unit_cost' => 50000]);
        $cloth = ConsumableItem::create(['name' => 'Kain', 'code' => 'CI-' . uniqid(), 'category' => 'supplies', 'unit' => 'pcs', 'current_stock' => 10, 'unit_cost' => null]);
        $memo = MaterialMemo::create(['memo_number' => 'MEMO-' . uniqid(), 'created_by' => $this->creator->id, 'store_id' => $booking->store_id, 'booking_id' => $booking->id]);
        $memo->items()->create(['item_type' => 'raw_material', 'item_id' => $glue->id, 'item_name' => $glue->name, 'unit' => 'liter', 'qty_taken' => 2]);
        $memo->items()->create(['item_type' => 'consumable_item', 'item_id' => $cloth->id, 'item_name' => $cloth->name, 'unit' => 'pcs', 'qty_taken' => 5]);

        return $memo;
    }

    private function rollUsage(Booking $booking, Spk $spk, float $meters, ?InstallFailureRequest $failure = null): void
    {
        $product = FilmProduct::create(['sku' => 'PPF-' . uniqid(), 'name' => 'Film PPF', 'product_type' => 'ppf', 'position' => 'front', 'base_price' => 1, 'is_active' => true]);
        $roll = ScrollCode::create(['code' => 'R-' . uniqid(), 'film_product_id' => $product->id, 'store_id' => $this->store->id, 'status' => 'allocated', 'total_length_meters' => 15, 'remaining_length_meters' => 15, 'purchase_cost' => 15000000]);
        $roll->usages()->create(['meters' => $meters, 'booking_id' => $booking->id, 'spk_id' => $spk->id, 'user_id' => $this->creator->id, 'install_failure_request_id' => $failure?->id]);
    }

    private function issuedInvoice(Booking $booking): void
    {
        $service = app(InvoiceService::class);
        $invoice = $service->createDraftForBooking($booking);
        $service->update($invoice, [], [['name' => 'PPF', 'service_type' => 'ppf', 'quantity' => 1, 'unit' => 'Unit', 'price' => 6000000, 'discount_percent' => 10]]);
        $invoice = $service->issue($invoice->fresh());
        $service->addPayment($invoice, 'dp', 'transfer', 1000000);
        $service->addPayment($invoice->fresh(), 'settlement', 'tunai', 2000000);
    }

    private function build(string $basis = MonthlyJobReportService::BASIS_COMPLETED, ?int $storeId = null): array
    {
        return app(MonthlyJobReportService::class)->build(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), $basis, $storeId);
    }

    public function test_one_job_row_carries_the_booking_spk_memo_value_and_invoice_figures(): void
    {
        $booking = $this->completedBooking('2026-11-20 15:00:00');
        $spk = $this->spk($booking, '2026-11-17 09:00:00', '2026-11-20 14:30:00');
        $this->memoWithItems($booking);
        $this->rollUsage($booking, $spk, 3);
        $this->issuedInvoice($booking);

        $row = $this->build()['pekerjaan'][0];

        $this->assertSame($booking->booking_number, $row['No Booking']);
        $this->assertSame('B 1234 ABC', $row['Plat']);
        $this->assertSame($spk->spk_number, $row['No SPK']);
        $this->assertSame(12000, $row['KM Masuk']);
        $this->assertSame(4, $row['Durasi Rencana (hari)']);
        $this->assertEquals(77.5, $row['Durasi Aktual (jam)']);
        $this->assertSame('2026-11-17 09:00:00', $row['Tanggal Masuk']);
        $this->assertSame('2026-11-20 15:00:00', $row['Tanggal Selesai']);
        $this->assertSame(2, $row['Jumlah Item Bahan'] - 1, 'Dua barang memo ditambah satu pemakaian roll.');
        $this->assertEquals(5400000.0, $row['Harga Akhir']);
        $this->assertEquals(1000000.0, $row['Uang Muka']);
        $this->assertEquals(2000000.0, $row['Pelunasan']);
        $this->assertEquals(2400000.0, $row['Sisa Tagihan']);
        $this->assertEquals(600000.0, $row['Diskon']);
        $this->assertSame('tunai', $row['Metode'], 'Metode dengan nominal terbesar (pelunasan tunai Rp2.000.000 lebih besar dari uang muka transfer).');
        $this->assertStringContainsString('Harga bahan belum lengkap', (string) $row['Keterangan']);
    }

    public function test_the_material_value_equals_the_booking_cogs_and_missing_prices_are_flagged_on_the_item_rows(): void
    {
        $booking = $this->completedBooking('2026-11-20 15:00:00');
        $spk = $this->spk($booking, '2026-11-17 09:00:00', '2026-11-20 14:30:00');
        $this->memoWithItems($booking);
        $this->rollUsage($booking, $spk, 3);

        $report = $this->build();
        $cogs = app(BookingCogsService::class)->forBookings([$booking->id])[$booking->id];

        $this->assertEquals(round($cogs['cost'], 2), $report['pekerjaan'][0]['Nilai Bahan'], 'Sama dengan HPP booking.');
        $this->assertEquals(3000000.0 + 100000.0, $report['pekerjaan'][0]['Nilai Bahan'], 'Roll Rp1.000.000 per meter x 3, bahan baku 2 x Rp50.000.');

        $byType = collect($report['bahan'])->keyBy('Jenis');
        $this->assertEquals(100000.0, $byType['Bahan Baku']['Nilai']);
        $this->assertSame('Harga belum diisi', $byType['Barang Habis Pakai']['Keterangan']);
        $this->assertNull($byType['Barang Habis Pakai']['Nilai']);
        $this->assertEquals(3000000.0, $byType['Roll PPF/WF']['Nilai']);
    }

    public function test_wasted_roll_material_from_a_failed_install_is_listed_apart_with_the_responsible_installer(): void
    {
        $booking = $this->completedBooking('2026-11-20 15:00:00');
        $spk = $this->spk($booking, '2026-11-17 09:00:00', '2026-11-20 14:30:00');
        $installer = User::create(['name' => 'Rina Installer', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $failure = InstallFailureRequest::create([
            'booking_id' => $booking->id, 'spk_id' => $spk->id, 'store_id' => $this->store->id, 'part' => 'Kap Mesin', 'product_type' => 'ppf', 'cause' => 'robek',
            'responsible_user_id' => $installer->id, 'requested_by' => $installer->id, 'status' => 'diambil',
        ]);
        $this->rollUsage($booking, $spk, 1.5, $failure);

        $row = collect($this->build()['bahan'])->firstWhere('Jenis', 'Roll (Gagal Pasang)');

        $this->assertSame('Kap Mesin', $row['Bagian']);
        $this->assertStringContainsString('Rina Installer', $row['Keterangan']);
        $this->assertEquals(1500000.0, $row['Nilai']);
    }

    public function test_the_month_follows_the_completion_date_or_the_checkin_date_and_only_completed_bookings_count(): void
    {
        $inNovember = $this->completedBooking('2026-11-20 15:00:00');
        $this->spk($inNovember, '2026-10-30 09:00:00', '2026-11-20 14:00:00');
        $inOctober = $this->completedBooking('2026-10-31 15:00:00');
        $this->spk($inOctober, '2026-11-02 09:00:00', '2026-10-31 14:00:00');
        $pending = $this->completedBooking('2026-11-21 15:00:00');
        $pending->forceFill(['status' => 'confirmed'])->saveQuietly();

        $this->assertSame([$inNovember->booking_number], collect($this->build()['pekerjaan'])->pluck('No Booking')->all());
        $this->assertSame([$inOctober->booking_number], collect($this->build(MonthlyJobReportService::BASIS_CHECKIN)['pekerjaan'])->pluck('No Booking')->all());
    }

    public function test_a_completed_booking_without_a_published_invoice_still_shows_with_an_empty_sale_and_a_note(): void
    {
        $booking = $this->completedBooking('2026-11-20 15:00:00');
        $booking->forceFill(['awaiting_invoice_at' => now()])->saveQuietly();
        app(InvoiceService::class)->createDraftForBooking($booking);

        $report = $this->build();
        $row = $report['pekerjaan'][0];

        $this->assertNull($row['No Invoice']);
        $this->assertNull($row['Harga Akhir']);
        $this->assertStringContainsString('Menunggu invoice', $row['Keterangan']);
        $this->assertSame(1, $report['ringkasan']['tanpa_invoice']);
    }

    public function test_payments_are_listed_per_row_with_the_booking_key_and_the_store_filter_applies(): void
    {
        $booking = $this->completedBooking('2026-11-20 15:00:00');
        $this->spk($booking, '2026-11-17 09:00:00', '2026-11-20 14:30:00');
        $this->issuedInvoice($booking);
        $other = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->completedBooking('2026-11-21 15:00:00', $other);

        $report = $this->build();
        $this->assertCount(2, $report['pekerjaan']);
        $this->assertCount(2, $report['pembayaran']);
        $this->assertSame([$booking->booking_number], collect($report['pembayaran'])->pluck('No Booking')->unique()->values()->all());

        $this->assertCount(1, $this->build(MonthlyJobReportService::BASIS_COMPLETED, $this->store->id)['pekerjaan']);
    }

    public function test_the_page_renders_for_the_admin_and_the_export_has_the_three_sheets(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => uniqid() . '@test.local', 'password' => 'x']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin, 'web');
        $this->completedBooking(Carbon::now()->subMonthNoOverflow()->startOfMonth()->addDays(5)->toDateTimeString());

        Livewire::test(MonthlyJobReport::class)->assertSuccessful()->assertSee('Booking selesai');

        $export = new MonthlyJobReportExport($this->build());
        $this->assertSame(['Pekerjaan', 'Bahan', 'Pembayaran', 'Bahan Bersama'], collect($export->sheets())->map(fn ($sheet) => $sheet->title())->all());

        Excel::fake();
        Livewire::test(MonthlyJobReport::class)->callAction('exportExcel');
        Excel::assertDownloaded('laporan-bulanan-' . Carbon::now()->subMonthNoOverflow()->format('Y-m') . '.xlsx');
    }
}
