<?php

namespace App\Console\Commands;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Exceptions\NomeServiceException;
use App\Models\AudioJob;
use App\Services\NomeAiService;
use App\Services\NomeResultProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncStuckNomeJobs extends Command
{
    protected $signature = 'nome:sync-stuck-jobs
        {--min-age=10 : Cek job yang sudah berumur lebih dari N menit}
        {--timeout-hours=6 : Tandai gagal bila masih diproses di Nome setelah N jam}
        {--orphan-minutes=30 : Tandai gagal bila audio tidak pernah terkirim ke Nome setelah N menit}';

    protected $description = 'Menyelesaikan job Nome yang webhook-nya tidak sampai atau yang macet';

    public function handle(NomeAiService $nome, NomeResultProcessor $processor): int
    {
        $minAge        = max(0, (int) $this->option('min-age'));
        $timeoutHours  = max(0, (int) $this->option('timeout-hours'));
        $orphanMinutes = max(0, (int) $this->option('orphan-minutes'));

        $counts = ['dicek' => 0, 'selesai' => 0, 'gagal' => 0, 'menunggu' => 0, 'dilewati' => 0];

        try {
            $jobs = AudioJob::query()
                ->whereIn('status', [AudioJobStatus::Pending->value, AudioJobStatus::Processing->value])
                ->where('created_at', '<=', now()->subMinutes($minAge))
                ->orderBy('id')
                ->limit(100)
                ->get();
        } catch (Throwable $e) {
            Log::error('nome:sync-stuck-jobs gagal membaca daftar job', ['error' => $e->getMessage()]);
            $this->error('Gagal membaca daftar job: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($jobs as $audioJob) {
            $counts['dicek']++;

            try {
                // Kasus 3: audio tidak pernah sampai ke Nome
                if (empty($audioJob->job_id)) {
                    if ($audioJob->created_at->lte(now()->subMinutes($orphanMinutes))) {
                        $outcome = $processor->markFailed(
                            $audioJob,
                            'Audio tidak sempat terkirim ke layanan AI. Silakan unggah ulang.'
                        );
                        $outcome !== null ? $counts['gagal']++ : null;
                        Log::warning('Nome sync: job tanpa job_id ditandai gagal', ['audio_job_id' => $audioJob->id]);
                    } else {
                        $counts['menunggu']++;
                    }

                    continue;
                }

                // Kasus 1 dan 2: tanyakan status ke Nome
                try {
                    $result = $nome->getJob($audioJob->job_id);
                } catch (NomeServiceException $e) {
                    if ($e->getCode() === 404) {
                        $outcome = $processor->markFailed(
                            $audioJob,
                            'Job tidak ditemukan di layanan AI. Silakan unggah ulang audio.'
                        );
                        $outcome !== null ? $counts['gagal']++ : null;
                        Log::warning('Nome sync: job 404 di Nome', ['job_id' => $audioJob->job_id]);
                    } else {
                        // Nome tidak terjangkau: coba lagi di putaran berikutnya
                        $counts['dilewati']++;
                        Log::warning('Nome sync: Nome tidak terjangkau', [
                            'job_id' => $audioJob->job_id,
                            'error'  => $e->getMessage(),
                        ]);
                    }

                    continue;
                }

                $status = $result['status'];

                if (in_array($status, ['completed', 'failed'], true)) {
                    $outcome = $processor->handleResult($audioJob, $status, $result);

                    if ($outcome === MemoStatus::Completed) {
                        $counts['selesai']++;
                        Log::info('Nome sync: job diselesaikan', ['job_id' => $audioJob->job_id]);
                    } elseif ($outcome === MemoStatus::Failed) {
                        $counts['gagal']++;
                        Log::info('Nome sync: job ditandai gagal', ['job_id' => $audioJob->job_id]);
                    }

                    continue;
                }

                // Masih pending/processing di Nome
                if ($audioJob->created_at->lte(now()->subHours($timeoutHours))) {
                    $outcome = $processor->markFailed(
                        $audioJob,
                        'Pemrosesan AI melewati batas waktu. Silakan unggah ulang audio.'
                    );
                    $outcome !== null ? $counts['gagal']++ : null;
                    Log::warning('Nome sync: job melewati batas waktu', ['job_id' => $audioJob->job_id]);
                } else {
                    $counts['menunggu']++;
                }
            } catch (Throwable $e) {
                $counts['dilewati']++;
                Log::error('Nome sync: error pada satu job', [
                    'audio_job_id' => $audioJob->id,
                    'error'        => $e->getMessage(),
                ]);
            }
        }

        $this->info(sprintf(
            'Dicek: %d | Selesai: %d | Gagal: %d | Masih menunggu: %d | Dilewati: %d',
            $counts['dicek'], $counts['selesai'], $counts['gagal'], $counts['menunggu'], $counts['dilewati']
        ));

        return self::SUCCESS;
    }
}