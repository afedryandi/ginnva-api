<?php

namespace Tests\Feature;

use App\Models\Spk;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Jam Masuk dari aplikasi dikirim dalam UTC dan harus tersimpan sebagai jam aplikasi (Asia/Jakarta), plus perintah koreksi data lamanya. */
class SpkCheckInTimeTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        config(['app.timezone' => 'Asia/Jakarta', 'features.booking_required_for_spk_memo' => false]);
        date_default_timezone_set('Asia/Jakarta');
        Role::findOrCreate('super_admin', 'web');
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    public function test_a_utc_time_from_the_app_is_stored_as_local_time(): void
    {
        $user = User::create(['name' => 'Admin', 'email' => 'a@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $user->assignRole('super_admin');

        $this->actingAs($user, 'api')->postJson('/api/staff/spks', [
            'customer_name' => 'Budi', 'store_id' => $this->store->id, 'checked_in_at' => '2026-12-23T03:00:00.000Z',
        ])->assertStatus(201);
        $spk = Spk::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('2026-12-23 10:00:00', $spk->getRawOriginal('checked_in_at'));

        // Aplikasi mengirim balik nilai yang dibacanya saat menyimpan ulang: jamnya tidak boleh bergeser.
        $this->actingAs($user, 'api')->putJson("/api/staff/spks/{$spk->id}", [
            'customer_name' => 'Budi', 'checked_in_at' => $spk->checked_in_at->toJSON(),
        ])->assertOk();
        $this->assertSame('2026-12-23 10:00:00', $spk->fresh()->getRawOriginal('checked_in_at'));
    }

    public function test_the_correction_command_only_moves_times_shifted_by_seven_hours(): void
    {
        $make = fn (string $number, string $checkedIn) => Spk::withoutGlobalScopes()->forceCreate([
            'spk_number' => $number, 'store_id' => $this->store->id, 'customer_name' => 'Budi', 'checked_in_at' => $checkedIn, 'created_at' => '2026-12-23 10:00:30',
        ]);
        $wrong = $make('SPK-A', '2026-12-23 03:00:00');
        $twice = $make('SPK-B', '2026-12-22 20:00:00');
        $right = $make('SPK-C', '2026-12-23 10:00:00');
        $manual = $make('SPK-D', '2026-12-23 08:00:00');
        $value = fn (Spk $spk) => $spk->fresh()->getRawOriginal('checked_in_at');

        $this->artisan('spk:koreksi-jam-masuk')->assertSuccessful();
        $this->assertSame('2026-12-23 03:00:00', $value($wrong), 'Tanpa --apply tidak ada yang berubah.');

        $this->artisan('spk:koreksi-jam-masuk', ['--apply' => true])->assertSuccessful();
        $this->artisan('spk:koreksi-jam-masuk', ['--apply' => true])->assertSuccessful();

        $this->assertSame('2026-12-23 10:00:00', $value($wrong));
        $this->assertSame('2026-12-23 10:00:00', $value($twice));
        $this->assertSame('2026-12-23 10:00:00', $value($right));
        $this->assertSame('2026-12-23 08:00:00', $value($manual));
    }
}
