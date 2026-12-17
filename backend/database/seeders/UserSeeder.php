<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class UserSeeder extends Seeder
{
    /**
     * Membuat akun awal. Aman dijalankan berulang (berdasarkan email).
     * Catatan: menjalankan ulang akan mengatur ulang password akun-akun ini.
     */
    public function run(): void
    {
        $password = $this->resolvePassword();

        $accounts = [
            ['name' => 'Admin Brida',    'email' => 'admin@brida.test',    'role' => UserRole::Admin],
            ['name' => 'Operator Rapat', 'email' => 'operator@brida.test', 'role' => UserRole::Operator],
            ['name' => 'Verifikator',    'email' => 'verifier@brida.test', 'role' => UserRole::Verifier],
        ];

        // Di produksi hanya akun admin yang dibuat
        if (app()->environment('production')) {
            $accounts = array_slice($accounts, 0, 1);
        }

        foreach ($accounts as $account) {
            User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name'     => $account['name'],
                    'password' => $password, // di-hash otomatis oleh cast pada model
                    'role'     => $account['role'],
                ]
            );
        }

        $this->command?->info(count($accounts).' akun diproses.');
    }

    private function resolvePassword(): string
    {
        $configured = config('services.seed.password');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if (app()->environment(['local', 'testing'])) {
            return 'password123';
        }

        throw new RuntimeException('Isi SEED_PASSWORD di .env sebelum menjalankan seeder di lingkungan ini.');
    }
}