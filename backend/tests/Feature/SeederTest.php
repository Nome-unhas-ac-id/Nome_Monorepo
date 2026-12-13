<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Models\Memo;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Seeder memakai password bawaan (password123) saat SEED_PASSWORD kosong
        config(['services.seed.password' => null]);
    }

    public function test_seeder_membuat_akun_dan_memo_contoh_serta_aman_diulang(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('memos', 4);
        $this->assertDatabaseCount('audio_jobs', 2);
        $this->assertSame(2, Memo::where('status', MemoStatus::Completed)->count());
    }

    public function test_akun_seed_bisa_login(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->postJson('/api/auth/login', ['email' => 'operator@brida.test', 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'operator');
    }

    public function test_operator_hanya_melihat_memo_miliknya_dan_admin_melihat_semua(): void
    {
        $this->seed(DatabaseSeeder::class);

        Sanctum::actingAs(User::where('email', 'operator@brida.test')->firstOrFail());
        $this->getJson('/api/memos')->assertOk()->assertJsonPath('data.meta.total', 3);

        Sanctum::actingAs(User::where('email', 'admin@brida.test')->firstOrFail());
        $this->getJson('/api/memos')->assertOk()->assertJsonPath('data.meta.total', 4);
    }

    public function test_memo_contoh_yang_selesai_bisa_diekspor_ke_pdf(): void
    {
        $this->seed(DatabaseSeeder::class);

        $operator = User::where('email', 'operator@brida.test')->firstOrFail();
        $memo     = Memo::where('user_id', $operator->id)->where('status', MemoStatus::Completed)->firstOrFail();

        Sanctum::actingAs($operator);

        $response = $this->get("/api/memos/{$memo->id}/export/pdf");

        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }
}