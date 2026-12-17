<?php

namespace App\Services;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use App\Models\Memo;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menerapkan hasil akhir job Nome (dari webhook atau pengecekan terjadwal)
 * ke memo dan audio job. Aman dipanggil berulang untuk job yang sama.
 */
class NomeResultProcessor
{
    /**
     * Terapkan hasil job. Hanya status completed/failed yang diproses.
     *
     * @param  array<string, mixed>  $payload  {job_id, status, transcript, structured_minutes, [error]}
     * @return MemoStatus|null Status memo hasil, atau null bila tidak ada perubahan
     */
    public function handleResult(AudioJob $audioJob, string $status, array $payload): ?MemoStatus
    {
        if (! in_array($status, ['completed', 'failed'], true)) {
            return null;
        }

        $minutes = $payload['structured_minutes'] ?? null;
        $success = $status === 'completed' && is_string($minutes) && trim($minutes) !== '';

        if ($success) {
            return $this->finalize(
                $audioJob,
                MemoStatus::Completed,
                function (Memo $memo, AudioJob $job) use ($minutes, $payload): void {
                    $memo->update([
                        'summary_text'  => Str::markdown($minutes, [
                            'html_input'         => 'strip',
                            'allow_unsafe_links' => false,
                        ]),
                        'ai_raw_json'   => $payload,
                        'status'        => MemoStatus::Completed,
                        'error_message' => null,
                    ]);
                    // Provider/model yang benar-benar dipakai (bisa cadangan), bila dikirim AI.
                    $job->update(['status' => AudioJobStatus::Completed, ...AudioJob::aiChoiceFrom($payload)]);
                }
            );
        }

        $message = is_string($payload['error'] ?? null)
            ? Str::limit($payload['error'], 500)
            : ($status === 'completed'
                ? 'Layanan AI tidak menghasilkan notulen.'
                : 'Pemrosesan AI gagal. Silakan unggah ulang audio.');

        return $this->markFailed($audioJob, $message, $payload);
    }

    /**
     * Tandai job dan memo gagal.
     *
     * @param  array<string, mixed>  $payload
     * @return MemoStatus|null null bila job sudah final sebelumnya
     */
    public function markFailed(AudioJob $audioJob, string $message, array $payload = []): ?MemoStatus
    {
        return $this->finalize(
            $audioJob,
            MemoStatus::Failed,
            function (Memo $memo, AudioJob $job) use ($message, $payload): void {
                $memo->update([
                    'ai_raw_json'   => $payload !== [] ? $payload : $memo->ai_raw_json,
                    'status'        => MemoStatus::Failed,
                    'error_message' => $message,
                ]);
                $job->update(['status' => AudioJobStatus::Failed, ...AudioJob::aiChoiceFrom($payload)]);
            }
        );
    }

    /**
     * Jalankan perubahan dalam transaksi dengan row lock.
     * Job yang sudah final dilewati, lalu audio dijadwalkan untuk dihapus.
     *
     * @param  Closure(Memo, AudioJob): void  $apply
     */
    private function finalize(AudioJob $audioJob, MemoStatus $result, Closure $apply): ?MemoStatus
    {
        $applied = DB::transaction(function () use ($audioJob, $apply): bool {
            $job = AudioJob::query()->whereKey($audioJob->id)->lockForUpdate()->first();

            if ($job === null || in_array($job->status, [AudioJobStatus::Completed, AudioJobStatus::Failed], true)) {
                return false;
            }

            $memo = Memo::query()->whereKey($job->memo_id)->lockForUpdate()->first();

            if ($memo === null) {
                return false;
            }

            $apply($memo, $job);

            return true;
        });

        if (! $applied) {
            return null;
        }

        CleanupAudioJob::dispatch($audioJob->id);

        return $result;
    }
}