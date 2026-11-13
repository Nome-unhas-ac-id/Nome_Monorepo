<?php

namespace App\Http\Middleware;

use App\Enums\WebhookLogStatus;
use App\Models\WebhookLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Memverifikasi keaslian webhook dari Nome.
 *
 * - Jika header X-Webhook-Signature ada dan secret dikonfigurasi:
 *   HMAC SHA-256 dari raw body harus cocok, bila tidak request ditolak.
 * - Jika tidak ada signature: token pada query string (?token=) harus cocok.
 * - Jika keduanya tidak terkonfigurasi, request selalu ditolak.
 */
class VerifyWebhookSignature
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $secret    = (string) config('services.nome.webhook_secret');
            $token     = (string) config('services.nome.webhook_token');
            $signature = $request->header('X-Webhook-Signature');

            // Mode 1: signature HMAC
            if ($signature !== null && $secret !== '') {
                $given    = strtolower(trim(Str::after((string) $signature, 'sha256=')));
                $expected = hash_hmac('sha256', $request->getContent(), $secret);

                if (! hash_equals($expected, $given)) {
                    return $this->reject($request);
                }

                return $next($request);
            }

            // Mode 2: token di URL
            $tokenValid = $token !== ''
                && hash_equals($token, (string) $request->query('token', ''));

            if ($tokenValid) {
                return $next($request);
            }

            return $this->reject($request);
        } catch (Throwable $e) {
            Log::error('Webhook: error saat verifikasi', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memverifikasi webhook.',
                'data'    => null,
                'errors'  => null,
            ], 500);
        }
    }

    /**
     * Catat percobaan yang gagal lalu balas 401.
     */
    private function reject(Request $request): JsonResponse
    {
        try {
            $signature = $request->header('X-Webhook-Signature');

            WebhookLog::create([
                'payload'    => Arr::only($request->json()->all(), ['job_id', 'status']),
                'signature'  => $signature !== null ? Str::limit((string) $signature, 250, '') : null,
                'ip_address' => $request->ip(),
                'status'     => WebhookLogStatus::InvalidSignature,
            ]);
        } catch (Throwable $e) {
            Log::error('Webhook: gagal mencatat log penolakan', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Webhook tidak sah.',
            'data'    => null,
            'errors'  => null,
        ], 401);
    }
}