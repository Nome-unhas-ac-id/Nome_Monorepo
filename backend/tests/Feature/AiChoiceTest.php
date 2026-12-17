<?php

namespace Tests\Feature;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Models\AudioJob;
use App\Services\NomeResultProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

/**
 * Pengguna memilih provider/model STT dan LLM per unggahan; kosong = default layanan AI.
 */
class AiChoiceTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
        Storage::fake('local');
        Queue::fake();
        Cache::flush();
    }

    /**
     * AI menerima job dan membalas provider/model final (default bila tidak dipilih).
     *
     * @param  array<string, string>  $resolved
     */
    private function fakeNomeAccepts(array $resolved = []): void
    {
        Http::fake([
            'nome.test/api/v1/transcriptions' => Http::response([
                'job_id' => 'job-1',
                'status' => 'pending',
                'message' => 'ok',
                ...$resolved,
            ], 202),
        ]);
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function upload(string $memoId, array $fields = [])
    {
        return $this->postJson("/api/memos/{$memoId}/upload-audio", [
            'audio' => UploadedFile::fake()->create('rapat.mp3', 512, 'audio/mpeg'),
            ...$fields,
        ]);
    }

    private function loggedInMemo()
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        return $this->makeMemo($user);
    }

    public function test_pilihan_pengguna_diteruskan_ke_ai_dan_disimpan(): void
    {
        $this->fakeNomeAccepts([
            'stt_provider' => 'local', 'stt_model' => 'medium',
            'llm_provider' => 'ollama', 'llm_model' => 'qwen3:4b',
        ]);
        $memo = $this->loggedInMemo();

        $this->upload($memo->id, ['stt_provider' => 'local', 'stt_model' => 'medium', 'llm_provider' => 'ollama'])
            ->assertStatus(202)
            ->assertJsonPath('data.ai.stt', ['provider' => 'local', 'model' => 'medium'])
            ->assertJsonPath('data.ai.llm', ['provider' => 'ollama', 'model' => 'qwen3:4b']);

        Http::assertSent(function (ClientRequest $r): bool {
            $fields = collect($r->data())->pluck('contents', 'name');

            return $fields['stt_provider'] === 'local'
                && $fields['stt_model'] === 'medium'
                && $fields['llm_provider'] === 'ollama'
                && ! $fields->has('llm_model');
        });

        $job = AudioJob::firstOrFail();
        $this->assertSame(['local', 'medium', 'ollama', 'qwen3:4b'], [$job->stt_provider, $job->stt_model, $job->llm_provider, $job->llm_model]);
    }

    public function test_tanpa_pilihan_tidak_mengirim_field_dan_mencatat_default_dari_ai(): void
    {
        $this->fakeNomeAccepts([
            'stt_provider' => 'groq', 'stt_model' => 'whisper-large-v3-turbo',
            'llm_provider' => 'gemini', 'llm_model' => 'gemini-3.8-flash',
        ]);
        $memo = $this->loggedInMemo();

        $this->upload($memo->id, ['stt_provider' => '', 'llm_model' => ''])->assertStatus(202);

        Http::assertSent(fn (ClientRequest $r): bool => collect($r->data())
            ->pluck('name')
            ->intersect(AudioJob::AI_CHOICE_FIELDS)
            ->isEmpty());

        $job = AudioJob::firstOrFail();
        $this->assertSame('gemini', $job->llm_provider);
        $this->assertSame('whisper-large-v3-turbo', $job->stt_model);
    }

    public function test_ai_lama_tanpa_field_pilihan_tetap_jalan(): void
    {
        $this->fakeNomeAccepts();
        $memo = $this->loggedInMemo();

        $this->upload($memo->id, ['llm_provider' => 'ollama'])
            ->assertStatus(202)
            ->assertJsonPath('data.ai.llm', ['provider' => 'ollama', 'model' => null])
            ->assertJsonPath('data.ai.stt', null);
    }

    public function test_format_pilihan_tidak_valid_ditolak_tanpa_memanggil_ai(): void
    {
        Http::fake();
        $memo = $this->loggedInMemo();

        $this->upload($memo->id, ['stt_provider' => 'groq whisper', 'llm_model' => '../rahasia'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stt_provider', 'llm_model']);

        Http::assertNothingSent();
        $this->assertDatabaseCount('audio_jobs', 0);
    }

    public function test_pilihan_yang_ditolak_ai_mengembalikan_memo_seperti_semula(): void
    {
        Http::fake([
            'nome.test/*' => Http::response(['detail' => "Provider LLM 'anthropic' belum dikonfigurasi di server (API key kosong)."], 422),
        ]);
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $memo = $this->makeMemo($user, ['status' => MemoStatus::Completed, 'error_message' => null]);

        $this->upload($memo->id, ['llm_provider' => 'anthropic'])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', "Pilihan AI tidak dapat dipakai: Provider LLM 'anthropic' belum dikonfigurasi di server (API key kosong).");

        $fresh = $memo->fresh();
        $this->assertSame(MemoStatus::Completed, $fresh->status);
        $this->assertNull($fresh->error_message);
        $this->assertDatabaseCount('audio_jobs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('audio'));
    }

    public function test_status_menampilkan_pilihan_ai(): void
    {
        $memo = $this->loggedInMemo();
        $memo->update(['status' => MemoStatus::Processing]);
        $this->makeAudioJob($memo, ['job_id' => 'job-9', 'stt_provider' => 'openai', 'stt_model' => 'gpt-transcribe']);

        $this->getJson("/api/memos/{$memo->id}/status")
            ->assertOk()
            ->assertJsonPath('data.audio_job.ai.stt', ['provider' => 'openai', 'model' => 'gpt-transcribe'])
            ->assertJsonPath('data.audio_job.ai.llm', null);
    }

    public function test_hasil_ai_mencatat_provider_cadangan_yang_dipakai(): void
    {
        $memo = $this->makeMemo($this->makeUser(), ['status' => MemoStatus::Processing]);
        $job = $this->makeAudioJob($memo, ['job_id' => 'job-5', 'llm_provider' => 'gemini', 'llm_model' => 'gemini-3.8-flash']);

        app(NomeResultProcessor::class)->handleResult($job, 'completed', [
            'job_id' => 'job-5', 'status' => 'completed', 'transcript' => 'halo',
            'structured_minutes' => '## Ringkasan', 'llm_provider' => 'ollama', 'llm_model' => 'qwen3:4b',
        ]);

        $fresh = $job->fresh();
        $this->assertSame(AudioJobStatus::Completed, $fresh->status);
        $this->assertSame(['ollama', 'qwen3:4b'], [$fresh->llm_provider, $fresh->llm_model]);
    }

    public function test_daftar_provider_disaring_dan_memakai_key_pengguna(): void
    {
        Http::fake([
            'nome.test/api/v1/providers/catalog' => Http::response([
                'keys' => [['id' => 'groq', 'label' => 'Groq', 'source' => 'user', 'valid' => true, 'error' => null, 'stt_models' => 2]],
                'stt' => [
                    'default' => ['provider' => 'groq', 'model' => 'whisper-large-v3-turbo'],
                    'fallback' => ['provider' => 'local', 'model' => 'small'],
                    'providers' => [[
                        'id' => 'groq', 'label' => 'Groq Whisper', 'local' => false, 'configured' => true, 'available' => true,
                        'default_model' => 'whisper-large-v3-turbo', 'models' => ['whisper-large-v3-turbo', 'whisper-large-v3'],
                        'custom_model_allowed' => true, 'secret' => 'jangan-bocor',
                    ]],
                ],
                'llm' => [
                    'default' => ['provider' => 'gemini', 'model' => 'gemini-3.8-flash'],
                    'fallback' => null,
                    'providers' => [[
                        'id' => 'ollama', 'label' => 'Ollama (lokal)', 'local' => true, 'configured' => true, 'available' => false,
                        'default_model' => 'qwen3:4b', 'models' => ['qwen3:4b'], 'custom_model_allowed' => true,
                    ]],
                ],
            ]),
        ]);
        $user = $this->makeUser();
        $user->aiKeys()->create(['provider' => 'groq', 'api_key' => 'gsk_user_secret_1', 'hint' => 'et_1']);
        Sanctum::actingAs($user);

        $this->getJson('/api/ai/providers')
            ->assertOk()
            ->assertJsonPath('data.stt.default', ['provider' => 'groq', 'model' => 'whisper-large-v3-turbo'])
            ->assertJsonPath('data.stt.ready', true)
            ->assertJsonPath('data.stt.providers.0.models', ['whisper-large-v3-turbo', 'whisper-large-v3'])
            ->assertJsonPath('data.stt.providers.0.models_source', 'suggested')
            ->assertJsonMissingPath('data.stt.providers.0.secret')
            ->assertJsonPath('data.llm.fallback', null)
            ->assertJsonPath('data.llm.providers.0.local', true)
            ->assertJsonPath('data.llm.providers.0.available', false)
            ->assertJsonPath('data.keys.0.source', 'user')
            ->assertJsonMissingPath('data.keys.0.stt_models');

        // Key pengguna dikirim ke layanan AI, tidak di-cache agar perubahan key langsung terlihat.
        Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://nome.test/api/v1/providers/catalog'
            && json_decode($r->body(), true) === ['api_keys' => ['groq' => 'gsk_user_secret_1']]);
        $this->getJson('/api/ai/providers')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_daftar_provider_dari_ai_lama_tanpa_katalog(): void
    {
        Http::fake([
            'nome.test/api/v1/providers/catalog' => Http::response(['detail' => 'Not Found'], 404),
            'nome.test/api/v1/providers' => Http::response([
                'stt' => ['default' => ['provider' => 'groq', 'model' => 'x'], 'fallback' => null, 'providers' => []],
                'llm' => ['default' => null, 'fallback' => null, 'providers' => []],
            ]),
        ]);
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/ai/providers')
            ->assertOk()
            ->assertJsonPath('data.stt.ready', true)
            ->assertJsonPath('data.llm.ready', false)
            ->assertJsonPath('data.keys', []);
    }

    public function test_key_pengguna_diteruskan_saat_unggah(): void
    {
        $this->fakeNomeAccepts();
        $memo = $this->loggedInMemo();
        $memo->user->aiKeys()->create(['provider' => 'gemini', 'api_key' => 'AIza-user-secret', 'hint' => 'cret']);

        $this->upload($memo->id)->assertStatus(202);

        Http::assertSent(function (ClientRequest $r): bool {
            $fields = collect($r->data())->pluck('contents', 'name');

            return json_decode($fields['api_keys'], true) === ['gemini' => 'AIza-user-secret'];
        });
    }

    public function test_tanpa_key_pengguna_field_api_keys_tidak_dikirim(): void
    {
        $this->fakeNomeAccepts();
        $memo = $this->loggedInMemo();

        $this->upload($memo->id)->assertStatus(202);

        Http::assertSent(fn (ClientRequest $r) => ! collect($r->data())->pluck('contents', 'name')->has('api_keys'));
    }

    public function test_daftar_provider_503_bila_ai_tidak_terjangkau(): void
    {
        Http::fake(['nome.test/*' => Http::response('Bad Gateway', 502)]);
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/ai/providers')->assertStatus(503)->assertJsonPath('success', false);
    }

    public function test_daftar_provider_butuh_login(): void
    {
        $this->getJson('/api/ai/providers')->assertUnauthorized();
    }
}
