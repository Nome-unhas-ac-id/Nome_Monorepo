<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AuthController extends Controller
{
    use ApiHelpers;

    /** Masa berlaku token (hari). */
    private const TOKEN_TTL_DAYS = 7;

    /**
     * Daftar akun baru. Role selalu operator; langsung mengembalikan token.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();

            $user = User::create([
                'name'     => $data['name'],
                'email'    => $data['email'],
                'password' => $data['password'], // di-hash otomatis oleh cast pada model
                'role'     => UserRole::Operator,
            ]);

            return $this->success($this->issueToken($user), 'Pendaftaran berhasil.', 201);
        } catch (UniqueConstraintViolationException) {
            // Dua pendaftaran dengan email sama pada saat bersamaan
            return $this->error('Validasi gagal.', 422, ['email' => ['Email sudah terdaftar.']]);
        } catch (Throwable $e) {
            Log::error('AuthController@register gagal', ['error' => $e->getMessage()]);

            return $this->error('Terjadi kesalahan saat mendaftar.', 500);
        }
    }

    /**
     * Login: kembalikan token dan data pengguna.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        try {
            $credentials = $request->validated();

            $user = User::where('email', $credentials['email'])->first();

            // Selalu lakukan pengecekan hash agar waktu respons tidak membocorkan
            // apakah email terdaftar atau tidak.
            $hash = $user?->password ?? '$2y$12$abcdefghijklmnopqrstuvQvFuwZ.f/z9qV8/Pqgq3P.A5xV/9QG.';
            $valid = Hash::check($credentials['password'], $hash);

            if ($user === null || ! $valid) {
                return $this->error('Email atau password salah.', 401);
            }

            return $this->success($this->issueToken($user), 'Login berhasil.');
        } catch (Throwable $e) {
            Log::error('AuthController@login gagal', ['error' => $e->getMessage()]);

            return $this->error('Terjadi kesalahan saat login.', 500);
        }
    }

    /**
     * Logout: cabut token yang sedang dipakai.
     */
    public function logout(Request $request): JsonResponse
    {
        try {
            $token = $request->user()?->currentAccessToken();

            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            return $this->success(null, 'Logout berhasil.');
        } catch (Throwable $e) {
            Log::error('AuthController@logout gagal', ['error' => $e->getMessage()]);

            return $this->error('Terjadi kesalahan saat logout.', 500);
        }
    }

    /**
     * Data pengguna yang sedang login.
     */
    public function me(Request $request): JsonResponse
    {
        try {
            return $this->success(
                $this->userData($request->user()),
                'Data pengguna berhasil diambil.'
            );
        } catch (Throwable $e) {
            Log::error('AuthController@me gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil data pengguna.', 500);
        }
    }

    /**
     * Ubah nama pengguna yang sedang login.
     */
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        try {
            $user = $request->user();
            $user->update(['name' => $request->validated()['name']]);

            return $this->success($this->userData($user->refresh()), 'Profil berhasil diperbarui.');
        } catch (Throwable $e) {
            Log::error('AuthController@updateProfile gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal memperbarui profil.', 500);
        }
    }

    /**
     * Ganti password. Token di perangkat lain dicabut; token yang dipakai tetap berlaku.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        try {
            $user = $request->user();
            $data = $request->validated();

            if (! Hash::check($data['current_password'], $user->password)) {
                return $this->error('Validasi gagal.', 422, ['current_password' => ['Password saat ini salah.']]);
            }

            $user->update(['password' => $data['password']]); // di-hash otomatis oleh cast pada model

            $current = $user->currentAccessToken();

            $others = $user->tokens();
            if ($current instanceof PersonalAccessToken) {
                $others->where('id', '!=', $current->id);
            }
            $others->delete();

            return $this->success(null, 'Password berhasil diubah. Perangkat lain perlu login ulang.');
        } catch (Throwable $e) {
            Log::error('AuthController@changePassword gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengubah password.', 500);
        }
    }

    /**
     * Buat token baru beserta data yang dikembalikan saat login/registrasi.
     *
     * @return array<string, mixed>
     */
    private function issueToken(User $user): array
    {
        $token = $user->createToken('api', ['*'], now()->addDays(self::TOKEN_TTL_DAYS));

        return [
            'token'      => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at,
            'user'       => $this->userData($user),
        ];
    }

    /**
     * Data pengguna yang aman ditampilkan.
     *
     * @return array<string, mixed>
     */
    private function userData(User $user): array
    {
        return [
            'id'    => $user->id,
            'name'  => $user->name,
            'email' => $user->email,
            'role'  => $user->role->value,
        ];
    }
}