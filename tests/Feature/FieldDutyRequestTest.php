<?php

namespace Tests\Feature;

use App\Filament\Resources\FieldDutyRequestResource;
use App\Filament\Resources\FieldDutyRequestResource\Pages\ListFieldDutyRequests;
use App\Models\Attendance;
use App\Models\FieldDutyRequest;
use App\Models\LeaveRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\AttendanceAudience;
use App\Services\AttendanceCorrectionService;
use App\Services\FieldDutyRequestService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pengajuan Dinas Luar (2026-11-12): karyawan yang bekerja satu hari penuh di luar toko mengajukan dengan tujuan yang jelas, boleh susulan.
 * Disetujui akses penuh, store manager toko itu, atau pengguna yang diberi aksi Ubah; setelah itu absensi hari tersebut tercatat Dinas Luar.
 * "Sekarang" dibekukan Kamis 12 November 2026 pukul 10:00.
 */
class FieldDutyRequestTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Store $otherStore;
    private User $andi;
    private User $manager;
    private User $otherManager;
    private User $admin;
    private FieldDutyRequestService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['kasir', 'store_manager', 'super_admin', 'direksi'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Carbon::setTestNow('2026-11-12 10:00:00');

        $this->store = $this->store('Toko A');
        $this->otherStore = $this->store('Toko B');
        $this->andi = $this->user('kasir', $this->store, 'Andi');
        $this->manager = $this->user('store_manager', $this->store, 'Manajer A');
        $this->otherManager = $this->user('store_manager', $this->otherStore, 'Manajer B');
        $this->admin = $this->user('super_admin', null, 'Admin');
        $this->service = app(FieldDutyRequestService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function store(string $name): Store
    {
        return Store::create([
            'city' => 'Jakarta', 'address' => 'Jl. A', 'name' => $name, 'is_active' => true,
            'opening_hours' => [
                ['days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], 'open' => '09:00', 'close' => '18:00'],
                ['days' => ['sun'], 'closed' => true],
            ],
        ]);
    }

    private function user(string $role, ?Store $store, string $name): User
    {
        return tap(User::create(['name' => $name, 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $store?->id, 'join_date' => '2025-01-01', 'is_active' => true]), fn (User $u) => $u->assignRole($role));
    }

    private function submit(array $override = [], ?User $as = null): FieldDutyRequest
    {
        return $this->service->submit($as ?? $this->andi, $override + [
            'date' => '2026-11-13',
            'description' => 'Kanvasing area Kelapa Gading dan sekitarnya',
        ]);
    }

    private function assertRejected(callable $submit, string $contains): void
    {
        try {
            $submit();
            $this->fail('Seharusnya ditolak: ' . $contains);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    // ------------------------------------------------------------- pengajuan

    public function test_a_valid_request_is_created_pending_and_tells_the_deciders(): void
    {
        $request = $this->submit();

        $this->assertSame('pending', $request->status);
        $this->assertSame('2026-11-13', $request->date->toDateString());
        $this->assertNotEmpty($this->manager->notifications()->get()->where('data.title', 'Pengajuan Dinas Luar Baru'), 'Store manager toko itu diberi tahu.');
        $this->assertNotEmpty($this->admin->notifications()->get()->where('data.title', 'Pengajuan Dinas Luar Baru'), 'Akses penuh diberi tahu.');
        $this->assertSame([], $this->otherManager->notifications()->get()->all(), 'Store manager toko lain tidak diganggu.');
        $this->assertSame([], $this->andi->notifications()->get()->all(), 'Pemohon tidak diberi tahu soal pengajuannya sendiri.');
    }

    public function test_it_can_be_filed_after_the_fact_but_only_within_the_window(): void
    {
        $this->assertSame('2026-11-11', $this->submit(['date' => '2026-11-11'])->date->toDateString());
        $this->assertSame('2026-11-05', $this->submit(['date' => '2026-11-05'])->date->toDateString(), '7 hari ke belakang masih boleh.');

        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-04']), 'paling lama 7 hari');
        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-27']), '14 hari ke depan');
    }

    public function test_the_purpose_is_required(): void
    {
        $this->assertRejected(fn () => $this->submit(['description' => '']), 'Jelaskan tujuan');
        $this->assertRejected(fn () => $this->submit(['description' => '   ']), 'Jelaskan tujuan');
    }

    public function test_one_request_per_day_and_not_on_leave_or_after_attending(): void
    {
        $this->submit();
        $this->assertRejected(fn () => $this->submit(), 'Sudah ada pengajuan');

        LeaveRequest::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'type' => 'izin', 'start_date' => '2026-11-16', 'end_date' => '2026-11-16', 'reason' => 'x', 'status' => 'approved']);
        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-16']), 'izin/cuti');

        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-12', 'entry_type' => 'clock', 'clock_in_at' => '2026-11-12 08:55:00']);
        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-12']), 'sudah ada catatan absensi');
    }

    public function test_an_alpha_day_can_still_be_filed_after_the_fact(): void
    {
        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-11', 'entry_type' => 'alpha']);

        $this->assertSame('pending', $this->submit(['date' => '2026-11-11'])->status);
    }

    // ------------------------------------------------------------- keputusan

    public function test_approval_records_the_day_as_field_duty_and_tells_the_requester(): void
    {
        $request = $this->submit();
        $this->service->approve($request, $this->manager, 'Hati-hati');

        $request->refresh();
        $this->assertSame('approved', $request->status);
        $this->assertSame($this->manager->id, $request->reviewed_by);

        $attendance = Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->first();
        $this->assertSame('field_duty', $attendance->entry_type);
        $this->assertNull($attendance->clock_in_at);
        $this->assertSame(0, $attendance->late_minutes);
        $this->assertSame('Kanvasing area Kelapa Gading dan sekitarnya', $attendance->note);
        $this->assertNotEmpty($this->andi->notifications()->get()->where('data.title', 'Pengajuan Dinas Luar Disetujui'));
    }

    public function test_approval_replaces_a_system_alpha_for_the_same_day(): void
    {
        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-11', 'entry_type' => 'alpha']);
        $request = $this->submit(['date' => '2026-11-11']);

        $this->service->approve($request, $this->admin);

        $rows = Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-11')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('field_duty', $rows->first()->entry_type);
    }

    public function test_approval_never_overwrites_an_attendance_made_after_filing(): void
    {
        $request = $this->submit(['date' => '2026-11-12']);
        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-12', 'entry_type' => 'clock', 'clock_in_at' => '2026-11-12 09:05:00']);

        $this->assertRejected(fn () => $this->service->approve($request, $this->manager), 'sudah punya catatan absensi');
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_only_the_right_people_can_decide(): void
    {
        $request = $this->submit();

        $this->assertRejected(fn () => $this->service->approve($request, $this->andi), 'milik sendiri');
        $this->assertRejected(fn () => $this->service->approve($request, $this->otherManager), 'Hanya akses penuh');
        $this->assertRejected(fn () => $this->service->approve($request, $this->user('kasir', $this->store, 'Rekan')), 'Hanya akses penuh');

        $managerRequest = $this->submit(['date' => '2026-11-14'], $this->manager);
        $this->assertRejected(fn () => $this->service->approve($managerRequest, $this->manager), 'milik sendiri');
        $this->service->approve($managerRequest, $this->admin);
        $this->assertSame('approved', $managerRequest->fresh()->status);
    }

    public function test_a_user_granted_the_update_action_can_decide_for_their_own_store_only(): void
    {
        $granted = $this->user('kasir', $this->store, 'Admin HR Toko A');
        $granted->update([
            'menu_access' => ['FieldDutyRequestResource'],
            'menu_permissions' => ['FieldDutyRequestResource' => ['update']],
        ]);

        $otherStaff = $this->user('kasir', $this->otherStore, 'Staf Toko B');
        $otherRequest = $this->submit(['date' => '2026-11-14'], $otherStaff);
        $this->assertRejected(fn () => $this->service->approve($otherRequest, $granted), 'Hanya akses penuh');

        $request = $this->submit();
        $this->assertNotEmpty($granted->notifications()->get()->where('data.title', 'Pengajuan Dinas Luar Baru'), 'Pemegang hak ikut diberi tahu.');

        $this->service->approve($request, $granted);
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_rejection_needs_a_reason_and_leaves_attendance_alone(): void
    {
        $request = $this->submit();

        $this->assertRejected(fn () => $this->service->reject($request, $this->manager, '  '), 'Alasan penolakan wajib');

        $this->service->reject($request, $this->manager, 'Tidak ada surat tugas');

        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertSame(0, Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->count());
        $this->assertStringContainsString('Tidak ada surat tugas', $this->andi->notifications()->get()->firstWhere('data.title', 'Pengajuan Dinas Luar Ditolak')->data['body']);
    }

    public function test_a_decided_request_cannot_be_decided_twice(): void
    {
        $request = $this->submit();
        $this->service->approve($request, $this->manager);

        $this->assertRejected(fn () => $this->service->reject($request, $this->admin, 'Salah'), 'sudah diputuskan');
    }

    // ------------------------------------------------------------- pembatalan

    public function test_cancelling_an_approved_future_day_removes_the_field_duty_record(): void
    {
        $request = $this->submit();
        $this->service->approve($request, $this->manager);

        $this->service->cancel($request, $this->andi->id);

        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame(0, Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->count());
    }

    public function test_an_approved_day_that_has_arrived_cannot_be_cancelled_and_others_cannot_cancel(): void
    {
        $request = $this->submit(['date' => '2026-11-12']);
        $this->service->approve($request, $this->manager);

        $this->assertRejected(fn () => $this->service->cancel($request, $this->andi->id), 'tidak bisa dibatalkan');
        $this->assertRejected(fn () => $this->service->cancel($request, $this->manager->id), 'bukan milik akun ini');
    }

    // ------------------------------------------------------------- dinas sebagian hari

    private function partial(string $date, string $from, string $to, ?User $as = null): FieldDutyRequest
    {
        return $this->submit(['date' => $date, 'start_time' => $from, 'end_time' => $to], $as);
    }

    private function clockRow(string $date, string $in, ?string $out = null, int $late = 0): Attendance
    {
        return Attendance::create([
            'user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => $date, 'entry_type' => 'clock',
            'clock_in_at' => "{$date} {$in}", 'clock_out_at' => $out ? "{$date} {$out}" : null, 'late_minutes' => $late,
        ]);
    }

    public function test_partial_day_needs_a_valid_window(): void
    {
        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-13', 'start_time' => '10:00']), 'jam mulai dan jam selesai');
        $this->assertRejected(fn () => $this->partial('2026-11-13', '13:00', '10:00'), 'harus setelah jam mulai');
        $this->assertRejected(fn () => $this->partial('2026-11-13', '10:00', '10:20'), 'minimal 30 menit');

        $request = $this->partial('2026-11-13', '10:00', '13:00');
        $this->assertTrue($request->isPartialDay());
        $this->assertSame('10:00–13:00', $request->windowLabel());
    }

    public function test_a_day_can_have_several_non_overlapping_windows_but_not_a_full_day_beside_them(): void
    {
        $this->partial('2026-11-13', '10:00', '12:00');
        $this->partial('2026-11-13', '14:00', '16:00');

        $this->assertRejected(fn () => $this->partial('2026-11-13', '11:00', '13:00'), 'bertabrakan');
        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-13']), 'Sudah ada pengajuan');

        $this->submit(['date' => '2026-11-14']);
        $this->assertRejected(fn () => $this->partial('2026-11-14', '10:00', '12:00'), 'Sudah ada pengajuan');
    }

    public function test_a_partial_day_can_be_filed_after_clocking_in_unlike_a_full_day(): void
    {
        $this->clockRow('2026-11-11', '14:00', null, 300);

        $this->assertRejected(fn () => $this->submit(['date' => '2026-11-11']), 'sudah ada catatan absensi');
        $this->assertSame('pending', $this->partial('2026-11-11', '10:00', '13:00')->status);
    }

    public function test_approval_discounts_only_the_covered_minutes_from_lateness(): void
    {
        // Toko buka 09:00, absen masuk 14:00 = 300 menit telat; dinas 10:00-13:00 menutup 180 menit.
        $row = $this->clockRow('2026-11-11', '14:00', null, 300);
        $request = $this->partial('2026-11-11', '10:00', '13:00');

        $this->service->approve($request, $this->manager);

        $this->assertSame(120, $row->fresh()->late_minutes);
        $this->assertSame('clock', $row->fresh()->entry_type, 'Dinas sebagian hari tidak mengubah jenis absensi.');
    }

    public function test_the_approver_can_widen_the_window_to_what_really_happened(): void
    {
        $row = $this->clockRow('2026-11-11', '14:00', null, 300);
        $request = $this->partial('2026-11-11', '10:00', '13:00');

        $this->service->approve($request, $this->manager, null, ['start_time' => '09:00', 'end_time' => '14:00']);

        $this->assertSame('09:00–14:00', $request->fresh()->windowLabel());
        $this->assertSame(0, $row->fresh()->late_minutes);

        $other = $this->partial('2026-11-13', '10:00', '12:00');
        $this->assertRejected(fn () => $this->service->approve($other, $this->manager, null, ['start_time' => '12:00', 'end_time' => '10:00']), 'harus setelah jam mulai');
    }

    public function test_a_window_that_reaches_closing_time_closes_the_open_clock_out(): void
    {
        $row = $this->clockRow('2026-11-11', '08:55');
        $request = $this->partial('2026-11-11', '10:00', '20:00');

        $this->service->approve($request, $this->manager);

        $row->refresh();
        $this->assertSame('2026-11-11 18:00:00', $row->clock_out_at->format('Y-m-d H:i:s'));
        $this->assertSame(0, $row->early_leave_minutes);
        $this->assertStringContainsString('otomatis', $row->note);
    }

    public function test_a_window_that_ends_before_closing_leaves_the_clock_out_to_the_employee(): void
    {
        $row = $this->clockRow('2026-11-11', '08:55');

        $this->service->approve($this->partial('2026-11-11', '10:00', '13:00'), $this->manager);

        $this->assertNull($row->fresh()->clock_out_at);
    }

    public function test_the_nightly_pass_closes_a_day_approved_in_advance(): void
    {
        $row = $this->clockRow('2026-11-12', '08:55');
        $request = $this->partial('2026-11-12', '10:00', '20:00');

        $this->service->approve($request, $this->manager); // sekarang 10:00, jam tutup belum lewat
        $this->assertNull($row->fresh()->clock_out_at);

        Carbon::setTestNow('2026-11-13 03:00:00');
        $this->assertSame(1, $this->service->closeCoveredRows(Carbon::parse('2026-11-12')));
        $this->assertSame('2026-11-12 18:00:00', $row->fresh()->clock_out_at->format('Y-m-d H:i:s'));
    }

    public function test_early_leave_covered_by_a_window_is_not_counted(): void
    {
        // Keluar 15:00 padahal tutup 18:00: 180 menit, dikurangi toleransi 15 = 165 menit pulang cepat.
        $row = $this->clockRow('2026-11-11', '09:00', '15:00');
        $row->recalculateTiming();
        $this->assertSame(165, $row->fresh()->early_leave_minutes);

        $this->service->approve($this->partial('2026-11-11', '15:00', '19:00'), $this->manager);

        $this->assertSame(0, $row->fresh()->early_leave_minutes);
    }

    /** Koreksi Absen karyawan yang lupa absen sama sekali (masuk 12:00, pulang jam tutup), lewat layanan yang sama dengan aplikasi dan panel. */
    private function correct(string $date, string $in, string $out): Attendance
    {
        $correction = app(AttendanceCorrectionService::class)->submit([
            'attendance_id' => null, 'user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => $date,
            'entry_type' => 'manual', 'clock_in_at' => "{$date} {$in}", 'clock_out_at' => "{$date} {$out}",
            'reason' => 'Lupa absen masuk dan keluar karena dinas luar pagi hari',
        ], $this->andi->id);

        return app(AttendanceCorrectionService::class)->approve($correction, $this->manager->id);
    }

    public function test_a_partial_duty_then_a_correction_for_the_rest_of_the_day_is_a_full_attendance_without_lateness(): void
    {
        // Toko 09:00-18:00. Dinas 08:30-12:00 disetujui dulu, lalu koreksi masuk 12:00 pulang 18:00.
        $this->service->approve($this->partial('2026-11-11', '08:30', '12:00'), $this->manager);

        $row = $this->correct('2026-11-11', '12:00', '18:00');

        $this->assertSame('manual', $row->entry_type, 'Tetap tercatat hadir (bukan alpha, bukan field_duty).');
        $this->assertSame(0, $row->fresh()->late_minutes, 'Jam 09:00-12:00 tercakup dinas.');
        $this->assertSame(0, $row->fresh()->early_leave_minutes);
    }

    public function test_the_order_does_not_matter_correction_first_then_the_duty_is_approved(): void
    {
        $request = $this->partial('2026-11-11', '08:30', '12:00');
        $row = $this->correct('2026-11-11', '12:00', '18:00');
        $this->assertSame(180, $row->fresh()->late_minutes, 'Tanpa dinas yang disetujui, 3 jam itu dihitung telat.');

        $this->service->approve($request, $this->manager);

        $this->assertSame(0, $row->fresh()->late_minutes);
        $this->assertSame('manual', $row->fresh()->entry_type);
    }

    public function test_only_the_hours_outside_the_approved_duty_are_still_counted_late(): void
    {
        // Dinas hanya 10:00-12:00: jam 09:00-10:00 tidak tercakup, tetap 60 menit telat.
        $this->service->approve($this->partial('2026-11-11', '10:00', '12:00'), $this->manager);

        $row = $this->correct('2026-11-11', '12:00', '18:00');

        $this->assertSame(60, $row->fresh()->late_minutes);
    }

    public function test_a_partial_window_does_not_excuse_the_missing_clock_in_reminder(): void
    {
        $audience = app(AttendanceAudience::class);
        $this->service->approve($this->partial('2026-11-13', '10:00', '13:00'), $this->manager);

        $this->assertFalse($audience->onLeaveIds($this->store, Carbon::parse('2026-11-13'))->contains($this->andi->id));
    }

    public function test_staff_api_files_a_partial_day(): void
    {
        $this->actingAs($this->andi, 'api');

        $this->postJson('/api/staff/field-duty-requests', ['date' => '2026-11-13', 'start_time' => '10:00', 'end_time' => '13:00', 'description' => 'Kanvasing area Kelapa Gading'])
            ->assertCreated()
            ->assertJsonPath('field_duty_request.is_full_day', false)
            ->assertJsonPath('field_duty_request.start_time', '10:00')
            ->assertJsonPath('field_duty_request.end_time', '13:00');

        $this->postJson('/api/staff/field-duty-requests', ['date' => '2026-11-14', 'start_time' => '10:00', 'description' => 'Kanvasing area Kelapa Gading'])->assertStatus(422);
    }

    // ------------------------------------------------------------- foto di lokasi

    private function approvedForToday(): FieldDutyRequest
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();
        $this->service->approve($request, $this->manager);
        Carbon::setTestNow('2026-11-13 10:00:00');

        return $request->fresh();
    }

    public function test_the_photo_at_the_location_can_be_sent_only_by_the_owner_on_the_day(): void
    {
        $request = $this->approvedForToday();
        $this->assertTrue($request->needsLocationPhoto());

        $this->actingAs($this->andi, 'api')
            ->post("/api/staff/field-duty-requests/{$request->id}/location-photo", ['photo' => \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600)], ['Accept' => 'application/json'])
            ->assertSuccessful()
            ->assertJsonPath('field_duty_request.needs_location_photo', false);

        $fresh = $request->fresh();
        $this->assertNotNull($fresh->location_photo);
        $this->assertNotNull($fresh->location_photo_at);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($fresh->location_photo);

        // Orang lain tidak menemukan pengajuannya.
        $this->actingAs($this->manager, 'api')
            ->post("/api/staff/field-duty-requests/{$request->id}/location-photo", ['photo' => \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600)], ['Accept' => 'application/json'])
            ->assertStatus(404);
    }

    private function sendPhoto(FieldDutyRequest $request, array $extra = [])
    {
        return $this->actingAs($this->andi, 'api')->post(
            "/api/staff/field-duty-requests/{$request->id}/location-photo",
            ['photo' => \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600)] + $extra,
            ['Accept' => 'application/json']
        );
    }

    public function test_the_gps_coordinates_are_saved_with_the_photo_and_give_a_maps_link(): void
    {
        $request = $this->approvedForToday();

        $this->sendPhoto($request, ['latitude' => '-6.2088000', 'longitude' => '106.8456000', 'accuracy' => '12.5', 'is_mocked' => 'false'])
            ->assertSuccessful()
            ->assertJsonPath('field_duty_request.location_maps_url', 'https://www.google.com/maps?q=-6.2088,106.8456');

        $fresh = $request->fresh();
        $this->assertEqualsWithDelta(-6.2088, $fresh->location_latitude, 0.00001);
        $this->assertEqualsWithDelta(106.8456, $fresh->location_longitude, 0.00001);
        $this->assertEqualsWithDelta(12.5, $fresh->location_accuracy, 0.01);
    }

    public function test_a_mocked_location_is_refused_and_no_photo_is_saved(): void
    {
        $request = $this->approvedForToday();

        $this->sendPhoto($request, ['latitude' => '-6.2', 'longitude' => '106.8', 'is_mocked' => 'true'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Lokasi palsu terdeteksi. Matikan aplikasi pengubah lokasi di ponsel lalu coba lagi.');

        $this->assertNull($request->fresh()->location_photo);
    }

    public function test_coordinates_are_required_only_when_the_feature_switch_is_on(): void
    {
        $request = $this->approvedForToday();

        config(['features.field_duty_coords_required' => true]);
        $this->sendPhoto($request)->assertStatus(422);
        $this->assertNull($request->fresh()->location_photo, 'Tanpa koordinat ditolak saat saklar menyala.');

        config(['features.field_duty_coords_required' => false]);
        $this->sendPhoto($request)->assertSuccessful();
        $this->assertNull($request->fresh()->location_latitude, 'Saat saklar mati, app lama tanpa koordinat tetap diterima.');
    }

    public function test_a_pending_request_can_send_the_photo_with_coordinates_on_the_day(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();   // tanggal 13 Nov, belum disetujui
        Carbon::setTestNow('2026-11-13 10:00:00');
        $request = $request->fresh();

        $this->assertTrue($request->canSendLocationPhoto(), 'Masih menunggu tetapi hari dinas sudah tiba: foto boleh dikirim.');

        $this->sendPhoto($request, ['latitude' => '-6.2', 'longitude' => '106.8', 'accuracy' => '8'])
            ->assertSuccessful()
            ->assertJsonPath('field_duty_request.status', 'pending');

        $this->assertNotNull($request->fresh()->location_photo);
        $this->assertEqualsWithDelta(-6.2, $request->fresh()->location_latitude, 0.00001);

        $this->service->approve($request->fresh(), $this->manager);
        $this->assertNotNull($request->fresh()->location_photo, 'Foto yang sudah dikirim ikut berlaku setelah disetujui.');
        $this->assertFalse($request->fresh()->canSendLocationPhoto());
    }

    public function test_a_catch_up_request_needs_the_photo_but_no_coordinates(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();   // tanggal 13 Nov
        $this->service->approve($request, $this->manager);
        Carbon::setTestNow('2026-11-15 10:00:00');   // dua hari sesudah hari dinas (disetujui susulan)
        $request = $request->fresh();

        $this->assertTrue($request->canSendLocationPhoto());
        $this->assertFalse($request->locationPhotoNeedsCoordinates());

        config(['features.field_duty_coords_required' => true]);
        $this->sendPhoto($request, ['latitude' => '-6.2', 'longitude' => '106.8'])->assertSuccessful();

        $fresh = $request->fresh();
        $this->assertNotNull($fresh->location_photo, 'Foto tetap berlaku untuk pengajuan susulan.');
        $this->assertNull($fresh->location_latitude, 'Koordinat tidak dicatat untuk pengajuan susulan, walau terkirim.');
    }

    public function test_a_catch_up_photo_does_not_require_coordinates_even_when_the_switch_is_on(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();
        $this->service->approve($request, $this->manager);
        Carbon::setTestNow('2026-11-15 10:00:00');

        config(['features.field_duty_coords_required' => true]);
        $this->sendPhoto($request->fresh())->assertSuccessful();
    }

    public function test_a_latitude_without_a_longitude_is_invalid(): void
    {
        $request = $this->approvedForToday();

        $this->sendPhoto($request, ['latitude' => '-6.2'])->assertStatus(422);
    }

    public function test_the_photo_is_refused_before_the_day_and_for_unapproved_requests(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $pending = $this->submit();   // tanggal 13 Nov, sekarang 12 Nov, belum disetujui

        $this->assertRejected(fn () => $this->service->attachLocationPhoto($pending, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('a.jpg', 600, 600)), 'sudah disetujui');

        $this->service->approve($pending, $this->manager);

        $this->assertRejected(fn () => $this->service->attachLocationPhoto($pending->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('a.jpg', 600, 600)), 'pada hari dinas');
    }

    public function test_a_full_day_duty_without_a_photo_is_voided_and_becomes_alpha(): void
    {
        $request = $this->approvedForToday();

        $this->assertSame(1, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')));

        $this->assertNull(Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->first());
        $this->assertSame('approved', $request->fresh()->status);
    }

    public function test_a_full_day_duty_with_a_photo_keeps_its_attendance(): void
    {
        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600));

        $this->assertSame(0, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')));

        $this->assertSame('field_duty', Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->value('entry_type'));
    }

    public function test_a_partial_day_duty_is_not_voided_without_a_photo(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $partial = $this->partial('2026-11-13', '10:00', '13:00');
        $this->service->approve($partial, $this->manager);
        $this->clockRow('2026-11-13', '09:00');

        $this->assertSame(0, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')));
        $this->assertNotNull(Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->first());
    }

    public function test_the_panel_page_sends_the_photo_for_staff_without_the_app(): void
    {
        $this->approvedForToday();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->andi);

        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertHasNoErrors();

        $this->assertNotNull(FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->value('location_photo'));
    }

    public function test_the_panel_page_records_the_gps_location_sent_by_the_browser_with_the_start_and_end_photos(): void
    {
        // Laporan pemilik 2026-11-30: Absen Masuk Lokasi dari Absensi Saya (iPhone) tidak mencatat lokasi karena halaman tidak pernah mengirimnya.
        $this->approvedForToday();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->andi);

        $page = Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto', -6.2001234, 106.8004321, 12.5)
            ->assertHasNoErrors();

        $duty = FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->firstOrFail();
        $this->assertEqualsWithDelta(-6.2001234, (float) $duty->location_latitude, 0.0000001);
        $this->assertEqualsWithDelta(106.8004321, (float) $duty->location_longitude, 0.0000001);
        $this->assertEqualsWithDelta(12.5, (float) $duty->location_accuracy, 0.01);

        $page->set('photo', \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600))
            ->call('submitPhoto', -6.2002, 106.8005, 9.0)
            ->assertHasNoErrors();

        $duty->refresh();
        $this->assertEqualsWithDelta(-6.2002, (float) $duty->end_latitude, 0.0000001);
        $this->assertEqualsWithDelta(106.8005, (float) $duty->end_longitude, 0.0000001);
    }

    public function test_the_panel_page_refuses_a_photo_without_location_when_coordinates_are_required_but_accepts_it_otherwise(): void
    {
        $this->approvedForToday();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->andi);

        config(['features.field_duty_coords_required' => true]);
        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertNotified('Lokasi belum terbaca');
        $this->assertNull(FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->value('location_photo'));

        // Koordinat di luar rentang dianggap tidak ada.
        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto', 999, 106.8, 5)
            ->assertNotified('Lokasi belum terbaca');

        // Saklar mati: foto tanpa lokasi tetap diterima (perilaku lama).
        config(['features.field_duty_coords_required' => false]);
        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertHasNoErrors();
        $duty = FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->firstOrFail();
        $this->assertNotNull($duty->location_photo);
        $this->assertNull($duty->location_latitude);
    }

    public function test_the_panel_page_also_takes_the_photo_while_the_request_is_still_pending_on_the_day(): void
    {
        // Link "Absen Masuk Lokasi" di Absensi Saya muncul untuk pengajuan yang masih menunggu di hari-H; halaman fotonya dulu hanya
        // menerima yang sudah disetujui, sehingga karyawan melihat "tidak ada dinas luar yang butuh foto".
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();
        Carbon::setTestNow('2026-11-13 10:00:00');
        $this->assertSame('pending', $request->fresh()->status);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->andi);

        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->assertSee('Dinas luar hari ini')
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertHasNoErrors();

        $this->assertNotNull(FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->value('location_photo'));
    }

    public function test_the_panel_page_rejects_a_missing_photo_and_other_peoples_duty(): void
    {
        $this->approvedForToday();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs($this->andi);
        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)->call('submitPhoto')->assertHasErrors(['photo' => 'required']);

        // Manajer tidak punya dinas luar sendiri hari ini, jadi foto tidak menempel ke dinas Andi.
        $this->actingAs($this->manager);
        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('lokasi.jpg', 600, 600))
            ->call('submitPhoto');

        $this->assertNull(FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->value('location_photo'));
    }
    // ------------------------------------------------------------- foto akhir

    private function sendEndPhoto(FieldDutyRequest $request, array $extra = [])
    {
        return $this->actingAs($this->andi, 'api')->post(
            "/api/staff/field-duty-requests/{$request->id}/end-photo",
            ['photo' => \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600)] + $extra,
            ['Accept' => 'application/json']
        );
    }

    public function test_the_end_photo_needs_the_start_photo_first_and_can_follow_it_without_delay(): void
    {
        $request = $this->approvedForToday();

        $this->sendEndPhoto($request)->assertStatus(422)->assertJsonPath('message', 'Kirim foto awal (saat tiba di lokasi) lebih dulu, baru foto akhir.');
        $this->assertFalse($request->fresh()->canSendEndPhoto());

        $this->sendPhoto($request, ['latitude' => '-6.2', 'longitude' => '106.8', 'accuracy' => '9'])->assertSuccessful();
        $this->assertTrue($request->fresh()->canSendEndPhoto(), 'Tanpa jeda minimum: boleh langsung setelah foto awal.');

        $this->sendEndPhoto($request, ['latitude' => '-6.3', 'longitude' => '106.9', 'accuracy' => '7', 'is_mocked' => 'false'])
            ->assertSuccessful()
            ->assertJsonPath('field_duty_request.needs_end_photo', false)
            ->assertJsonPath('field_duty_request.end_maps_url', 'https://www.google.com/maps?q=-6.3,106.9');

        $fresh = $request->fresh();
        $this->assertNotNull($fresh->end_photo);
        $this->assertNotNull($fresh->end_photo_at);
        $this->assertEqualsWithDelta(-6.3, $fresh->end_latitude, 0.00001);
        $this->assertEqualsWithDelta(-6.2, $fresh->location_latitude, 0.00001, 'Foto awal tidak tertimpa.');
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($fresh->end_photo);

        $this->sendEndPhoto($request)->assertStatus(422)->assertJsonPath('message', 'Foto akhir sudah dikirim.');
    }

    public function test_the_end_photo_refuses_a_mocked_location_and_follows_the_coordinate_switch(): void
    {
        $request = $this->approvedForToday();
        $this->sendPhoto($request)->assertSuccessful();

        $this->sendEndPhoto($request, ['latitude' => '-6.2', 'longitude' => '106.8', 'is_mocked' => 'true'])->assertStatus(422);
        $this->assertNull($request->fresh()->end_photo);

        config(['features.field_duty_coords_required' => true]);
        $this->sendEndPhoto($request)->assertStatus(422);
        $this->assertNull($request->fresh()->end_photo);
    }

    public function test_a_catch_up_end_photo_is_accepted_without_coordinates(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $request = $this->submit();
        $this->service->approve($request, $this->manager);
        Carbon::setTestNow('2026-11-15 10:00:00');

        config(['features.field_duty_coords_required' => true]);
        $this->sendPhoto($request->fresh())->assertSuccessful();
        $this->sendEndPhoto($request->fresh(), ['latitude' => '-6.2', 'longitude' => '106.8'])->assertSuccessful();

        $this->assertNotNull($request->fresh()->end_photo);
        $this->assertNull($request->fresh()->end_latitude);
    }

    public function test_the_end_photo_is_required_to_keep_a_full_day_duty_only_when_the_switch_is_on(): void
    {
        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));

        config(['features.field_duty_end_photo_required' => false]);
        $this->assertSame(0, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')), 'Saklar mati: foto awal saja cukup.');

        config(['features.field_duty_end_photo_required' => true]);
        $this->assertSame(1, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')), 'Saklar menyala: tanpa foto akhir dinas dibatalkan.');
        $this->assertNull(Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->first());
    }

    public function test_a_full_day_duty_with_both_photos_keeps_its_attendance_when_the_switch_is_on(): void
    {
        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));
        $this->service->attachEndPhoto($request->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600));

        config(['features.field_duty_end_photo_required' => true]);
        $this->assertSame(0, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')));
        $this->assertSame('field_duty', Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->value('entry_type'));
    }

    // ------------------------------------------------------------- pengingat dan pemulihan foto akhir

    private function inboxTitles(User $user): array
    {
        // Pemberitahuan persetujuan pengajuan bukan bagian yang diuji di sini.
        return $user->notifications()->get()->map(fn ($n) => $n->data['title'] ?? null)->reject(fn ($title) => $title === 'Pengajuan Dinas Luar Disetujui')->values()->all();
    }

    public function test_the_end_photo_reminder_goes_15_minutes_before_the_requested_end_time_once(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $partial = $this->partial('2026-11-13', '10:00', '13:00');
        $this->service->approve($partial, $this->manager);
        Carbon::setTestNow('2026-11-13 10:30:00');
        $this->service->attachLocationPhoto($partial->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));

        Carbon::setTestNow('2026-11-13 12:40:00');   // belum 12:45
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();
        $this->assertSame([], $this->inboxTitles($this->andi));

        Carbon::setTestNow('2026-11-13 12:46:00');
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();
        $this->assertSame(['Jangan Lupa Foto Akhir Dinas'], $this->inboxTitles($this->andi));

        Carbon::setTestNow('2026-11-13 12:51:00');   // putaran berikutnya: tidak diulang
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();
        $this->assertCount(1, $this->inboxTitles($this->andi));
    }

    public function test_the_end_photo_reminder_skips_those_who_already_sent_it_and_full_days_use_the_closing_time(): void
    {
        $request = $this->approvedForToday();   // sehari penuh, toko tutup 18:00 => ingatkan 17:45
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));

        Carbon::setTestNow('2026-11-13 17:40:00');
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();
        $this->assertSame([], $this->inboxTitles($this->andi));

        $this->service->attachEndPhoto($request->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600));
        Carbon::setTestNow('2026-11-13 17:50:00');
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();
        $this->assertSame([], $this->inboxTitles($this->andi), 'Foto akhir sudah dikirim: tidak diingatkan.');
    }

    public function test_the_end_photo_reminder_only_threatens_the_consequence_that_really_applies(): void
    {
        $remind = function (bool $endRequired): string {
            \App\Models\Attendance::query()->delete();
            \Illuminate\Support\Facades\Cache::flush();
            $this->andi->notifications()->delete();
            config(['features.field_duty_end_photo_required' => $endRequired]);
            Carbon::setTestNow('2026-11-13 17:50:00');
            $this->artisan('field-duty:remind-end-photo')->assertSuccessful();

            return (string) ($this->andi->notifications()->get()->first()?->data['body'] ?? '');
        };

        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));

        $this->assertStringNotContainsString('tidak dihitung hadir', $remind(false), 'Foto akhir belum wajib: pesan tidak mengancam dengan konsekuensi yang belum berlaku.');
        $this->assertStringContainsString('tanpa foto akhir, dinas sehari penuh tidak dihitung hadir', $remind(true));
    }

    public function test_the_reminder_for_a_full_day_without_any_photo_mentions_both_photos(): void
    {
        $this->approvedForToday();

        Carbon::setTestNow('2026-11-13 17:50:00');
        $this->artisan('field-duty:remind-end-photo')->assertSuccessful();

        $this->assertSame(['Jangan Lupa Foto Dinas Luar'], $this->inboxTitles($this->andi));
    }

    public function test_a_late_photo_that_completes_the_set_restores_a_voided_duty_automatically(): void
    {
        config(['features.field_duty_end_photo_required' => true]);
        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));

        $this->assertSame(1, $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13')), 'Lupa foto akhir: dibatalkan.');
        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-13', 'entry_type' => 'alpha']);

        Carbon::setTestNow('2026-11-15 09:00:00');   // dua hari kemudian, masih dalam 7 hari
        $this->service->attachEndPhoto($request->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600));

        $this->assertSame('field_duty', Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->value('entry_type'));
        $this->assertContains('Dinas Luar Dipulihkan', $this->inboxTitles($this->andi));
    }

    public function test_a_photo_older_than_the_catch_up_limit_does_not_restore_and_only_a_manager_can(): void
    {
        config(['features.field_duty_end_photo_required' => true]);
        $request = $this->approvedForToday();
        $this->service->attachLocationPhoto($request, $this->andi, \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600));
        $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13'));

        Carbon::setTestNow('2026-11-25 09:00:00');   // 12 hari kemudian
        $this->service->attachEndPhoto($request->fresh(), $this->andi, \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600));
        $this->assertNull(Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->first());
        $this->assertTrue($this->service->needsRestore($request->fresh()));

        // Karyawan sendiri dan manajer toko lain tidak boleh; manajer toko itu boleh.
        $this->assertRejected(fn () => $this->service->restoreByManager($request->fresh(), $this->andi), 'memutuskan');
        $this->assertRejected(fn () => $this->service->restoreByManager($request->fresh(), $this->otherManager), 'memutuskan');

        $this->service->restoreByManager($request->fresh(), $this->manager);
        $this->assertSame('field_duty', Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->value('entry_type'));
        $this->assertFalse($this->service->needsRestore($request->fresh()));
        $this->assertRejected(fn () => $this->service->restoreByManager($request->fresh(), $this->manager), 'Tidak bisa dipulihkan');
    }

    public function test_restoring_never_overwrites_real_attendance(): void
    {
        $request = $this->approvedForToday();
        $this->service->voidUnprovenDuty(Carbon::parse('2026-11-13'));
        Carbon::setTestNow('2026-11-14 09:00:00');
        Attendance::create(['user_id' => $this->andi->id, 'store_id' => $this->store->id, 'date' => '2026-11-13', 'entry_type' => 'manual', 'clock_in_at' => '2026-11-13 09:00:00', 'clock_out_at' => '2026-11-13 17:00:00']);

        $this->assertRejected(fn () => $this->service->restoreByManager($request->fresh(), $this->manager), 'Tidak bisa dipulihkan');
        $this->assertSame('manual', Attendance::withoutGlobalScopes()->where('user_id', $this->andi->id)->whereDate('date', '2026-11-13')->value('entry_type'));
    }

    public function test_the_panel_page_sends_the_start_photo_then_the_end_photo(): void
    {
        $this->approvedForToday();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->andi);

        Livewire::test(\App\Filament\Pages\FieldDutyPhoto::class)
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('awal.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertHasNoErrors()
            ->set('photo', \Illuminate\Http\UploadedFile::fake()->image('akhir.jpg', 600, 600))
            ->call('submitPhoto')
            ->assertHasNoErrors();

        $duty = FieldDutyRequest::withoutGlobalScopes()->where('user_id', $this->andi->id)->first();
        $this->assertNotNull($duty->location_photo);
        $this->assertNotNull($duty->end_photo);
    }

    public function test_the_api_list_flags_the_requests_that_still_need_the_photo(): void
    {
        $this->approvedForToday();

        $this->actingAs($this->andi, 'api')->getJson('/api/staff/field-duty-requests')
            ->assertSuccessful()
            ->assertJsonPath('field_duty_requests.0.needs_location_photo', true)
            ->assertJsonPath('field_duty_requests.0.location_photo_url', null);
    }

    // ------------------------------------------------------------- pengingat absen

    public function test_a_field_duty_day_is_not_chased_as_a_missing_clock_in(): void
    {
        $request = $this->submit(['date' => '2026-11-12']);
        $audience = app(AttendanceAudience::class);

        $this->assertFalse($audience->onLeaveIds($this->store, Carbon::parse('2026-11-12'))->contains($this->andi->id), 'Menunggu: masih diharapkan absen.');

        $this->service->approve($request, $this->manager);

        $this->assertTrue($audience->onLeaveIds($this->store, Carbon::parse('2026-11-12'))->contains($this->andi->id));
    }

    // ------------------------------------------------------------- API aplikasi

    public function test_staff_api_can_file_list_and_cancel_their_own_requests(): void
    {
        $this->actingAs($this->andi, 'api');

        $response = $this->postJson('/api/staff/field-duty-requests', ['date' => '2026-11-13', 'description' => 'Kanvasing area Kelapa Gading'])
            ->assertCreated()
            ->assertJsonPath('field_duty_request.status', 'pending');
        $id = $response->json('field_duty_request.id');

        $this->getJson('/api/staff/field-duty-requests')
            ->assertOk()
            ->assertJsonCount(1, 'field_duty_requests')
            ->assertJsonPath('field_duty_requests.0.can_cancel', true);

        $this->postJson("/api/staff/field-duty-requests/{$id}/cancel")->assertOk();
        $this->assertSame('cancelled', FieldDutyRequest::withoutGlobalScopes()->find($id)->status);
    }

    public function test_staff_api_rejects_a_bad_request_and_hides_other_peoples_requests(): void
    {
        $others = $this->submit(['date' => '2026-11-13'], $this->manager);

        $this->actingAs($this->andi, 'api');
        $this->postJson('/api/staff/field-duty-requests', ['date' => '2026-11-13', 'description' => ''])->assertStatus(422);
        $this->postJson('/api/staff/field-duty-requests', ['date' => '2026-11-13'])->assertStatus(422);
        $this->getJson('/api/staff/field-duty-requests')->assertJsonCount(0, 'field_duty_requests');
        $this->postJson("/api/staff/field-duty-requests/{$others->id}/cancel")->assertStatus(404);
    }

    // ------------------------------------------------------------- panel

    public function test_the_panel_lists_by_role_and_the_deciders_see_the_approve_action(): void
    {
        $mine = $this->submit();
        $this->submit(['date' => '2026-11-14'], $this->user('kasir', $this->store, 'Rekan'));
        $this->submit(['date' => '2026-11-13'], $this->user('kasir', $this->otherStore, 'Staf Toko B'));

        $this->actingAs($this->andi, 'web');
        $this->assertSame([$mine->id], FieldDutyRequestResource::getEloquentQuery()->pluck('id')->all(), 'Karyawan biasa hanya melihat miliknya.');
        Livewire::test(ListFieldDutyRequests::class)
            ->assertTableActionHidden('approve', $mine)
            ->assertTableActionVisible('cancel', $mine);

        $this->actingAs($this->manager, 'web');
        $this->assertCount(2, FieldDutyRequestResource::getEloquentQuery()->get(), 'Store manager melihat pengajuan tokonya.');

        $this->actingAs($this->admin, 'web');
        $this->assertCount(3, FieldDutyRequestResource::getEloquentQuery()->get());
        Livewire::test(ListFieldDutyRequests::class)
            ->assertTableActionVisible('approve', $mine)
            ->callTableAction('approve', $mine, ['review_notes' => 'Setuju']);

        $this->assertSame('approved', $mine->fresh()->status);
    }
}
