<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\VehicleExitCodeMail;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleExitPermit;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Surat izin keluar kendaraan, Task 5: aksi terbit dan batal di daftar Booking (panel).
 */
class VehicleExitPermitPanelTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach (['admin', 'spv_finance', 'store_manager', 'super_admin'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'is_active' => true]);
        $user->assignRole($role);
        $this->actingAs($user, 'web');

        return $user;
    }

    private function booking(array $overrides = [], array $customer = []): Booking
    {
        $customer = Customer::create(array_merge(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999), 'email' => 'budi' . uniqid() . '@test.local'], $customer));

        return Booking::create(array_merge([
            'booking_number' => 'BKG-PNL-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id,
            'service_type' => 'Pelindung Cat (PPF)', 'product_ppf' => true, 'preferred_date' => now()->toDateString(),
            'status' => 'completed', 'vehicle_plate' => 'B1234XYZ',
        ], $overrides));
    }

    public function test_admin_issues_permit_from_booking_list(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking();

        Livewire::test(ListBookings::class)
            ->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative'])
            ->assertHasNoTableActionErrors();

        $permit = VehicleExitPermit::where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame('Pak Supir', $permit->pickup_name);
        Mail::assertSent(VehicleExitCodeMail::class);
    }

    public function test_whatsapp_notification_is_shown_when_owner_has_no_email_or_app(): void
    {
        $this->actingAsRole('spv_finance');
        $booking = $this->booking([], ['email' => null]);

        Livewire::test(ListBookings::class)
            ->callTableAction('exit_permit', $booking, ['pickup_name' => 'Bu Rina', 'pickup_relation' => 'representative'])
            ->assertNotified();

        $this->assertSame(1, VehicleExitPermit::where('booking_id', $booking->id)->count());
        Mail::assertNotSent(VehicleExitCodeMail::class);
    }

    public function test_action_hidden_for_other_roles(): void
    {
        $this->actingAsRole('store_manager');
        $booking = $this->booking();

        Livewire::test(ListBookings::class)->assertTableActionHidden('exit_permit', $booking);
    }

    public function test_action_hidden_before_completion(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking(['status' => 'confirmed']);

        Livewire::test(ListBookings::class)->assertTableActionHidden('exit_permit', $booking);
    }

    public function test_void_action_cancels_active_permit(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking();
        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);

        Livewire::test(ListBookings::class)->callTableAction('void_exit_permit', $booking);

        $this->assertSame('void', VehicleExitPermit::where('booking_id', $booking->id)->firstOrFail()->status());
    }

    public function test_print_action_opens_signed_pdf_only_when_permit_is_active(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking();

        Livewire::test(ListBookings::class)->assertTableActionHidden('print_exit_permit', $booking);

        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);
        $permit = VehicleExitPermit::where('booking_id', $booking->id)->firstOrFail();

        Livewire::test(ListBookings::class)
            ->assertTableActionVisible('print_exit_permit', $booking)
            ->assertTableActionHasUrl('print_exit_permit', $permit->pdfUrl(), $booking)
            ->assertTableActionShouldOpenUrlInNewTab('print_exit_permit', $booking);

        Livewire::test(ListBookings::class)->callTableAction('void_exit_permit', $booking);
        Livewire::test(ListBookings::class)->assertTableActionHidden('print_exit_permit', $booking);
    }

    public function test_activity_log_has_no_code_or_hash(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking();

        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);

        $logged = Activity::where('subject_type', VehicleExitPermit::class)->get();
        $this->assertGreaterThan(0, $logged->count());
        $this->assertFalse($logged->contains(fn ($a) => str_contains(json_encode($a->properties), 'code_hash')));
    }
    /** Booking tanpa akun pelanggan (atau akun tanpa kontak): surat tetap bisa terbit dari nama dan No. HP di booking. */
    public function test_permit_can_be_issued_from_the_contact_on_the_booking(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking(['customer_id' => null, 'customer_name' => 'PT Contoh Jaya', 'phone_number' => '08118255590']);

        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);

        $permit = VehicleExitPermit::where('booking_id', $booking->id)->firstOrFail();
        $body = $this->lastNotificationBody();

        $this->assertStringContainsString('PT Contoh Jaya', $body);
        $this->assertStringContainsString('08118255590', $body);
        $this->assertSame(1, preg_match('/<strong>(\d{6})<\/strong>/', $body, $match), 'Kode tampil di panel.');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($match[1], $permit->code_hash));
        $this->assertStringContainsString('PT Contoh Jaya', view('pdf.vehicle_exit_permit', ['permit' => $permit->load('booking.customer', 'booking.store')])->render());
    }

    public function test_the_code_is_shown_even_when_it_was_already_emailed(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking();

        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);

        Mail::assertSent(VehicleExitCodeMail::class, fn ($mail) => str_contains($this->lastNotificationBody(), "<strong>{$mail->code}</strong>"));
    }

    public function test_a_deleted_customer_account_is_still_not_contacted(): void
    {
        $this->actingAsRole('admin');
        $booking = $this->booking(['phone_number' => '08118255590']);
        $booking->customer->delete();

        Livewire::test(ListBookings::class)->callTableAction('exit_permit', $booking, ['pickup_name' => 'Pak Supir', 'pickup_relation' => 'representative']);

        $this->assertSame(0, VehicleExitPermit::count());
    }

    private function lastNotificationBody(): string
    {
        return (string) (collect(session()->get('filament.notifications'))->last()['body'] ?? '');
    }
}
