<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

/**
 * What a CMS adapter must implement. The core never names a CMS; it asks the registry.
 *
 * Do not confuse appRoot() with the document root. On Magento 2 the document root is `pub/`,
 * one level inside the application root. Versioning or allow-listing `pub/` would leave out
 * `app/design`, `app/code` and `app/etc`, which are the files a person edits. Drupal's `web/`,
 * Symfony's and Laravel's `public/` and a WordPress subdirectory install have the same shape.
 */
interface AdapterInterface
{
    /** Stable machine id, stored in the install row. */
    public function id(): string;

    /** What a human sees in the UI. */
    public function label(): string;

    /**
     * Does this adapter recognise the site at $docRoot?
     *
     * Tried in registry order; PlainPhp matches always and is last.
     */
    public function detect(string $docRoot): bool;

    /**
     * The application root, given the document root.
     *
     * Equal to the document root for WordPress and plain PHP; one level up for Magento 2.
     * The git repository, the write allow-list and the CMS lookup all use this one answer.
     */
    public function appRoot(string $docRoot): string;

    /**
     * The write allow-list: directories and files the agent may change, relative to the
     * application root. Only these paths are writable; everything else is refused.
     *
     * @return list<string>
     */
    public function contentPaths(): array;

    /**
     * What git must not track: generated output, caches, uploads, vendored code.
     *
     * Tracking generated output buries the files a person edits and makes every commit noisy.
     *
     * @return list<string>
     */
    public function ignorePaths(): array;

    /**
     * Where to send the browser to have the CMS assert who it is, or null when this platform
     * has no admin session to borrow.
     *
     * @param string $state The single-use state value we created.
     * @param string $siteUrl The site's own base URL.
     */
    public function identityUrl(string $state, string $siteUrl): ?string;

    /**
     * Verify what that route handed back, or null if it does not verify.
     *
     * Verification covers the HMAC and the expiry only. The caller checks that the state is ours
     * and has not been used before, because the adapter does not store state.
     *
     * @param array<string, string> $query  The callback's query parameters.
     * @param string                $secret The shared secret from config.
     * @param int                   $now    Our clock, never the asserting side's.
     * @param int                   $ttl    Seconds a ticket stays valid.
     */
    public function verifyTicket(array $query, string $secret, int $now, int $ttl): ?Identity;

    /**
     * Platform commands to run after files change, as argument arrays.
     *
     * A write may not show on the site until the platform is told. On Magento a plain cache
     * flush does not replace a deployed static file, so that knowledge lives here, not in the
     * core.
     *
     * @param list<string> $paths Changed paths, relative to the application root.
     * @return list<list<string>> Commands as argv arrays, never as one concatenated string.
     */
    public function afterApply(array $paths): array;

    /**
     * The folders the site can render a preview of, before approval, for the given changed paths.
     *
     * A preview is a private copy of each folder with the waiting change in it. The site reads
     * that copy instead of its own folder for the owner's browser only, through a hook in the
     * CMS (for WordPress, the bridge plugin swaps the active theme). An adapter without such a
     * hook returns nothing, and the drawer shows what it can in the browser: stylesheets and
     * wording.
     *
     * @param list<string> $paths Changed paths, relative to the application root.
     * @return list<string> Folders relative to the application root, each one a whole unit the
     *                      site can read from somewhere else (a WordPress theme).
     */
    public function previewRoots(array $paths): array;

    /**
     * Where the CMS itself, a plugin, a theme or its translations went to a newer version, and
     * which of these changed files changed at that time. Decided by the version (or date) each one
     * states: it must be newer on disk than in the last commit. A file written at another time,
     * before or after, or with no time, is left out: where it lies does not say who changed it.
     *
     * @param array<string, int>       $files Changed paths, relative to the application root, and
     *                                        when each was last written (0 when it is gone).
     * @param \Closure(string): ?string $was   The file's start as last committed, or null.
     * @param \Closure(string): ?string $now   The file's start on disk, or null.
     * @return list<array{kind: string, name: string, from: string, to: string, files: list<string>}> kind is core, plugin,
     *                                        theme or translations.
     */
    public function updatesIn(array $files, \Closure $was, \Closure $now): array;
}
