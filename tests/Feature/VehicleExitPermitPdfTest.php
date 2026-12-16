<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Services\VehicleExitPermitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Surat izin keluar kendaraan, Task 3: PDF surat lewat tautan bertanda tangan, tanpa kode.
 */
class VehicleExitPermitPdfTest extends TestCase
{
    use RefreshDatabase;

    private array $issued;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Role::findOrCreate('admin', 'web');
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'email' => 'b' . uniqid() . '@test.local']);
        $booking = Booking::create([
            'booking_number' => 'BKG-PDF-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->toDateString(),
            'status' => 'completed', 'vehicle_plate' => 'B1234XYZ',
        ]);
        $admin = User::create(['name' => 'Kasir', 'email' => 'k' . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store->id, 'is_active' => true]);
        $admin->assignRole('admin');

        $this->issued = app(VehicleExitPermitService::class)->issue($booking, $admin, 'Pak Supir', 'representative');
    }

    public function test_signed_url_returns_pdf(): void
    {
        $response = $this->get($this->issued['permit']->pdfUrl());

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
    }

    public function test_unsigned_url_is_forbidden(): void
    {
        $this->get(route('exit-permits.pdf', ['permit' => $this->issued['permit']->permit_number]))->assertForbidden();
    }

    public function test_expired_signature_is_forbidden(): void
    {
        $url = URL::temporarySignedRoute('exit-permits.pdf', now()->subMinute(), ['permit' => $this->issued['permit']->permit_number]);

        $this->get($url)->assertForbidden();
    }

    public function test_pdf_view_does_not_contain_code(): void
    {
        $permit = $this->issued['permit']->load('booking.customer', 'booking.store');
        $html = view('pdf.vehicle_exit_permit', ['permit' => $permit])->render();

        $this->assertStringContainsString($permit->permit_number, $html);
        $this->assertStringContainsString('B1234XYZ', $html);
        $this->assertStringContainsString('Pak Supir', $html);
        $this->assertStringNotContainsString($this->issued['code'], $html);
    }

    public function test_pdf_header_uses_the_ginnva_logo_and_company_address_like_the_other_pdfs(): void
    {
        $permit = $this->issued['permit']->load('booking.customer', 'booking.store');
        $html = view('pdf.vehicle_exit_permit', ['permit' => $permit])->render();

        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('Thamrin Business Center', $html);
        $this->assertStringContainsString('www.ginnva.id', $html);
    }

    public function test_unknown_permit_is_not_found(): void
    {
        $url = URL::temporarySignedRoute('exit-permits.pdf', now()->addHour(), ['permit' => 'SIK-00000000-0000']);

        $this->get($url)->assertNotFound();
    }
}
