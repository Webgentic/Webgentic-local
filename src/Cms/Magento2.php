<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

/**
 * Magento 2.
 *
 * The important method is appRoot(). On a standard install the document root is `<app>/pub/`,
 * so the application root is one level above what the web server serves. Versioning `pub/`
 * would leave out `app/design`, `app/code` and `app/etc`, the files a person edits, and
 * would track a large amount of generated static output instead.
 *
 * Sign-in through the CMS is not offered. Magento's admin is a separate application with
 * its own session and permissions, so borrowing it would need an admin controller in a small
 * module of its own. identityUrl() returns null, so on Magento only local
 * accounts can sign in (see INSTALL.md).
 */
final class Magento2 implements AdapterInterface
{
    /** Set by appRoot(), so contentPaths() can look at app/code. */
    private ?string $root = null;

    public function id(): string
    {
        return 'magento2';
    }

    public function label(): string
    {
        return 'Magento 2';
    }

    public function detect(string $docRoot): bool
    {
        // The web server points at the document root, which is normally `pub/`, so look in its
        // parent as well. app/etc/env.php is not inside `pub/` on a standard install.
        $candidates = [$docRoot, dirname($docRoot)];

        foreach ($candidates as $root) {
            if (is_file($root . '/app/etc/env.php') && is_file($root . '/bin/magento')) {
                return true;
            }
        }

        return false;
    }

    public function appRoot(string $docRoot): string
    {
        $this->root = $this->findRoot(rtrim($docRoot, '/\\'));

        return $this->root;
    }

    private function findRoot(string $docRoot): string
    {

        // The common layout: the document root is pub/ and the application root is its parent.
        if (basename($docRoot) === 'pub' && is_file(dirname($docRoot) . '/bin/magento')) {
            return dirname($docRoot);
        }

        // A root-served install (pub/ not used as the document root), or a symlinked layout.
        if (is_file($docRoot . '/bin/magento')) {
            return $docRoot;
        }

        if (is_file(dirname($docRoot) . '/bin/magento')) {
            return dirname($docRoot);
        }

        return $docRoot;
    }

    public function contentPaths(): array
    {
        // Relative to the application root, not the document root. A Magento installed from
        // its source repository keeps its own modules in app/code/Magento; those are Magento's
        // code, not the site's, so app/code is offered one vendor folder at a time without it.
        $paths = ['app/design', 'app/i18n'];
        $code = $this->root === null ? null : $this->root . '/app/code';

        if ($code === null || !is_dir($code . '/Magento')) {
            $paths[] = 'app/code';

            return $paths;
        }

        foreach (glob($code . '/*', GLOB_ONLYDIR) ?: [] as $vendor) {
            if (basename($vendor) !== 'Magento') {
                $paths[] = 'app/code/' . basename($vendor);
            }
        }

        return $paths;
    }

    public function ignorePaths(): array
    {
        // pub/static and pub/media hold generated output and uploads. var/ and generated/ are
        // build artefacts.
        return [
            'pub/static',
            'pub/media',
            'var',
            'generated',
            'vendor',
            'node_modules',
            'app/etc/env.php',
            'app/etc/config.php',
            '.htaccess',
        ];
    }

    public function identityUrl(string $state, string $siteUrl): ?string
    {
        // There is no admin module to sign in through, so Magento installs use local accounts.
        return null;
    }

    public function verifyTicket(array $query, string $secret, int $now, int $ttl): ?Identity
    {
        return null;
    }

    public function afterApply(array $paths): array
    {
        $touchesDesign = false;

        foreach ($paths as $path) {
            if (str_starts_with($path, 'app/design') || str_starts_with($path, 'app/code')) {
                $touchesDesign = true;
                break;
            }
        }

        if (!$touchesDesign) {
            return [];
        }

        // A plain cache flush does not replace a deployed static file. Magento serves
        // pub/static, so a theme edit stays invisible until the static content is rebuilt.
        // setup:upgrade and di:compile are left out on purpose: they are deployment steps, not
        // content steps, and a failure in either can take the shop down.
        return [
            ['php', 'bin/magento', 'cache:flush'],
            ['php', 'bin/magento', 'setup:static-content:deploy', '-f'],
        ];
    }

    /**
     * No preview hook in Magento yet: the drawer shows stylesheets and wording in the browser.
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
