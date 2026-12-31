<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use Webgentic\Local\Cms\AdapterInterface;

/**
 * Decides which paths the agent may read or write. This class holds the rules; other code
 * applies them.
 *
 * The agent has file tools only (read, search, edit, write) and no shell, so only paths are
 * judged. The rules are applied in four places:
 *
 *   1. `bin/wgl-guard`, before every file tool call in a turn.
 *   2. `Change\Stage`, when it copies a live file into the staging directory.
 *   3. `Change\Applier` and `Change\Reverter`, when a change reaches the live site. They do not
 *      trust the staged files.
 *   4. The permission rules passed to the CLI, which the bridge builds from patterns().
 *
 * Writes use an allow-list: a path is writable only if the CMS adapter names its folder, and it
 * is checked after realpath(), so a symlink cannot lead out of that folder. Two pattern lists
 * (credentials, and server configuration that may be read but not changed) refuse a file even
 * inside an allowed folder. Reads are judged differently: see mayRead().
 */
final class DenyList
{
    /**
     * Directory names refused anywhere in a path, at any depth, regardless of the allow-list.
     *
     * @var list<string>
     */
    private const DENIED_SEGMENTS = [
        '.git',
        '.svn',
        '.hg',
        '.ssh',
        '.aws',
        '.gnupg',
        '.docker',
        '.claude',
        '.config',
        'node_modules',
    ];

    /**
     * File-name patterns that are never readable and never writable. A pattern without a slash
     * is matched against every segment of the path; one with a slash is matched against the end
     * of the path, so 'app/etc/env.php' means that file under any application root. `*` matches
     * any run of characters, case is ignored.
     *
     * @var list<string>
     */
    private const NO_ACCESS_PATTERNS = [
        '.env', '.env.*', '*.pem', '*.key', '*.p12', '*.pfx',
        'id_rsa*', 'id_ed25519*', 'id_ecdsa*',
        'auth.json', 'credentials.json', '.credentials.json',
        '.htpasswd', '.netrc', '.git-credentials', '.npmrc', '.my.cnf', '.pgpass',
        // The CLI's settings hold the key of an Anthropic Console sign-in.
        '.claude.json*',
        'wp-config.php', 'app/etc/env.php',
        'sites/*/settings.php', 'sites/*/settings.*.php', 'configuration.php',
        'webgentic-local-*',
        // Database dumps and database files: a copy of the site's data, often with passwords.
        '*.sql', '*.sql.gz', '*.sql.bz2', '*.dump', '*.sqlite', '*.sqlite3', '*.db',
        // Old copies of the files above (wp-config.php.bak, old-wp-config.php, .env_old, a
        // Magento 1 app/etc/local.xml, app/etc/env_old.php) and of anything else: a backup is a
        // copy with nobody watching it.
        // "*wp-config*.php*", not "wp-config*": a plugin folder can be named after wp-config.
        '*wp-config*.php*', '.env*', 'app/etc/env.php*', 'app/etc/env*.php', 'app/etc/local.xml', 'app/etc/local.xml*',
        'configuration.php*', '*.bak', '*.old', '*.orig', '*.save', '*.swp', '*.backup', '*~',
    ];

    /**
     * Refused to an AI app connected over MCP, on top of the list above. Logs carry customers'
     * names, addresses and orders. Webgentic's own AI may still read them to find a fault the
     * owner asked about; an app holding a key may not.
     */
    private const MCP_ONLY_PATTERNS = ['*.log', '*.log.*', 'error_log', '*_log', '*errorlog', '*errorlog.*'];

