<?php

namespace App\Http\Controllers;

use App\Exceptions\NomeServiceException;
use App\Http\Controllers\Concerns\ApiHelpers;
use App\Services\NomeAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiProviderController extends Controller
{
    use ApiHelpers;

    /**
     * Provider STT/LLM yang bisa dipilih pengguna saat unggah audio: hanya yang
     * punya API key (milik pengguna atau server) atau model lokal terpasang,
     * dengan daftar model yang disediakan key tersebut. Layanan AI menyimpan
     * daftar model per key di memori, jadi di sini tidak di-cache: status key
     * dan model lokal yang baru diunduh langsung terlihat.
     */
    public function index(Request $request, NomeAiService $nome): JsonResponse
    {
        try {
            $providers = $nome->getProviders($request->user()->aiKeyMap());
        } catch (NomeServiceException $e) {
            return $this->error('Daftar model AI belum tersedia: layanan AI tidak terjangkau.', 503);
        }

        return $this->success($providers, 'Daftar provider AI.');
    }
}
