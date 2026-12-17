<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tes tidak boleh bergantung pada isi .env
        config([
            'services.registration.enabled' => true,
            'services.registration.code'    => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return array_merge([
            'name'                  => 'Pengguna Baru',
            'email'                 => 'baru@test.com',
            'password'              => 'rahasia123',
            'password_confirmation' => 'rahasia123',
        ], $override);
    }

    public function test_pendaftaran_berhasil_membuat_akun_operator_dan_mengembalikan_token(): void
    {
        $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Pendaftaran berhasil.')
            ->assertJsonPath('data.user.email', 'baru@test.com')
            ->assertJsonPath('data.user.role', 'operator')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['token', 'expires_at', 'user' => ['id', 'name', 'email', 'role']]]);

        $user = User::where('email', 'baru@test.com')->firstOrFail();
        $this->assertSame('operator', $user->role->value);
        $this->assertTrue(Hash::check('rahasia123', $user->password));
        $this->assertNotSame('rahasia123', $user->password);
    }

    public function test_token_hasil_pendaftaran_langsung_bisa_dipakai(): void
    {
        $token = $this->postJson('/api/auth/register', $this->payload())->json('data.token');

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'baru@test.com');

        $this->withToken($token)->postJson('/api/memos', ['title' => 'Rapat Pertama', 'meeting_date' => '2026-11-10'])
            ->assertCreated();
    }

    public function test_akun_baru_bisa_login_dengan_password_yang_didaftarkan(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->postJson('/api/auth/login', ['email' => 'baru@test.com', 'password' => 'rahasia123'])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'operator');
    }

    public function test_role_tidak_bisa_dipalsukan_lewat_request(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['role' => 'admin']))
            ->assertCreated()
            ->assertJsonPath('data.user.role', 'operator');

        $this->assertDatabaseHas('users', ['email' => 'baru@test.com', 'role' => 'operator']);
    }

    public function test_email_yang_sudah_terdaftar_ditolak_termasuk_beda_huruf_besar(): void
    {
        User::factory()->create(['email' => 'baru@test.com']);

        $this->postJson('/api/auth/register', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/auth/register', $this->payload(['email' => 'BARU@Test.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_email_disimpan_dalam_huruf_kecil(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => '  Baru@Test.COM ']))
            ->assertCreated()
            ->assertJsonPath('data.user.email', 'baru@test.com');
    }

    public function test_validasi_input(): void
    {
        $this->postJson('/api/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['name', 'email', 'password']);

        // Terlalu pendek
        $this->postJson('/api/auth/register', $this->payload(['password' => 'abc123', 'password_confirmation' => 'abc123']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Tanpa angka
        $this->postJson('/api/auth/register', $this->payload(['password' => 'hurufsaja', 'password_confirmation' => 'hurufsaja']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Tanpa huruf
        $this->postJson('/api/auth/register', $this->payload(['password' => '1234567890', 'password_confirmation' => '1234567890']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Konfirmasi tidak cocok
        $this->postJson('/api/auth/register', $this->payload(['password_confirmation' => 'beda12345']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Email tidak valid
        $this->postJson('/api/auth/register', $this->payload(['email' => 'bukan-email']))
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_kode_pendaftaran_wajib_bila_dikonfigurasi(): void
    {
        config(['services.registration.code' => 'RAHASIA-123']);

        // Tanpa kode
        $this->postJson('/api/auth/register', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_code']);

        // Kode salah
        $this->postJson('/api/auth/register', $this->payload(['registration_code' => 'salah']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_code']);

        $this->assertDatabaseCount('users', 0);

        // Kode benar
        $this->postJson('/api/auth/register', $this->payload(['registration_code' => 'RAHASIA-123']))
            ->assertCreated();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_tanpa_kode_terkonfigurasi_kode_yang_dikirim_diabaikan(): void
    {
        config(['services.registration.code' => null]);

        $this->postJson('/api/auth/register', $this->payload(['registration_code' => 'apa-saja']))
            ->assertCreated();
    }

    public function test_pendaftaran_ditutup_lewat_konfigurasi(): void
    {
        config(['services.registration.enabled' => false]);

        $this->postJson('/api/auth/register', $this->payload())
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Pendaftaran akun sedang ditutup.');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_pendaftaran_dibatasi_per_ip(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/auth/register', $this->payload(['email' => "user{$i}@test.com"]))
                ->assertCreated();
        }

        $this->postJson('/api/auth/register', $this->payload(['email' => 'user11@test.com']))
            ->assertStatus(429)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('users', 10);
    }
}