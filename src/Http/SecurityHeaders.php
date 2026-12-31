<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * Response headers applied to everything the application serves.
 *
 * They are set here and in the shipped Apache and nginx configs. The server configs cover
 * static files and requests that never reach PHP. These cover installs where the application
 * runs behind a server configured by hand, without the shipped files.
 */
final class SecurityHeaders
{
    /**
     * @param bool         $secure         The request came over HTTPS.
     * @param list<string> $frameAncestors Origins allowed to show the interface in a frame: the
     *                                     website's own address, for the drawer on its pages.
     *                                     Empty means nobody may frame it.
     * @return array<string, string>
     */
    public static function all(bool $secure, array $frameAncestors = []): array
    {
        $ancestors = self::ancestors($frameAncestors);
        // The full page shows the website in a frame: the site's own addresses, and no others.
        $sites = array_values(array_diff($ancestors, ["'self'"]));

        $headers = [
            // No inline script and no eval. The UI's scripts are files from this origin and
            // need neither. Inline styles are allowed because the diff view sets a few style
            // attributes, and a nonce for styles would add complexity for little gain.
            'Content-Security-Policy' => implode('; ', array_filter([
                "default-src 'self'",
                "script-src 'self'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data:",
                // The browser makes requests to this origin only.
                "connect-src 'self'",
                $sites === [] ? '' : "frame-src 'self' " . implode(' ', $sites),
                "font-src 'self'",
                "object-src 'none'",
                "base-uri 'none'",
                "form-action 'self'",
                // Framed only by the website it edits, for the drawer on the site's own pages.
                // Any other site that framed it could trick a person into clicking "Approve".
                'frame-ancestors ' . ($ancestors === [] ? "'none'" : implode(' ', $ancestors)),
            ])),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The microphone for this origin alone, for Dictate. The browser still asks the person.
            'Permissions-Policy' => 'camera=(), geolocation=(), microphone=(self), usb=(), payment=()',
            // A diff, a plan and a change log are not for a shared cache.
            'Cache-Control' => 'no-store, max-age=0',
        ];

        // X-Frame-Options cannot name an origin. Browsers that know CSP ignore it when
        // frame-ancestors is set, and the old ones that do not would refuse the drawer, so it is
        // sent only when nobody may frame the interface.
        if ($ancestors === []) {
            $headers['X-Frame-Options'] = 'DENY';
        }

        if ($secure) {
            // Only over HTTPS, because browsers ignore HSTS sent over plain HTTP. The lifetime
            // is one week, not a year, so a hostname set up wrongly is not pinned for long.
            $headers['Strict-Transport-Security'] = 'max-age=604800';
        }

        return $headers;
    }

    /**
     * Keep only 'self' and well-formed origins (scheme, host and optional port, nothing else), so a typo
     * in the config cannot widen the policy to a wildcard or a whole scheme.
     *
     * @param list<string> $origins
     * @return list<string>
     */
    public static function ancestors(array $origins): array
    {
        $clean = [];

        foreach ($origins as $origin) {
            $origin = rtrim(trim((string) $origin), '/');

            if ($origin === "'self'") {
                $clean[$origin] = true;

                continue;
            }

            if (preg_match('#^https?://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:[0-9]{1,5})?$#iD', $origin) === 1) {
                $clean[strtolower($origin)] = true;
            }
        }

        return array_keys($clean);
    }
}
