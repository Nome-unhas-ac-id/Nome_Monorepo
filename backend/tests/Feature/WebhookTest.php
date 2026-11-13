<?php

namespace Tests\Feature;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
        Queue::fake();
    }

    private function makeProcessingJob(string $jobId = 'job-123'): AudioJob
    {
        $memo = $this->makeMemo($this->makeUser(), ['status' => MemoStatus::Processing]);

        return $this->makeAudioJob($memo, ['job_id' => $jobId]);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return array_merge([
            'job_id'             => 'job-123',
            'status'             => 'completed',
            'transcript'         => 'halo semua',
            'structured_minutes' => "## Ringkasan\n- Poin pertama\n- Poin kedua",
        ], $override);
    }

    private function sendCallback(array $payload, string $query = '?token=test-token')
    {
        return $this->postJson('/api/webhooks/nome-callback'.$query, $payload);
    }

    /**
     * Kirim webhook bertanda tangan HMAC dengan raw body yang persis sama.
     */
    private function signedCall(array $payload, ?string $signature = null, string $query = '')
    {
        $body       = json_encode($payload);
        $signature ??= hash_hmac('sha256', $body, 'test-secret');

        return $this->call('POST', '/api/webhooks/nome-callback'.$query, [], [], [], [
            'CONTENT_TYPE'             => 'application/json',
            'HTTP_ACCEPT'              => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        ], $body);
    }

    public function test_tanpa_token_atau_token_salah_ditolak_dan_dicatat(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(), '')->assertStatus(401)->assertJsonPath('success', false);
        $this->sendCallback($this->payload(), '?token=salah')->assertStatus(401);

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
        $this->assertDatabaseHas('webhook_logs', ['status' => 'invalid_signature']);
        Queue::assertNothingPushed();
    }

    public function test_webhook_completed_mengisi_ringkasan_dan_menjadwalkan_pembersihan_audio(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'completed');

        $memo = $job->memo->fresh();
        $this->assertSame(MemoStatus::Completed, $memo->status);
        $this->assertStringContainsString('<h2>Ringkasan</h2>', $memo->summary_text);
        $this->assertStringContainsString('<li>Poin pertama</li>', $memo->summary_text);
        $this->assertSame('halo semua', $memo->ai_raw_json['transcript']);
        $this->assertNull($memo->error_message);
        $this->assertSame(AudioJobStatus::Completed, $job->fresh()->status);

        Queue::assertPushed(CleanupAudioJob::class, fn ($j) => $j->audioJobId === $job->id);
        $this->assertDatabaseHas('webhook_logs', ['status' => 'processed']);
    }

    public function test_html_berbahaya_pada_ringkasan_dibuang(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['structured_minutes' => "<script>alert(1)</script>\n\nTeks aman"]))->assertOk();

        $summary = $job->memo->fresh()->summary_text;
        $this->assertStringNotContainsString('<script', $summary);
        $this->assertStringContainsString('Teks aman', $summary);
    }

    public function test_webhook_failed_menandai_memo_gagal_dengan_pesan_umum(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['status' => 'failed', 'structured_minutes' => null]))
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $memo = $job->memo->fresh();
        $this->assertSame(MemoStatus::Failed, $memo->status);
        $this->assertSame('Pemrosesan AI gagal. Silakan unggah ulang audio.', $memo->error_message);
        $this->assertSame(AudioJobStatus::Failed, $job->fresh()->status);
        Queue::assertPushed(CleanupAudioJob::class);
    }

    public function test_pesan_error_dari_nome_dipakai_bila_ada(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['status' => 'failed', 'structured_minutes' => null, 'error' => 'Kuota habis']))->assertOk();

        $this->assertSame('Kuota habis', $job->memo->fresh()->error_message);
    }

    public function test_completed_tanpa_ringkasan_dianggap_gagal(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['structured_minutes' => '   ']))->assertOk();

        $memo = $job->memo->fresh();
        $this->assertSame(MemoStatus::Failed, $memo->status);
        $this->assertSame('Layanan AI tidak menghasilkan notulen.', $memo->error_message);
    }

    public function test_status_belum_selesai_hanya_diakui(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['status' => 'processing']))
            ->assertOk()
            ->assertJsonPath('message', 'Webhook diterima.');

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_webhook_ganda_tidak_menimpa_hasil_pertama(): void
    {
        $job = $this->makeProcessingJob();

        $this->sendCallback($this->payload(['structured_minutes' => '## Pertama']))->assertOk();

        $this->sendCallback($this->payload(['structured_minutes' => '## Kedua']))
            ->assertOk()
            ->assertJsonPath('message', 'Webhook sudah pernah diproses.');

        $summary = $job->memo->fresh()->summary_text;
        $this->assertStringContainsString('Pertama', $summary);
        $this->assertStringNotContainsString('Kedua', $summary);
        Queue::assertPushed(CleanupAudioJob::class, 1);
    }

    public function test_payload_tidak_valid_ditolak(): void
    {
        $this->sendCallback(['status' => 'completed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['job_id']);

        $this->sendCallback(['job_id' => 'x', 'status' => 'bukan-status'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);
    }

    public function test_job_tidak_dikenal_mendapat_404(): void
    {
        // Butuh sekitar 1 detik karena ada percobaan ulang pencarian job_id
        $this->sendCallback($this->payload(['job_id' => 'tidak-ada']))
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_signature_hmac_yang_benar_diterima(): void
    {
        $job = $this->makeProcessingJob();

        $this->signedCall($this->payload())->assertOk();

        $this->assertSame(MemoStatus::Completed, $job->memo->fresh()->status);
    }

    public function test_signature_dengan_awalan_sha256_diterima(): void
    {
        $job     = $this->makeProcessingJob();
        $payload = $this->payload();

        $this->signedCall($payload, 'sha256='.hash_hmac('sha256', json_encode($payload), 'test-secret'))->assertOk();

        $this->assertSame(MemoStatus::Completed, $job->memo->fresh()->status);
    }

    public function test_signature_salah_ditolak_walau_token_url_benar(): void
    {
        $job = $this->makeProcessingJob();

        $this->signedCall($this->payload(), 'signature-palsu', '?token=test-token')->assertStatus(401);

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
    }

    public function test_isi_diubah_setelah_ditandatangani_ditolak(): void
    {
        $job      = $this->makeProcessingJob();
        $asli     = $this->payload();
        $signature = hash_hmac('sha256', json_encode($asli), 'test-secret');

        $this->signedCall($this->payload(['structured_minutes' => '## Palsu']), $signature)->assertStatus(401);

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
    }
}