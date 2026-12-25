<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Installer dan leader installer hanya bisa melihat booking dan SPK (keputusan pemilik 2026-12-21); hanya store manager dan akses penuh
 * yang boleh mengubah. Ditegakkan di server supaya aplikasi lama yang belum diperbarui tetap ditolak.
 */
class InstallerReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        foreach (['store_manager', 'installer', 'installer_leader', 'direksi'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->store = Store::create(['city' => 'Jakarta', 'address' => 'Jl. Test 1', 'name' => 'Toko A', 'is_active' => true]);
    }

    private function user(string $role): User
    {
        $user = User::create(['name' => ucfirst($role) . ' ' . uniqid(), 'email' => uniqid() . '@test.local', 'password' => 'x', 'store_id' => $this->store->id]);
        $user->assignRole($role);

        return $user;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function writeRoutes(): array
    {
        return [
            'buat SPK' => ['POST', '/api/staff/spks'],
            'ubah SPK' => ['PUT', '/api/staff/spks/1'],
            'tanda kerusakan' => ['PUT', '/api/staff/spks/1/damage-marks'],
            'produk film' => ['PUT', '/api/staff/spks/1/film-products'],
            'lingkup PPF' => ['PUT', '/api/staff/spks/1/ppf-scope'],
            'tambah layanan' => ['POST', '/api/staff/spks/1/services'],
            'durasi' => ['PUT', '/api/staff/spks/1/duration'],
            'foto penerimaan' => ['POST', '/api/staff/bookings/1/intake-photos'],
            'hapus foto penerimaan' => ['DELETE', '/api/staff/bookings/1/intake-photos/1'],
            'QC' => ['POST', '/api/staff/bookings/1/qc'],
            'koreksi tahap' => ['POST', '/api/staff/bookings/1/stage-correction'],
            'jadwal ulang' => ['PUT', '/api/staff/bookings/1/reschedule'],
            'tugaskan installer' => ['PUT', '/api/staff/bookings/1/installers'],
        ];
    }

    /** @dataProvider writeRoutes */
    public function test_installer_dan_leader_ditolak_mengubah(string $method, string $uri): void
    {
        foreach (['installer', 'installer_leader'] as $role) {
            $this->actingAs($this->user($role), 'api')
                ->json($method, $uri, [])
                ->assertStatus(403)
                ->assertJsonPath('code', 'read_only_role');
        }
    }

    /** @dataProvider writeRoutes */
    public function test_store_manager_dan_akses_penuh_tidak_diblokir(string $method, string $uri): void
    {
        foreach (['store_manager', 'direksi'] as $role) {
            $response = $this->actingAs($this->user($role), 'api')->json($method, $uri, []);

            $this->assertNotSame('read_only_role', $response->json('code'), "{$role} tidak boleh ditolak {$method} {$uri}");
        }
    }

    public function test_leader_yang_diberi_akses_menu_booking_tidak_lagi_baca_saja(): void
    {
        $leader = $this->user('installer_leader');
        $this->assertTrue($leader->isBookingSpkReadOnly());

        $leader->update(['menu_access' => ['BookingResource']]);
        $leader = $leader->fresh();
        $this->assertFalse($leader->isBookingSpkReadOnly());

        $response = $this->actingAs($leader, 'api')->putJson('/api/staff/spks/1', []);
        $this->assertNotSame('read_only_role', $response->json('code'));
    }

    public function test_update_tahap_lewat_chat_ditolak_tetapi_chat_teks_tidak(): void
    {
        foreach (['installer', 'installer_leader'] as $role) {
            $user = $this->user($role);

            $this->actingAs($user, 'api')->postJson('/api/staff/bookings/1/messages', ['type' => 'stage', 'stage' => 'qc'])
                ->assertStatus(403)->assertJsonPath('code', 'read_only_role');

            $text = $this->actingAs($user, 'api')->postJson('/api/staff/bookings/1/messages', ['type' => 'text', 'body' => 'halo']);
            $this->assertNotSame('read_only_role', $text->json('code'));
        }
    }

    public function test_installer_tetap_boleh_melihat_dan_chat_tetapi_tidak_lagi_mengajukan_gagal_pasang(): void
    {
        $installer = $this->user('installer');

        $this->actingAs($installer, 'api')->getJson('/api/staff/spks')->assertOk();

        foreach ([['POST', '/api/staff/bookings/1/messages']] as [$method, $uri]) {
            $response = $this->actingAs($installer, 'api')->json($method, $uri, []);

            $this->assertNotSame('read_only_role', $response->json('code'), "{$method} {$uri} tidak boleh diblokir");
        }

        // Gagal pasang diinput admin; installer tidak lagi mengajukan sendiri.
        $this->actingAs($installer, 'api')->postJson('/api/staff/spks/1/failures', [])->assertStatus(403)->assertJsonPath('code', 'read_only_role');
    }
}
