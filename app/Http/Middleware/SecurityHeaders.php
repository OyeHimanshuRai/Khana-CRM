<?php

namespace App\Http\Middleware;

use App\Support\Csp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser-side hardening applied to every response.
 *
 * The Content-Security-Policy is App\Support\Csp: nonce-based, so this site's
 * own inline scripts run and an injected one does not. It is sent as
 * Report-Only until CSP_MODE=enforce - see config/security.php. Output escaping
 * (e() everywhere, markdown with html stripped) is still the first wall.
 *
 * Headers a controller already set are left alone: the email preview sets its
 * own framing rules.
 */
class SecurityHeaders
{
    /** @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        // A new nonce for every request, before any view is rendered.
        Csp::fresh();

        $response = $next($request);

        $defaults = [
            // Stops a pasted-in upload being re-interpreted as a script.
            'X-Content-Type-Options' => 'nosniff',
            // Nobody else may frame the admin (clickjacking).
            'X-Frame-Options' => 'SAMEORIGIN',
            // Do not leak order and customer URLs to third-party links.
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The scanner needs the camera and the shop map needs location.
            // Nothing here uses the microphone or USB; Razorpay's checkout frame may use the payment sheet.
            'Permissions-Policy' => 'camera=(self), geolocation=(self), microphone=(), usb=(), payment=(self "https://api.razorpay.com")',
            // Razorpay opens its bank/card window as a popup and must keep talking to it; same-origin left it blank.
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
            /*
             | The parts of a Content Security Policy that cost nothing: no
             | plugins, no <base> tag rewriting every relative link to
             | somebody else's server, and nobody outside framing a page
             | (the modern form of X-Frame-Options above). Script and style
             | sources are not restricted yet - the screens still carry
             | inline scripts, and a policy that broke the till would be
             | switched off within the hour.
             */
            'Content-Security-Policy' => "object-src 'none'; base-uri 'self'; frame-ancestors 'self'",
        ];

        // Only over HTTPS: sending it on plain HTTP is ignored, and on a dev
        // box that later gets a certificate it would pin the wrong thing.
        if ($request->isSecure() && app()->isProduction()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        /*
         | The full policy, for pages only (an API answer or an image has nothing to run). A response that already
         | chose its own Content-Security-Policy keeps it - the email preview does.
         */
        $isPage = str_contains((string) $response->headers->get('Content-Type'), 'text/html');
        $mode = Csp::mode();

        if ($isPage && ! $response->headers->has('Content-Security-Policy')) {
            if ($mode === 'enforce') {
                $defaults['Content-Security-Policy'] = Csp::policy($request);
            } elseif ($mode === 'report' && ! $response->headers->has('Content-Security-Policy-Report-Only')) {
                $response->headers->set('Content-Security-Policy-Report-Only', Csp::policy($request));
            }
        }

        foreach ($defaults as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
