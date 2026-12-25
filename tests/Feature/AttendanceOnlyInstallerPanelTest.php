<?php

namespace Tests\Feature;

use App\Filament\Pages\DashboardHome;
use App\Filament\Pages\FieldDutyPhoto;
use App\Filament\Pages\MyAttendance;
use App\Models\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Installer yang memakai iPhone (belum ada aplikasinya) absen lewat panel: boleh masuk HANYA bila hak aksesnya persis "Absen Saya"
 * (keputusan pemilik 2026-12-23). Selain itu installer tetap tidak bisa masuk panel.
 */
class AttendanceOnlyInstallerPanelTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['installer', 'store_manager', 'partner'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function user(?array $menuAccess, array $roles = ['installer'], array $extra = []): User
    {
        $user = User::create(array_merge(['name' => 'Ins ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'menu_access' => $menuAccess], $extra));
        foreach ($roles as $role) {
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    public function test_only_an_installer_ticked_for_absen_saya_alone_may_enter_the_panel(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($this->user(['MyAttendance'])->canAccessPanel($panel));

        $this->assertFalse($this->user(null)->canAccessPanel($panel), 'Kosong tidak boleh otomatis membuka panel.');
        $this->assertFalse($this->user([])->canAccessPanel($panel));
        $this->assertFalse($this->user(['MyAttendance', 'BookingResource'])->canAccessPanel($panel));
        $this->assertFalse($this->user(['BookingResource'])->canAccessPanel($panel));
        $this->assertFalse($this->user(['MyAttendance'], ['installer'], ['is_active' => false])->canAccessPanel($panel));
        $this->assertFalse($this->user(['MyAttendance'], ['partner'])->canAccessPanel($panel));
        $this->assertFalse($this->user(['MyAttendance'], ['installer', 'partner'])->canAccessPanel($panel));
    }

    public function test_the_owner_can_switch_it_on_and_off_from_the_user_form(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $installer = $this->user(null);
        $this->actingAs($this->user(null, ['super_admin']), 'web');
        $page = \App\Filament\Resources\UserResource\Pages\EditUser::class;

        \Livewire\Livewire::test($page, ['record' => $installer->getKey()])
            ->assertFormSet(['panel_attendance' => false])
            ->fillForm(['panel_attendance' => true])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['MyAttendance'], $installer->fresh()->menu_access);

        \Livewire\Livewire::test($page, ['record' => $installer->getKey()])
            ->assertFormSet(['panel_attendance' => true])
            ->fillForm(['panel_attendance' => false])->call('save')->assertHasNoFormErrors();
        $this->assertNull($installer->fresh()->menu_access);
    }

    public function test_nothing_but_absen_saya_opens_for_that_installer(): void
    {
        $this->actingAs($this->user(['MyAttendance']), 'web');
        $panel = Filament::getPanel('admin');

        $this->assertTrue(MyAttendance::canAccess());

        $openResources = array_values(array_filter($panel->getResources(), fn ($r) => $r::canViewAny() || (array_key_exists('create', $r::getPages()) && $r::canCreate())));
        $this->assertSame([], $openResources);

        // Beranda boleh (kosong, tempat mendarat setelah login); Foto Dinas Luar bagian dari Absen Saya.
        // Kluster Karyawan hanya wadah menu Absen Saya.
        $allowed = [MyAttendance::class, DashboardHome::class, FieldDutyPhoto::class, \App\Filament\Clusters\KaryawanCluster::class];
        $openPages = array_values(array_filter($panel->getPages(), fn ($p) => ! in_array($p, $allowed, true) && $p::canAccess()));
        $this->assertSame([], $openPages);

        $openWidgets = array_values(array_filter($panel->getWidgets(), function ($w) {
            $class = is_string($w) ? $w : $w->widget;

            return $class !== \Filament\Widgets\AccountWidget::class && $class::canView();
        }));
        $this->assertSame([], $openWidgets);
    }

    public function test_the_attendance_page_loads_and_other_menus_are_refused(): void
    {
        $this->actingAs($this->user(['MyAttendance']), 'web');

        $this->get(MyAttendance::getUrl())->assertOk();
        $this->get(DashboardHome::getUrl())->assertOk();
        $this->get(\App\Filament\Resources\BookingResource::getUrl('index'))->assertForbidden();
        $this->get(\App\Filament\Resources\SpkResource::getUrl('index'))->assertForbidden();
    }
}
