<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class DiaryApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');
        $bucket = 'diary-api:'.$request->ip();
        if (RateLimiter::tooManyAttempts($bucket, 60)) {
            return response()->json(['message' => 'Příliš mnoho požadavků.'], 429)
                ->header('Retry-After', RateLimiter::availableIn($bucket));
        }
        RateLimiter::hit($bucket);

        $token = $request->bearerToken();
        $key = DB::table('diary_api_keys')->whereNull('revoked_at')
            ->where('token_hash', hash('sha256', (string) $token));
        if (! $token || ! $key->exists()) {
            return response()->json(['message' => 'Chybějící nebo neplatný API klíč.'], 401)
                ->header('WWW-Authenticate', 'Bearer');
        }
        $key->update(['last_used_at' => now()]);

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
