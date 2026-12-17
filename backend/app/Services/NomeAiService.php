<?php

namespace App\Services;

use App\Exceptions\NomeServiceException;
use App\Models\AudioJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Klien HTTP untuk AI Microservice Nome.
 */
class NomeAiService
{
    /**
     * Kirim berkas audio ke Nome dan kembalikan job_id beserta provider/model yang ditetapkan.
     *
     * @param  string  $absolutePath  Path absolut berkas audio di server
     * @param  string  $originalName  Nama berkas yang dikirim ke Nome
     * @param  array<string, string>  $aiChoice  stt_provider, stt_model, llm_provider, llm_model (opsional)
     * @return array{job_id: string, stt_provider?: string, stt_model?: string, llm_provider?: string, llm_model?: string}
     *
     * @throws NomeServiceException Kode 422 bila layanan AI menolak pilihan provider/model.
     */
    public function submitAudio(string $absolutePath, string $originalName, array $aiChoice = []): array
    {
        $client = $this->client();

        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw new NomeServiceException('Berkas audio tidak ditemukan di server.');
        }

        $handle = fopen($absolutePath, 'r');
        if ($handle === false) {
            throw new NomeServiceException('Berkas audio tidak dapat dibaca.');
        }

        try {
            $response = $client
                ->attach('audio', $handle, $originalName)
                ->post('/api/v1/transcriptions', [
                    'webhook_url' => $this->buildWebhookUrl(),
                    ...AudioJob::aiChoiceFrom($aiChoice),
                ]);
        } catch (ConnectionException $e) {
            Log::error('Nome: koneksi gagal saat mengirim audio', ['error' => $e->getMessage()]);
            throw new NomeServiceException('Tidak dapat terhubung ke layanan AI.', 0, $e);
        } catch (Throwable $e) {
            Log::error('Nome: error tak terduga saat mengirim audio', ['error' => $e->getMessage()]);
            throw new NomeServiceException('Terjadi kesalahan saat mengirim audio ke layanan AI.', 0, $e);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        // Pilihan provider/model ditolak (tidak dikenal, nama tidak valid, API key kosong).
        // FastAPI membalas {"detail": "<pesan>"}; validasi bawaannya membalas detail berupa array.
        $detail = $response->json('detail');
        if ($response->status() === 422 && is_string($detail) && $detail !== '') {
            throw new NomeServiceException('Pilihan AI tidak dapat dipakai: '.Str::limit($detail, 300), 422);
        }

        if (! $response->successful()) {
            Log::warning('Nome: permintaan ditolak', [
                'status' => $response->status(),
                'body'   => Str::limit($response->body(), 500),
            ]);
            throw new NomeServiceException(
                "Layanan AI menolak permintaan (HTTP {$response->status()}).",
                $response->status()
            );
        }

        $jobId = $response->json('job_id');
        if (! is_string($jobId) || $jobId === '') {
            Log::error('Nome: respons tanpa job_id', ['body' => Str::limit($response->body(), 500)]);
            throw new NomeServiceException('Respons layanan AI tidak valid (job_id tidak ada).');
        }

        return ['job_id' => $jobId, ...AudioJob::aiChoiceFrom((array) $response->json())];
    }

    /**
     * Daftar provider STT/LLM beserta model default (GET /api/v1/providers).
     *
     * @return array{stt: array<string, mixed>, llm: array<string, mixed>}
     *
     * @throws NomeServiceException
     */
    public function getProviders(): array
    {
        try {
            $response = $this->client()->timeout(10)->get('/api/v1/providers');
        } catch (NomeServiceException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Nome: gagal mengambil daftar provider', ['error' => $e->getMessage()]);
            throw new NomeServiceException('Tidak dapat terhubung ke layanan AI.', 0, $e);
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data['stt'] ?? null) || ! is_array($data['llm'] ?? null)) {
            throw new NomeServiceException("Daftar provider AI tidak tersedia (HTTP {$response->status()}).", $response->status());
        }

