<?php

namespace App\Http\Controllers;

use App\Enums\AudioJobStatus;
use App\Enums\WebhookLogStatus;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Models\AudioJob;
use App\Models\WebhookLog;
use App\Services\NomeResultProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
    public function nomeCallback(Request $request, NomeResultProcessor $processor): JsonResponse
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

            $result = $processor->handleResult($audioJob, $status, $payload);

            $log->update(['status' => WebhookLogStatus::Processed]);

            if ($result === null) {
                return $this->success(null, 'Webhook sudah pernah diproses.');
            }

            return $this->success([
                'memo_id' => $audioJob->memo_id,
                'status'  => $result->value,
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
            $audioJob = AudioJob::where('job_id', $jobId)->first();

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