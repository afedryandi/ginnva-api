<?php

namespace Tests\Feature;

use App\Filament\Resources\FailurePartRuleResource;
use App\Filament\Resources\FailurePartRuleResource\Pages\CreateFailurePartRule;
use App\Filament\Resources\FailurePartRuleResource\Pages\EditFailurePartRule;
use App\Filament\Resources\FailurePartRuleResource\Pages\ListFailurePartRules;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FailurePartRule;
use App\Models\Store;
use App\Models\User;
use App\Services\InstallFailureService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Layar panel "Aturan Gagal Pasang" (Fase 2c, dilengkapi 2026-11-30): bagian kendaraan yang boleh diajukan dan penanda perlu persetujuan. Hanya akses
 * penuh yang mengubah; aturan yang dimatikan langsung memengaruhi pilihan bagian di aplikasi.
 */
class FailurePartRuleResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['super_admin', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function user(string $role): User
    {
        $store = Store::firstOrCreate(['name' => 'Toko A'], ['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'is_active' => true]);
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store->id]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_admin_sees_the_seeded_rules_and_can_add_and_change_a_part(): void
    {
        $this->actingAs($this->user('super_admin'), 'web');

        $this->assertGreaterThan(15, FailurePartRule::count(), 'Aturan awal (15 PPF dan bagian kaca) terisi lewat migrasi.');
        Livewire::test(ListFailurePartRules::class)->assertSuccessful()->assertSee('Kap Mesin');

        Livewire::test(CreateFailurePartRule::class)
            ->fillForm(['part' => 'Pintu Samping Geser', 'product_type' => 'ppf', 'requires_approval' => false, 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $rule = FailurePartRule::where('part', 'Pintu Samping Geser')->firstOrFail();
        $this->assertFalse($rule->requires_approval);
        $this->assertGreaterThan(0, $rule->sort_order);

        Livewire::test(EditFailurePartRule::class, ['record' => $rule->getKey()])
            ->fillForm(['requires_approval' => true])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($rule->fresh()->requires_approval);
    }

    public function test_a_part_name_must_be_unique_and_rules_cannot_be_deleted(): void
    {
        $this->actingAs($this->user('super_admin'), 'web');

        Livewire::test(CreateFailurePartRule::class)
            ->fillForm(['part' => 'Kap Mesin', 'product_type' => 'ppf'])
            ->call('create')
            ->assertHasFormErrors(['part' => 'unique']);

        $rule = FailurePartRule::where('part', 'Kap Mesin')->firstOrFail();
        $this->assertFalse(FailurePartRuleResource::canDelete($rule));
    }

    public function test_only_full_access_can_change_the_rules(): void
    {
        $this->actingAs($this->user('store_manager'), 'web');
        $rule = FailurePartRule::where('part', 'Kap Mesin')->firstOrFail();

        $this->assertFalse(FailurePartRuleResource::canCreate());
        $this->assertFalse(FailurePartRuleResource::canEdit($rule));
    }

    public function test_switching_a_part_off_removes_it_from_the_parts_installers_can_pick(): void
    {
        $customer = Customer::create(['name' => 'Budi', 'phone_number' => '0812' . random_int(1000000, 9999999)]);
        $store = Store::firstOrCreate(['name' => 'Toko A'], ['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'is_active' => true]);
        $booking = Booking::create([
            'booking_number' => 'BKG-TEST-' . uniqid(), 'customer_id' => $customer->id, 'store_id' => $store->id, 'service_type' => 'PPF', 'product_ppf' => true,
            'preferred_date' => now()->addDays(3)->toDateString(), 'status' => 'confirmed', 'customer_name' => 'Budi', 'phone_number' => '0812',
        ]);
        $service = app(InstallFailureService::class);

        $this->assertTrue($service->partsFor($booking)->contains('part', 'Kap Mesin'));

        FailurePartRule::where('part', 'Kap Mesin')->update(['is_active' => false]);
        $this->assertFalse($service->partsFor($booking->fresh())->contains('part', 'Kap Mesin'));
    }
}
