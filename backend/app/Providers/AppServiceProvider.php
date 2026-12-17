<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $tooMany = fn () => response()->json([
                'success' => false,
                'message' => 'Terlalu banyak percobaan login. Coba lagi beberapa saat lagi.',
                'data'    => null,
                'errors'  => null,
            ], 429);

            return [
                Limit::perMinute(5)
                    ->by(Str::lower((string) $request->input('email')).'|'.$request->ip())
                    ->response($tooMany),
                Limit::perMinute(20)
                    ->by($request->ip())
                    ->response($tooMany),
            ];
        });
        
        RateLimiter::for('password', function (Request $request) {
            return Limit::perMinute(5)
                ->by((string) ($request->user()?->id ?: $request->ip()))
                ->response(fn () => response()->json([
                    'success' => false,
                    'message' => 'Terlalu banyak percobaan. Coba lagi beberapa saat lagi.',
                    'data'    => null,
                    'errors'  => null,
                ], 429));
        });
        
        RateLimiter::for('register', function (Request $request) {
            return Limit::perHour(10)
                ->by($request->ip())
                ->response(fn () => response()->json([
                    'success' => false,
                    'message' => 'Terlalu banyak pendaftaran dari alamat ini. Coba lagi nanti.',
                    'data'    => null,
                    'errors'  => null,
                ], 429));
        });
    }
}