    /**
     * Server configuration: readable, so the agent can understand the site, but never
     * writable, because a changed rewrite rule or PHP setting is not a content change.
     *
     * @var list<string>
     */
    private const READ_ONLY_PATTERNS = ['.htaccess', '.user.ini', 'php.ini', 'web.config'];
    /**
     * Database tables that must never be written. The agent has no SQL tool; DataRules reads this
     * list for SQL in the code a change adds, with any table prefix, and
     * `tests/Unit/DenyListTest.php` asserts that every entry is still present.
     *
     * @var list<string>
     */
    public const PROTECTED_TABLES = [
        // WordPress / WooCommerce.
        'wp_users', 'wp_usermeta', 'wp_wc_orders', 'wp_wc_order_stats',
        'wp_woocommerce_order_items', 'wp_woocommerce_order_itemmeta',
        'wp_wc_customer_lookup', 'wp_wc_order_product_lookup', 'wp_wc_tax_rate_classes',
        'wp_woocommerce_tax_rates', 'wp_woocommerce_shipping_zone_methods',
        'wp_wc_orders_meta', 'wp_wc_order_addresses', 'wp_wc_order_operational_data', 'wp_woocommerce_payment_tokens',
        'wp_woocommerce_payment_tokenmeta', 'wp_woocommerce_tax_rate_locations', 'wp_woocommerce_shipping_zones',
        'wp_woocommerce_shipping_zone_locations',
        // Magento.
        'sales_order', 'sales_order_item', 'sales_order_payment', 'sales_order_grid',
        'sales_invoice', 'sales_creditmemo', 'quote', 'quote_item', 'quote_payment',
        'customer_entity', 'customer_address_entity', 'customer_grid_flat',
        'tax_calculation', 'tax_calculation_rate', 'tax_calculation_rule', 'tax_class',
        'salesrule', 'catalogrule', 'catalog_product_entity_decimal',
        'core_config_data', 'admin_user', 'admin_passwords', 'oauth_token',
        'sales_order_address', 'sales_payment_transaction', 'quote_address', 'authorization_role', 'authorization_rule',
        // Drupal and Drupal Commerce.
        'users_field_data', 'users_data', 'user__roles', 'commerce_order', 'commerce_order_item', 'commerce_payment',
        'commerce_payment_method',
    ];

    /** @var list<string> Absolute, realpath-resolved roots the agent may write under. */
    private array $allowedRoots;

    /** @var list<string> Absolute, realpath-resolved roots refused even inside an allowed one. */
    private array $blockedRoots;

    /** @var list<string> Resolved roots handed to the AI, longest first. Patterns without a slash judge the part below. */
    private array $handedRoots;

