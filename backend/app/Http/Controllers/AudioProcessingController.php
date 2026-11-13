<?php

namespace App\Http\Controllers;

use App\Enums\AudioJobStatus;
use App\Enums\MemoStatus;
use App\Exceptions\NomeServiceException;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Http\Requests\UploadAudioRequest;
use App\Jobs\CleanupAudioJob;
use App\Models\AudioJob;
use App\Models\Memo;
use App\Services\NomeAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AudioProcessingController extends Controller
{
    use ApiHelpers;

    /**
     * Simpan audio lokal lalu kirim ke Nome.
     */
    public function upload(UploadAudioRequest $request, NomeAiService $nome, string $id): JsonResponse
    {
        $memo = $this->findMemo($request, $id);

        if ($memo === null) {
            return $this->error('Memo tidak ditemukan.', 404);
        }

        if (in_array($memo->status, [MemoStatus::Pending, MemoStatus::Processing], true)) {
            return $this->error('Memo sedang diproses. Tunggu sampai selesai.', 409);
        }

        $file     = $request->file('audio');
        $fileSize = $file->getSize();
        $origName = $file->getClientOriginalName();
        $path     = null;
        $audioJob = null;

        try {
            $path = $file->store('audio', 'local');

            if ($path === false) {
                throw new RuntimeException('Gagal menyimpan berkas audio.');
            }

            $audioJob = AudioJob::create([
                'memo_id'    => $memo->id,
                'audio_path' => $path,
                'file_size'  => $fileSize,
                'status'     => AudioJobStatus::Pending,
            ]);

            $memo->update(['status' => MemoStatus::Pending, 'error_message' => null]);

            $jobId = $nome->submitAudio(Storage::disk('local')->path($path), $origName);

            $audioJob->update(['job_id' => $jobId, 'status' => AudioJobStatus::Processing]);
            $memo->update(['status' => MemoStatus::Processing]);

            return $this->success([
                'memo_id' => $memo->id,
                'job_id'  => $jobId,
                'status'  => MemoStatus::Processing->value,
            ], 'Audio diterima dan sedang diproses.', 202);
        } catch (NomeServiceException $e) {
            $this->failUpload($memo, $audioJob, $path, $e->getMessage());

            return $this->error($e->getMessage(), 502);
        } catch (Throwable $e) {
            Log::error('AudioProcessingController@upload gagal', ['error' => $e->getMessage()]);
            $this->failUpload($memo, $audioJob, $path, 'Terjadi kesalahan saat memproses audio.');

            return $this->error('Terjadi kesalahan saat memproses audio.', 500);
        }
    }

    /**
     * Status pemrosesan (untuk polling oleh frontend).
     */
    public function status(Request $request, string $id): JsonResponse
    {
        try {
            $memo = $this->findMemo($request, $id);

            if ($memo === null) {
                return $this->error('Memo tidak ditemukan.', 404);
            }

            $audioJob = $memo->latestAudioJob;

            return $this->success([
                'memo_id'       => $memo->id,
                'status'        => $memo->status->value,
                'error_message' => $memo->error_message,
                'has_summary'   => ! empty($memo->summary_text),
                'audio_job'     => $audioJob === null ? null : [
                    'job_id'     => $audioJob->job_id,
                    'status'     => $audioJob->status->value,
                    'file_size'  => $audioJob->file_size,
                    'updated_at' => $audioJob->updated_at,
                ],
            ], 'Status berhasil diambil.');
        } catch (Throwable $e) {
            Log::error('AudioProcessingController@status gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil status.', 500);
        }
    }

    /**
     * Tandai gagal dan hapus berkas audio.
     */
    private function failUpload(Memo $memo, ?AudioJob $audioJob, ?string $path, string $message): void
    {
        try {
            $memo->update(['status' => MemoStatus::Failed, 'error_message' => $message]);

            if ($audioJob !== null) {
                $audioJob->update(['status' => AudioJobStatus::Failed]);
                CleanupAudioJob::dispatch($audioJob->id);
            } elseif ($path !== null) {
                Storage::disk('local')->delete($path);
            }
        } catch (Throwable $e) {
            Log::error('failUpload gagal', ['error' => $e->getMessage()]);
        }
    }
}