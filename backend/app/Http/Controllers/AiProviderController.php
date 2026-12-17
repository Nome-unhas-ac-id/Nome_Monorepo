<?php

namespace App\Http\Controllers;

use App\Exceptions\NomeServiceException;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Services\NomeAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class AiProviderController extends Controller
{
    use ApiHelpers;

    /** Daftar provider jarang berubah; cukup ditanyakan ke layanan AI sekali per menit. */
    private const CACHE_KEY = 'nome.ai_providers';

    private const CACHE_SECONDS = 60;

    /**
     * Provider STT/LLM yang bisa dipilih saat unggah audio, beserta model default.
     */
    public function index(NomeAiService $nome): JsonResponse
    {
        try {
            $providers = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $nome->getProviders());
        } catch (NomeServiceException $e) {
            return $this->error('Daftar model AI belum tersedia. Audio tetap diproses dengan pengaturan default server.', 503);
        }

        return $this->success($providers, 'Daftar provider AI.');
    }
}
