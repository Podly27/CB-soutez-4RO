<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class DiaryImportLink
{
    // InfinityFree's first-visit redirect keeps the query but drops fragments.
    // Once through it, move the payload into a fragment before session tracking or analytics.
    public function handle(Request $request, Closure $next)
    {
        if (!$request->isMethod('GET') || !$request->routeIs('submissionForm', 'submissionTest')
            || !$request->query->has('prefill')) {
            return $next($request);
        }

        $target = $request->routeIs('submissionTest')
            ? route('submissionTest', [], false)
            : route('submissionForm', ['step' => 2, 'import' => 1], false);

        $encoded = $request->query('prefill');
        $json = is_string($encoded) && preg_match('/\A[A-Za-z0-9_-]{1,1800}\z/', $encoded)
            ? base64_decode(strtr($encoded, '-_', '+/'), true) : false;

        // Invalid links use the same visible error and manual fallback as malformed fragments.
        return response('', 302, [
            'Location' => $target.'#4ro='.rawurlencode($json === false ? '' : $json),
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