    /**
     * @param list<string> $allowedRoots Absolute paths from the CMS adapter's content list.
     * @param list<string> $blockedRoots The install's own tree: data dir, stage, credentials.
     * @param string|null  $appRoot      When given, a pattern without a slash is matched only on the
     *                                   part of a path below it, so the name of a folder above the site
     *                                   ("webgentic-local-staging") cannot refuse the whole site.
     * @param list<string> $turnRoots    This turn's staging copy and files folder, judged the same
     *                                   way. Only bin/wgl-guard has them. Being listed here
     *                                   allows nothing by itself.
     */
    public function __construct(array $allowedRoots, array $blockedRoots = [], ?string $appRoot = null, array $turnRoots = [])
    {
        $handed = array_filter([$appRoot, ...$turnRoots], static fn (?string $root): bool => $root !== null && trim($root) !== '');
        $this->handedRoots = array_values(array_map([self::class, 'resolveRoot'], $handed));
        usort($this->handedRoots, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        // Resolve the roots, not just normalise them. isInside() compares strings, so a root
        // given as a symlink or a Windows 8.3 short name (sys_get_temp_dir() returns one) would
        // never match a candidate path that realpath() has already expanded.
        $this->allowedRoots = array_values(array_filter(array_map(
            [self::class, 'resolveRoot'],
            $allowedRoots
        )));
        $this->blockedRoots = array_values(array_filter(array_map(
            [self::class, 'resolveRoot'],
            $blockedRoots
        )));
    }

    /** @var array<string, true> Single files that are not to be read, resolved. */
    private array $unread = [];

    /**
     * The same rules, and these files under the roots handed to the AI are not read either:
     * the ones SecretScanner::credentialFiles() found to hold a password.
     *
     * @param list<string> $relative Paths from a root.
     */
    public function alsoUnread(array $relative): self
    {
        $with = clone $this;

        foreach ($this->handedRoots as $root) {
            foreach ($relative as $path) {
                $with->unread[self::resolveRoot($root . '/' . ltrim($path, '/'))] = true;
            }
        }

        return $with;
    }

    /**
     * The same rules for putting an earlier version back. Undo is the owner's act and shows the
     * AI nothing, so a file that has since come to hold a password can still be restored.
     */
    public function forUndo(): self
    {
        $with = clone $this;
        $with->unread = [];

        return $with;
    }

    /** A root, resolved with realpath when it exists, and normalised either way. */
    private static function resolveRoot(string $path): string
    {
        return self::resolve($path) ?? self::normalise($path);
    }

    /**
     * Build the deny-list for an install.
     *
     * @param string       $appRoot   The application root from the adapter, not the document root.
     * @param list<string> $ownPaths  Paths belonging to the install itself.
     */
    public static function forInstall(
        AdapterInterface $adapter,
        string $appRoot,
        array $ownPaths = []
    ): self {
        $appRoot = self::normalise($appRoot);
        $allowed = [];

        foreach ($adapter->contentPaths() as $relative) {
            $allowed[] = $relative === '.' ? $appRoot : $appRoot . '/' . trim($relative, '/');
        }

        return new self($allowed, $ownPaths, $appRoot);
    }

    /** @return list<string> */
    public function allowedRoots(): array
    {
        return $this->allowedRoots;
    }

    /** @return list<string> */
    public function blockedRoots(): array
    {
        return $this->blockedRoots;
    }

    /**
     * May the agent write to this path?
     *
     * $path does not have to exist, because a new file is the normal case. The path is resolved
     * from its nearest existing ancestor (see resolve()), so a symlinked parent is still caught.
     *
     * @return Verdict allowed, or refused with a reason a human can act on.
     */
    public function mayWrite(string $path): Verdict
    {
        $resolved = self::resolve($path);

        if ($resolved === null) {
            return Verdict::refuse('Path could not be resolved: ' . $path);
        }

        // The whole path: a refused folder name counts above a handed root too, as it always has.
        foreach (self::segmentsOf($resolved) as $segment) {
            if (in_array($segment, self::DENIED_SEGMENTS, true)) {
                return Verdict::refuse('Refused directory "' . $segment . '" in ' . $path);
            }
        }

        $hit = self::matchesAny($this->belowHandedRoot($resolved), $resolved, array_merge(self::NO_ACCESS_PATTERNS, self::READ_ONLY_PATTERNS));

        if ($hit !== null) {
            return Verdict::refuse('Refused: ' . $path . ' matches the protected pattern "' . $hit . '".');
        }

        // Some web servers run x.php.png as PHP, and no check would read it as PHP.
        if (preg_match('/\.(?:' . implode('|', FileKind::PHP_ENDINGS) . ')\./i', basename($resolved)) === 1) {
            return Verdict::refuse('Refused: ' . $path . ' has a PHP ending before its last ending, and some web servers would run it.');
        }

        // What may not be read may not be written over either.
        if (isset($this->unread[$resolved])) {
            return Verdict::refuse('Refused: ' . $path . ' holds a password or a key.');
        }

        foreach ($this->blockedRoots as $blocked) {
            if (self::isInside($resolved, $blocked)) {
                return Verdict::refuse(
                    'Path is inside the Webgentic Local install itself: ' . $path
                );
            }
        }

        foreach ($this->allowedRoots as $allowed) {
            if (self::isInside($resolved, $allowed)) {
                return Verdict::allow();
            }
        }

        return Verdict::refuse(
            'Path is outside every allowed content directory: ' . $path
            . '. Allowed: ' . implode(', ', $this->allowedRoots)
        );
    }

    /**
     * May the agent read this path?
     *
     * Wider than mayWrite() on purpose: reading does not need an allowed content folder. It
     * refuses the denied directory names, the no-access file patterns, the install's own tree,
     * and /proc and /sys. `bin/wgl-guard` separately limits reads to the website and the
     * staging copy.
     */
    public function mayRead(string $path): Verdict
    {
        $resolved = self::resolve($path);

        if ($resolved === null) {
            return Verdict::refuse('Path could not be resolved: ' . $path);
        }

        // The whole path: a refused folder name counts above a handed root too, as it always has.
        foreach (self::segmentsOf($resolved) as $segment) {
            if (in_array($segment, self::DENIED_SEGMENTS, true)) {
                return Verdict::refuse('Refused directory "' . $segment . '" in ' . $path);
            }
        }

        $hit = self::matchesAny($this->belowHandedRoot($resolved), $resolved, self::NO_ACCESS_PATTERNS);

        if ($hit !== null) {
            return Verdict::refuse('Refused: ' . $path . ' matches the protected pattern "' . $hit . '".');
        }

        if (isset($this->unread[$resolved])) {
            return Verdict::refuse('Refused: ' . $path . ' holds a password or a key.');
        }

        foreach ($this->blockedRoots as $blocked) {
            if (self::isInside($resolved, $blocked)) {
                return Verdict::refuse(
                    'Path is inside the Webgentic Local install itself: ' . $path
                );
            }
        }

        // /proc/<pid>/environ holds a process's environment, which can include the Claude
        // token. The Unix user split is the main protection; this is a second layer, and it also
        // covers /proc/self/environ, which the user split cannot.
        // Test the normalised path as well as the resolved one: realpath() is unreliable under
        // /proc, and where /proc does not exist the resolved path gains a drive letter.
        foreach ([self::normalise($path), $resolved] as $candidate) {
            if (
                $candidate === '/proc' || $candidate === '/sys'
                || str_starts_with($candidate, '/proc/') || str_starts_with($candidate, '/sys/')
            ) {
                return Verdict::refuse('Refused: ' . $path);
            }
        }

        return Verdict::allow();
    }

    /** mayRead, and the patterns kept from an AI app connected over MCP. */
    public function mayReadOverMcp(string $path): Verdict
    {
        $verdict = $this->mayRead($path);

        if (!$verdict->allowed) {
            return $verdict;
        }

        $resolved = self::resolve($path);

        $hit = $resolved === null ? 'unresolved' : self::matchesAny($this->belowHandedRoot($resolved), $resolved, self::MCP_ONLY_PATTERNS);

        return $hit === null ? $verdict : Verdict::refuse('Refused to an AI app: ' . $path . ' matches "' . $hit . '".');
    }

    /**
     * The file-name patterns, grouped for building the CLI's permission rules.
     *
     * 'no_read' files are refused for reading and writing. 'no_write' files are refused for
     * writing only. A read rule needs 'no_read'; a write or edit rule needs both lists.
     *
     * @return array{no_read: list<string>, no_write: list<string>}
     */
    public static function patterns(): array
    {
        return ['no_read' => self::NO_ACCESS_PATTERNS, 'no_write' => self::READ_ONLY_PATTERNS];
    }

    /** @return list<string> Folder names refused at any depth. */
    public static function deniedFolders(): array
    {
        return self::DENIED_SEGMENTS;
    }

    /**
     * The refused folder or secret file a search's file pattern names, or null. It judges what
     * is written: a wildcard that happens to match a secret file is not caught here.
     */
    public static function namedByPattern(string $pattern): ?string
    {
        foreach (self::segmentsOf($pattern) as $segment) {
            if (in_array(strtolower($segment), self::DENIED_SEGMENTS, true)) {
                return $segment;
            }
        }

        return self::matchesAny($pattern, $pattern, self::NO_ACCESS_PATTERNS);
    }

    /**
     * The part of a resolved path below the innermost root handed to the AI, or the whole path
     * outside them all. Where such a root sits on the server is not judged: the installer itself
     * calls the staging folder "webgentic-local-stage".
     */
    private function belowHandedRoot(string $resolved): string
    {
        foreach ($this->handedRoots as $root) {
            if (self::isInside($resolved, $root)) {
                return (string) substr($resolved, strlen(rtrim($root, '/')) + 1);
            }
        }

        return $resolved;
    }

    /**
     * @param string $below The part below the handed root, judged by patterns without a slash.
     * @param string $whole The whole resolved path, judged by patterns with a slash: a site kept in
     *                      sites/example.com would otherwise cut 'sites/<name>/settings.php' in two.
     * @param list<string> $patterns
     * @return string|null The pattern that matched.
     */
    private static function matchesAny(string $below, string $whole, array $patterns): ?string
    {
        $segments = self::segmentsOf($below);

        foreach ($patterns as $pattern) {
            $regex = '/^' . str_replace('\*', '[^\/]*', preg_quote($pattern, '/')) . '$/i';

            if (!str_contains($pattern, '/')) {
                foreach ($segments as $segment) {
                    if (preg_match($regex, $segment) === 1) {
                        return $pattern;
                    }
                }
                continue;
            }

            // A path pattern is anchored to the end of the path and to a segment boundary.
            $tail = '/(?:^|\/)' . str_replace('\*', '[^\/]+', preg_quote($pattern, '/')) . '$/i';

            if (preg_match($tail, $whole) === 1) {
                return $pattern;
            }
        }

        return null;
    }
    /** @return list<string> */
    private static function segmentsOf(string $path): array
    {
        return array_values(array_filter(preg_split('#[/\\\\]+#', $path) ?: []));
    }

    /**
     * Is $path at or below $root?
     *
     * This is a string compare, so both sides must already use the same separator and the same
     * case rule. Run both through normalise() first.
     */
    private static function isInside(string $path, string $root): bool
    {
        if ($path === $root) {
            return true;
        }

        return str_starts_with($path, rtrim($root, '/') . '/');
    }

    /**
     * One separator, no trailing slash, no `.` or `..` segments left.
     *
     * Case is folded on Windows only, where the filesystem is case-insensitive and a compare
     * that is not would let `C:/Site/WP-CONTENT` escape an allow-list naming `wp-content`.
     */
    public static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        if ($path === '') {
            return '';
        }

        $isAbsolute = $path[0] === '/' || preg_match('#^[A-Za-z]:/#', $path) === 1;
        $out = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }

