<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use Webgentic\Local\Support\Json;
use Webgentic\Local\Support\Random;

/**
 * WordPress.
 *
 * Sign-in through WordPress is a handshake, not an include. Loading `wp-load.php` from our web
 * tier to call `wp_get_current_user()` would give the web tier the database credentials in
 * `wp-config.php`. Instead WordPress states who the user is from inside itself, through the
 * mu-plugin in `cms/wordpress-mu-plugin/`, and we verify a signed ticket. See Auth\CmsHandshake.
 */
final class WordPress implements AdapterInterface
{
    public function id(): string
    {
        return 'wordpress';
    }

    public function label(): string
    {
        return 'WordPress';
    }

    public function detect(string $docRoot): bool
    {
        // wp-config.php may sit one level above the document root, a layout WordPress itself
        // documents, so check both places. Also require wp-includes, so a stray wp-config.php
        // backup on another kind of site does not match.
        $hasConfig = is_file($docRoot . '/wp-config.php')
            || is_file(dirname($docRoot) . '/wp-config.php');

        return $hasConfig && is_dir($docRoot . '/wp-includes');
    }

    public function appRoot(string $docRoot): string
    {
        return $docRoot;
    }

    public function contentPaths(): array
    {
        // Themes, mu-plugins, plugins and languages: where a person edits a WordPress site.
        // wp-admin, wp-includes and the root PHP files are left out on purpose. A core edit is
        // lost on the next WordPress update, and ordinary requests do not need one.
        return [
            'wp-content/themes',
            'wp-content/mu-plugins',
            'wp-content/plugins',
            'wp-content/languages',
        ];
    }

    public function ignorePaths(): array
    {
        return [
            'wp-content/uploads',
            'wp-content/cache',
            'wp-content/upgrade',
            'wp-content/backups',
            'wp-content/w3tc-config',
            'wp-content/advanced-cache.php',
            'wp-content/object-cache.php',
            'wp-content/debug.log',
            'wp-content/et-cache',
            // A database kept in a file (the SQLite plugin's folder): customers and orders.
            // Never part of the record of the site, and a sale is not an edit made outside.
            'wp-content/database',
            'wp-config.php',
            '.htaccess',
            'node_modules',
            'vendor',
        ];
    }

    public function identityUrl(string $state, string $siteUrl): ?string
    {
        return rtrim($siteUrl, '/')
            . '/wp-admin/admin-post.php?action=wgl_signin&state=' . urlencode($state);
    }

    public function verifyTicket(array $query, string $secret, int $now, int $ttl): ?Identity
    {
        $ticket = $query['ticket'] ?? '';

        if ($ticket === '' || $secret === '') {
            return null;
        }

        return self::verifySignedTicket($ticket, $secret, $now, $ttl);
    }

    public function afterApply(array $paths): array
    {
        // The runner skips this when WP-CLI is not installed. A theme or plugin edit can leave
        // a stale object cache showing the old markup.
        return [
            ['wp', 'cache', 'flush'],
        ];
    }

