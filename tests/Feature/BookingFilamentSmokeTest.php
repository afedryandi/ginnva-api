<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Filament\Resources\BookingResource\RelationManagers\CancellationRequestsRelationManager;
use App\Filament\Resources\BookingResource\RelationManagers\MessagesRelationManager;
use App\Filament\Resources\BookingResource\RelationManagers\RescheduleRequestsRelationManager;
use App\Filament\Widgets\BookingStatsWidget;
use App\Filament\Widgets\PerluPerhatianWidget;
use App\Models\Booking;
use App\Models\BookingCancellationRequest;
use App\Models\BookingRescheduleRequest;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Smoke test halaman Filament Booking: semua halaman, filter, relation
 * manager, dan widget baru harus bisa dirender tanpa error (kolom/filter/
 * ikon salah menghasilkan 500 yang tidak tertangkap test service).
 */
class BookingFilamentSmokeTest extends TestCase
{
    use RefreshDatabase;

    private Booking $confirmed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChartOfAccountSeeder::class);
        Http::fake();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'x']);
        $admin->assignRole('super_admin');
        // Panel admin Filament memakai guard 'web' (sesi); actingAs 'web' juga menjadikannya
        // guard default seperti saat request panel sungguhan.
        $this->actingAs($admin, 'web');

        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko Test', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);

        $make = fn (array $o) => Booking::create(array_merge([
            'booking_number' => 'BKG-TEST-' . uniqid(),
            'customer_id'    => $customer->id,
            'store_id'       => $store->id,
            'service_type'   => 'Pelindung Cat (PPF)',
            'product_ppf'    => true,
            'preferred_date' => now()->addDays(3)->toDateString(),
            'status'         => 'confirmed',
        ], $o));

        $pending = $make(['status' => 'pending']);
        $this->confirmed = $make(['current_stage' => 'ppf_installation']);
        $make(['preferred_date' => now()->subDays(3)->toDateString()]); // lewat tanggal, belum dikerjakan
        $cancelled = $make(['status' => 'pending']);
        $cancelled->cancelWith('staff', null, 'Uji batal');

        BookingRescheduleRequest::create([
            'booking_id' => $pending->id, 'customer_id' => $customer->id,
            'requested_date' => now()->addDays(9)->toDateString(), 'status' => 'pending',
        ]);
        BookingCancellationRequest::create([
            'booking_id' => $this->confirmed->id, 'customer_id' => $customer->id,
            'reason' => 'Berhalangan', 'status' => 'pending',
        ]);
    }

    public function test_booking_list_renders_with_records(): void
    {
        Livewire::test(ListBookings::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords(Booking::whereIn('status', ['pending', 'confirmed'])->get());
    }

    public function test_every_booking_filter_can_be_applied(): void
    {
        foreach (['pending_sla', 'reschedule_requested', 'cancellation_requested', 'overdue_confirmed', 'siap_qc', 'upcoming'] as $filter) {
            Livewire::test(ListBookings::class)
                ->filterTable($filter)
                ->assertSuccessful();
        }
    }

    public function test_siap_qc_filter_finds_booking_at_last_product_stage(): void
    {
        Livewire::test(ListBookings::class)
            ->filterTable('siap_qc')
            ->assertCanSeeTableRecords([$this->confirmed]);
    }

    public function test_booking_view_and_edit_pages_render(): void
    {
        Livewire::test(ViewBooking::class, ['record' => $this->confirmed->getKey()])->assertSuccessful();
        Livewire::test(EditBooking::class, ['record' => $this->confirmed->getKey()])->assertSuccessful();
    }

    public function test_the_booking_can_be_printed_as_pdf_from_the_list_and_the_view_page(): void
    {
        Livewire::test(ListBookings::class)
            ->callTableAction('print_booking', $this->confirmed)
            ->assertFileDownloaded('Booking-' . str_replace(['/', ' '], '-', $this->confirmed->booking_number) . '.pdf');

        Livewire::test(ViewBooking::class, ['record' => $this->confirmed->getKey()])
            ->callAction('cetakBooking')
            ->assertFileDownloaded('Booking-' . str_replace(['/', ' '], '-', $this->confirmed->booking_number) . '.pdf');
    }

    public function test_booking_create_page_renders(): void
    {
        Livewire::test(CreateBooking::class)->assertSuccessful();
    }

    public function test_relation_managers_render(): void
    {
        foreach ([MessagesRelationManager::class, RescheduleRequestsRelationManager::class, CancellationRequestsRelationManager::class] as $manager) {
            Livewire::test($manager, ['ownerRecord' => $this->confirmed, 'pageClass' => ViewBooking::class])
                ->assertSuccessful();
        }
    }

    public function test_dashboard_widgets_render(): void
    {
        Livewire::test(PerluPerhatianWidget::class)->assertSuccessful();
        Livewire::test(BookingStatsWidget::class)->assertSuccessful();
    }

    public function test_completed_status_option_is_disabled_until_quality_check(): void
    {
        $this->assertNotNull($this->confirmed->completionBlocker());

        $this->confirmed->update(['current_stage' => 'qc']);
        $this->assertNull($this->confirmed->fresh()->completionBlocker());
        $this->assertTrue(BookingResource::canViewAny());
    }

    // ------------------------------------------------------------- kendaraan (Fase 1 pengerjaan ulang booking)

    private function withVehicle(): Booking
    {
        $this->confirmed->update([
            'vehicle_plate' => 'B 1234 ABC', 'vehicle_brand' => 'Toyota', 'vehicle_model' => 'Fortuner',
            'vehicle_variant' => 'VRZ', 'vehicle_color' => 'Hitam', 'vehicle_year' => 2022, 'vehicle_size' => 'L',
        ]);

        return $this->confirmed->fresh();
    }

    public function test_the_list_shows_and_searches_the_vehicle_plate(): void
    {
        $booking = $this->withVehicle();

        Livewire::test(ListBookings::class)
            ->assertSuccessful()
            ->assertSee('B 1234 ABC')
            ->assertSee('Toyota Fortuner')
            ->searchTable('B 1234 ABC')
            ->assertCanSeeTableRecords([$booking]);
    }

    public function test_the_view_page_shows_the_vehicle_section(): void
    {
        $booking = $this->withVehicle();

        Livewire::test(ViewBooking::class, ['record' => $booking->getKey()])
            ->assertSuccessful()
            ->assertSee('Kendaraan')
            ->assertSee('B 1234 ABC')
            ->assertSee('Toyota Fortuner VRZ')
            ->assertSee('Hitam');
    }

    public function test_the_edit_form_accepts_a_valid_plate_in_any_spelling_and_rejects_an_invalid_one(): void
    {
        $booking = $this->withVehicle();

        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->assertFormFieldExists('vehicle_plate')
            ->fillForm(['vehicle_plate' => 'ABC'])
            ->call('save')
            ->assertHasFormErrors(['vehicle_plate']);

        // Booking terkonfirmasi: data kendaraan terkunci, jadi koreksi plat lewat "Buka kunci data" (akses penuh, alasan wajib).
        Livewire::test(EditBooking::class, ['record' => $booking->getKey()])
            ->fillForm(['core_unlocked' => true, 'unlock_reason' => 'Koreksi penulisan plat', 'vehicle_plate' => 'd 99-xy'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('D 99 XY', $booking->fresh()->vehicle_plate);
    }

    public function test_the_admin_panel_cannot_confirm_a_booking_that_has_an_open_reschedule_request(): void
    {
        $pending = Booking::where('status', 'pending')->whereHas('rescheduleRequests', fn ($q) => $q->where('status', 'pending'))->firstOrFail();

        Livewire::test(EditBooking::class, ['record' => $pending->getKey()])
            ->fillForm(['status' => 'confirmed'])
            ->call('save')
            ->assertNotified('Ada pengajuan jadwal ulang');

        $this->assertSame('pending', $pending->fresh()->status, 'Konfirmasi dari panel diblokir selama pengajuan jadwal ulang belum diputuskan.');

        // Jalur lain (kode) juga dijaga di model.
        try {
            $pending->update(['status' => 'confirmed']);
            $this->fail('Model harus menolak konfirmasi.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('jadwal ulang', $e->getMessage());
        }

        // Setelah pengajuannya diputuskan, konfirmasi lewat model diizinkan.
        $pending->rescheduleRequests()->where('status', 'pending')->update(['status' => 'rejected']);
        $pending->fresh()->update(['status' => 'confirmed']);
        $this->assertSame('confirmed', $pending->fresh()->status);
    }
}
