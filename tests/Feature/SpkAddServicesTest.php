<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pelanggan menambah layanan saat datang ke toko (booking PPF jadi PPF + Kaca Film), keputusan pemilik 2026-12-01: tombol Tambah Layanan di SPK,
 * ditulis ke booking, hanya menambah, hanya untuk store manager, leader installer, dan akses penuh.
 */
class SpkAddServicesTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate('store_manager', 'web');
        Role::findOrCreate('installer', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role, ?Store $store = null): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => ($store ?? $this->store)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function ppfBooking(array $overrides = []): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        return Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'ppf_exterior' => true, 'ppf_scope' => Booking::PPF_SCOPE_PARTIAL,
            'preferred_date' => now()->addDays(3)->toDateString(), 'status' => 'confirmed', 'customer_name' => 'Budi Santoso', 'phone_number' => '081234567890',
        ], $overrides));
    }

    private function spkFor(Booking $booking): Spk
    {
        $this->actingAs($this->user('store_manager'), 'api')->postJson('/api/staff/spks', [
            'booking_id' => $booking->id, 'customer_name' => 'Budi',
            'checklist_items' => [['category' => 'perlengkapan', 'label' => 'STNK', 'is_checked' => true]],
        ])->assertStatus(201);

        return Spk::where('booking_id', $booking->id)->firstOrFail();
    }

    public function test_the_spk_tells_a_store_manager_which_services_can_be_added(): void
    {
        $spk = $this->spkFor($this->ppfBooking());

        $response = $this->actingAs($this->user('store_manager'), 'api')->getJson("/api/staff/spks/{$spk->id}")->assertOk();

        $response->assertJsonPath('services.can_add', true);
        $this->assertSame(['kaca_film', 'detailing', 'premium_wash'], collect($response->json('services.addable'))->pluck('key')->all());
        $this->assertSame(['ppf'], collect($response->json('services.current'))->pluck('key')->all());
    }

    public function test_adding_kaca_film_updates_the_booking_the_work_items_and_warns_about_the_duration(): void
    {
        $booking = $this->ppfBooking();
        $spk = $this->spkFor($booking);

        $response = $this->actingAs($this->user('store_manager'), 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['kaca_film']])->assertOk();

        $this->assertTrue((bool) $booking->fresh()->product_kaca_film);
        $this->assertTrue((bool) $booking->fresh()->product_ppf);
        $this->assertStringContainsString('Kaca Film', $booking->fresh()->service_type);
        $this->assertNotEmpty($response->json('warnings'));
        $this->assertStringContainsString('Lama Pengerjaan', $response->json('warnings.0'));

        $checked = $spk->fresh()->checklistItems()->where('category', 'pekerjaan')->where('is_checked', true)->pluck('label')->all();
        $this->assertNotEmpty(array_filter($checked, fn ($l) => stripos($l, 'kaca') !== false || stripos($l, 'film') !== false), 'Uraian Pekerjaan SPK harus ikut mencentang kaca film.');

        $this->assertDatabaseHas('activity_log', ['subject_id' => $booking->id, 'description' => 'Layanan ditambahkan dari SPK: Kaca Film (Window Film)']);
    }

    public function test_a_draft_invoice_gets_new_lines_at_zero_and_keeps_the_prices_already_filled(): void
    {
        $booking = $this->ppfBooking();
        $spk = $this->spkFor($booking);
        $invoice = app(InvoiceService::class)->createDraftForBooking($booking);
        $this->assertNotNull($invoice);
        $invoice->items()->first()->update(['price' => 5_000_000, 'total' => 5_000_000]);
        $linesBefore = $invoice->items()->count();

        $response = $this->actingAs($this->user('store_manager'), 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['kaca_film']])->assertOk();

        $items = $invoice->fresh()->items()->get();
        $this->assertGreaterThan($linesBefore, $items->count());
        $this->assertEquals(5_000_000, (float) $items->first()->price, 'Harga yang sudah diisi tidak boleh hilang.');
        $this->assertEquals(0, (float) $items->last()->price);
        $this->assertNotNull($response->json('invoice_note'));
    }

    public function test_an_issued_invoice_is_left_alone_with_a_note(): void
    {
        $booking = $this->ppfBooking();
        $spk = $this->spkFor($booking);
        $invoice = app(InvoiceService::class)->createDraftForBooking($booking);
        $invoice->update(['status' => 'unpaid']);
        $linesBefore = $invoice->items()->count();

        $response = $this->actingAs($this->user('store_manager'), 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['detailing']])->assertOk();

        $this->assertSame($linesBefore, Invoice::find($invoice->id)->items()->count());
        $this->assertStringContainsString('sudah terbit', $response->json('invoice_note'));
    }

    public function test_installers_cannot_add_services_and_the_buttons_stay_hidden_for_them(): void
    {
        $booking = $this->ppfBooking();
        $spk = $this->spkFor($booking);
        $installer = $this->user('installer');
        $booking->installers()->attach($installer->id);

        $this->actingAs($installer, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['kaca_film']])->assertStatus(403);
        $this->assertFalse((bool) $booking->fresh()->product_kaca_film);

        $info = $this->actingAs($installer, 'api')->getJson("/api/staff/spks/{$spk->id}");
        if ($info->status() === 200) {
            $info->assertJsonPath('services.can_add', false);
        }
    }

    public function test_services_cannot_be_added_to_a_finished_booking_twice_or_with_an_invalid_value_or_across_stores(): void
    {
        $booking = $this->ppfBooking();
        $spk = $this->spkFor($booking);
        $manager = $this->user('store_manager');

        $this->actingAs($manager, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['ppf']])->assertStatus(422);
        $this->actingAs($manager, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => []])->assertStatus(422);

        $this->actingAs($manager, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['detailing']])->assertOk();
        $this->actingAs($manager, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['detailing']])->assertStatus(422);

        $otherStore = Store::create(['city' => 'Bandung', 'address' => 'Jl. B', 'name' => 'Toko B', 'is_active' => true]);
        $this->actingAs($this->user('store_manager', $otherStore), 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['premium_wash']])->assertStatus(404);

        $booking->update(['status' => 'completed']);
        $this->actingAs($manager, 'api')->postJson("/api/staff/spks/{$spk->id}/services", ['services' => ['premium_wash']])->assertStatus(422);
        $this->assertFalse((bool) $booking->fresh()->product_premium_wash);
    }
}
