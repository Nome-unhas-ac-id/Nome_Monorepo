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
        $aiChoice = $request->aiChoice();
        $previous = ['status' => $memo->status, 'error_message' => $memo->error_message];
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
                ...$aiChoice,
            ]);

            $memo->update(['status' => MemoStatus::Pending, 'error_message' => null]);

            // API key pengguna ikut dikirim agar layanan AI memakai kuota pengguna sendiri.
            $submission = $nome->submitAudio(Storage::disk('local')->path($path), $origName, $aiChoice, $request->user()->aiKeyMap());
            $jobId      = $submission['job_id'];
            // Layanan AI mengembalikan provider/model final (default bila pengguna tidak memilih).
            $resolved   = AudioJob::aiChoiceFrom($submission) + $aiChoice;

            $audioJob->update(['job_id' => $jobId, 'status' => AudioJobStatus::Processing, ...$resolved]);
            $memo->update(['status' => MemoStatus::Processing]);

            return $this->success([
                'memo_id' => $memo->id,
                'job_id'  => $jobId,
                'status'  => MemoStatus::Processing->value,
                'ai'      => $this->aiChoiceOf($audioJob),
            ], 'Audio diterima dan sedang diproses.', 202);
        } catch (NomeServiceException $e) {
            if ($e->getCode() === 422) {
                // Pilihan provider/model ditolak: bukan kegagalan pemrosesan, kembalikan memo seperti semula.
                $this->discardUpload($memo, $previous, $audioJob, $path);

                return $this->error($e->getMessage(), 422, ['ai' => [$e->getMessage()]]);
            }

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
                    'ai'         => $this->aiChoiceOf($audioJob),
                ],
            ], 'Status berhasil diambil.');
        } catch (Throwable $e) {
            Log::error('AudioProcessingController@status gagal', ['error' => $e->getMessage()]);

            return $this->error('Gagal mengambil status.', 500);
        }
    }

    /**
     * Provider/model STT dan LLM sebuah job (null pada job lama).
     *
     * @return array{stt: ?array{provider: string, model: ?string}, llm: ?array{provider: string, model: ?string}}
     */
    private function aiChoiceOf(AudioJob $audioJob): array
    {
        $pair = fn (?string $provider, ?string $model) => $provider === null ? null : ['provider' => $provider, 'model' => $model];

        return [
            'stt' => $pair($audioJob->stt_provider, $audioJob->stt_model),
            'llm' => $pair($audioJob->llm_provider, $audioJob->llm_model),
        ];
    }

    /**
     * Batalkan unggahan yang ditolak sebelum diproses: hapus job dan berkas, pulihkan status memo.
     *
     * @param  array{status: MemoStatus, error_message: ?string}  $previous
     */
    private function discardUpload(Memo $memo, array $previous, ?AudioJob $audioJob, ?string $path): void
    {
        try {
            $memo->update($previous);
            $audioJob?->delete();
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
        } catch (Throwable $e) {
            Log::error('discardUpload gagal', ['error' => $e->getMessage()]);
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