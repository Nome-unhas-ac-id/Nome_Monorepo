<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menolak pendaftaran bila REGISTRATION_ENABLED=false.
 */
class EnsureRegistrationOpen
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $open = filter_var(config('services.registration.enabled'), FILTER_VALIDATE_BOOLEAN);

        if (! $open) {
            return response()->json([
                'success' => false,
                'message' => 'Pendaftaran akun sedang ditutup.',
                'data'    => null,
                'errors'  => null,
            ], 403);
        }

        return $next($request);
    }
}