<?php

namespace App\Services;

use App\Exceptions\NomeServiceException;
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
     * Kirim berkas audio ke Nome dan kembalikan job_id.
     *
     * @param  string  $absolutePath  Path absolut berkas audio di server
     * @param  string  $originalName  Nama berkas yang dikirim ke Nome
     * @return string job_id dari Nome
     *
     * @throws NomeServiceException
     */
    public function submitAudio(string $absolutePath, string $originalName): string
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

        return $jobId;
    }

    /**
     * Ambil status dan hasil job (dipakai sebagai cadangan bila webhook tidak sampai).
     *
     * @return array{job_id: string, status: string, transcript: ?string, structured_minutes: ?string}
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