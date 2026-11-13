<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(UserSeeder::class);

        // Data contoh hanya untuk lingkungan pengembangan
        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoMemoSeeder::class);
        }
    }
}