        $joined = implode('/', $out);

        if ($isAbsolute && preg_match('#^[A-Za-z]:#', $joined) !== 1) {
            $joined = '/' . $joined;
        }

        if (DIRECTORY_SEPARATOR === '\\') {
            $joined = strtolower($joined);
        }

        return rtrim($joined, '/') !== '' ? rtrim($joined, '/') : $joined;
    }

    /**
     * Resolve $path for comparison, starting from the nearest ancestor that exists.
     *
     * realpath() returns false for a file that does not exist yet. The agent often creates new
     * files, so this resolves the nearest existing parent and appends the rest. That still
     * catches a symlinked parent directory.
     */
    public static function resolve(string $path): ?string
    {
        if (trim($path) === '') {
            return null;
        }

        $normalised = self::normalise($path);
        $real = @realpath($normalised);

        if (is_string($real) && $real !== '') {
            return self::normalise($real);
        }

        $tail = [];
        $candidate = $normalised;

        for ($depth = 0; $depth < 64; $depth++) {
            $parent = dirname($candidate);

            if ($parent === $candidate) {
                break;
            }

            array_unshift($tail, basename($candidate));
            $realParent = @realpath($parent);

            if (is_string($realParent) && $realParent !== '') {
                return self::normalise($realParent . '/' . implode('/', $tail));
            }

            $candidate = $parent;
        }

        // Nothing on the path exists. Use the normalised form, which has no `..` left. Refusing
        // here would block a first write into a content directory that does not exist yet.
        return $normalised;
    }
}
