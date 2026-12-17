<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    private function siti(string $password = 'rahasia123'): User
    {
        return User::factory()->create([
            'name'     => 'Siti',
            'email'    => 'siti@test.com',
            'password' => $password,
            'role'     => 'operator',
        ]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function passwordPayload(array $override = []): array
    {
        return array_merge([
            'current_password'      => 'rahasia123',
            'password'              => 'passbaru456',
            'password_confirmation' => 'passbaru456',
        ], $override);
    }

    // ---------- ubah nama ----------

    public function test_ubah_nama_berhasil_dan_dirapikan(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/profile', ['name' => '  Siti Rahma  '])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Siti Rahma')
            ->assertJsonPath('data.email', 'siti@test.com');

        $this->assertSame('Siti Rahma', $user->fresh()->name);
    }

    public function test_email_dan_role_tidak_dapat_diubah_lewat_profil(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/profile', ['name' => 'Baru', 'email' => 'lain@test.com', 'role' => 'admin'])
            ->assertOk()
            ->assertJsonPath('data.role', 'operator');

        $fresh = $user->fresh();
        $this->assertSame('siti@test.com', $fresh->email);
        $this->assertSame('operator', $fresh->role->value);
    }

    public function test_validasi_nama(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/profile', [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['name']);

        $this->putJson('/api/auth/profile', ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertSame('Siti', $user->fresh()->name);
    }

    public function test_endpoint_akun_butuh_login(): void
    {
        $this->putJson('/api/auth/profile', ['name' => 'X'])->assertUnauthorized();
        $this->putJson('/api/auth/password', $this->passwordPayload())->assertUnauthorized();
    }

    // ---------- ganti password ----------

    public function test_ganti_password_berhasil(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/password', $this->passwordPayload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('passbaru456', $fresh->password));
        $this->assertFalse(Hash::check('rahasia123', $fresh->password));
        $this->assertNotSame('passbaru456', $fresh->password);
    }

    public function test_login_memakai_password_baru_dan_password_lama_ditolak(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);
        $this->putJson('/api/auth/password', $this->passwordPayload())->assertOk();

        $this->postJson('/api/auth/login', ['email' => 'siti@test.com', 'password' => 'passbaru456'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'siti@test.com', 'password' => 'rahasia123'])->assertUnauthorized();
    }

    public function test_password_saat_ini_yang_salah_ditolak(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/password', $this->passwordPayload(['current_password' => 'salah123']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'Password saat ini salah.');

        $this->assertTrue(Hash::check('rahasia123', $user->fresh()->password));
    }

    public function test_validasi_kekuatan_password_baru(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        // Terlalu pendek
        $this->putJson('/api/auth/password', $this->passwordPayload(['password' => 'abc123', 'password_confirmation' => 'abc123']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Tanpa angka
        $this->putJson('/api/auth/password', $this->passwordPayload(['password' => 'hurufsaja', 'password_confirmation' => 'hurufsaja']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Tanpa huruf
        $this->putJson('/api/auth/password', $this->passwordPayload(['password' => '1234567890', 'password_confirmation' => '1234567890']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->assertTrue(Hash::check('rahasia123', $user->fresh()->password));
    }

    public function test_validasi_kesamaan_dan_konfirmasi_password_baru(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        // Sama dengan password lama
        $this->putJson('/api/auth/password', $this->passwordPayload(['password' => 'rahasia123', 'password_confirmation' => 'rahasia123']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Konfirmasi tidak cocok
        $this->putJson('/api/auth/password', $this->passwordPayload(['password_confirmation' => 'beda12345']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Body kosong
        $this->putJson('/api/auth/password', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password', 'password']);

        $this->assertTrue(Hash::check('rahasia123', $user->fresh()->password));
    }

    public function test_token_perangkat_lain_dicabut_sedangkan_token_yang_dipakai_tetap_berlaku(): void
    {
        $user      = $this->siti();
        $other     = $this->makeUser();
        $current   = $user->createToken('perangkat-ini')->plainTextToken;
        $elsewhere = $user->createToken('perangkat-lain')->plainTextToken;
        $other->createToken('milik-orang-lain');

        $this->withToken($current)->putJson('/api/auth/password', $this->passwordPayload())->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());

        // Guard menyimpan pengguna di memori selama satu tes, jadi harus di-reset
        $this->app['auth']->forgetGuards();
        $this->withToken($elsewhere)->getJson('/api/auth/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/auth/me')->assertOk();
    }

    public function test_percobaan_ganti_password_dibatasi(): void
    {
        $user = $this->siti();
        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/auth/password', $this->passwordPayload(['current_password' => 'salah123']))
                ->assertUnprocessable();
        }

        $this->putJson('/api/auth/password', $this->passwordPayload())
            ->assertStatus(429)
            ->assertJsonPath('success', false);

        $this->assertTrue(Hash::check('rahasia123', $user->fresh()->password));
    }
}