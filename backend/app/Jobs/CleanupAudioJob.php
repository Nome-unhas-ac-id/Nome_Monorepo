<?php

namespace App\Jobs;

use App\Models\AudioJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Menghapus berkas audio fisik setelah webhook diterima atau proses AI gagal.
 */
class CleanupAudioJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $audioJobId)
    {
    }

    public function handle(): void
    {
        try {
            $audioJob = AudioJob::find($this->audioJobId);

            if ($audioJob === null || empty($audioJob->audio_path)) {
                return; // sudah dibersihkan atau tidak ada
            }

            $disk = Storage::disk('local');

            if ($disk->exists($audioJob->audio_path)) {
                $disk->delete($audioJob->audio_path);
            }

            $audioJob->update(['audio_path' => null]);
        } catch (Throwable $e) {
            Log::error('CleanupAudioJob gagal', [
                'audio_job_id' => $this->audioJobId,
                'error'        => $e->getMessage(),
            ]);

            throw $e; // lempar ulang agar queue melakukan retry
        }
    }
}