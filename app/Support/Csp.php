<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The Content-Security-Policy, and the per-request number that lets this site's own inline scripts run.
 *
 * ---------------------------------------------------------------------------
 * What it is for
 * ---------------------------------------------------------------------------
 *
 * Output escaping is what stops cross-site scripting here, and one forgotten `{!! !!}` is all it takes to lose.
 * The policy is the second wall: a browser runs a script only if it is a file from this site, from one of the few
 * services named below, or an inline block carrying this request's nonce. Text an attacker manages to put in a page
 * has no nonce, so it does not run - and neither does an injected onclick="..." attribute, because the pages no
 * longer contain any (see public/assets/js/page-actions.js).
 *
 * Styles stay open to inline `style=` attributes: the pages use thousands of them, and injected CSS cannot run
 * code. That is a deliberate trade, not an oversight.
 *
 * ---------------------------------------------------------------------------
 * Three modes (config/security.php, CSP_MODE)
 * ---------------------------------------------------------------------------
 *
 *   off       only the cheap directives that were always sent (no plugins, no <base>, no framing by others)
 *   report    the full policy is sent as Report-Only: browsers tell /api/v1/csp-report what it WOULD have blocked,
 *             and block nothing. The way to find out what a real browser on a real page does before enforcing
 *   enforce   the full policy is enforced
 */
final class Csp
{
    private static ?string $nonce = null;

    /** The nonce for the request being answered. One per request; Blade's @nonce prints it. */
    public static function nonce(): string
    {
        return self::$nonce ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    /** Start a new request with a new nonce. */
    public static function fresh(): void
    {
        self::$nonce = null;
    }

    public static function mode(): string
    {
        $mode = (string) config('security.csp.mode', 'report');

        return in_array($mode, ['off', 'report', 'enforce'], true) ? $mode : 'report';
    }

    /** The whole policy, for this request. */
    public static function policy(Request $request, string $reportUri = '/api/v1/csp-report'): string
    {
        $socket = self::socketHost();

        $directives = [
            "default-src 'self'",
            // Our own files, this request's inline blocks, and the services a page loads code from.
            "script-src 'self' 'nonce-".self::nonce()."' ".implode(' ', (array) config('security.csp.script_hosts', [])),
            "style-src 'self' 'unsafe-inline' ".implode(' ', (array) config('security.csp.style_hosts', [])),
            "font-src 'self' data: ".implode(' ', (array) config('security.csp.style_hosts', [])),
            // Product photos and QR codes are ours or data: URLs; a logo may come from anywhere over https.
            "img-src 'self' data: blob: https:",
            "media-src 'self' data: blob:",
            "connect-src 'self' ".implode(' ', array_filter(array_merge((array) config('security.csp.connect_hosts', []), [$socket]))),
            "frame-src 'self' ".implode(' ', (array) config('security.csp.frame_hosts', [])),
            "worker-src 'self'",
            "manifest-src 'self'",
            "form-action 'self' ".implode(' ', (array) config('security.csp.frame_hosts', [])),
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'self'",
        ];

        if ($reportUri !== '') {
            $directives[] = 'report-uri '.$reportUri;
        }

        return implode('; ', $directives);
    }

    /** Where the live-kitchen socket lives, so the page may open it. */
    private static function socketHost(): string
    {
        $host = (string) config('broadcasting.connections.reverb.options.host');

        if ($host === '' || config('broadcasting.default') !== 'reverb') {
            return '';
        }

        $secure = config('broadcasting.connections.reverb.options.scheme', 'https') === 'https';
        $port = (int) config('broadcasting.connections.reverb.options.port', 443);
        $default = $secure ? 443 : 80;

        return ($secure ? 'wss://' : 'ws://').$host.($port !== $default ? ':'.$port : '');
    }
}
