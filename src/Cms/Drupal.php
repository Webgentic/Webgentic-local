<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

use JsonException;
use Webgentic\Local\Support\Json;

/**
 * Drupal 10 and 11, composer layout.
 *
 * A Drupal site built from the recommended composer template has two roots. The composer root
 * holds `composer.json`, `vendor/` and the exported configuration; the web server is pointed at
 * a folder inside it, normally `web/`, which holds `core/`, `modules/`, `themes/` and `sites/`.
 * The application root is the composer root, so a version history made at the web root would
 * leave out `vendor/` and `composer.json`, and one made at the composer root without an
 * allow-list would let the agent edit Drupal core and every contributed module.
 *
 * The allow-list is therefore two folders, `modules/custom` and `themes/custom` inside the web
 * root. Everything else a Drupal site is made of (core, contributed code, `vendor/`) is code
 * that composer owns and replaces on the next update, and `sites/` holds the database password
 * in `settings.php`, so nothing under it is ever writable.
 *
 * The web root is not always called `web`. The composer scaffold plugin records where it lives
 * in `composer.json` under `extra.drupal-scaffold.locations.web-root`, and hosts commonly use
 * `docroot` or `public`, so that setting is read rather than assumed.
 *
 * One instance answers for one site. contentPaths(), ignorePaths() and afterApply() take no
 * arguments, so the instance learns where the site is from the last detect() or appRoot() call
 * that recognised a Drupal tree. An instance that has not been asked yet answers for the
 * standard `web/` layout and runs no commands.
 */
final class Drupal implements AdapterInterface
{
    private const DEFAULT_WEB_ROOT = 'web';

    /** composer.json is a few kilobytes; anything past this is not one worth parsing. */
    private const MAX_COMPOSER_JSON_BYTES = 1048576;

    /** The composer root learned from detect() or appRoot(), or null before either has run. */
    private ?string $appRoot = null;

    /**
     * The web root relative to the composer root: `web`, `docroot`, `public`, or an empty
     * string when composer.json declares the composer root itself as the web root.
     */
    private string $webRoot = self::DEFAULT_WEB_ROOT;

    public function id(): string
    {
        return 'drupal';
    }

    public function label(): string
    {
        return 'Drupal';
    }

    public function detect(string $docRoot): bool
    {
        $site = self::locate($docRoot);

        if ($site === null) {
            return false;
        }

        $this->appRoot = $site['app'];
        $this->webRoot = $site['web'];

        return true;
    }

    public function appRoot(string $docRoot): string
    {
        $site = self::locate($docRoot);

        if ($site === null) {
            return rtrim($docRoot, '/\\');
        }

        $this->appRoot = $site['app'];
        $this->webRoot = $site['web'];

        return $site['app'];
    }

    public function contentPaths(): array
    {
        // Custom code only. `sites/` is deliberately not here: settings.php holds the database
        // password, and a path that can reach `sites/default/files` can reach it too.
        return [
            self::join($this->webRoot, 'themes/custom'),
            self::join($this->webRoot, 'modules/custom'),
        ];
    }

    public function ignorePaths(): array
    {
        // Every entry is anchored at the application root, so a bare `node_modules` would miss
        // the ones that matter: each custom theme and module builds its own.
        return [
            'vendor',
            self::join($this->webRoot, 'core'),
            self::join($this->webRoot, 'modules/contrib'),
            self::join($this->webRoot, 'themes/contrib'),
            self::join($this->webRoot, 'profiles/contrib'),
            self::join($this->webRoot, 'libraries'),
            self::join($this->webRoot, 'sites/*/files'),
            self::join($this->webRoot, 'sites/*/private'),
            self::join($this->webRoot, 'sites/*/settings*.php'),
            self::join($this->webRoot, 'sites/*/services*.yml'),
            self::join($this->webRoot, 'themes/custom/*/node_modules'),
            self::join($this->webRoot, 'modules/custom/*/node_modules'),
            // Drupal's recommended place for private files is beside the web root, not in it.
            'private',
            'node_modules',
            '.env',
        ];
    }

    public function identityUrl(string $state, string $siteUrl): ?string
    {
        // Signing in through a Drupal admin session would need a small module on the site to
        // assert who the administrator is. There is none, so Drupal installs use the local
        // accounts created from the command line.
        return null;
    }

    public function verifyTicket(array $query, string $secret, int $now, int $ttl): ?Identity
    {
        return null;
    }

