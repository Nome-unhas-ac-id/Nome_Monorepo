<?php

namespace Tests\Feature;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class AudioUploadTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
        Storage::fake('local');
        Queue::fake();
    }

    private function fakeNomeAccepts(): void
    {
        Http::fake([
            'nome.test/*' => fn () => Http::response([
                'job_id'  => 'job-' . uniqid(), 
                'status'  => 'pending', 
                'message' => 'ok'
            ], 202),
        ]);
    }

    private function upload(string $memoId, ?UploadedFile $file = null)
    {
        return $this->postJson("/api/memos/{$memoId}/upload-audio", [
            'audio' => $file ?? UploadedFile::fake()->create('rapat.mp3', 1024, 'audio/mpeg'),
        ]);
    }

    public function test_upload_berhasil_mengirim_ke_nome_dan_mengubah_status(): void
    {
        $this->fakeNomeAccepts();
        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        // Simpan respons ke variabel agar kita bisa membaca ID acaknya
        $response = $this->upload($memo->id);
            
        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'processing');

        // Pastikan job_id tidak kosong, lalu simpan nilainya
        $jobId = $response->json('data.job_id');
        $this->assertNotEmpty($jobId);

        $this->assertSame(MemoStatus::Processing, $memo->fresh()->status);

        $audioJob = AudioJob::firstOrFail();
        // Cek apakah ID acak dari balasan sama dengan yang tersimpan di DB
        $this->assertSame($jobId, $audioJob->job_id); 
        $this->assertSame(AudioJobStatus::Processing, $audioJob->status);
        $this->assertNotNull($audioJob->file_size);
        Storage::disk('local')->assertExists($audioJob->audio_path);

        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/v1/transcriptions')
            && $r->hasFile('audio')
            && $r->hasHeader('ngrok-skip-browser-warning', '69420'));
    }

    public function test_upload_ulang_diizinkan_untuk_memo_selesai_atau_gagal(): void
    {
        $this->fakeNomeAccepts();
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        foreach ([MemoStatus::Completed, MemoStatus::Failed] as $status) {
            $memo = $this->makeMemo($user, ['status' => $status, 'error_message' => 'lama']);

            $this->upload($memo->id)->assertStatus(202);

            $fresh = $memo->fresh();
            $this->assertSame(MemoStatus::Processing, $fresh->status);
            $this->assertNull($fresh->error_message);
        }
    }

    public function test_memo_yang_sedang_diproses_menolak_upload_baru(): void
    {
        Http::fake();
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Processing]);
        Sanctum::actingAs($user);

        $this->upload($memo->id)->assertStatus(409)->assertJsonPath('success', false);

        Http::assertNothingSent();
        $this->assertDatabaseCount('audio_jobs', 0);
    }

    public function test_memo_orang_lain_tidak_ditemukan(): void
    {
        Http::fake();
        $memo = $this->makeMemo($this->makeUser());
        Sanctum::actingAs($this->makeUser());

        $this->upload($memo->id)->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_upload_butuh_login(): void
    {
        $memo = $this->makeMemo($this->makeUser());

        $this->upload($memo->id)->assertUnauthorized();
    }

    public function test_validasi_berkas_audio(): void
    {
        Http::fake();
        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        // Tanpa berkas
        $this->postJson("/api/memos/{$memo->id}/upload-audio", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['audio']);

        // Format tidak didukung
        $this->upload($memo->id, UploadedFile::fake()->create('virus.exe', 10))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['audio']);

        $this->upload($memo->id, UploadedFile::fake()->create('dokumen.pdf', 10))
            ->assertUnprocessable();

        // Lebih dari 100 MB (size() hanya mengubah ukuran yang dilaporkan, tidak membuat berkas besar)
        $this->upload($memo->id, UploadedFile::fake()->create('besar.mp3', 1, 'audio/mpeg')->size(102401))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['audio']);

        Http::assertNothingSent();
        $this->assertDatabaseCount('audio_jobs', 0);
    }

    public function test_nome_tidak_terjangkau_menandai_memo_gagal(): void
    {
        Http::fake(function () {
            throw new ConnectionException('refused');
        });

        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->upload($memo->id)
            ->assertStatus(502)
            ->assertJsonPath('message', 'Tidak dapat terhubung ke layanan AI.');

        $fresh = $memo->fresh();
        $this->assertSame(MemoStatus::Failed, $fresh->status);
        $this->assertSame('Tidak dapat terhubung ke layanan AI.', $fresh->error_message);
        $this->assertSame(AudioJobStatus::Failed, AudioJob::firstOrFail()->status);

        Queue::assertPushed(CleanupAudioJob::class);
    }

    public function test_nome_menolak_permintaan(): void
    {
        Http::fake(['nome.test/*' => Http::response(['detail' => 'error'], 500)]);

        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->upload($memo->id)
            ->assertStatus(502)
            ->assertJsonPath('message', 'Layanan AI menolak permintaan (HTTP 500).');

        $this->assertSame(MemoStatus::Failed, $memo->fresh()->status);
        Queue::assertPushed(CleanupAudioJob::class);
    }

    public function test_respons_nome_tanpa_job_id_dianggap_gagal(): void
    {
        Http::fake(['nome.test/*' => Http::response(['status' => 'pending'], 202)]);

        $user = $this->makeUser();
        $memo = $this->makeMemo($user);
        Sanctum::actingAs($user);

        $this->upload($memo->id)
            ->assertStatus(502)
            ->assertJsonPath('message', 'Respons layanan AI tidak valid (job_id tidak ada).');

        $this->assertSame(MemoStatus::Failed, $memo->fresh()->status);
    }

    public function test_status_pemrosesan(): void
    {
        $user = $this->makeUser();
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Processing]);
        $this->makeAudioJob($memo, ['job_id' => 'job-xyz', 'file_size' => 2048]);
        Sanctum::actingAs($user);

        $this->getJson("/api/memos/{$memo->id}/status")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.has_summary', false)
            ->assertJsonPath('data.audio_job.job_id', 'job-xyz')
            ->assertJsonPath('data.audio_job.file_size', 2048);
    }

    public function test_status_memo_orang_lain_tidak_ditemukan(): void
    {
        $memo = $this->makeMemo($this->makeUser());
        Sanctum::actingAs($this->makeUser());

        $this->getJson("/api/memos/{$memo->id}/status")->assertNotFound();
    }
}