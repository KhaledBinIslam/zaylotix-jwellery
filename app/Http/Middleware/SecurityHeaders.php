<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline hardening headers on every response - cheap, has no effect on
 * legitimate use, and closes off clickjacking/MIME-sniffing/referrer-leak
 * classes of issue that a reverse proxy config alone often forgets to set.
 *
 * Also the Content-Security-Policy: a fresh 128-bit nonce per request is
 * handed to Laravel's Vite helper (so every @vite tag carries it), and the
 * layout reads the same value via Vite::cspNonce() for its two inline
 * scripts (theme bootstrap, Ziggy @routes). See
 * docs/jewellery/13_PRODUCTION_CHECKLIST.md section 6 for the per-directive reasoning.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        Vite::useCspNonce($nonce);

        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), geolocation=(), microphone=()');

        $header = filter_var(config('app.csp_report_only', false), FILTER_VALIDATE_BOOL)
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';
        $response->headers->set($header, $this->policy(Vite::cspNonce() ?? $nonce));

        // HSTS only where it is provably right: a real HTTPS request in production. Sending it over plain HTTP is
        // ignored by browsers anyway, and sending it from a dev/staging host would pin that host to HTTPS.
        if ($request->isSecure() && app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Bug found live, twice: first on /app/* (a restaurant order's "add
        // item" POST followed by an Inertia partial reload could come back
        // with the pre-add state), then again on the PUBLIC /login page -
        // reached directly, it rendered as raw JSON instead of the page: the
        // browser's own HTTP cache replayed an earlier Inertia XHR JSON
        // response for a later real navigation. No route here benefits from
        // browser caching, so this applies to every response; static files
        // never reach this middleware in production.
        $response->headers->set('Cache-Control', 'no-store, must-revalidate');

        // Only the public home page ("/") is meant for search engines; sign-in forms and the signed-in areas are not.
        if ($request->is('login', 'admin', 'admin/*', 'app', 'app/*')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        $dev = $this->viteDevOrigin();
        $devWs = $dev ? preg_replace('#^http#', 'ws', $dev) : null;

        // style-src keeps 'unsafe-inline' on purpose: the Vue templates use static style="..." attributes in ~70
        // components (Vue may hoist static markup and insert it via innerHTML, i.e. parsed style attributes, which a
        // nonce cannot cover), and Inertia's progress bar injects its own <style> element without a nonce. Inline
        // style cannot execute script; script-src stays strictly nonce-based. Google Fonts CSS/fonts are loaded by the
        // layout, so their two origins are allowed for style/font only.
        $directives = [
            'default-src' => ["'self'"],
            'script-src' => array_filter(["'self'", "'nonce-{$nonce}'", $dev]),
            'style-src' => array_filter(["'self'", "'unsafe-inline'", 'https://fonts.googleapis.com', $dev]),
            'img-src' => ["'self'", 'data:', 'blob:'],
            'font-src' => ["'self'", 'https://fonts.gstatic.com', 'data:'],
            'connect-src' => array_filter(["'self'", $dev, $devWs]),
            'frame-ancestors' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'object-src' => ["'none'"],
        ];

        return implode('; ', array_map(fn ($k, $v) => $k.' '.implode(' ', $v), array_keys($directives), $directives));
    }

    /** The Vite dev server's origin - only in a local environment while `npm run dev` has written public/hot. */
    private function viteDevOrigin(): ?string
    {
        if (! app()->isLocal()) {
            return null;
        }
        $hot = public_path('hot');
        if (! is_file($hot)) {
            return null;
        }
        $url = trim((string) file_get_contents($hot));
        $parts = parse_url($url);
        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[') ? "[{$parts['host']}]" : $parts['host'];

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
