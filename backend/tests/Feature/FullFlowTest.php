<?php

namespace Tests\Feature;

use App\Models\AudioJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class FullFlowTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    public function test_alur_lengkap_dari_login_sampai_pdf(): void
    {
        $this->configureNome();
        config(['queue.default' => 'sync']);
        Storage::fake('local');
        Http::fake([
            'nome.test/*' => Http::response(['job_id' => 'job-flow', 'status' => 'pending', 'message' => 'ok'], 202),
        ]);

        User::factory()->create(['email' => 'op@test.com', 'password' => 'rahasia123', 'role' => 'operator']);

        // 1. Login
        $token = $this->postJson('/api/auth/login', ['email' => 'op@test.com', 'password' => 'rahasia123'])
            ->assertOk()
            ->json('data.token');
        $this->withToken($token);

        // 2. Buat memo
        $memoId = $this->postJson('/api/memos', [
            'title'        => 'Rapat Alur Lengkap',
            'meeting_date' => '2026-11-10',
            'attendees'    => [['name' => 'Budi Santoso']],
        ])->assertCreated()->json('data.id');

        // 3. Upload audio
        $this->postJson("/api/memos/{$memoId}/upload-audio", [
            'audio' => UploadedFile::fake()->create('rapat.mp3', 512, 'audio/mpeg'),
        ])->assertStatus(202);

        $audioPath = AudioJob::firstOrFail()->audio_path;
        Storage::disk('local')->assertExists($audioPath);

        $this->getJson("/api/memos/{$memoId}/status")->assertJsonPath('data.status', 'processing');

        // 4. Nome mengirim hasil lewat webhook
        $this->postJson('/api/webhooks/nome-callback?token=test-token', [
            'job_id'             => 'job-flow',
            'status'             => 'completed',
            'transcript'         => 'halo semua',
            'structured_minutes' => "## Ringkasan\n- Poin pertama",
        ])->assertOk();

        // 5. Audio sudah dihapus, memo selesai
        Storage::disk('local')->assertMissing($audioPath);
        $this->assertNull(AudioJob::firstOrFail()->audio_path);

        $this->getJson("/api/memos/{$memoId}/status")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.has_summary', true);

        // 6. Preview dan export
        $this->getJson("/api/memos/{$memoId}/preview")
            ->assertOk()
            ->assertJsonPath('data.can_export', true);

        $pdf = $this->get("/api/memos/{$memoId}/export/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }
}