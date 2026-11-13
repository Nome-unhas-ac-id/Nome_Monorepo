<?php

namespace Tests\Feature;

use App\Exceptions\NomeServiceException;
use App\Services\NomeAiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesFixtures;
use Tests\TestCase;

class NomeServiceTest extends TestCase
{
    use MakesFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureNome();
    }

    private function service(): NomeAiService
    {
        return $this->app->make(NomeAiService::class);
    }

    public function test_webhook_url_memakai_base_url_dan_token(): void
    {
        $this->assertSame(
            'https://app.test/api/webhooks/nome-callback?token=test-token',
            $this->service()->buildWebhookUrl()
        );
    }

    public function test_webhook_url_tanpa_token_tidak_punya_query(): void
    {
        config(['services.nome.webhook_token' => '']);

        $this->assertSame('https://app.test/api/webhooks/nome-callback', $this->service()->buildWebhookUrl());
    }

    public function test_webhook_url_jatuh_ke_app_url_bila_base_url_kosong(): void
    {
        config([
            'services.nome.webhook_base_url' => '',
            'services.nome.webhook_token'    => '',
            'app.url'                        => 'https://fallback.test/',
        ]);

        $this->assertSame('https://fallback.test/api/webhooks/nome-callback', $this->service()->buildWebhookUrl());
    }

    public function test_get_job_mengembalikan_data_dan_mengirim_header_ngrok(): void
    {
        Http::fake(['nome.test/*' => Http::response([
            'job_id' => 'j1', 'status' => 'completed', 'transcript' => 'a', 'structured_minutes' => 'b',
        ])]);

        $result = $this->service()->getJob('j1');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('b', $result['structured_minutes']);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/api/v1/transcriptions/j1')
            && $r->hasHeader('ngrok-skip-browser-warning', '69420'));
    }

    public function test_get_job_404_melempar_exception_berkode_404(): void
    {
        Http::fake(['nome.test/*' => Http::response([], 404)]);

        $this->expectException(NomeServiceException::class);
        $this->expectExceptionCode(404);

        $this->service()->getJob('tidak-ada');
    }

    public function test_check_health_ok(): void
    {
        Http::fake(['nome.test/*' => Http::response(['status' => 'ok', 'providers' => ['ollama' => 'online']])]);

        $this->assertSame('ok', $this->service()->checkHealth()['status']);
    }

    public function test_check_health_saat_nome_tidak_terjangkau(): void
    {
        Http::fake(function () {
            throw new ConnectionException('refused');
        });

        $this->assertSame('unreachable', $this->service()->checkHealth()['status']);
    }

    public function test_submit_audio_dengan_berkas_hilang_gagal(): void
    {
        $this->expectException(NomeServiceException::class);
        $this->expectExceptionMessage('Berkas audio tidak ditemukan di server.');

        $this->service()->submitAudio('/tidak/ada/berkas.mp3', 'berkas.mp3');
    }

    public function test_base_url_belum_dikonfigurasi(): void
    {
        config(['services.nome.base_url' => null]);

        $this->expectException(NomeServiceException::class);
        $this->expectExceptionMessage('NOME_API_URL belum dikonfigurasi.');

        $this->service()->submitAudio('/tidak/ada/berkas.mp3', 'berkas.mp3');
    }
}