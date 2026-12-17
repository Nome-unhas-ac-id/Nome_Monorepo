<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    private function createAdmin(): User
    {
        return User::factory()->create([
            'email'    => 'admin@test.com',
            'password' => 'password123',
            'role'     => 'admin',
        ]);
    }

    public function test_login_berhasil_mengembalikan_token_dan_data_user(): void
    {
        $this->createAdmin();

        $this->postJson('/api/auth/login', ['email' => 'admin@test.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.role', 'admin')
            ->assertJsonStructure([
                'success', 'message', 'errors',
                'data' => ['token', 'token_type', 'expires_at', 'user' => ['id', 'name', 'email', 'role']],
            ]);
    }

    public function test_token_hasil_login_bisa_dipakai_mengakses_me(): void
    {
        $this->createAdmin();

        $token = $this->postJson('/api/auth/login', ['email' => 'admin@test.com', 'password' => 'password123'])
            ->json('data.token');

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@test.com');
    }

    public function test_password_salah_ditolak(): void
    {
        $this->createAdmin();

        $this->postJson('/api/auth/login', ['email' => 'admin@test.com', 'password' => 'salah'])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Email atau password salah.');
    }

    public function test_email_tidak_terdaftar_mendapat_pesan_yang_sama(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'tidak@ada.com', 'password' => 'apa-saja'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Email atau password salah.');
    }

    public function test_login_tanpa_data_gagal_validasi(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_percobaan_login_dibatasi(): void
    {
        $this->createAdmin();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'admin@test.com', 'password' => 'salah'])
                ->assertUnauthorized();
        }

        $this->postJson('/api/auth/login', ['email' => 'admin@test.com', 'password' => 'salah'])
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_logout_mencabut_token(): void
    {
        $token = $this->makeUser()->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Guard menyimpan user di memori selama satu tes, jadi harus di-reset
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        $token = $this->makeUser()->createToken('t', ['*'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_tanpa_login_dan_tanpa_header_accept_tetap_json_401(): void
    {
        // Sengaja memakai get() biasa, bukan getJson()
        $this->get('/api/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Anda belum login atau sesi telah berakhir.');
    }
}