        return ['stt' => $this->providerGroup($data['stt']), 'llm' => $this->providerGroup($data['llm'])];
    }

    /**
     * Saring satu kelompok provider ke bentuk yang dikirim ke frontend.
     *
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function providerGroup(array $group): array
    {
        $selection = fn ($value) => is_array($value) && is_string($value['provider'] ?? null) && is_string($value['model'] ?? null)
            ? ['provider' => $value['provider'], 'model' => $value['model']]
            : null;

        $providers = [];
        foreach ((array) ($group['providers'] ?? []) as $provider) {
            if (! is_array($provider) || ! is_string($provider['id'] ?? null)) {
                continue;
            }
            $providers[] = [
                'id'                   => $provider['id'],
                'label'                => (string) ($provider['label'] ?? $provider['id']),
                'local'                => (bool) ($provider['local'] ?? false),
                'available'            => (bool) ($provider['available'] ?? $provider['configured'] ?? false),
                'default_model'        => (string) ($provider['default_model'] ?? ''),
                'models'               => array_values(array_filter((array) ($provider['models'] ?? []), 'is_string')),
                'custom_model_allowed' => (bool) ($provider['custom_model_allowed'] ?? true),
            ];
        }

        return [
            'default'   => $selection($group['default'] ?? null),
            'fallback'  => $selection($group['fallback'] ?? null),
            'providers' => $providers,
        ];
    }

    /**
     * Ambil status dan hasil job (dipakai sebagai cadangan bila webhook tidak sampai).
     *
     * @return array{job_id: string, status: string, transcript: ?string, structured_minutes: ?string, stt_provider?: string, stt_model?: string, llm_provider?: string, llm_model?: string}
     *
     * @throws NomeServiceException
     */
    public function getJob(string $jobId): array
    {
        $client = $this->client();

        try {
            $response = $client->get('/api/v1/transcriptions/'.urlencode($jobId));
        } catch (ConnectionException $e) {
            Log::error('Nome: koneksi gagal saat cek job', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            throw new NomeServiceException('Tidak dapat terhubung ke layanan AI.', 0, $e);
        } catch (Throwable $e) {
            Log::error('Nome: error saat cek job', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            throw new NomeServiceException('Terjadi kesalahan saat mengecek status job.', 0, $e);
        }

        if ($response->status() === 404) {
            throw new NomeServiceException('Job tidak ditemukan di layanan AI.', 404);
        }

        if (! $response->successful()) {
            throw new NomeServiceException(
                "Gagal mengecek status job (HTTP {$response->status()}).",
                $response->status()
            );
        }

        return [
            'job_id'             => (string) $response->json('job_id', $jobId),
            'status'             => (string) $response->json('status', ''),
            'transcript'         => $response->json('transcript'),
            'structured_minutes' => $response->json('structured_minutes'),
            ...AudioJob::aiChoiceFrom((array) $response->json()),
        ];
    }

    /**
     * Cek apakah Nome dapat dijangkau dan provider-nya siap.
     *
     * @return array<string, mixed>
     */
    public function checkHealth(): array
    {
        try {
            $response = $this->client()->get('/api/v1/health/providers');

            return $response->successful()
                ? (array) $response->json()
                : ['status' => 'error', 'http_status' => $response->status()];
        } catch (Throwable $e) {
            Log::warning('Nome: health check gagal', ['error' => $e->getMessage()]);

            return ['status' => 'unreachable'];
        }
    }

    /**
     * URL webhook yang dikirim ke Nome, lengkap dengan token pengaman.
     */
    public function buildWebhookUrl(): string
    {
        $base  = rtrim((string) (config('services.nome.webhook_base_url') ?: config('app.url')), '/');
        $token = (string) config('services.nome.webhook_token');

        return $base.'/api/webhooks/nome-callback'.($token !== '' ? '?token='.urlencode($token) : '');
    }

    /**
     * HTTP client dasar untuk Nome.
     *
     * @throws NomeServiceException
     */
    private function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.nome.base_url'), '/');

        if ($baseUrl === '') {
            throw new NomeServiceException('NOME_API_URL belum dikonfigurasi.');
        }

        return Http::baseUrl($baseUrl)
            ->acceptJson()
            ->withHeaders(['ngrok-skip-browser-warning' => '69420'])
            ->connectTimeout(15)
            ->timeout((int) config('services.nome.timeout', 300));
    }
}