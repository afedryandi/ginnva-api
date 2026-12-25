<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Filament\Resources\SpkResource;
use App\Models\Booking;
use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Staff yang hanya boleh melihat SPK diarahkan ke halaman lihat, bukan halaman edit (403). */
class ViewOnlyRecordLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_see_spk_from_a_booking_opens_a_page_the_user_may_open(): void
    {
        Http::fake();
        config(['features.booking_required_for_spk_memo' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Role::findOrCreate('kasir', 'web');
        Role::findOrCreate('super_admin', 'web');
        $store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true]);
        $user = User::create(['name' => 'Finance', 'email' => 'f@test.local', 'password' => 'x', 'is_active' => true, 'store_id' => $store->id,
            'menu_access' => ['BookingResource', 'SpkResource'], 'menu_permissions' => ['BookingResource' => ['view'], 'SpkResource' => ['view']]]);
        $user->assignRole('kasir');
        $this->actingAs($user, 'web');

        $booking = Booking::withoutGlobalScopes()->forceCreate(['booking_number' => 'BK-1', 'store_id' => $store->id, 'source' => 'walk_in', 'status' => 'confirmed',
            'customer_name' => 'Budi', 'phone_number' => '0812', 'preferred_date' => now()->toDateString(), 'service_type' => 'ppf']);
        $spk = Spk::withoutGlobalScopes()->forceCreate(['spk_number' => 'SPK-1', 'store_id' => $store->id, 'booking_id' => $booking->id, 'customer_name' => 'Budi']);

        $view = SpkResource::getUrl('view', ['record' => $spk]);
        Livewire::test(ViewBooking::class, ['record' => $booking->getKey()])->assertActionHasUrl('lihatSpk', $view);
        $this->get($view)->assertOk();

        $user->assignRole('super_admin');
        $this->assertSame(SpkResource::getUrl('edit', ['record' => $spk]), SpkResource::openUrl($spk));
    }
}
