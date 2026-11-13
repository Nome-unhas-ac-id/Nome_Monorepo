<?php

namespace Tests\Feature;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class SyncStuckJobsTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $jobAttributes
     */
    private function stuckJob(array $jobAttributes = []): AudioJob
    {
        $memo = $this->makeMemo($this->makeUser(), ['status' => MemoStatus::Processing]);

        return $this->makeAudioJob($memo, array_merge(['job_id' => 'sync-001'], $jobAttributes));
    }

    private function fakeNome(array $body, int $status = 200): void
    {
        Http::fake(['nome.test/*' => Http::response($body, $status)]);
    }

    public function test_webhook_yang_hilang_diselesaikan_lewat_pengecekan(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome([
            'job_id'             => 'sync-001',
            'status'             => 'completed',
            'transcript'         => 'halo',
            'structured_minutes' => "## Ringkasan\n- Poin",
        ]);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Selesai: 1')
            ->assertSuccessful();

        $memo = $job->memo->fresh();
        $this->assertSame(MemoStatus::Completed, $memo->status);
        $this->assertStringContainsString('<h2>Ringkasan</h2>', $memo->summary_text);
        $this->assertSame(AudioJobStatus::Completed, $job->fresh()->status);
        Queue::assertPushed(CleanupAudioJob::class);
    }

    public function test_nome_melaporkan_gagal(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome(['job_id' => 'sync-001', 'status' => 'failed', 'transcript' => null, 'structured_minutes' => null]);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Gagal: 1')
            ->assertSuccessful();

        $memo = $job->memo->fresh();
        $this->assertSame(MemoStatus::Failed, $memo->status);
        $this->assertSame('Pemrosesan AI gagal. Silakan unggah ulang audio.', $memo->error_message);
    }

    public function test_job_yang_masih_diproses_nome_dibiarkan(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome(['job_id' => 'sync-001', 'status' => 'processing']);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Masih menunggu: 1')
            ->assertSuccessful();

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
    }

    public function test_job_melewati_batas_waktu_ditandai_gagal(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome(['job_id' => 'sync-001', 'status' => 'processing']);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0, '--timeout-hours' => 0])
            ->expectsOutputToContain('Gagal: 1')
            ->assertSuccessful();

        $this->assertSame(
            'Pemrosesan AI melewati batas waktu. Silakan unggah ulang audio.',
            $job->memo->fresh()->error_message
        );
    }

    public function test_job_tanpa_job_id_yang_sudah_lama_ditandai_gagal_tanpa_memanggil_nome(): void
    {
        Http::fake();
        $job = $this->stuckJob(['job_id' => null]);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0, '--orphan-minutes' => 0])
            ->expectsOutputToContain('Gagal: 1')
            ->assertSuccessful();

        $this->assertSame(MemoStatus::Failed, $job->memo->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_job_tanpa_job_id_yang_masih_baru_ditunggu(): void
    {
        Http::fake();
        $job = $this->stuckJob(['job_id' => null]);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Masih menunggu: 1')
            ->assertSuccessful();

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
    }

    public function test_job_tidak_ada_di_nome_ditandai_gagal(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome(['detail' => 'Job not found'], 404);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Gagal: 1')
            ->assertSuccessful();

        $this->assertSame(
            'Job tidak ditemukan di layanan AI. Silakan unggah ulang audio.',
            $job->memo->fresh()->error_message
        );
    }

    public function test_nome_error_membuat_job_dilewati_bukan_digagalkan(): void
    {
        $job = $this->stuckJob();
        $this->fakeNome(['detail' => 'boom'], 500);

        $this->artisan('nome:sync-stuck-jobs', ['--min-age' => 0])
            ->expectsOutputToContain('Dilewati: 1')
            ->assertSuccessful();

        $this->assertSame(MemoStatus::Processing, $job->memo->fresh()->status);
        $this->assertSame(AudioJobStatus::Processing, $job->fresh()->status);
    }

    public function test_job_baru_dan_job_yang_sudah_final_tidak_dicek(): void
    {
        Http::fake();
        $this->stuckJob();                                              // masih baru (< 10 menit)
        $this->stuckJob(['job_id' => 'done', 'status' => AudioJobStatus::Completed]);

        $this->artisan('nome:sync-stuck-jobs')
            ->expectsOutputToContain('Dicek: 0')
            ->assertSuccessful();

        Http::assertNothingSent();
    }
}