<?php

namespace Tests\Feature;

use App\Filament\Resources\FilmProductResource;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\LeaveRequestResource;
use App\Filament\Resources\AttendanceResource;
use App\Filament\Resources\BookingResource;
use App\Filament\Resources\VehicleResource;
use App\Filament\Pages\SalesSummaryReport;
use App\Models\Store;
use App\Models\User;
use App\Support\DeskAdminPolicy;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Role admin untuk Tab kantor (keputusan pemilik 2026-12-14): boleh input data harian seperti akses penuh, tetapi omzet, data karyawan,
 * sistem/hak akses, harga/master data (hanya lihat), hapus permanen, serta persetujuan dan void invoice tertutup.
 */
class DeskAdminPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        foreach (['admin', 'super_admin', 'store_manager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function userWith(string $role, ?array $menuAccess = null): User
    {
        $store = Store::first() ?? Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko Test', 'is_active' => true]);
        $user = User::create(['name' => ucfirst($role), 'email' => $role . uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store->id, 'is_active' => true, 'menu_access' => $menuAccess]);
        $user->assignRole($role);

        return $user;
    }

    public function test_admin_keeps_daily_input_menus(): void
    {
        $admin = $this->userWith('admin');

        foreach ([BookingResource::class, InvoiceResource::class, AttendanceResource::class] as $resource) {
            $this->assertTrue($admin->hasMenuAccess($resource), class_basename($resource));
        }
    }

    public function test_admin_gets_explicit_menus_like_memo_and_stock_without_ticking_but_not_the_closed_ones(): void
    {
        $admin = $this->userWith('admin'); // menu_access kosong = pilihan "Akses penuh"
        $kasir = $this->userWith('store_manager');
        config(['features.consumables' => false]);

        foreach ([\App\Filament\Resources\MaterialMemoResource::class, \App\Filament\Resources\PurchaseRequestResource::class, \App\Filament\Resources\InventoryItemResource::class] as $menu) {
            $this->assertTrue($admin->hasExplicitMenuAccess($menu), class_basename($menu) . ' terbuka untuk admin tanpa dicentang.');
            $this->assertFalse($kasir->hasExplicitMenuAccess($menu), class_basename($menu) . ' tetap eksplisit untuk role lain.');
        }

        $this->assertFalse($admin->hasExplicitMenuAccess(SalesSummaryReport::class), 'Menu omzet tetap tertutup untuk admin.');
        $this->assertFalse($admin->hasExplicitMenuAccess(\App\Filament\Resources\ConsumableItemResource::class), 'Menu yang dimatikan saklar fitur tetap tertutup.');
    }

    public function test_admin_cannot_open_revenue_employee_and_system_menus_even_when_ticked(): void
    {
        $ticked = ['SalesSummaryReport', 'LeaveRequestResource', 'ActivityResource', 'PayrollResource'];
        $admin = $this->userWith('admin', $ticked);

        $this->assertFalse($admin->hasMenuAccess(SalesSummaryReport::class));
        $this->assertFalse($admin->hasMenuAccess(LeaveRequestResource::class));
        $this->assertFalse($admin->hasMenuAccess('ActivityResource'));
        $this->assertFalse($admin->hasExplicitMenuAccess(SalesSummaryReport::class));
    }

    public function test_admin_can_view_price_and_master_data_but_not_change_it(): void
    {
        $admin = $this->userWith('admin', ['FilmProductResource', 'VehicleResource']);

        foreach ([FilmProductResource::class, VehicleResource::class] as $resource) {
            $this->assertTrue($admin->hasMenuAccess($resource), class_basename($resource));
            $this->assertFalse($admin->hasModuleAction($resource, 'create', true), class_basename($resource) . ' create');
            $this->assertFalse($admin->hasModuleAction($resource, 'update', true), class_basename($resource) . ' update');
        }
    }

    public function test_admin_cannot_delete_or_void_even_when_ticked(): void
    {
        $admin = $this->userWith('admin', ['BookingResource']);
        $admin->update(['menu_permissions' => ['BookingResource' => ['view', 'create', 'update', 'delete', 'void']]]);

        $this->assertTrue($admin->fresh()->hasModuleAction(BookingResource::class, 'create', false));
        $this->assertFalse($admin->fresh()->hasModuleAction(BookingResource::class, 'delete', true));
        $this->assertFalse($admin->fresh()->hasModuleAction(BookingResource::class, 'void', true));
        $this->assertFalse($admin->fresh()->canVoidInvoices());
    }

    public function test_admin_cannot_decide_attendance_corrections(): void
    {
        $admin = $this->userWith('admin', ['AttendanceResource']);
        $admin->update(['menu_permissions' => ['AttendanceResource' => ['view', 'update']]]);

        $this->assertFalse($admin->fresh()->canDecideAttendanceCorrections());
    }

    public function test_admin_can_create_spk_and_memo_when_menu_is_ticked(): void
    {
        $admin = $this->userWith('admin', ['MaterialMemoResource', 'SpkResource']);

        $this->assertTrue($admin->canCreateSpk());
        $this->assertTrue($admin->canWriteMemo());
        $this->assertFalse($this->userWith('store_manager', ['MaterialMemoResource'])->canWriteMemo());
    }

    public function test_other_roles_are_not_affected(): void
    {
        $manager = $this->userWith('store_manager');
        $owner = $this->userWith('super_admin');

        $this->assertTrue($manager->hasMenuAccess(LeaveRequestResource::class));
        $this->assertTrue($manager->canVoidInvoices());
        $this->assertTrue($owner->hasMenuAccess(SalesSummaryReport::class));
        $this->assertTrue($owner->hasModuleAction(FilmProductResource::class, 'update', false));
        $this->assertTrue($owner->canVoidInvoices());
    }

    public function test_every_listed_menu_key_exists_in_the_menu_options(): void
    {
        $method = new ReflectionMethod(\App\Filament\Resources\UserResource::class, 'menuAccessOptions');
        $method->setAccessible(true);
        $known = collect($method->invoke(null))->flatMap(fn ($group) => array_keys($group))->all();

        foreach (array_merge(DeskAdminPolicy::HIDDEN, DeskAdminPolicy::READ_ONLY) as $key) {
            $this->assertContains($key, $known, "Kunci menu tidak dikenal: {$key}");
        }
    }
}
