<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Penanda "Perlu Dicek" pada absen (audit Absensi 2026-11-30): absen tidak diblokir, hanya diberi tanda untuk admin.
 * Dua penanda: aplikasi Android yang tidak mengirim status lokasi palsu, dan koordinat absen masuk sama persis dengan 2 absen sebelumnya.
 */
class AttendanceCheckFlagsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Storage::fake('public');
        Storage::fake('local');
        Role::findOrCreate('kasir', 'web');
        Carbon::setTestNow('2026-10-07 09:10:00');

        $this->store = Store::create([
            'city' => 'Jakarta', 'address' => 'Jl. A', 'name' => 'Toko A', 'is_active' => true,
            'latitude' => -6.2000, 'longitude' => 106.8000, 'attendance_radius_meters' => 100,
            'opening_hours' => [['days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], 'open' => '09:00', 'close' => '18:00']],
        ]);
        $this->staff = User::create(['name' => 'Staff', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'join_date' => '2025-01-01']);
        $this->staff->assignRole('kasir');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function absen(string $action, array $data = [], ?string $platform = null)
    {
        $headers = ['Accept' => 'application/json'] + ($platform ? ['X-App-Platform' => $platform] : []);

        return $this->actingAs($this->staff, 'api')->post("/api/staff/attendance/{$action}", array_merge([
            'latitude' => -6.2000, 'longitude' => 106.8000, 'photo' => UploadedFile::fake()->image('s.jpg', 400, 400),
        ], $data), $headers);
    }

    private function pastDay(string $date, float $lat = -6.2000, float $lng = 106.8000): void
    {
        Attendance::create([
            'user_id' => $this->staff->id, 'store_id' => $this->store->id, 'date' => $date, 'entry_type' => 'clock',
            'clock_in_at' => "{$date} 09:00:00", 'clock_in_latitude' => $lat, 'clock_in_longitude' => $lng,
        ]);
    }

    public function test_an_android_app_that_omits_the_mock_status_is_flagged_but_still_recorded(): void
    {
        $this->absen('clock-in', [], 'android')->assertSuccessful();

        $attendance = Attendance::firstOrFail();
        $this->assertSame([Attendance::FLAG_MOCK_UNREPORTED], $attendance->check_flags);
        $this->assertSame('android', $attendance->client_platform);
        $this->assertTrue($attendance->hasCheckFlags());
    }

    public function test_an_android_app_that_reports_the_mock_status_is_not_flagged(): void
    {
        $this->absen('clock-in', ['is_mocked' => 'false'], 'android')->assertSuccessful();

        $this->assertNull(Attendance::firstOrFail()->check_flags);
    }

    public function test_ios_never_reports_the_mock_status_and_is_not_flagged_for_it(): void
    {
        $this->absen('clock-in', [], 'ios')->assertSuccessful();

        $this->assertNull(Attendance::firstOrFail()->check_flags);
    }

    public function test_identical_coordinates_on_three_attendances_in_a_row_are_flagged(): void
    {
        $this->pastDay('2026-10-05');
        $this->pastDay('2026-10-06');

        $this->absen('clock-in', ['is_mocked' => 'false'], 'android')->assertSuccessful();

        $this->assertSame([Attendance::FLAG_SAME_COORDINATES], Attendance::whereDate('date', '2026-10-07')->firstOrFail()->check_flags);
    }

    public function test_natural_gps_drift_between_days_is_not_flagged(): void
    {
        $this->pastDay('2026-10-05', -6.2000312, 106.8000114);
        $this->pastDay('2026-10-06', -6.2000000, 106.8000000);

        // Selisih di desimal ke-5 (sekitar 1 meter) = gerakan GPS asli.
        $this->absen('clock-in', ['latitude' => -6.20004, 'longitude' => 106.80003, 'is_mocked' => 'false'], 'android')->assertSuccessful();

        $this->assertNull(Attendance::whereDate('date', '2026-10-07')->firstOrFail()->check_flags);
    }

    public function test_fewer_than_two_earlier_attendances_cannot_trigger_the_coordinate_flag(): void
    {
        $this->pastDay('2026-10-06');

        $this->absen('clock-in', ['is_mocked' => 'false'], 'android')->assertSuccessful();

        $this->assertNull(Attendance::whereDate('date', '2026-10-07')->firstOrFail()->check_flags);
    }

    public function test_clocking_out_keeps_the_flags_from_clock_in(): void
    {
        $this->absen('clock-in', [], 'android')->assertSuccessful();
        $this->absen('clock-out', ['is_mocked' => 'false'], 'android')->assertSuccessful();

        $this->assertSame([Attendance::FLAG_MOCK_UNREPORTED], Attendance::firstOrFail()->check_flags);
    }

    public function test_the_panel_filter_lists_only_flagged_attendances(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        Role::findOrCreate('super_admin', 'web');
        $admin = User::create(['name' => 'Admin', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $admin->assignRole('super_admin');

        $flagged = Attendance::create(['user_id' => $this->staff->id, 'store_id' => $this->store->id, 'date' => '2026-10-07', 'entry_type' => 'clock', 'clock_in_at' => '2026-10-07 09:00:00', 'check_flags' => [Attendance::FLAG_MOCK_UNREPORTED]]);
        $other = User::create(['name' => 'Rekan', 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id, 'join_date' => '2025-01-01']);
        $clean = Attendance::create(['user_id' => $other->id, 'store_id' => $this->store->id, 'date' => '2026-10-07', 'entry_type' => 'clock', 'clock_in_at' => '2026-10-07 09:00:00']);

        $this->actingAs($admin, 'web');

        \Livewire\Livewire::test(\App\Filament\Resources\AttendanceResource\Pages\ListAttendances::class)
            ->assertSuccessful()
            ->filterTable('has_check_flags')
            ->assertCanSeeTableRecords([$flagged])
            ->assertCanNotSeeTableRecords([$clean]);
    }
}
