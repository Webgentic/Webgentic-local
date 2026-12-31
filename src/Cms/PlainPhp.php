<?php

declare(strict_types=1);

namespace Webgentic\Local\Cms;

/**
 * The base case: any PHP or static website, with no platform knowledge at all.
 *
 * It detects nothing, matches every site, and is last in the registry. It makes no
 * assumptions about the platform.
 *
 * Its content allow-list is the whole application root minus what DenyList always refuses,
 * because a hand-built site has no convention to narrow it. This is the widest allow-list of
 * any adapter, and `bin/wgl doctor` reports it.
 */
final class PlainPhp implements AdapterInterface
{
    public function id(): string
    {
        return 'plainphp';
    }

    public function label(): string
    {
        return 'Plain PHP or static site';
    }

    public function detect(string $docRoot): bool
    {
        return true;
    }

    public function appRoot(string $docRoot): string
    {
        return rtrim($docRoot, '/\\');
    }

    public function contentPaths(): array
    {
        // A single dot means the application root itself. DenyList still refuses the install's
        // own tree, `.git`, credential files and server configuration.
        return ['.'];
    }

    public function ignorePaths(): array
    {
        return [
            'node_modules',
            'vendor',
            'cache',
            'tmp',
            '.env',
        ];
    }

    public function identityUrl(string $state, string $siteUrl): ?string
    {
        // There is no admin session to borrow, so only local accounts can sign in.
        return null;
    }

    public function verifyTicket(array $query, string $secret, int $now, int $ttl): ?Identity
    {
        return null;
    }

    public function afterApply(array $paths): array
    {
        return [];
    }

    /**
     * No preview hook in a plain PHP site yet: the drawer shows stylesheets and wording in the browser.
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
