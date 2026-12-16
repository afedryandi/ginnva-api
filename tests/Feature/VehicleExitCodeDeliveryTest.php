<?php

namespace Tests\Feature;

use App\Mail\VehicleExitCodeMail;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Store;
use App\Models\User;
use App\Services\VehicleExitCodeDelivery;
use App\Services\VehicleExitPermitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Surat izin keluar kendaraan, Task 2: kode dikirim ke pemilik (push + email), atau tautan WhatsApp manual bila tidak ada jalur lain.
 */
class VehicleExitCodeDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'tiket-1']]], 200)]);
        Mail::fake();
        Role::findOrCreate('admin', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $this->admin = User::create(['name' => 'Kasir', 'email' => 'k' . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        $this->admin->assignRole('admin');
    }

    private function issued(array $customer = [], bool $withApp = false): array
    {
        $customer = Customer::create(array_merge(['name' => 'Budi', 'phone_number' => '081234567890', 'email' => 'budi' . uniqid() . '@test.local'], $customer));
        if ($withApp) {
            DeviceToken::create(['customer_id' => $customer->id, 'token' => 'ExponentPushToken[abc' . uniqid() . ']', 'platform' => 'android']);
        }

        $booking = Booking::create([
            'booking_number' => 'BKG-DLV-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->toDateString(),
            'status' => 'completed', 'vehicle_plate' => 'B1234XYZ',
        ]);

        return app(VehicleExitPermitService::class)->issue($booking, $this->admin, 'Pak Supir', 'representative');
    }

    public function test_sends_push_and_email_when_customer_has_app_and_email(): void
    {
        $issued = $this->issued([], true);

        $result = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        $this->assertEqualsCanonicalizing(['push', 'email'], $result['channels']);
        $this->assertStringStartsWith('https://wa.me/62', $result['whatsapp_url'], 'Tautan WhatsApp selalu disiapkan supaya pelanggan cepat diberi tahu.');
        Mail::assertSent(VehicleExitCodeMail::class, fn ($m) => $m->code === $issued['code']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'exp.host') && str_contains(json_encode($request->data()), $issued['code']));
    }

    public function test_email_only(): void
    {
        $issued = $this->issued();

        $result = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        $this->assertSame(['email'], $result['channels']);
        $this->assertStringStartsWith('https://wa.me/62', $result['whatsapp_url']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'exp.host'));
    }

    public function test_whatsapp_link_only_when_no_app_and_no_email(): void
    {
        $issued = $this->issued(['email' => null]);

        $result = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        $this->assertSame([], $result['channels']);
        $this->assertNotNull($result['whatsapp_url']);
        Mail::assertNotSent(VehicleExitCodeMail::class);
    }

    public function test_code_is_always_kept_in_the_customer_app_inbox_even_without_a_device_token(): void
    {
        $issued = $this->issued(['email' => null]);

        $result = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        $inbox = \App\Models\CustomerNotification::where('customer_id', $issued['permit']->booking->customer_id)->get();
        $this->assertCount(1, $inbox);
        $this->assertStringContainsString($issued['code'], $inbox->first()->body);
        $this->assertSame([], $result['channels'], 'Kotak masuk bukan jalur pengiriman: tautan WhatsApp manual tetap muncul.');
        $this->assertNotNull($result['whatsapp_url']);
    }

    public function test_whatsapp_link_contains_code_and_normalized_phone(): void
    {
        $issued = $this->issued(['email' => null]);

        $url = app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code'])['whatsapp_url'];

        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $url);
        $text = urldecode(substr($url, strlen('https://wa.me/6281234567890?text=')));
        $this->assertStringContainsString($issued['code'], $text);
        $this->assertStringContainsString('B1234XYZ', $text);
        $this->assertStringContainsString('Pak Supir', $text);
        $this->assertStringContainsString('izin-keluar', $text);
    }

    public function test_nothing_deliverable_returns_no_channel_and_no_link(): void
    {
        $issued = $this->issued(['email' => null]);
        $issued['permit']->booking->customer->update(['phone_number' => '']);

        $result = app(VehicleExitCodeDelivery::class)->send($issued['permit']->fresh(), $issued['code']);

        $this->assertSame([], $result['channels']);
        $this->assertNull($result['whatsapp_url']);
    }

    public function test_code_is_not_written_to_activity_log(): void
    {
        $issued = $this->issued([], true);
        app(VehicleExitCodeDelivery::class)->send($issued['permit'], $issued['code']);

        $this->assertGreaterThan(0, Activity::count());
        $this->assertFalse(Activity::all()->contains(fn ($a) => str_contains(json_encode($a->properties), $issued['code'])));
    }
}
