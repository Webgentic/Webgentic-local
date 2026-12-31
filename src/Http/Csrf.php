<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * CSRF: an Origin check plus a token that must match the session's.
 *
 * SameSite=Lax alone is not enough. This tool is installed beside a website, so another
 * application is often on the same registrable domain. SameSite treats `shop.example.com`
 * and `agent.example.com` as the same site, so a compromised plugin on the website could POST
 * to the approve endpoint with the user's cookie attached. The Origin check covers that, and
 * the token covers a browser that sends no Origin.
 */
final class Csrf
{
    public const HEADER = 'x-wgl-csrf';

    /**
     * @param list<string> $allowedOrigins Usually one: the install's own base URL.
     * @return string|null An error message, or null when the request is acceptable.
     */
    public static function check(Request $request, string $sessionToken, array $allowedOrigins): ?string
    {
        if (!$request->isWrite()) {
            return null;
        }

        $origin = $request->header('origin');

        if ($origin !== '') {
            if (!self::originAllowed($origin, $allowedOrigins)) {
                return 'This request came from ' . $origin . ', which is not this install.';
            }
        } else {
            // No Origin header. Check Referer if there is one. If there is neither, rely on
            // the token alone.
            $referer = $request->header('referer');

            if ($referer !== '') {
                $refererOrigin = self::originOf($referer);

                if ($refererOrigin !== '' && !self::originAllowed($refererOrigin, $allowedOrigins)) {
                    return 'This request came from ' . $refererOrigin . ', which is not this install.';
                }
            }
        }

        // The header only: a token in an address ends up in server logs.
        $submitted = $request->header(self::HEADER);

        if ($submitted === '' || $sessionToken === '' || !hash_equals($sessionToken, $submitted)) {
            return 'This form has expired. Reload the page and try again.';
        }

        return null;
    }

    /**
     * For the two forms that come before there is a session, sign-in and the claim: whether the
     * browser says another website sent this one. A request with no Origin is let through.
     *
     * @param list<string> $allowedOrigins
     */
    public static function fromElsewhere(Request $request, array $allowedOrigins): bool
    {
        $origin = $request->header('origin');

        return strtolower($request->header('sec-fetch-site')) === 'cross-site'
            || ($origin !== '' && !self::originAllowed($origin, $allowedOrigins));
    }

    /** @param list<string> $allowed */
    private static function originAllowed(string $origin, array $allowed): bool
    {
        $normalised = self::normalise($origin);

        foreach ($allowed as $candidate) {
            if ($candidate === '') {
                continue;
            }
            if (hash_equals(self::normalise($candidate), $normalised)) {
                return true;
            }
        }

        return false;
    }

    private static function originOf(string $url): string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $origin = $parts['scheme'] . '://' . $parts['host'];

        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    /**
     * Compare origins by scheme, host and port, ignoring any path.
     *
     * An origin never has a path, so a configured base URL of `https://host/webgentic-local`
     * would otherwise never match the browser's `https://host` and every write would be
     * refused.
     */
    private static function normalise(string $origin): string
    {
        $resolved = self::originOf($origin);

        return strtolower($resolved !== '' ? $resolved : rtrim($origin, '/'));
    }
}