    /**
     * Verify a `<base64url(json)>.<base64url(hmac)>` ticket.
     *
     * It is static and takes the clock as an argument, so it can be shared and tested.
     *
     *  - The signature is compared with hash_equals, not ===.
     *  - The expiry is checked against our clock ($now), not the sender's.
     *  - A ttl ceiling refuses a ticket that claims a far-future expiry.
     *  - The signed state is returned, not trusted. The caller must match it against its own
     *    record and accept it only once.
     */
    public static function verifySignedTicket(string $ticket, string $secret, int $now, int $ttl): ?Identity
    {
        $parts = explode('.', $ticket);

        if (count($parts) !== 2) {
            return null;
        }

        [$payloadPart, $signaturePart] = $parts;

        $payload = Random::base64UrlDecode($payloadPart);
        $signature = Random::base64UrlDecode($signaturePart);

        if ($payload === '' || $signature === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $payload, $secret, true);

        if (!hash_equals($expected, $signature)) {
            return null;
        }

        try {
            $claims = Json::decodeObject($payload);
        } catch (\JsonException) {
            return null;
        }

        $exp = isset($claims['exp']) && is_int($claims['exp']) ? $claims['exp'] : 0;

        if ($exp <= $now || $exp > $now + $ttl) {
            return null;
        }

        $uid = isset($claims['uid']) && is_scalar($claims['uid']) ? (string) $claims['uid'] : '';
        $email = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : '';

        if ($uid === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $name = isset($claims['name']) && is_string($claims['name']) ? $claims['name'] : $email;

        $state = isset($claims['state']) && is_string($claims['state']) ? $claims['state'] : '';

        return new Identity($uid, strtolower($email), $name, $state);
    }

    /**
     * Mint a ticket as the plugin does, so the test suite can prove the handshake offline;
     * in production the mu-plugin does this inside WordPress, where the capability check is.
     *
     * @param array<string, mixed> $claims
     */
    public static function mintTicket(array $claims, string $secret): string
    {
        $payload = Json::encode($claims);

        return Random::base64Url($payload)
            . '.' . Random::base64Url(hash_hmac('sha256', $payload, $secret, true));
    }

    /**
     * The theme folders the change touches. The bridge plugin renders a preview from a copy of
     * the active theme (and its parent); plugins load too early in WordPress to be swapped, so a
     * plugin file shows after approval.
     */
    public function previewRoots(array $paths): array
    {
        $roots = [];

        foreach ($paths as $path) {
            if (
                preg_match('#^wp-content/themes/([A-Za-z0-9._-]+)/#', str_replace('\\', '/', $path), $match) === 1
                && $match[1] !== '.' && $match[1] !== '..'
            ) {
                $roots['wp-content/themes/' . $match[1]] = true;
            }
        }

        return array_keys($roots);
    }

    /** WordPress's own files in the root. index.php is left out: releases do not change it, people do. */
    private const CORE_ROOT_FILES = [
        'license.txt', 'readme.html', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php',
        'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php',
        'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
    ];

    /** A file written longer than this before or after the one that states the version is not counted with it. */
    private const UPDATE_SECONDS = 600;

    public function updatesIn(array $files, \Closure $was, \Closure $now): array
    {
        $groups = [];

        foreach (array_keys($files) as $path) {
            $path = (string) $path;

            if (preg_match('#^(?:wp-admin|wp-includes)/.#', $path) === 1 || in_array($path, self::CORE_ROOT_FILES, true)) {
                $groups['core'][] = $path;
            } elseif (preg_match('#^wp-content/(plugins|themes)/([^/]+)/.#', $path, $m) === 1) {
                $groups[$m[1] . '/' . $m[2]][] = $path;
            } elseif (preg_match('#^wp-content/languages/((?:plugins/|themes/)?[^/]+?)(?:-[0-9a-f]{32}\.json|\.l10n\.php|\.po|\.mo)$#', $path, $m) === 1) {
                $groups['languages/' . $m[1]][] = $path;
            }
        }

        $out = [];

        foreach ($groups as $group => $paths) {
            $kind = explode('/', (string) $group)[0];
            $found = null;

            // The one file that states the version: it is among the changed ones, or this is no update.
            foreach ($paths as $path) {
                $states = match ($kind) {
                    'core' => $path === 'wp-includes/version.php',
                    'plugins' => substr_count($path, '/') === 3 && str_ends_with($path, '.php'),
                    'themes' => substr_count($path, '/') === 3 && str_ends_with($path, '/style.css'),
                    default => str_ends_with($path, '.po'),
                };

                if (!$states || ($after = self::statedIn($kind, $now($path))) === null) {
                    continue;
                }

                $before = self::statedIn($kind, $was($path));

                if ($before !== null && version_compare($after[1], $before[1], '>')) {
                    $found = [$after[0], $files[$path], $before[1], $after[1]];
                    break;
                }
            }

            if ($found === null) {
                continue;
            }

            $out[] = [
                'kind' => ['core' => 'core', 'plugins' => 'plugin', 'themes' => 'theme'][$kind] ?? 'translations',
                'name' => $found[0],
                'from' => $found[2],
                'to' => $found[3],
                'files' => array_values(array_filter($paths, static fn (string $p): bool => $files[$p] > 0 && abs($files[$p] - $found[1]) <= self::UPDATE_SECONDS)),
            ];
        }

        return $out;
    }

    /**
     * The name and version a file states about its plugin, theme, translation or WordPress itself.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function statedIn(string $kind, ?string $text): ?array
    {
        $text = substr((string) $text, 0, 8192);
        $one = static fn (string $pattern): string => preg_match($pattern, $text, $m) === 1 ? trim($m[1]) : '';

        if ($kind === 'core') {
            $name = 'WordPress';
            $version = $one('/^\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]/m');
        } elseif ($kind === 'languages') {
            // Only what translate.wordpress.org wrote: a translation made on the site is a person's work.
            $name = 'translations';
            $version = str_contains($text, 'X-Generator: GlotPress') ? str_replace([' ', ':'], ['.', '.'], $one('/^"PO-Revision-Date: (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)/m')) : '';
            $version = str_replace('-', '.', $version);
        } else {
            $name = $one('/^[ \t\/*#@]*' . ($kind === 'plugins' ? 'Plugin' : 'Theme') . ' Name:(.*)$/mi');
            $version = $one('/^[ \t\/*#@]*Version:(.*)$/mi');
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags($name)));

        return $name === '' || preg_match('/^\d[0-9A-Za-z.+-]{0,30}/', $version, $m) !== 1 ? null : [mb_strimwidth($name, 0, 40, ''), rtrim($m[0], '.')];
    }
}
