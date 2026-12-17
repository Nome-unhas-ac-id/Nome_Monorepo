<?php

namespace Tests\Feature;

use App\Models\UserAiKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

/**
 * Pengguna menyimpan API key AI sendiri dan mengunduh model lokal dari Pengaturan.
 */
class AiKeyTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
    }

    private function fakeVerify(?bool $valid, string $message = 'ok'): void
    {
        Http::fake([
            'nome.test/api/v1/providers/verify-key' => Http::response(['valid' => $valid, 'message' => $message]),
        ]);
    }

    public function test_daftar_key_tanpa_nilai_key(): void
    {
        $user = $this->makeUser();
        $user->aiKeys()->create(['provider' => 'openai', 'api_key' => 'sk-rahasia-1234', 'hint' => '1234']);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/ai/keys')
            ->assertOk()
            ->assertJsonCount(count(UserAiKey::PROVIDERS), 'data')
            ->assertJsonPath('data.0.provider', 'gemini')
            ->assertJsonPath('data.0.has_key', false)
            ->assertJsonPath('data.1.provider', 'openai')
            ->assertJsonPath('data.1.has_key', true)
            ->assertJsonPath('data.1.hint', '1234')
            ->assertJsonPath('data.2.kinds', ['llm']);

        $this->assertStringNotContainsString('sk-rahasia', $response->getContent());
    }

    public function test_key_yang_diterima_disimpan_terenkripsi(): void
    {
        $this->fakeVerify(true, 'API key Google Gemini diterima.');
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->putJson('/api/ai/keys/gemini', ['api_key' => '  AIza-rahasia-5678  '])
            ->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.keys.0.has_key', true)
            ->assertJsonPath('data.keys.0.hint', '5678');

        Http::assertSent(fn (ClientRequest $r) => $r['provider'] === 'gemini' && $r['api_key'] === 'AIza-rahasia-5678');
        $this->assertSame(['gemini' => 'AIza-rahasia-5678'], $user->aiKeyMap());
        $this->assertStringNotContainsString('AIza-rahasia', (string) DB::table('user_ai_keys')->value('api_key'));
    }

    public function test_key_yang_ditolak_provider_tidak_disimpan(): void
    {
        $this->fakeVerify(false, 'API key ditolak OpenAI: Incorrect API key');
        Sanctum::actingAs($this->makeUser());

        $this->putJson('/api/ai/keys/openai', ['api_key' => 'sk-salah-1234'])
            ->assertStatus(422)
            ->assertJsonPath('errors.api_key.0', 'API key ditolak OpenAI: Incorrect API key');

        $this->assertDatabaseCount('user_ai_keys', 0);
    }

    public function test_key_tetap_disimpan_bila_belum_bisa_diperiksa(): void
    {
        Http::fake(['nome.test/*' => Http::response('Bad Gateway', 502)]);
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->putJson('/api/ai/keys/groq', ['api_key' => 'gsk_baru_9999'])
            ->assertOk()
            ->assertJsonPath('data.verified', null);

        $this->assertSame(['groq' => 'gsk_baru_9999'], $user->aiKeyMap());
    }

    public function test_key_diganti_dan_dihapus(): void
    {
        $this->fakeVerify(true);
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->putJson('/api/ai/keys/anthropic', ['api_key' => 'sk-ant-lama-1111'])->assertOk();
        $this->putJson('/api/ai/keys/anthropic', ['api_key' => 'sk-ant-baru-2222'])->assertOk();
        $this->assertSame(['anthropic' => 'sk-ant-baru-2222'], $user->aiKeyMap());

        $this->deleteJson('/api/ai/keys/anthropic')->assertOk()->assertJsonPath('data.keys.2.has_key', false);
        $this->assertSame([], $user->aiKeyMap());
    }

    public function test_key_milik_pengguna_lain_tidak_terlihat(): void
    {
        $other = $this->makeUser();
        $other->aiKeys()->create(['provider' => 'gemini', 'api_key' => 'AIza-orang-lain', 'hint' => 'lain']);
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/ai/keys')->assertJsonPath('data.0.has_key', false);
        $this->deleteJson('/api/ai/keys/gemini')->assertOk();
        $this->assertSame(['gemini' => 'AIza-orang-lain'], $other->aiKeyMap());
    }

    public function test_provider_atau_format_key_tidak_valid(): void
    {
        Sanctum::actingAs($this->makeUser());

        $this->putJson('/api/ai/keys/azure', ['api_key' => 'abcdefghij'])->assertNotFound();
        $this->putJson('/api/ai/keys/gemini', ['api_key' => 'ada spasi di key'])->assertStatus(422)
            ->assertJsonPath('errors.api_key.0', 'API key tidak boleh berisi spasi atau karakter khusus.');
        $this->putJson('/api/ai/keys/gemini', ['api_key' => 'pendek'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_key_butuh_login(): void
    {
        $this->getJson('/api/ai/keys')->assertUnauthorized();
        $this->putJson('/api/ai/keys/gemini', ['api_key' => 'AIza-12345678'])->assertUnauthorized();
    }

    public function test_daftar_dan_unduh_model_lokal(): void
    {
        Http::fake([
            'nome.test/api/v1/local-models' => Http::sequence()
                ->push([
                    'stt' => ['online' => true, 'models' => [
                        ['id' => 'small', 'size_mb' => 485, 'installed' => true, 'downloadable' => true, 'status' => 'installed', 'progress' => null, 'error' => null],
                    ]],
                    'llm' => ['online' => false, 'models' => []],
                ])
                ->push(['kind' => 'stt', 'model' => 'medium', 'status' => 'downloading', 'progress' => null, 'error' => null], 202)
                ->push(['detail' => 'Ollama belum berjalan di server, jadi model LLM lokal belum bisa diunduh.'], 422),
        ]);
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/ai/local-models')
            ->assertOk()
            ->assertJsonPath('data.stt.models.0.id', 'small')
            ->assertJsonPath('data.stt.models.0.installed', true)
            ->assertJsonPath('data.llm.online', false);

        $this->postJson('/api/ai/local-models', ['kind' => 'stt', 'model' => 'medium'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'downloading');

        $this->postJson('/api/ai/local-models', ['kind' => 'llm', 'model' => 'qwen3:8b'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ollama belum berjalan di server, jadi model LLM lokal belum bisa diunduh.');

        $this->postJson('/api/ai/local-models', ['kind' => 'tts', 'model' => '../x'])->assertStatus(422);
        Http::assertSentCount(3);
    }

    public function test_model_lokal_503_bila_ai_tidak_terjangkau(): void
    {
        Http::fake(['nome.test/*' => Http::response('Bad Gateway', 502)]);
        Sanctum::actingAs($this->makeUser());

        $this->getJson('/api/ai/local-models')->assertStatus(503);
        $this->postJson('/api/ai/local-models', ['kind' => 'stt', 'model' => 'medium'])->assertStatus(503);
    }
}
