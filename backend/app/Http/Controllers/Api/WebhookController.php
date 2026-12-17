<?php

namespace App\Http\Controllers;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Enums\WebhookLogStatus;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use App\Models\WebhookLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class WebhookController extends Controller
{
    use ApiHelpers;

    /**
     * Terima hasil dari Nome: {job_id, status, transcript, structured_minutes}.
     * Keaslian request sudah diverifikasi middleware verify.webhook.
     */
    public function nomeCallback(Request $request): JsonResponse
    {
        $payload = $request->json()->all();
        $log     = null;

        try {
            $signature = $request->header('X-Webhook-Signature');

            $log = WebhookLog::create([
                'payload'    => Arr::only($payload, ['job_id', 'status']),
                'signature'  => $signature !== null ? Str::limit((string) $signature, 250, '') : null,
                'ip_address' => $request->ip(),
                'status'     => WebhookLogStatus::Received,
            ]);

            $validator = Validator::make($payload, [
                'job_id' => ['required', 'string', 'max:100'],
                'status' => ['required', Rule::in(array_column(AudioJobStatus::cases(), 'value'))],
            ]);

            if ($validator->fails()) {
                $log->update(['status' => WebhookLogStatus::Failed]);

                return $this->error('Payload webhook tidak valid.', 422, $validator->errors()->toArray());
            }

            $audioJob = $this->findAudioJob($payload['job_id']);

            if ($audioJob === null) {
                $log->update(['status' => WebhookLogStatus::Failed]);

                return $this->error('Job tidak ditemukan.', 404);
            }

            $status = $payload['status'];

            // Belum selesai: cukup diakui
            if (in_array($status, ['pending', 'processing'], true)) {
                $log->update(['status' => WebhookLogStatus::Processed]);

                return $this->success(null, 'Webhook diterima.');
            }

            // Webhook ganda untuk job yang sudah final
            if (in_array($audioJob->status, [AudioJobStatus::Completed, AudioJobStatus::Failed], true)) {
                $log->update(['status' => WebhookLogStatus::Processed]);

                return $this->success(null, 'Webhook sudah pernah diproses.');
            }

            $memo    = $audioJob->memo;
            $minutes = $payload['structured_minutes'] ?? null;
            $success = $status === 'completed' && is_string($minutes) && trim($minutes) !== '';

            DB::transaction(function () use ($success, $minutes, $payload, $status, $memo, $audioJob): void {
                if ($success) {
                    $memo->update([
                        'summary_text'  => Str::markdown($minutes, [
                            'html_input'         => 'strip',
                            'allow_unsafe_links' => false,
                        ]),
                        'ai_raw_json'   => $payload,
                        'status'        => MemoStatus::Completed,
                        'error_message' => null,
                    ]);
                    $audioJob->update(['status' => AudioJobStatus::Completed]);

                    return;
                }

                $message = is_string($payload['error'] ?? null)
                    ? Str::limit($payload['error'], 500)
                    : ($status === 'completed'
                        ? 'Layanan AI tidak menghasilkan notulen.'
                        : 'Pemrosesan AI gagal. Silakan unggah ulang audio.');

                $memo->update([
                    'ai_raw_json'   => $payload,
                    'status'        => MemoStatus::Failed,
                    'error_message' => $message,
                ]);
                $audioJob->update(['status' => AudioJobStatus::Failed]);
            });

            CleanupAudioJob::dispatch($audioJob->id);

            $log->update(['status' => WebhookLogStatus::Processed]);

            return $this->success([
                'memo_id' => $memo->id,
                'status'  => $success ? MemoStatus::Completed->value : MemoStatus::Failed->value,
            ], 'Webhook berhasil diproses.');
        } catch (Throwable $e) {
            Log::error('WebhookController@nomeCallback gagal', ['error' => $e->getMessage()]);

            try {
                $log?->update(['status' => WebhookLogStatus::Failed]);
            } catch (Throwable) {
                // abaikan: log tidak boleh menutupi error utama
            }

            return $this->error('Gagal memproses webhook.', 500);
        }
    }

    /**
     * Cari job berdasarkan job_id Nome. Dicoba beberapa kali karena job_id
     * baru disimpan setelah Nome membalas 202.
     */
    private function findAudioJob(string $jobId): ?AudioJob
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $audioJob = AudioJob::with('memo')->where('job_id', $jobId)->first();

            if ($audioJob !== null) {
                return $audioJob;
            }

            if ($attempt < 2) {
                usleep(500_000);
            }
        }

        return null;
    }
}