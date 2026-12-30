<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\InventoryItem;
use App\Models\ScrollCode;
use App\Models\Store;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Jual roll utuh lewat invoice (keputusan pemilik 2026-12-29). */
class RollSaleTest extends TestCase
{
    use RefreshDatabase;

    private Store $house;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        InventoryItem::query()->delete();
        $this->house = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Ginnva House', 'is_active' => true]);
    }

    private function roll(string $code, string $status = 'unallocated'): ScrollCode
    {
        $roll = ScrollCode::create(['code' => $code, 'status' => $status, 'usage_count' => 0, 'total_length_meters' => 15, 'remaining_length_meters' => 15, 'store_id' => $status === 'unallocated' ? null : $this->house->id, 'allocated_at' => $status === 'unallocated' ? null : now()]);
        InventoryItem::create(['code' => "INV-{$code}", 'name' => 'Film', 'category' => 'PPF', 'status' => $status === 'unallocated' ? 'in_stock' : 'out', 'scroll_code_id' => $roll->id]);

        return $roll;
    }

    private function line(?ScrollCode $roll, float $price = 5_000_000): array
    {
        return ['film_product_id' => null, 'scroll_code_id' => $roll?->id, 'service_type' => null, 'name' => 'Roll', 'quantity' => 1, 'unit' => 'Roll', 'price' => $price, 'discount_percent' => 0, 'note' => null];
    }

    private function invoice(array $lines, string $status = 'unpaid', array $data = []): Invoice
    {
        return app(InvoiceService::class)->create(['store_id' => $this->house->id, 'customer_name' => 'Bengkel', 'issue_date' => now()->toDateString()] + $data, $lines, null, $status);
    }

    private function assertRoll(ScrollCode $roll, string $status, string $itemStatus): void
    {
        $this->assertSame([$status, $itemStatus], [$roll->fresh()->status, $roll->inventoryItem()->first()->status]);
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Seharusnya ditolak.');
    }

    public function test_the_invoice_form_offers_only_whole_rolls_and_fills_the_line(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $admin = \App\Models\User::create(['name' => 'Admin', 'email' => 'a@test.local', 'password' => 'x', 'store_id' => $this->house->id, 'is_active' => true]);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        $whole = $this->roll('R-UTUH');
        $used = $this->roll('R-PAKAI', 'allocated');
        $used->recordUsage(1);

        $options = \App\Filament\Resources\InvoiceResource::rollOptions(null);
        $this->assertSame([$whole->id], array_keys($options));
        $this->assertStringContainsString('R-UTUH', $options[$whole->id]);

        $page = \Livewire\Livewire::test(\App\Filament\Resources\InvoiceResource\Pages\CreateInvoice::class)
            ->fillForm(['store_id' => $this->house->id, 'customer_name' => 'Bengkel', 'issue_date' => now()->toDateString()]);
        $key = array_key_first($page->get('data.items'));
        $page->set("data.items.{$key}.scroll_code_id", $whole->id);

        $this->assertSame('Roll', $page->get("data.items.{$key}.unit"));
        $this->assertSame(1, (int) $page->get("data.items.{$key}.quantity"));
        $this->assertStringContainsString('R-UTUH', $page->get("data.items.{$key}.name"));

        $page->set("data.items.{$key}.price", 5000000)->call('create')->assertHasNoFormErrors();
        $invoice = Invoice::firstOrFail();
        $this->assertSame($whole->id, $invoice->items()->first()->scroll_code_id);
        $this->assertStringContainsString('Kode roll: R-UTUH', view('pdf.invoice', ['invoice' => $invoice])->render());
    }

    public function test_a_draft_keeps_the_stock_and_issuing_sells_the_roll(): void
    {
        $roll = $this->roll('R-1');
        $invoice = $this->invoice([$this->line($roll)], 'draft');
        $this->assertRoll($roll, 'unallocated', 'in_stock');

        app(InvoiceService::class)->issue($invoice);

        $this->assertRoll($roll, 'sold', 'out');
        $this->assertSame('out', $roll->inventoryItem()->first()->movements()->first()->type);
    }

    public function test_an_invoice_saved_as_issued_sells_at_once_and_voiding_restores_where_the_roll_was(): void
    {
        $inWarehouse = $this->roll('R-1');
        $takenOut = $this->roll('R-2', 'allocated');
        $invoice = $this->invoice([$this->line($inWarehouse), $this->line($takenOut)]);
        $this->assertRoll($inWarehouse, 'sold', 'out');
        $this->assertRoll($takenOut, 'sold', 'out');

        app(InvoiceService::class)->void($invoice);

        $this->assertRoll($inWarehouse, 'unallocated', 'in_stock');
        $this->assertRoll($takenOut, 'allocated', 'out');
    }

    public function test_a_draft_paid_in_full_also_sells_the_roll(): void
    {
        $roll = $this->roll('R-1');
        $invoice = $this->invoice([$this->line($roll)], 'draft');

        app(InvoiceService::class)->addPayment($invoice, 'settlement', 'tunai', 5_000_000);

        $this->assertRoll($roll, 'sold', 'out');
    }

    public function test_a_used_roll_cannot_be_sold_even_when_used_after_the_draft(): void
    {
        $roll = $this->roll('R-1', 'allocated');
        $invoice = $this->invoice([$this->line($roll)], 'draft');
        $roll->recordUsage(2);

        $this->assertRefused(fn () => app(InvoiceService::class)->issue($invoice));

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertSame('allocated', $roll->fresh()->status);
        $this->assertFalse(ScrollCode::sellable()->whereKey($roll->id)->exists());
    }

    public function test_one_roll_cannot_be_sold_twice(): void
    {
        $roll = $this->roll('R-1');
        $second = $this->invoice([$this->line($roll)], 'draft');
        $this->invoice([$this->line($roll)]);

        $this->assertRefused(fn () => app(InvoiceService::class)->issue($second));
        $this->assertRefused(fn () => $this->invoice([$this->line($roll)]));
        $this->assertSame(2, Invoice::count(), 'Invoice yang gagal tidak tersimpan.');
    }

    public function test_a_roll_line_is_refused_on_a_booking_invoice(): void
    {
        $booking = Booking::create(['booking_number' => 'BKG-R-1', 'customer_name' => 'Budi', 'phone_number' => '081234567890', 'store_id' => $this->house->id, 'service_type' => 'PPF', 'product_ppf' => true, 'preferred_date' => '2026-12-29', 'status' => 'confirmed']);

        $this->assertRefused(fn () => $this->invoice([$this->line($this->roll('R-1'))], 'draft', ['booking_id' => $booking->id]));
    }

    public function test_an_issued_invoice_keeps_its_roll_lines(): void
    {
        $roll = $this->roll('R-1');
        $other = $this->roll('R-2');
        $invoice = $this->invoice([$this->line($roll)]);
        $service = app(InvoiceService::class);

        $service->update($invoice, ['notes' => 'Diantar'], [$this->line($roll, 4_500_000)]);
        $this->assertRoll($roll, 'sold', 'out');

        $this->assertRefused(fn () => $service->update($invoice->fresh(), [], [$this->line($other)]));
        $this->assertRefused(fn () => $service->update($invoice->fresh(), [], [$this->line(null)]));
        $this->assertRoll($other, 'unallocated', 'in_stock');
    }

    public function test_the_sale_movement_cannot_be_reversed_and_a_roll_on_an_invoice_cannot_be_deleted(): void
    {
        $roll = $this->roll('R-1');
        $onDraft = $this->roll('R-2');
        $this->invoice([$this->line($roll)]);
        $this->invoice([$this->line($onDraft)], 'draft');
        $item = $roll->inventoryItem()->first();

        $this->assertRefused(fn () => $item->reverseLastMovement($item->movements()->first(), null, 'Salah'));
        $this->assertSame('out', $item->fresh()->status);
        $this->assertContains('1 baris invoice', $onDraft->deleteBlockers());
    }

    public function test_a_sold_roll_cannot_be_used_moved_or_cut_into_offcuts(): void
    {
        $roll = $this->roll('R-1');
        $this->invoice([$this->line($roll)]);
        $sold = $roll->fresh();

        $this->assertRefused(fn () => $sold->recordUsage(1));
        $this->assertRefused(fn () => $sold->storeOffcuts(1, null, null, null));
        $this->assertRefused(fn () => $sold->inventoryItem()->first()->recordMovement('in', null));
        $this->assertNull($sold->inventoryItem()->first()->movementDirection());
    }
}
