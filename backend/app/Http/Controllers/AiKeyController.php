<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ApiHelpers;
use App\Http\Requests\SaveAiKeyRequest;
use App\Models\UserAiKey;
use App\Services\NomeAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API key AI milik pengguna. Key tidak pernah dikirim balik; hanya 4 karakter terakhir.
 */
class AiKeyController extends Controller
{
    use ApiHelpers;

    /**
     * Daftar provider yang menerima API key beserta status key pengguna.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->success($this->keysOf($request), 'Daftar API key AI.');
    }

    /**
     * Simpan atau ganti key satu provider. Key yang ditolak provider tidak disimpan;
     * bila provider tidak terjangkau, key tetap disimpan dengan peringatan.
     */
    public function update(SaveAiKeyRequest $request, NomeAiService $nome, string $provider): JsonResponse
    {
        if (! isset(UserAiKey::PROVIDERS[$provider])) {
            return $this->error('Provider tidak dikenal.', 404);
        }

        $apiKey = $request->apiKey();
        $check  = $nome->verifyKey($provider, $apiKey);

        if ($check['valid'] === false) {
            return $this->error($check['message'], 422, ['api_key' => [$check['message']]]);
        }

        $request->user()->aiKeys()->updateOrCreate(
            ['provider' => $provider],
            ['api_key' => $apiKey, 'hint' => UserAiKey::hintFor($apiKey)],
        );

        $message = $check['valid'] === true
            ? 'API key '.UserAiKey::PROVIDERS[$provider]['label'].' tersimpan.'
            : 'API key tersimpan, tetapi belum bisa diperiksa: '.$check['message'];

        return $this->success([
            'keys'     => $this->keysOf($request),
            'verified' => $check['valid'],
        ], $message);
    }

    /**
     * Hapus key satu provider.
     */
    public function destroy(Request $request, string $provider): JsonResponse
    {
        if (! isset(UserAiKey::PROVIDERS[$provider])) {
            return $this->error('Provider tidak dikenal.', 404);
        }

        $request->user()->aiKeys()->where('provider', $provider)->delete();

        return $this->success(['keys' => $this->keysOf($request)], 'API key dihapus.');
    }

    /**
     * @return list<array{provider: string, label: string, kinds: list<string>, has_key: bool, hint: ?string, updated_at: mixed}>
     */
    private function keysOf(Request $request): array
    {
        $saved = $request->user()->aiKeys()->get()->keyBy('provider');
        $keys  = [];

        foreach (UserAiKey::PROVIDERS as $provider => $info) {
            $key    = $saved->get($provider);
            $keys[] = [
                'provider'   => $provider,
                'label'      => $info['label'],
                'kinds'      => $info['kinds'],
                'has_key'    => $key !== null,
                'hint'       => $key?->hint,
                'updated_at' => $key?->updated_at,
            ];
        }

        return $keys;
    }
}