    /**
     * Rebuild Drupal's caches so a change to a Twig template, a library or a module's YAML
     * shows up. Drupal caches rendered markup, discovered libraries and service definitions,
     * so a saved file can look unchanged until `drush cr` runs.
     *
     * Returns an empty list when there is nothing to run: the command exists only if drush is
     * installed in the site's own `vendor/bin`, and the adapter does not look for a drush on
     * the PATH, because that one may belong to another site or another Drupal version. It also
     * returns nothing until detect() or appRoot() has located the site, since without a root
     * there is no `vendor/bin` to look in. The caller runs the command with the application
     * root as its working directory, which is why the path is relative.
     *
     * Every content path is code or markup that Drupal caches, so the changed paths do not
     * narrow the answer.
     */
    public function afterApply(array $paths): array
    {
        if ($this->appRoot === null || !is_file($this->appRoot . '/vendor/bin/drush')) {
            return [];
        }

        return [
            ['vendor/bin/drush', 'cr'],
        ];
    }

    /**
     * Find the composer root and web root for a document root, or null when it is not Drupal.
     *
     * Two entry points are accepted, because web servers are pointed at both: the composer
     * root itself (the web root is a folder below it) and the web root (the composer root is
     * its parent). Core's own `Drupal.php` is the identity check; composer.json alone proves
     * nothing, since half the PHP world has one.
     *
     * @return array{app: string, web: string}|null
     */
    private static function locate(string $docRoot): ?array
    {
        $docRoot = rtrim($docRoot, '/\\');

        if ($docRoot === '') {
            return null;
        }

        if (is_file($docRoot . '/composer.json')) {
            $web = self::declaredWebRoot($docRoot . '/composer.json') ?? self::DEFAULT_WEB_ROOT;

            if (is_file($docRoot . '/' . self::join($web, 'core/lib/Drupal.php'))) {
                return ['app' => $docRoot, 'web' => $web];
            }
        }

        $parent = rtrim(dirname($docRoot), '/\\');
        $name = basename($docRoot);

        // The folder's own name goes into the allow-list, so a name that is not a plain folder
        // name (dots, glob characters, separators) is refused rather than trusted.
        if (
            $parent !== ''
            && self::isPlainPath($name)
            && is_file($parent . '/composer.json')
            && is_file($docRoot . '/core/lib/Drupal.php')
        ) {
            return ['app' => $parent, 'web' => $name];
        }

        return null;
    }

    /**
     * The web root composer.json declares, `''` when it declares the composer root itself, and
     * null when it declares nothing usable.
     *
     * The value comes from a file the site owner controls, and it ends up in the write
     * allow-list. `../elsewhere` would move the allow-list out of the application, so any
     * value that is not a plain relative folder path is treated as not declared.
     */
    private static function declaredWebRoot(string $composerJson): ?string
    {
        $raw = @file_get_contents($composerJson, false, null, 0, self::MAX_COMPOSER_JSON_BYTES);

        if (!is_string($raw)) {
            return null;
        }

        // Some editors save a UTF-8 byte order mark, which json_decode refuses.
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;

        try {
            $data = Json::decodeObject($raw);
        } catch (JsonException) {
            return null;
        }

        $extra = $data['extra'] ?? null;
        $scaffold = is_array($extra) ? ($extra['drupal-scaffold'] ?? null) : null;
        $locations = is_array($scaffold) ? ($scaffold['locations'] ?? null) : null;
        $declared = is_array($locations) ? ($locations['web-root'] ?? null) : null;

        if (!is_string($declared)) {
            return null;
        }

        $declared = trim(str_replace('\\', '/', $declared));

        while (str_starts_with($declared, './')) {
            $declared = substr($declared, 2);
        }

        // An absolute path is not a folder inside this application, and trimming its leading
        // slash would quietly turn `/var/www/html` into the relative `var/www/html`.
        if (str_starts_with($declared, '/')) {
            return null;
        }

        $declared = rtrim($declared, '/');

        if ($declared === '' || $declared === '.') {
            return '';
        }

        return self::isPlainPath($declared) ? $declared : null;
    }

    /**
     * True for one or more folder names joined by `/`, each starting with a letter, digit or
     * underscore, so `..`, `.`, hidden folders, absolute paths and glob characters never pass.
     */
    private static function isPlainPath(string $path): bool
    {
        $segment = '[A-Za-z0-9_][A-Za-z0-9._-]*';

        return preg_match('~^' . $segment . '(?:/' . $segment . ')*$~D', $path) === 1;
    }

    /** Join a path onto the web root, which is empty when the composer root is the web root. */
    private static function join(string $webRoot, string $path): string
    {
        return $webRoot === '' ? $path : $webRoot . '/' . $path;
    }

    /**
     * No preview hook in Drupal yet: the drawer shows stylesheets and wording in the browser.
     */
    public function previewRoots(array $paths): array
    {
        return [];
    }

    /** Its own code is not in the record of the site here, so a changed file is never called an update. */
    public function updatesIn(array $files, \Closure $was, \Closure $now): array
    {
        return [];
    }
}
