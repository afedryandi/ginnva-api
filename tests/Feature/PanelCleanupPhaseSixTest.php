<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\MaterialMemoResource;
use App\Filament\Resources\SpkResource;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use App\Support\GuideCatalog;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fase 6 rombakan alur (2026-11-30): bersih-bersih panel. Saat aplikasi baru beredar (saklar menyala), SPK dan memo hanya dilihat di panel (koreksi darurat
 * tetap untuk akses penuh), aksi Catat Penjualan dan DP hilang dari panel, endpoint penjualan lama di aplikasi dihentikan, dan Panduan ikut berubah.
 */
class PanelCleanupPhaseSixTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['super_admin', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $user->assignRole($role);

        return $user;
    }

    private function completedBooking(): Booking
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $booking = Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $this->store->id, 'service_type' => 'Pelindung Cat (PPF)',
            'product_ppf' => true, 'preferred_date' => now()->addDays(3)->toDateString(), 'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812',
        ]);
        $booking->forceFill(['status' => 'completed', 'completed_at' => now()])->saveQuietly();

        return $booking->fresh();
    }

    public function test_spk_and_memo_are_view_only_for_staff_once_the_new_flow_is_on_but_full_access_keeps_emergency_corrections(): void
    {
        $spk = Spk::create(['spk_number' => 'SPK-1', 'store_id' => $this->store->id, 'customer_name' => 'Budi']);
        $manager = $this->user('store_manager');
        $admin = $this->user('super_admin');

        config(['features.booking_required_for_spk_memo' => false]);
        $this->actingAs($manager, 'web');
        $this->assertTrue(SpkResource::canCreate(), 'Saklar mati: alur lama.');
        $this->assertFalse(SpkResource::canEdit($spk), 'Edit SPK hanya akses penuh.');

        config(['features.booking_required_for_spk_memo' => true]);
        $this->assertFalse(SpkResource::canCreate());
        $this->assertFalse(SpkResource::canEdit($spk));
        $this->assertFalse(MaterialMemoResource::canCreate());

        $this->actingAs($admin, 'web');
        $this->assertFalse(SpkResource::canCreate(), 'SPK dibuat di aplikasi, bukan panel, juga untuk akses penuh.');
        $this->assertTrue(SpkResource::canEdit($spk), 'Koreksi darurat akses penuh.');
    }

    public function test_the_sale_and_down_payment_actions_are_gone_from_the_booking_list(): void
    {
        config(['features.money_menus' => true]);
        $booking = $this->completedBooking();
        $this->actingAs($this->user('super_admin'), 'web');

        Livewire::test(ListBookings::class)
            ->assertTableActionDoesNotExist('process_referral')
            ->assertTableActionDoesNotExist('receive_down_payment')
            ->assertTableActionDoesNotExist('refund_unused_dp');
    }

    public function test_the_old_sale_endpoints_in_the_app_answer_gone(): void
    {
        $booking = $this->completedBooking();
        $manager = $this->user('store_manager');

        $this->actingAs($manager, 'api')->getJson("/api/staff/bookings/{$booking->id}/sale")->assertStatus(410);
        $this->actingAs($manager, 'api')->postJson("/api/staff/bookings/{$booking->id}/sale", [])->assertStatus(410);
    }

    public function test_the_guides_describe_the_invoice_flow_and_no_longer_mention_the_removed_actions(): void
    {
        $text = collect(GuideCatalog::all())->map(fn ($g) => implode(' ', array_merge([$g['title'], $g['summary']], $g['steps'], $g['tips'])))->implode(' ');
        $sales = collect(GuideCatalog::all())->firstWhere('id', 'penjualan');

        $this->assertStringNotContainsString('Catat Penjualan', $text, 'Tidak ada lagi petunjuk yang menyebut aksi yang sudah hilang.');
        $this->assertStringNotContainsString('Catat Uang Muka', $text);
        $this->assertStringNotContainsString('Kembalikan Sisa DP', $text);

        $salesText = implode(' ', array_merge($sales['steps'], $sales['tips']));
        foreach (['Voucher', 'Kode Referral Partner', 'Jenis Layanan', 'Terbitkan', 'Catat Pembayaran', 'menunggu invoice'] as $term) {
            $this->assertStringContainsString($term, $salesText, "Panduan Penjualan versi invoice tidak menyebut \"{$term}\".");
        }
    }
}
