<?php

namespace App\Http\Controllers;

use App\Exceptions\NomeServiceException;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Http\Requests\DownloadLocalModelRequest;
use App\Services\NomeAiService;
use Illuminate\Http\JsonResponse;

/**
 * Model STT (Whisper) dan LLM (Ollama) lokal di server AI: daftar dan unduh.
 * Model yang boleh diunduh dibatasi oleh layanan AI.
 */
class LocalModelController extends Controller
{
    use ApiHelpers;

    public function index(NomeAiService $nome): JsonResponse
    {
        try {
            return $this->success($nome->getLocalModels(), 'Daftar model lokal.');
        } catch (NomeServiceException $e) {
            return $this->error('Daftar model lokal belum tersedia: layanan AI tidak terjangkau.', 503);
        }
    }

    public function store(DownloadLocalModelRequest $request, NomeAiService $nome): JsonResponse
    {
        $data = $request->validated();

        try {
            $state = $nome->downloadLocalModel($data['kind'], $data['model']);
        } catch (NomeServiceException $e) {
            return $e->getCode() === 422
                ? $this->error($e->getMessage(), 422, ['model' => [$e->getMessage()]])
                : $this->error('Layanan AI tidak terjangkau. Coba lagi nanti.', 503);
        }

        $message = ($state['status'] ?? '') === 'installed' ? 'Model sudah terpasang.' : 'Model sedang diunduh.';

        return $this->success($state, $message, 202);
    }
}
