<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeploymentCheck
{
    public const PREFIX = '4ro-check.';
    public const COOKIE = 'four_ro_check_session';

    public const CAPTCHA_COOKIE = 'four_ro_recaptcha_session';

    // Runs before StartSession. Normal OAuth requests never use the check cookie.
    public function handle(Request $request, Closure $next)
    {
        $state = $request->routeIs('authGoogleCallback') ? $request->query('state') : null;
        $callback = is_string($state) && str_starts_with($state, self::PREFIX);
        $captcha = $request->routeIs('captchaCheckStart', 'captchaCheckFinish');
        if (! $captcha && ! $callback && ! $request->routeIs('googleCheckStart', 'googleCheckFinish')) {
            return $next($request);
        }

        $cookie = $captcha ? self::CAPTCHA_COOKIE : self::COOKIE;
        $file = base_path($captcha ? '.4ro-recaptcha-check' : '.4ro-google-check');
        abort_unless(is_file($file) && ! is_link($file), 404);
        $ticket = file_get_contents($file);
        abort_unless(preg_match('/\A(release[a-f0-9]{7}-\d+-\d+):(\d{10}):[a-f0-9]{64}\z/', $ticket, $parts)
            && (int) $parts[2] > time() && (int) $parts[2] <= time() + 660
            && ($callback || $request->route('release') === $parts[1]), 404);

        config(['session.driver' => 'file', 'session.cookie' => $cookie,
            'session.secure' => true, 'session.same_site' => 'lax', 'session.lottery' => [0, 100]]);
        abort_unless(app('session')->driver()->getName() === $cookie, 503);

        $db = DB::connection();
        $db->statement('SET SESSION TRANSACTION READ ONLY');
        abort_unless((int) $db->selectOne('SELECT @@session.tx_read_only AS ro')->ro === 1, 503);
        $db->beforeExecuting(static function ($sql) {
            if (! preg_match('/^\s*select\s/i', $sql)) {
                throw new \RuntimeException('Read-only Google check');
            }
        });
        $request->attributes->set($captcha ? 'captchaCheck' : 'googleCheck', $ticket);
        $response = $next($request);
        // Keep the normal browser session and its CSRF cookie intact.
        foreach ($response->headers->getCookies() as $outgoing) {
            if ($outgoing->getName() !== $cookie) {
                $response->headers->removeCookie($outgoing->getName(), $outgoing->getPath(), $outgoing->getDomain());
            }
        }
        return $response->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
