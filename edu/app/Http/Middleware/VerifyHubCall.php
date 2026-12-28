<?php

namespace App\Http\Middleware;

use App\Support\HubIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when the bkesari hub signed it (D-053):
 *
 *   X-Bkesari-Call-Ts   Unix time in seconds, within 60 seconds of now
 *   X-Bkesari-Call-Sig  base64url HMAC-SHA256, key HUB_PROXY_SECRET, over
 *                       "bkesari-call-v1\n<path>\n<ts>\n<sha256 of the body, hex>"
 *
 * Anything else, and any call while HUB_PROXY_SECRET is blank, is "not found".
 */
class VerifyHubCall
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.hub.proxy_secret', '');
        $ts = (string) $request->headers->get('X-Bkesari-Call-Ts', '');
        $message = implode("\n", ['bkesari-call-v1', '/'.ltrim($request->path(), '/'), $ts, hash('sha256', $request->getContent())]);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $secret, true)), '+/', '-_'), '=');

        abort_unless(
            $secret !== '' && preg_match('/^\d{1,12}$/', $ts) === 1 && abs(now()->getTimestamp() - (int) $ts) < HubIdentity::MAX_SKEW
                && hash_equals($expected, (string) $request->headers->get('X-Bkesari-Call-Sig', '')),
            404,
        );

        return $next($request);
    }
}
