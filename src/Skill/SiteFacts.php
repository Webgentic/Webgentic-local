<?php

declare(strict_types=1);

namespace Webgentic\Local\Skill;

use PhpToken;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Seo\PageFacts;
use Webgentic\Local\Seo\SiteReader;

/**
 * What the site is built with, and the facts a security review is written from.
 *
 * An AI reads these and writes about the site as if they were true, so two rules hold throughout.
 * What could not be read is "unknown", never "ok". And nothing secret leaves: of wp-config.php only
 * five names and whether each is true or false; never a user name, an email address, a cookie's
 * value or a line of a file.
 *
 * It only reads: files under the application root, one question to the website's own plugin, and at
 * most MAX_REQUESTS plain GETs of the site's own address.
 */
final class SiteFacts
{
    public const MAX_ENTRIES = 60_000;
    public const MAX_REQUESTS = 20;

    private const REQUEST_SECONDS = 5;

    /** No request starts after this long spent asking, so asking ends within about 14 seconds. */
    private const ASKING_SECONDS = 9.0;

    private const WALK_SECONDS = 5.0;
    private const HOPS = 3;
    private const CONSTANTS = ['WP_DEBUG', 'WP_DEBUG_DISPLAY', 'WP_DEBUG_LOG', 'DISALLOW_FILE_EDIT', 'FORCE_SSL_ADMIN'];
    private const RUNS_AS_PHP = '/\.(?:php[3-8]?|phtml|pht|phar)$/';

    /** Folders that hold programs: an archive or a .sql file there usually came with them. */
    private const CODE_FOLDERS = '#(?:^|/)(?:plugins|themes|mu-plugins|vendor|node_modules|wp-includes|wp-admin|core|lib|modules)/#';

    /** Plugins by their folder's name, for what a person wants to know the site has. */
    private const KINDS = [
        'shop' => ['woocommerce', 'easy-digital-downloads', 'wp-e-commerce'],
        'forms' => ['contact-form-7', 'wpforms-lite', 'wpforms', 'gravityforms', 'ninja-forms', 'fluentform', 'formidable', 'forminator', 'everest-forms', 'happyforms'],
        'seo' => ['wordpress-seo', 'wordpress-seo-premium', 'seo-by-rank-math', 'all-in-one-seo-pack', 'wp-seopress', 'autodescription', 'slim-seo'],
        'cache' => ['wp-super-cache', 'w3-total-cache', 'wp-rocket', 'litespeed-cache', 'wp-fastest-cache', 'cache-enabler', 'sg-cachepress', 'breeze', 'hummingbird-performance', 'redis-cache'],
        'builder' => ['elementor', 'elementor-pro', 'beaver-builder-lite-version', 'bb-plugin', 'siteorigin-panels', 'js_composer', 'divi-builder', 'brizy', 'oxygen', 'breakdance'],
        'limits' => ['limit-login-attempts-reloaded', 'loginizer', 'login-lockdown', 'wordfence', 'better-wp-security', 'all-in-one-wp-security-and-firewall'],
    ];

    private readonly string $root;
    private readonly string $siteUrl;
    private int $asked = 0;
    private float $spent = 0.0;

    /** @var array<string, mixed>|null What the website's plugin said; false before it was asked. */
    private array|null|false $said = false;
    private float $bridgeSeconds = 0.0;

    /** @var array<string, mixed>|null The home page, fetched once. */
    private ?array $front = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $installed = null;

    /**
     * @param string        $appRoot The application root (on Magento one above pub/).
     * @param \Closure|null $http    For tests: (url, agent) => [status, headers, body, ms, error?, cert_until?],
     *                               one request with no redirect followed.
     * @param int           $most    Files and folders looked at, at most.
     */
    public function __construct(
        string $appRoot,
        string $siteUrl,
        private readonly AdapterInterface $adapter,
        private readonly ?\Closure $http = null,
        private readonly ?ContentBridge $bridge = null,
        private readonly int $most = self::MAX_ENTRIES
    ) {
        $this->root = rtrim(str_replace('\\', '/', $appRoot), '/');
        $this->siteUrl = $siteUrl === '' ? '' : rtrim($siteUrl, '/') . '/';
    }

    // ------------------------------------------------------------------ what it is built with --

    /**
     * What the site is built with. A null means it could not be read, and `notes` says why.
     *
     * @return array<string, mixed>
     */
    public function site(): array
    {
        $said = $this->said();
        $plugins = $this->plugins();
        $themes = $this->themes();
        $theme = $this->activeTheme($themes);
        $notes = [];
        $on = static fn (string $kind): array => array_values(array_map(
            static fn (array $p): string => $p['name'],
            array_filter($plugins, static fn (array $p): bool => $p['active'] === true && in_array(self::slug($p['file']), self::KINDS[$kind], true))
        ));
        $builders = $on('builder');

        if ($theme !== null && in_array(strtolower($theme['parent']['folder'] ?? $theme['folder']), ['divi', 'bricks'], true)) {
            $builders[] = $theme['parent']['name'] ?? $theme['name'];
        }

        if ($said === null && $this->adapter->id() === 'wordpress') {
            $notes[] = 'The website did not say which plugins are switched on, so the shop, forms, SEO, cache and page builder lists are left empty. Counts, menus and the site\'s name are not known either.';
        } elseif ($said === null && $this->adapter->id() !== 'plainphp') {
            $notes[] = 'Which modules and theme are switched on is kept in the database, which is not read here.';
        }

        $language = $this->words($said['language'] ?? '', 20) ?: $this->pageLanguage();
        $languages = $this->wordList($said['languages'] ?? [], 20, 20) ?: ($language === '' ? [] : [$language]);
        $counts = is_array($said['counts'] ?? null) ? $said['counts'] : [];
        $whole = static fn (mixed $n): ?int => is_int($n) && $n >= 0 ? $n : null;
        $menus = null;

        // None found is not "no menu": a theme can write its links into its own files.
        if (is_array($said['menus'] ?? null) && $said['menus'] !== []) {
            $menus = [];

            foreach (array_slice(array_values($said['menus']), 0, 12) as $menu) {
                if (is_array($menu)) {
                    $menus[] = [
                        'name' => $this->words($menu['name'] ?? '', 80),
                        'location' => $this->words($menu['location'] ?? '', 40),
                        'items' => $this->wordList($menu['items'] ?? [], 20, 80),
                    ];
                }
            }
        }

        $changed = array_filter(array_column($plugins, 'changed'));
        // Names of files and folders are the owner's words too. Masked only now: matching needs the real ones.
        $folders = fn (array $row): array => array_replace($row, ['folder' => $this->words($row['folder'], 200)]);

        if ($theme !== null) {
            $theme = array_replace($folders($theme), ['parent' => $theme['parent'] === null ? null : $folders($theme['parent'])]);
        }

        return [
            'platform' => ['id' => $this->adapter->id(), 'name' => $this->adapter->label(), 'version' => $this->version()],
            'php' => $this->php(),
            'name' => $said === null ? null : $this->words($said['name'] ?? '', 120),
            'tagline' => $said === null ? null : $this->words($said['tagline'] ?? '', 200),
            'language' => $language === '' ? null : $language,
            'languages' => $languages,
            'theme' => $theme,
            'themes' => array_map(fn (array $t): array => array_replace($folders($t), ['parent_folder' => $this->words($t['parent_folder'], 100)]), $themes),
            'plugins' => array_map(fn (array $p): array => array_replace($p, ['file' => $this->words($p['file'], 200)]), $plugins),
            'shop' => $this->adapter->id() === 'magento2' ? 'Magento' : ($on('shop')[0] ?? null),
            'forms' => $on('forms'),
            'seo' => $on('seo'),
            'cache' => $on('cache'),
            'builder' => $builders,
            'counts' => ['pages' => $whole($counts['pages'] ?? null), 'posts' => $whole($counts['posts'] ?? null), 'products' => $whole($counts['products'] ?? null)],
            'menus' => $menus,
            'permalinks' => is_string($said['permalinks'] ?? null) ? ($said['permalinks'] === '' ? 'plain' : $this->words($said['permalinks'], 100)) : null,
            'changed' => ['theme' => $theme['changed'] ?? null, 'plugins' => $changed === [] ? null : max($changed)],
            'notes' => $notes,
        ];
    }

    /** @return array<string, mixed>|null What the website's own plugin says, asked once. */
    private function said(): ?array
    {
        if ($this->said === false) {
            $began = hrtime(true);
            $this->said = $this->bridge?->facts();
            $this->bridgeSeconds = (hrtime(true) - $began) / 1e9;
        }

        return $this->said;
    }

    private function publicRoot(): string
    {
        $folders = match ($this->adapter->id()) {
            'magento2' => ['pub'],
            'drupal' => ['web', 'docroot', 'public'],
            default => [],
        };

        foreach ($folders as $folder) {
            if (is_file($this->root . '/' . $folder . '/index.php')) {
                return $this->root . '/' . $folder;
            }
        }

        return $this->root;
    }

    private function version(): ?string
    {
        $number = '([0-9][0-9A-Za-z.\-]{0,30})';

        switch ($this->adapter->id()) {
            case 'wordpress':
                // Read as text: including it would run the site's own code.
                return preg_match('/^\s*\$wp_version\s*=\s*[\'"]' . $number . '[\'"]/m', self::read($this->root . '/wp-includes/version.php'), $m) === 1 ? $m[1] : null;
            case 'drupal':
                return preg_match('/\bconst\s+VERSION\s*=\s*[\'"]' . $number . '[\'"]/', self::read($this->publicRoot() . '/core/lib/Drupal.php'), $m) === 1 ? $m[1] : null;
            case 'magento2':
                foreach ($this->packages() as $package) {
                    if (in_array($package['name'] ?? '', ['magento/product-community-edition', 'magento/product-enterprise-edition', 'magento/magento2-base'], true)) {
                        return $this->words($package['version'] ?? '', 30) ?: null;
                    }
                }

                $composer = json_decode(self::read($this->root . '/composer.json', 1_048_576), true);

                return $this->words($composer['version'] ?? '', 30) ?: null;
            default:
                return null;
        }
    }

    /** @return list<array<string, mixed>> */
    private function packages(): array
    {
        $lock = json_decode(self::read($this->root . '/composer.lock', 8_388_608), true);

        return array_values(array_filter((array) ($lock['packages'] ?? []), 'is_array'));
    }

    private function php(): ?string
    {
        $said = $this->said()['php'] ?? '';

        if (!is_string($said) || $said === '') {
            $said = implode(' ', $this->front()['headers']['x-powered-by'] ?? []);
            $said = preg_match('#PHP/([0-9][0-9.]{0,15})#i', $said, $m) === 1 ? $m[1] : '';
        }

        return preg_match('/^[0-9]+\.[0-9]+[0-9A-Za-z.+~\-]{0,40}$/D', $said) === 1 ? $said : null;
    }

    private function pageLanguage(): string
    {
        return preg_match('/<html\b[^>]{0,300}?\blang\s*=\s*["\']([A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})?)["\']/i', substr($this->front()['body'], 0, 4000), $m) === 1 ? $m[1] : '';
    }

    /** @return list<array{name: string, folder: string, version: string, parent_folder: string, changed: ?string}> */
    private function themes(): array
    {
        $themes = [];

        if ($this->adapter->id() === 'wordpress') {
            foreach (self::folders($this->root . '/wp-content/themes') as $folder) {
                $style = $this->root . '/wp-content/themes/' . $folder . '/style.css';
                $head = self::read($style, 8192);
                $name = $this->header($head, 'Theme Name');

                if ($name !== '') {
                    $themes[] = [
                        'name' => $name,
                        'folder' => $folder,
                        'version' => $this->header($head, 'Version'),
                        'parent_folder' => $this->header($head, 'Template'),
                        'changed' => self::newest(dirname($style)),
                    ];
                }
            }
        } elseif ($this->adapter->id() === 'magento2') {
            foreach (self::matching($this->root . '/app/design/frontend', ['*', '*', 'theme.xml']) as $file) {
                $xml = self::read($file, 8192);
                $themes[] = [
                    'name' => $this->words(preg_match('#<title>([^<]{1,100})</title>#', $xml, $m) === 1 ? $m[1] : basename(dirname($file)), 100),
                    'folder' => basename(dirname($file, 2)) . '/' . basename(dirname($file)),
                    'version' => '',
                    'parent_folder' => $this->words(preg_match('#<parent>([^<]{1,100})</parent>#', $xml, $m) === 1 ? $m[1] : '', 100),
                    'changed' => self::newest(dirname($file)),
                ];
            }
        } elseif ($this->adapter->id() === 'drupal') {
            foreach ($this->drupalInfo('themes') as $info) {
                $themes[] = ['name' => $info['name'], 'folder' => $info['folder'], 'version' => $info['version'], 'parent_folder' => $info['base'], 'changed' => $info['changed']];
            }
        }

        return array_slice($themes, 0, 40);
    }

    /**
     * The theme the site uses, only when the website says which: the newest folder is not it.
     *
     * @param list<array{name: string, folder: string, version: string, parent_folder: string, changed: ?string}> $themes
     * @return array{name: string, folder: string, version: string, changed: ?string, parent: ?array{name: string, folder: string, version: string, changed: ?string}}|null
     */
    private function activeTheme(array $themes): ?array
    {
        if ($this->adapter->id() !== 'wordpress') {
            return null;
        }

        $said = $this->said();
        $folder = is_string($said['theme'] ?? null) ? $said['theme'] : '';
        $parent = is_string($said['parent'] ?? null) ? $said['parent'] : '';

        // An older plugin knows nothing of "facts" but does say which theme. Not asked when the
        // website was slow to answer the first time.
        if ($folder === '' && $this->bridge !== null && $this->bridgeSeconds < 2.0) {
            $inUse = $this->bridge->themesInUse() ?? [];
            $folder = basename($inUse[0] ?? '');
            $parent = basename($inUse[1] ?? '');
        }

        $byFolder = array_column($themes, null, 'folder');
        $one = static function (string $folder) use ($byFolder): ?array {
            $t = $byFolder[$folder] ?? null;

            return $t === null ? null : ['name' => $t['name'], 'folder' => $t['folder'], 'version' => $t['version'], 'changed' => $t['changed']];
        };
        $active = $one($folder);

        return $active === null ? null : $active + ['parent' => $parent !== '' && $parent !== $folder ? $one($parent) : null];
    }

    /** @return list<array{name: string, file: string, version: string, active: ?bool, must_use: bool, changed: ?string}> */
    private function plugins(): array
    {
        if ($this->installed !== null) {
            return $this->installed;
        }

        $found = [];

        if ($this->adapter->id() === 'wordpress') {
            $said = $this->said();
            $active = is_array($said['active'] ?? null) ? $said['active'] : null;
            $dir = $this->root . '/wp-content/plugins';

            foreach (['' => self::matching($dir, ['*.php'])] + self::perFolder($dir) as $folder => $files) {
                foreach ($files as $file) {
                    $head = self::read($file, 8192);
                    $name = $this->header($head, 'Plugin Name');

                    if ($name === '') {
                        continue;
                    }

                    $relative = ($folder === '' ? '' : $folder . '/') . basename($file);
                    $found[] = ['name' => $name, 'file' => $relative, 'version' => $this->header($head, 'Version'),
                        'active' => $active === null ? null : in_array($relative, $active, true), 'must_use' => false, 'changed' => self::day($file)];

                    // One plugin to a folder; single files beside the folders are each their own.
                    if ($folder !== '') {
                        break;
                    }
                }
            }

            // WordPress runs every PHP file here, named or not.
            foreach (self::matching($this->root . '/wp-content/mu-plugins', ['*.php']) as $file) {
                $head = self::read($file, 8192);
                $found[] = ['name' => $this->header($head, 'Plugin Name') ?: $this->words(basename($file), 100), 'file' => basename($file),
                    'version' => $this->header($head, 'Version'), 'active' => true, 'must_use' => true, 'changed' => self::day($file)];
            }
        } elseif ($this->adapter->id() === 'drupal') {
            foreach ($this->drupalInfo('modules') as $info) {
                $found[] = ['name' => $info['name'], 'file' => $info['folder'], 'version' => $info['version'], 'active' => null, 'must_use' => false, 'changed' => $info['changed']];
            }
        } elseif ($this->adapter->id() === 'magento2') {
            $on = [];

            // config.php lists the modules and nothing secret; env.php, which holds the keys, is never opened.
            if (preg_match_all('/[\'"]([A-Za-z0-9]+_[A-Za-z0-9]+)[\'"]\s*=>\s*([01])\b/', self::read($this->root . '/app/etc/config.php', 262_144), $m, PREG_SET_ORDER) !== false) {
                foreach ($m as $module) {
                    $on[$module[1]] = $module[2] === '1';
                }
            }

            foreach (self::matching($this->root . '/app/code', ['*', '*', 'etc', 'module.xml']) as $file) {
                $module = dirname($file, 2);
                $name = basename(dirname($module)) . '_' . basename($module);
                $composer = json_decode(self::read($module . '/composer.json', 65_536), true);
                $found[] = ['name' => $this->words($name, 100), 'file' => 'app/code/' . basename(dirname($module)) . '/' . basename($module),
                    'version' => $this->words($composer['version'] ?? '', 30), 'active' => $on[$name] ?? null, 'must_use' => false, 'changed' => self::day($file)];
            }

            foreach ($this->packages() as $package) {
                if (($package['type'] ?? '') === 'magento2-module' && !str_starts_with((string) ($package['name'] ?? ''), 'magento/')) {
                    $found[] = ['name' => $this->words($package['name'] ?? '', 100), 'file' => 'composer', 'version' => $this->words($package['version'] ?? '', 30),
                        'active' => null, 'must_use' => false, 'changed' => null];
                }
            }
        }

        return $this->installed = array_slice($found, 0, 250);
    }

    /** @return list<array{name: string, folder: string, version: string, base: string, changed: ?string}> */
    private function drupalInfo(string $kind): array
    {
        $out = [];
        $public = $this->publicRoot();

        foreach ([['*', '*.info.yml'], ['*', '*', '*.info.yml']] as $depth) {
            foreach (self::matching($public . '/' . $kind, $depth) as $file) {
                $yml = self::read($file, 16_384);
                $value = fn (string $key): string => preg_match('/^' . preg_quote($key, '/') . '\s*:\s*[\'"]?([^\'"\r\n#]{1,100})/m', $yml, $m) === 1 ? $this->words($m[1], 100) : '';
                $out[] = ['name' => $value('name') ?: basename($file, '.info.yml'), 'folder' => substr(dirname($file), strlen($public) + 1),
                    'version' => $value('version'), 'base' => $value('base theme'), 'changed' => self::day($file)];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------- the security review --

    /**
     * Facts for a security review.
     *
     * @return list<array{id: string, state: 'ok'|'look'|'bad'|'unknown', title: string, evidence: string}>
     */
    public function security(): array
    {
        $wordpress = $this->adapter->id() === 'wordpress';

        // Asking first: the website's answers are the part that can run out of time.
        $outside = $this->outside();

        return array_merge(
            $wordpress ? $this->settings() : [],
            $this->files(),
            $wordpress ? [$this->untested(), $this->updates(), ...$this->accounts()] : [],
            $outside
        );
    }

    /** @return array{id: string, state: string, title: string, evidence: string} */
    private static function fact(string $id, string $state, string $title, string $evidence): array
    {
        return ['id' => $id, 'state' => $state, 'title' => $title, 'evidence' => $evidence];
    }

    /**
     * The five settings of wp-config.php, each true, false, or null for a value that is neither.
     * The file is read as PHP's own tokens and no other value in it is kept, however it is written.
     *
     * @return array{names: array<string, ?bool>, elsewhere: bool, printing: bool}|null elsewhere: the file reads
     *         other files, so a name it does not define may still be set. printing: it sets display_errors
     *         itself. Null when the file cannot be read.
     */
    private function constants(): ?array
    {
        $file = $this->root . '/wp-config.php';

        // WordPress also takes it from one folder up, unless that folder is another WordPress.
        if (!is_file($file) && !is_file(dirname($this->root) . '/wp-settings.php')) {
            $file = dirname($this->root) . '/wp-config.php';
        }

        $code = self::read($file, 524_288);

        if ($code === '') {
            return null;
        }

        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $names = [];
        $elsewhere = false;
        $printing = false;
        $depth = 0;
        // "if (x): endif;" has no braces to count, so in such a file nothing is taken as certain to run.
        $colons = array_filter($tokens, static fn (PhpToken $t): bool => $t->is([T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH])) !== [];

        foreach ($tokens as $i => $token) {
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            }

            if (strtolower(ltrim($token->text, '\\')) === 'ini_set' && trim($tokens[$i + 2]->text ?? '', '\'"') === 'display_errors') {
                $printing = $printing || !in_array(strtolower(trim($tokens[$i + 4]->text ?? '', '\'"')), ['', '0', 'off', 'false'], true)
                    || ($tokens[$i + 5]->text ?? '') !== ')';
            }

            if ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                $statement = '';

                for ($j = $i + 1; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                    $statement .= $tokens[$j]->text;
                }

                $elsewhere = $elsewhere || !str_contains($statement, 'wp-settings.php');
                continue;
            }

            $name = '';
            $value = null;
            $after = '';

            if (strtolower(ltrim($token->text, '\\')) === 'define' && ($tokens[$i + 1]->text ?? '') === '(' && ($tokens[$i + 3]->text ?? '') === ',') {
                [$name, $value, $after] = [substr($tokens[$i + 2]->text, 1, -1), $tokens[$i + 4]->text ?? '', $tokens[$i + 5]->text ?? ''];
            } elseif ($token->is(T_CONST) && ($tokens[$i + 2]->text ?? '') === '=') {
                [$name, $value, $after] = [$tokens[$i + 1]->text, $tokens[$i + 3]->text ?? '', $tokens[$i + 4]->text ?? ''];
            }

            if (!in_array($name, self::CONSTANTS, true)) {
                continue;
            }

            // After a read of another file, that file may have set it first. Under a condition, it may not run.
            $certain = !$colons && !$elsewhere && self::alwaysRuns($tokens, $i, $depth, $name);
            $read = $certain && in_array($after, [')', ',', ';'], true)
                ? match (strtolower((string) $value)) {
                'true', '1' => true, 'false', '0' => false, default => null
                }
                : null;
            // Set twice with two answers: which of them runs cannot be told from the text.
            $names[$name] = array_key_exists($name, $names) && $names[$name] !== $read ? null : $read;
        }

        return ['names' => $names, 'elsewhere' => $elsewhere, 'printing' => $printing];
    }

    /**
     * Whether the define at $at runs every time: a statement of its own outside every block, or
     * behind a guard that asks only whether its own name is defined already.
     *
     * @param list<PhpToken> $tokens without spaces and comments
     */
    private static function alwaysRuns(array $tokens, int $at, int $depth, string $name): bool
    {
        $text = static fn (int $i): string => strtolower($tokens[$i]->text ?? '');
        $starts = static fn (int $i): bool => $i < 0 || in_array($tokens[$i]->text, [';', '}'], true) || $tokens[$i]->is(T_OPEN_TAG);
        // defined ( 'NAME' ) ending at $end
        $asks = static fn (int $end): bool => $text($end) === ')' && substr($tokens[$end - 1]->text ?? '', 1, -1) === $name
            && $text($end - 2) === '(' && $text($end - 3) === 'defined';
        $before = $text($at - 1) === '@' ? $at - 2 : $at - 1;

        if ($depth === 0 && $starts($before)) {
            return true;
        }

        if ($depth === 0 && in_array($text($before), ['||', 'or'], true)) {
            return $asks($before - 1) && $starts($before - 5);
        }

        $braced = $text($before) === '{';
        $before -= $braced ? 1 : 0;

        return $depth === ($braced ? 1 : 0) && $text($before) === ')' && $asks($before - 1) && $text($before - 5) === '!'
            && $text($before - 6) === '(' && $text($before - 7) === 'if' && $starts($before - 8);
    }

    /** @return list<array{id: string, state: string, title: string, evidence: string}> */
    private function settings(): array
    {
        $config = $this->constants();
        // 'true', 'false', 'not set' or 'unclear'. Words, so that no value of the file is ever passed on.
        $is = static function (string $name) use ($config): string {
            if ($config === null || (!array_key_exists($name, $config['names']) && $config['elsewhere'])) {
                return 'unclear';
            }

            if (!array_key_exists($name, $config['names'])) {
                return 'not set';
            }

            return match ($config['names'][$name]) {
                true => 'true', false => 'false', default => 'unclear'
            };
        };
        $cannot = $config === null ? 'wp-config.php could not be read.' : 'wp-config.php does not say this plainly, so it is not guessed.';

        [$debug, $display, $log] = [$is('WP_DEBUG'), $is('WP_DEBUG_DISPLAY'), $is('WP_DEBUG_LOG')];
        $title = 'PHP errors shown to visitors';
        $shown = match (true) {
            $debug === 'false' || $debug === 'not set' => ['ok', 'WordPress debugging is off.'],
            $debug === 'unclear' => ['unknown', $cannot],
            $display === 'false' => ['look', 'WP_DEBUG is on. WP_DEBUG_DISPLAY is false, so errors are not printed, but debugging should be off on a live site.'],
            $display === 'unclear' && array_key_exists('WP_DEBUG_DISPLAY', $config['names'] ?? []) => ['unknown', 'WP_DEBUG is on. Whether errors are printed (WP_DEBUG_DISPLAY) is not said plainly.'],
            $display === 'unclear' => ['unknown', 'WP_DEBUG is on. ' . $cannot],
            default => ['bad', 'WP_DEBUG is on and WP_DEBUG_DISPLAY is not false, so PHP errors can be printed on pages.'],
        };
        if (($config['printing'] ?? false) && $shown[0] !== 'bad') {
            $shown = ['unknown', 'wp-config.php sets display_errors itself, so whether PHP errors are printed cannot be said from WP_DEBUG.'];
        }

        $facts = [self::fact('debug-display', $shown[0], $title, $shown[1])];

        $lies = is_file($this->root . '/wp-content/debug.log');
        $logged = match (true) {
            $debug === 'true' && $log === 'true' => ['look', 'WP_DEBUG and WP_DEBUG_LOG are on, so errors are written to a log file.'],
            $lies => ['look', 'A debug.log file is in wp-content, from debugging now or earlier.'],
            $debug === 'unclear' => ['unknown', $cannot],
            $debug === 'true' && $log === 'unclear' => ['unknown', 'WP_DEBUG is on. WP_DEBUG_LOG does not plainly say true or false, and may name a log file elsewhere.'],
            default => ['ok', 'No debug log is being written, and there is none in wp-content.'],
        };
        $facts[] = self::fact('debug-log', $logged[0], 'WordPress debug log', $logged[1]);

        $editor = match ($is('DISALLOW_FILE_EDIT')) {
            'true' => ['ok', 'DISALLOW_FILE_EDIT is true.'],
            'unclear' => ['unknown', $cannot],
            default => ['look', 'DISALLOW_FILE_EDIT is not true, so an administrator account can change theme and plugin code from the admin.'],
        };
        $facts[] = self::fact('file-editor', $editor[0], 'Editing code from the WordPress admin', $editor[1]);

        $https = str_starts_with(strtolower($this->siteUrl), 'https://');
        $admin = match (true) {
            $is('FORCE_SSL_ADMIN') === 'true' => ['ok', 'FORCE_SSL_ADMIN is true.'],
            $is('FORCE_SSL_ADMIN') === 'false' => ['look', 'FORCE_SSL_ADMIN is false.'],
            $is('FORCE_SSL_ADMIN') === 'unclear' => ['unknown', $cannot],
            $https => ['ok', 'The website\'s address is https, and WordPress then signs people in over https.'],
            default => ['look', 'FORCE_SSL_ADMIN is not set and the website\'s address is not https.'],
        };
        $facts[] = self::fact('admin-https', $admin[0], 'https for signing in to the admin', $admin[1]);

        return $facts;
    }

    /**
     * One pass over the website folder, the uploads first and WordPress's own folders last.
     *
     * @return array{found: array<string, list<string>>, seen: int, stopped: bool, unread: int}
     */
    private function walk(): array
    {
        $public = $this->publicRoot();
        $uploads = $this->uploads();
        $found = ['php' => [], 'dumps' => [], 'database' => [], 'backups' => [], 'archives' => [], 'copies' => [], 'writable' => [], 'env' => [], 'git' => []];
        $queues = [$uploads !== '' && is_dir($public . '/' . $uploads) ? [$uploads] : [], [''], []];
        $seen = 0;
        $unread = 0;
        $stopped = false;
        $deadline = microtime(true) + self::WALK_SECONDS;
        $windows = DIRECTORY_SEPARATOR === '\\';

        foreach ($queues as $q => $unused) {
            for ($at = 0; !$stopped && isset($queues[$q][$at]); $at++) {
                $folder = $queues[$q][$at];
                $names = @scandir($public . ($folder === '' ? '' : '/' . $folder));

                if ($names === false) {
                    $unread++;
                    continue;
                }

                foreach ($names as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }

                    $inside = $folder === '' ? $name : $folder . '/' . $name;

                    if ($seen >= $this->most || ($seen % 500 === 499 && microtime(true) > $deadline)) {
                        $stopped = true;
                        break;
                    }

                    $seen++;
                    $path = $public . '/' . $inside;
                    $shown = ($public === $this->root ? '' : substr($public, strlen($this->root) + 1) . '/') . $inside;
                    $link = is_link($path);

                    if (!$windows && !$link && ((int) @fileperms($path) & 0002) !== 0) {
                        $found['writable'][] = $shown;
                    }

                    // The uploads were walked first.
                    $done = $q > 0 && $inside === $uploads;

                    if (is_dir($path)) {
                        if ($name === '.git') {
                            $found['git'][] = $shown;
                        } elseif (!$link && !$done) {
                            $later = $q === 1 && in_array($name, ['wp-admin', 'wp-includes', 'vendor', 'node_modules'], true);
                            $queues[$later ? 2 : $q][] = $inside;
                        }

                        continue;
                    }

                    $kind = $this->kindOfFile(strtolower($name), strtolower($inside), $path, $uploads !== '' && str_starts_with($inside, $uploads . '/'));

                    if ($kind !== '') {
                        $found[$kind][] = $shown;
                    }
                }
            }
        }

        return ['found' => $found, 'seen' => $seen, 'stopped' => $stopped, 'unread' => $unread];
    }

    private function kindOfFile(string $name, string $inside, string $path, bool $uploaded): string
    {
        if ($uploaded && preg_match(self::RUNS_AS_PHP, $name) === 1) {
            return self::doesNothing($path) ? '' : 'php';
        }

        if ($name === '.env') {
            return 'env';
        }

        if (self::isConfigCopy($name)) {
            return 'copies';
        }

        $code = preg_match(self::CODE_FOLDERS, $inside) === 1;
        $meant = preg_match('/backup|dump|export|updraft/', $inside) === 1;

        if (preg_match('/\.(?:sql|dump)(?:\.(?:gz|zip|bz2|xz|tar\.gz))?$/', $name) === 1) {
            return !$code || $meant || (int) @filesize($path) > 1_048_576 ? 'dumps' : '';
        }

        if (preg_match('/\.sqlite3?$/', $name) === 1) {
            return 'database';
        }

        if (preg_match('/\.(?:zip|tar|tgz|gz|bz2|xz|7z|rar|wpress|jpa)$/', $name) === 1) {
            if ($code && !$meant) {
                return '';
            }

            return $meant || preg_match('/database|public_html|htdocs|wwwroot|wp-content[^\/]*$|(?:^|[\/_-])(?:www|site)[._-]|\.(?:wpress|jpa)$/', $inside) === 1 ? 'backups' : 'archives';
        }

        return '';
    }

    private static function isConfigCopy(string $name): bool
    {
        if (preg_match('/^\.?wp-config/', $name) === 1) {
            return !in_array($name, ['wp-config.php', 'wp-config-sample.php'], true);
        }

        if (str_starts_with($name, '.env')) {
            return $name !== '.env' && preg_match('/\.(?:example|sample|dist|template)$/', $name) !== 1;
        }

        return preg_match('/^\.?(?:settings|env|config|configuration|local|database)(?:\.local)?\.(?:php|xml|ini|yml|yaml|json)(?:~|[._ -](?:bak|old|orig|save|saved|backup|copy|swp|swo|txt)\d*)$/', $name) === 1;
    }

    /** Only an opening tag, comments and a bare stop: the "silence is golden" files. */
    private static function doesNothing(string $file): bool
    {
        if ((int) @filesize($file) > 2048) {
            return false;
        }

        $code = @file_get_contents($file);

        if ($code === false) {
            return false;
        }

        foreach (PhpToken::tokenize($code) as $token) {
            if (!$token->is([T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_EXIT]) && !in_array($token->text, [';', '(', ')'], true)) {
                return false;
            }
        }

        return true;
    }

    private function uploads(): string
    {
        return match ($this->adapter->id()) {
            'wordpress' => 'wp-content/uploads',
            'drupal' => 'sites/default/files',
            'magento2' => 'media',
            default => 'uploads',
        };
    }

    /** @return list<array{id: string, state: string, title: string, evidence: string}> */
    private function files(): array
    {
        $walk = $this->walk();
        $found = $walk['found'];
        $short = '';

        if ($walk['stopped']) {
            $short = ' The look stopped after ' . $walk['seen'] . ' files and folders, so there may be more.';
        } elseif ($walk['unread'] > 0) {
            $short = ' ' . self::count($walk['unread'], 'folder') . ' could not be read.';
        }

        $listed = static function (array $paths): string {
            $first = array_map(static fn (string $p): string => self::shownPath($p), array_slice($paths, 0, 5));

            return count($paths) . ' found: ' . implode(', ', $first) . (count($paths) > 5 ? ' and ' . (count($paths) - 5) . ' more' : '') . '.';
        };
        // Nothing found by a look that did not get everywhere is not "nothing there".
        $one = static fn (string $id, string $title, array $paths, string $state, string $none): array => $paths === []
            ? self::fact($id, $short === '' ? 'ok' : 'unknown', $title, $none . $short)
            : self::fact($id, $state, $title, $listed($paths) . $short);

        $facts = [
            $one('uploads-php', 'PHP files in the uploads folder', $found['php'], 'bad', 'None found under ' . $this->uploads() . '.'),
            $one('database-dumps', 'Database dumps in the website folder', $found['dumps'], 'bad', 'None found.'),
            $one('database-file', 'Database kept as a file in the website folder', $found['database'], 'look', 'None found.'),
        ];
        $facts[] = $found['backups'] !== []
            ? $one('backup-archives', 'Backups and archives in the website folder', array_merge($found['backups'], $found['archives']), 'bad', '')
            : $one('backup-archives', 'Backups and archives in the website folder', $found['archives'], 'look', 'None found.');
        $facts[] = $one('config-copies', 'Copies of configuration files in the website folder', $found['copies'], 'bad', 'None found.');

        $top = [
            'env-file' => ['env', '.env', '.env file in the website folder', ''],
            'git-folder' => ['git', '.git', '.git folder in the website folder', ' Webgentic keeps its record of changes in one, so the web server has to refuse it.'],
        ];

        $listable = @scandir($this->publicRoot()) !== false;

        foreach ($top as $id => [$kind, $name, $title, $note]) {
            $at = $this->publicRoot() . '/' . $name;
            $shown = ($this->publicRoot() === $this->root ? '' : basename($this->publicRoot()) . '/') . $name;
            $paths = array_values(array_unique(array_merge(file_exists($at) && is_readable($at) ? [$shown] : [], $found[$kind])));
            $facts[] = $paths === []
                ? self::fact($id, $listable ? 'ok' : 'unknown', $title, $listable ? 'No ' . $name . ' at the top of the website folder.' : 'The website folder could not be listed.')
                : self::fact($id, 'look', $title, $listed($paths) . $note . ' Whether it can be fetched is told by the check from outside.');
        }

        $facts[] = DIRECTORY_SEPARATOR === '\\'
            ? self::fact('world-writable', 'unknown', 'No file or folder that every user of the server can write', 'This server runs Windows, where these permissions cannot be read this way.')
            : $one(
                'world-writable',
                'No file or folder that every user of the server can write',
                $found['writable'],
                preg_grep(self::RUNS_AS_PHP, $found['writable']) ? 'bad' : 'look',
                'None found.'
            );

        return $facts;
    }

    /** @return array{id: string, state: string, title: string, evidence: string} */
    private function untested(): array
    {
        $title = 'Plugins their makers may no longer keep up';
        $here = self::series($this->version() ?? '');
        $old = [];
        $known = 0;
        $silent = 0;

        foreach ($this->plugins() as $plugin) {
            if ($plugin['must_use']) {
                continue;
            }

            $folder = dirname($plugin['file']);
            $readme = $folder === '.' ? '' : self::read($this->root . '/wp-content/plugins/' . $folder . '/readme.txt', 4096);
            $tested = preg_match('/^\s*Tested up to\s*:\s*([0-9]+\.[0-9]+)/mi', $readme, $m) === 1 ? $m[1] : '';

            if ($tested === '' || $here === null) {
                $silent++;
                continue;
            }

            $known++;

            // More than three releases behind is what WordPress itself warns of.
            if ($here - (int) self::series($tested) > 3) {
                $old[] = $plugin['name'] . ' (tested up to ' . $tested . ')';
            }
        }

        $rest = $silent > 0 ? ' ' . self::count($silent, 'plugin') . ' could not be judged from its files.' : '';

        if ($old !== []) {
            return self::fact('plugins-untested', 'look', $title, 'Not tested by their maker with a recent WordPress, as their own readme says: '
                . implode(', ', array_slice($old, 0, 8)) . (count($old) > 8 ? ' and ' . (count($old) - 8) . ' more' : '') . '.' . $rest);
        }

        return self::fact('plugins-untested', $known > 0 ? 'ok' : 'unknown', $title, $known > 0
            ? self::count($known, 'plugin') . ($known === 1 ? ' says it was' : ' say they were') . ' tested with a recent WordPress.' . $rest
            : 'No plugin\'s files say which WordPress it was tested with.');
    }

    /** @return array{id: string, state: string, title: string, evidence: string} */
    private function updates(): array
    {
        $title = 'Updates waiting';
        $updates = $this->said()['updates'] ?? null;

        if (!is_array($updates) || !is_int($updates['checked'] ?? null)) {
            return self::fact('updates-waiting', 'unknown', $title, 'The website did not give its list of waiting updates.');
        }

        $here = $this->version() ?? '';
        $branch = static fn (string $v): string => implode('.', array_slice(explode('.', $v), 0, 2));
        $security = false;
        $waiting = [];

        foreach ($this->wordList($updates['core'] ?? [], 10, 20) as $version) {
            $security = $security || ($here !== '' && $branch($version) === $branch($here) && version_compare($version, $here, '>'));
            $waiting[] = 'WordPress ' . $version;
        }

        $names = array_column($this->plugins(), 'name', 'file');
        $themes = array_column($this->themes(), 'name', 'folder');

        foreach (['plugins' => ['file', $names], 'themes' => ['folder', $themes]] as $kind => [$key, $called]) {
            foreach (is_array($updates[$kind] ?? null) ? array_slice($updates[$kind], 0, 100) : [] as $one) {
                if (is_array($one) && is_string($one[$key] ?? null)) {
                    $waiting[] = ($called[$one[$key]] ?? $this->words($one[$key], 80)) . ' ' . $this->words($one['version'] ?? '', 30);
                }
            }
        }

        // 0: WordPress has no full answer. What it does list is still waiting.
        $whole = $updates['checked'] > 0;
        $day = gmdate('j F Y', $updates['checked']);

        if ($waiting === [] && !$whole) {
            return self::fact('updates-waiting', 'unknown', $title, 'WordPress has had no full answer about what needs updating.');
        }

        if ($waiting === []) {
            return $updates['checked'] < time() - 14 * 86400
                ? self::fact('updates-waiting', 'unknown', $title, 'WordPress last looked for updates on ' . $day . ', too long ago to go by.')
                : self::fact('updates-waiting', 'ok', $title, 'WordPress found nothing to update when it looked on ' . $day . '.');
        }

        return self::fact(
            'updates-waiting',
            $security ? 'bad' : 'look',
            $title,
            ($security ? 'A security and fix release of WordPress for this version is waiting. ' : '')
            . ($whole ? count($waiting) . ' waiting on ' . $day : 'At least ' . count($waiting) . ' waiting') . ': ' . implode(', ', array_slice($waiting, 0, 12)) . (count($waiting) > 12 ? ' and ' . (count($waiting) - 12) . ' more' : '') . '.'
        );
    }

    /** @return list<array{id: string, state: string, title: string, evidence: string}> */
    private function accounts(): array
    {
        $said = $this->said();
        $not = 'The website did not say.';
        $role = preg_match('/^[a-z0-9_-]{1,40}$/D', is_string($said['default_role'] ?? null) ? $said['default_role'] : '') === 1 ? $said['default_role'] : '';

        $signUp = match (true) {
            !is_bool($said['registration'] ?? null) => ['unknown', $not],
            !$said['registration'] => ['ok', 'Visitors cannot make accounts.'],
            !in_array($role, ['subscriber', 'customer'], true) => ['bad', 'Anyone can make an account, and a new one gets the role "' . ($role ?: 'not said') . '".'],
            default => ['look', 'Anyone can make an account, with the role "' . $role . '".'],
        };
        $comments = match (true) {
            !is_bool($said['comments'] ?? null) => ['unknown', $not],
            $said['comments'] => ['look', 'New posts take comments, which draws spam if nothing filters it.'],
            default => ['ok', 'New posts do not take comments.'],
        };
        $admins = is_int($said['admins'] ?? null) ? $said['admins'] : 0;
        $many = match (true) {
            $admins < 1 => ['unknown', $not],
            $admins > 3 => ['look', $admins . ' accounts can do everything. Each is a way in.'],
            default => ['ok', self::count($admins, 'administrator account') . '.'],
        };

        return [
            self::fact('registration', $signUp[0], 'Accounts visitors can make', $signUp[1]),
            self::fact('comments', $comments[0], 'Comments on new posts', $comments[1]),
            self::fact('administrators', $many[0], 'Administrator accounts', $many[1]),
        ];
    }

    // --------------------------------------------------------------------------- from outside --

    /**
     * One GET of the site's own address, within the caps. Header names are in small letters.
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string, error: string, cert_until: ?int}
     */
    private function ask(string $url): array
    {
        $none = ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'not asked, the time for these checks ran out', 'cert_until' => null];

        if ($this->asked >= self::MAX_REQUESTS || $this->spent >= self::ASKING_SECONDS) {
            return $none;
        }

        $this->asked++;
        $began = hrtime(true);
        $url = (string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $m): string => rawurlencode($m[0]), $url);
        $answer = $this->http !== null
            ? ($this->http)($url, SiteReader::AGENT)
            : SiteReader::send($url, SiteReader::AGENT, self::REQUEST_SECONDS, self::REQUEST_SECONDS);
        $this->spent += (hrtime(true) - $began) / 1e9;
        $headers = [];

        foreach ($answer['headers'] as $line) {
            $parts = explode(':', (string) $line, 2);

            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
        }

        return ['status' => (int) $answer['status'], 'headers' => $headers, 'body' => (string) $answer['body'],
            'error' => (string) ($answer['error'] ?? ''), 'cert_until' => $answer['cert_until'] ?? null];
    }

    private function own(string $url): bool
    {
        try {
            return (new SiteReader($this->siteUrl))->owns($url);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * An address with its redirects followed while they stay on the site. `left` says it redirects
     * on to somewhere that was not followed: another website, or one step too many.
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string, error: string, cert_until: ?int, final: string, left: bool, cookies: list<string>}
     */
    private function follow(string $url): array
    {
        $cookies = [];

        for ($hop = 0;; $hop++) {
            $answer = $this->ask($url);
            $cookies = array_merge($cookies, $answer['headers']['set-cookie'] ?? []);
            $to = $answer['status'] >= 300 && $answer['status'] < 400 && isset($answer['headers']['location'][0])
                ? PageFacts::resolve($answer['headers']['location'][0], $url)
                : null;

            if ($to === null || !$this->own($to) || $hop >= self::HOPS) {
                return $answer + ['final' => $url, 'left' => $to !== null, 'cookies' => $cookies];
            }

            $url = explode('#', $to, 2)[0];
        }
    }

    /** @return array<string, mixed> The home page, asked once. */
    private function front(): array
    {
        if ($this->front === null) {
            $this->front = $this->own($this->siteUrl)
                ? $this->follow($this->siteUrl)
                : ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'the website\'s own address is not set', 'cert_until' => null, 'final' => '', 'left' => false, 'cookies' => []];
        }

        return $this->front;
    }

    /** @return list<array{id: string, state: string, title: string, evidence: string}> */
    private function outside(): array
    {
        $wordpress = $this->adapter->id() === 'wordpress';
        $titles = [
            'https' => 'https',
            'https-redirect' => 'Redirect from http to https',
            'certificate' => 'Certificate',
            'header-hsts' => 'Strict-Transport-Security header',
            'header-csp' => 'Content-Security-Policy header',
            'header-nosniff' => 'X-Content-Type-Options header',
            'header-frame' => 'Protection from being shown in a frame',
            'header-referrer' => 'Referrer-Policy header',
            'header-permissions' => 'Permissions-Policy header',
            'cookies' => 'Cookies set by the home page',
            'version-disclosure' => 'Version numbers given away',
            'uploads-listing' => 'Listing of the uploads folder',
        ] + ($wordpress ? [
            'user-list' => 'User names over the REST address',
            'xmlrpc' => 'xmlrpc.php',
            'readme-file' => 'WordPress readme file',
            'debug-log-served' => 'Debug log over the web',
        ] : []) + [
            'env-served' => '.env over the web',
            'git-served' => '.git over the web',
        ] + ($wordpress ? ['login-limit' => 'Limit on password guessing'] : []);

        $states = [];
        $say = static function (string $id, string $state, string $evidence) use (&$states): void {
            $states[$id] = [$state, $evidence];
        };
        $front = $this->front();
        // The https address: the one set here, or the one an http address sends visitors to.
        $secureAt = '';

        foreach ([$this->siteUrl, $front['final']] as $address) {
            $secureAt = $secureAt === '' && str_starts_with(strtolower($address), 'https://') ? $address : $secureAt;
        }

        $secureAddress = $secureAt !== '';
        $until = $front['cert_until'];

        if ($until === null && $this->http === null && $secureAddress && $this->asked < self::MAX_REQUESTS) {
            $this->asked++;
            $began = hrtime(true);
            $until = SiteReader::certificateUntil((string) parse_url($secureAt, PHP_URL_HOST), (int) (parse_url($secureAt, PHP_URL_PORT) ?: 443), self::REQUEST_SECONDS);
            $this->spent += (hrtime(true) - $began) / 1e9;
        }

        $days = $until === null ? null : (int) floor(($until - time()) / 86400);
        $refused = $front['status'] === 0 && str_contains($front['error'], 'certificate');

        if (!$secureAddress) {
            $say('certificate', 'unknown', 'The website\'s address is not https.');
        } elseif ($days !== null && $days < 0) {
            $say('certificate', 'bad', 'The certificate ran out ' . self::count(-$days, 'day') . ' ago.');
        } elseif ($refused) {
            $say('certificate', 'bad', 'A secure connection could not be made. Browsers may warn visitors away.');
        } elseif ($days === null) {
            $say('certificate', 'unknown', 'The certificate could not be read.');
        } else {
            $say('certificate', $days < 14 ? 'bad' : ($days < 30 ? 'look' : 'ok'), self::count($days, 'day') . ' left, until ' . gmdate('j F Y', (int) $until) . '.');
        }

        // Nothing came back at all: the rest would only wait to be told the same.
        if ($front['status'] !== 0) {
            $this->fromHome($front, $say);
            $this->probes($front, $wordpress, $say);
        }

        $why = $front['status'] === 0 ? 'The website could not be read from here (' . ($front['error'] ?: 'no answer') . ').' : 'This could not be read.';

        return array_map(
            static fn (string $id): array => self::fact($id, $states[$id][0] ?? 'unknown', $titles[$id], $states[$id][1] ?? $why),
            array_keys($titles)
        );
    }

    /**
     * https, the headers, cookies and version numbers, all from the home page.
     *
     * @param array<string, mixed>                  $front
     * @param \Closure(string, string, string): void $say
     */
    private function fromHome(array $front, \Closure $say): void
    {
        $secure = str_starts_with(strtolower($front['left'] ? $this->siteUrl : $front['final']), 'https://');
        $unread = 'The home page redirects somewhere that was not followed, so no page of this site was read.';

        if ($front['left']) {
            $say('https', 'unknown', $unread);
        } else {
            $say('https', $secure ? 'ok' : 'bad', $secure ? 'The home page is served over https.' : 'The home page is served over plain http, so what people type can be read on the way.');
        }
        $parts = parse_url($this->siteUrl);

        if (!str_starts_with(strtolower($this->siteUrl), 'https://') && $front['left']) {
            $say('https-redirect', 'unknown', $unread);
        } elseif (!str_starts_with(strtolower($this->siteUrl), 'https://')) {
            $say('https-redirect', $secure ? 'ok' : 'bad', $secure ? 'A visit to the http address ends on https.' : 'A visit over http stays on http.');
        } elseif (isset($parts['port']) && $parts['port'] !== 443) {
            $say('https-redirect', 'unknown', 'The address has a port of its own, so there is no plain http address to try.');
        } else {
            $plain = $this->ask('http://' . ($parts['host'] ?? '') . ($parts['path'] ?? '/'));
            $to = $plain['headers']['location'][0] ?? '';

            if ($plain['status'] >= 300 && $plain['status'] < 400 && str_starts_with(strtolower($to), 'https://') && $this->own($to)) {
                $say('https-redirect', 'ok', 'http answers with a redirect (' . $plain['status'] . ') to https.');
            } elseif ($plain['status'] >= 200 && $plain['status'] < 300) {
                $say('https-redirect', 'bad', 'The http address answers with a page and does not send visitors to https.');
            } else {
                $say('https-redirect', 'unknown', 'The http address gave no clear answer.');
            }
        }

        if ($front['left'] || $front['status'] < 200 || $front['status'] >= 300) {
            $why = $front['left'] ? 'The home page redirects somewhere that was not followed: another website, or too many steps.' : 'The home page answered ' . $front['status'] . ', so its headers are not the site\'s usual ones.';

            foreach (['header-hsts', 'header-csp', 'header-nosniff', 'header-frame', 'header-referrer', 'header-permissions', 'cookies', 'version-disclosure'] as $id) {
                $say($id, 'unknown', $why);
            }

            return;
        }

        $header = static fn (string $name): string => implode(', ', $front['headers'][$name] ?? []);
        $set = static function (string $id, bool $good, string $name) use ($say): void {
            $say($id, $good ? 'ok' : 'look', $name . ($good ? ' is sent with the home page.' : ' is not sent with the home page.'));
        };
        $csp = $header('content-security-policy');

        if ($secure) {
            $set('header-hsts', $header('strict-transport-security') !== '', 'Strict-Transport-Security');
        } else {
            $say('header-hsts', 'unknown', 'Browsers only read this over https, and the site is not on https.');
        }

        $set('header-csp', $csp !== '', 'Content-Security-Policy');
        $set('header-nosniff', stripos($header('x-content-type-options'), 'nosniff') !== false, 'X-Content-Type-Options: nosniff');
        $set('header-frame', $header('x-frame-options') !== '' || stripos($csp, 'frame-ancestors') !== false, 'Frame protection (X-Frame-Options or frame-ancestors)');
        $set('header-referrer', $header('referrer-policy') !== '' && stripos($header('referrer-policy'), 'unsafe-url') === false, 'A safe Referrer-Policy');
        $set('header-permissions', $header('permissions-policy') !== '', 'Permissions-Policy');

        $bare = [];

        foreach ($front['cookies'] as $cookie) {
            $pieces = array_map('trim', explode(';', $cookie));
            // The name only: what follows "=" is the visitor's own, and is never kept.
            $name = self::shownPath(explode('=', (string) array_shift($pieces), 2)[0]);
            $flags = array_map(static fn (string $p): string => strtolower(explode('=', $p, 2)[0]), $pieces);
            $missing = array_values(array_filter(['Secure', 'HttpOnly'], static fn (string $f): bool => !in_array(strtolower($f), $flags, true)));

            if ($missing !== []) {
                $bare[$name] = $name . ' (no ' . implode(', no ', $missing) . ')';
            }
        }

        $say('cookies', $bare === [] ? 'ok' : 'look', $bare !== []
            ? implode('; ', array_slice($bare, 0, 8)) . '.'
            : ($front['cookies'] === [] ? 'The home page sets no cookies.' : 'Every cookie of the home page has Secure and HttpOnly.'));

        $told = [];

        foreach (['server' => 'Server', 'x-powered-by' => 'X-Powered-By', 'x-generator' => 'X-Generator'] as $name => $label) {
            if (preg_match('/\d+\.\d+/', $header($name)) === 1) {
                $told[] = $label . ': ' . $this->words($header($name), 80);
            }
        }

        if (preg_match('/<meta\s[^>]{0,100}?name=["\']generator["\'][^>]{0,100}?content=["\']([^"\'<>]{0,80}\d+\.\d+[^"\'<>]{0,40})["\']/i', $front['body'], $m) === 1) {
            $told[] = 'generator tag: ' . $this->words($m[1], 80);
        }

        $say('version-disclosure', $told === [] ? 'ok' : 'look', $told === []
            ? 'No version numbers in the home page\'s headers or generator tag.'
            : implode('; ', $told) . '.');
    }

    /**
     * Files and addresses that should not answer. A page that says "not found" with a 200 must not
     * count as found: each answer is held against the one for an address made up on the spot, and
     * must also look like the thing asked for.
     *
     * @param array<string, mixed>                  $front
     * @param \Closure(string, string, string): void $say
     */
    private function probes(array $front, bool $wordpress, \Closure $say): void
    {
        $parts = parse_url($front['left'] ? $this->siteUrl : $front['final']);
        $base = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . rtrim((string) (parse_url($this->siteUrl, PHP_URL_PATH) ?: ''), '/') . '/';
        $nothing = $this->follow($base . 'wgl-' . bin2hex(random_bytes(8)));

        // 'there', 'not there', or null when it could not be told.
        $probe = function (string $path, \Closure $is) use ($base, $nothing): ?string {
            $answer = $this->follow($base . $path);
            $status = $answer['status'];

            // Refused the way a made-up address is: something in front is turning these checks away.
            $blocked = in_array($status, [401, 403], true) && $nothing['status'] === $status;

            if ($status === 0 || $answer['left'] || $blocked || $status === 429 || $status >= 500) {
                return null;
            }

            if ($status === $nothing['status'] && $answer['body'] === $nothing['body']) {
                return 'not there';
            }

            return $is($status, $answer['body']) ? 'there' : 'not there';
        };
        $tell = static function (string $id, ?string $found, string $state, string $there, string $not) use ($say): void {
            $say($id, $found === null ? 'unknown' : ($found === 'there' ? $state : 'ok'), $found === null ? 'The website gave no clear answer.' : ($found === 'there' ? $there : $not));
        };
        $page = static fn (string $body): bool => preg_match('/<(?:!doctype|html|head|body)\b/i', substr($body, 0, 2000)) === 1;
        $uploads = $this->uploads();

        $tell(
            'env-served',
            $probe('.env', static fn (int $s, string $b): bool => $s === 200 && !$page($b) && preg_match('/^[ \t]*(?:export[ \t]+)?[A-Za-z_][A-Za-z0-9_.]{1,60}[ \t]*=/m', $b) === 1),
            'bad',
            '/.env can be fetched by anyone. Treat every key in it as known and change it.',
            '/.env is not served.'
        );
        $tell(
            'git-served',
            $probe('.git/HEAD', static fn (int $s, string $b): bool => $s === 200 && preg_match('#^(?:ref: refs/|[0-9a-f]{40}\s*$)#', $b) === 1),
            'bad',
            '/.git/HEAD can be fetched, so the site\'s code and its history can be taken.',
            '/.git/HEAD is not served.'
        );

        if ($wordpress) {
            $tell(
                'debug-log-served',
                $probe('wp-content/debug.log', static fn (int $s, string $b): bool => $s === 200 && !$page($b) && preg_match('/^\[\d{2}-[A-Za-z]{3}-\d{4} |\bPHP (?:Notice|Warning|Fatal|Deprecated|Parse)/m', $b) === 1),
                'bad',
                '/wp-content/debug.log can be fetched by anyone.',
                '/wp-content/debug.log is not served.'
            );
        }

        $tell(
            'uploads-listing',
            $probe($uploads . '/', static fn (int $s, string $b): bool => $s === 200 && preg_match('#<(?:title|h1)>\s*Index of\b#i', $b) === 1),
            'bad',
            '/' . $uploads . '/ lists its files to anyone.',
            '/' . $uploads . '/ does not list its files.'
        );

        if ($wordpress) {
            $count = 0;
            $users = static function (int $status, string $body) use (&$count): bool {
                $list = $status === 200 ? json_decode($body, true) : null;
                $count = is_array($list) && array_is_list($list)
                    ? count(array_filter($list, static fn (mixed $u): bool => is_array($u) && (isset($u['slug']) || isset($u['name']))))
                    : 0;

                return $count > 0;
            };
            $listed = $probe('wp-json/wp/v2/users', $users);

            // With plain permalinks the same list is under another address.
            if ($listed === 'not there') {
                $listed = $probe('?rest_route=/wp/v2/users', $users);
            }

            $tell('user-list', $listed, 'look', 'Anyone can read the names of ' . self::count($count, 'user') . ' from the site\'s REST address.', 'The REST address gives no user names.');
            $tell(
                'xmlrpc',
                $probe('xmlrpc.php', static fn (int $s, string $b): bool => str_contains($b, 'XML-RPC server accepts POST requests only')),
                'look',
                'xmlrpc.php answers. It lets passwords be tried many at a time.',
                'xmlrpc.php does not answer.'
            );
            $tell(
                'readme-file',
                $probe('readme.html', static fn (int $s, string $b): bool => $s === 200 && preg_match('#<title>[^<]{0,80}ReadMe#i', $b) === 1),
                'look',
                '/readme.html is served, which shows the site runs WordPress.',
                '/readme.html is not served.'
            );

            $form = $probe('wp-login.php', static fn (int $s, string $b): bool => $s === 200 && str_contains($b, 'loginform'));
            $limits = array_values(array_map(
                static fn (array $p): string => $p['name'],
                array_filter($this->plugins(), static fn (array $p): bool => $p['active'] === true && in_array(self::slug($p['file']), self::KINDS['limits'], true))
            ));
            $say('login-limit', 'unknown', ($form === 'there' ? 'A sign-in page is at wp-login.php. ' : 'No sign-in form was seen at wp-login.php. ')
                . ($limits !== [] ? $limits[0] . ' is switched on, which can limit tries; its settings are not read.' : 'Whether repeated wrong passwords are limited cannot be told from outside.'));
        }
    }

    // ---------------------------------------------------------------------------------- small --

    /** Text from the site, fit to hand on: one line, no email address, no long dash, no longer than $most. */
    private function words(mixed $words, int $most): string
    {
        if (!is_string($words)) {
            return '';
        }

        $words = mb_scrub(mb_substr($words, 0, 2000), 'UTF-8');
        $words = (string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $words);
        $words = (string) preg_replace('/[^\s@<>()"\',;:]+@[^\s@<>()"\',;:]+\.[^\s@<>()"\',;:]+/u', '[email address]', $words);
        $words = str_replace(["\u{2014}", "\u{2013}", "\u{2026}"], ['-', '-', '.'], $words);

        return trim(mb_substr($words, 0, $most));
    }

    /** @return list<string> */
    private function wordList(mixed $list, int $count, int $most): array
    {
        $out = is_array($list) ? array_map(fn (mixed $one): string => $this->words($one, $most), array_slice(array_values($list), 0, $count)) : [];

        return array_values(array_filter($out, static fn (string $w): bool => $w !== ''));
    }

    /**
     * A file's path or a cookie's name as it is told: backup tools and sessions put hard to guess
     * letters in names so that nobody finds them, so those are not written out.
     */
    private static function shownPath(string $path): string
    {
        $path = (string) preg_replace('/(?<![A-Za-z0-9])(?=[A-Za-z]*\d)(?=\d*[A-Za-z])[A-Za-z0-9]{10,}(?![A-Za-z0-9])/', '***', mb_scrub($path, 'UTF-8'));
        $path = (string) preg_replace('/[^\s\/@]+@[^\s\/@]+\.[A-Za-z]{2,}/u', '[email address]', $path);
        $path = str_replace(["\u{2014}", "\u{2013}", "\u{2026}"], ['-', '-', '.'], (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $path));

        return mb_substr($path, 0, 160);
    }

    /** A line of a WordPress file header, read the way WordPress reads it. */
    private function header(string $head, string $key): string
    {
        return preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($key, '/') . ':(.*)$/mi', str_replace("\r", "\n", $head), $m) === 1
            ? $this->words((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', strip_tags($m[1])), 100)
            : '';
    }

    private static function count(int $n, string $what): string
    {
        return $n . ' ' . $what . ($n === 1 ? '' : 's');
    }

    /** "6.8.1" as 68: WordPress counts its releases in tenths. */
    private static function series(string $version): ?int
    {
        return preg_match('/^(\d+)\.(\d)/', $version, $m) === 1 ? (int) $m[1] * 10 + (int) $m[2] : null;
    }

    private static function slug(string $file): string
    {
        return str_contains($file, '/') ? dirname($file) : basename($file, '.php');
    }

    private static function read(string $file, int $most = 262_144): string
    {
        $text = is_file($file) ? @file_get_contents($file, false, null, 0, $most) : false;

        return $text === false ? '' : $text;
    }

    private static function day(string $file): ?string
    {
        $time = @filemtime($file);

        return $time === false ? null : gmdate('Y-m-d', $time);
    }

    /** The day anything in a folder was last written, from its first 400 files and folders. */
    private static function newest(string $folder): ?string
    {
        $queue = [$folder];
        $newest = 0;
        $seen = 0;

        for ($at = 0; isset($queue[$at]) && $seen < 400; $at++) {
            foreach (@scandir($queue[$at]) ?: [] as $name) {
                if ($name === '.' || $name === '..' || $name === '.git' || $name === 'node_modules' || ++$seen > 400) {
                    continue;
                }

                $path = $queue[$at] . '/' . $name;
                $newest = max($newest, (int) @filemtime($path));

                if (is_dir($path) && !is_link($path)) {
                    $queue[] = $path;
                }
            }
        }

        return $newest > 0 ? gmdate('Y-m-d', $newest) : null;
    }

    /** @return list<string> The folders inside a folder, by name. */
    private static function folders(string $folder): array
    {
        return array_slice(array_values(array_filter(
            @scandir($folder) ?: [],
            static fn (string $name): bool => $name[0] !== '.' && is_dir($folder . '/' . $name)
        )), 0, 250);
    }

    /** @return array<string, list<string>> Each folder's PHP files. */
    private static function perFolder(string $folder): array
    {
        $out = [];

        foreach (self::folders($folder) as $name) {
            $out[$name] = self::matching($folder . '/' . $name, ['*.php']);
        }

        return $out;
    }

    /**
     * Files under $folder whose path follows $parts, each "*", "*.ext" or a name. Not glob(): a
     * site's folder may have brackets in its name.
     *
     * @param list<string> $parts
     * @return list<string>
     */
    private static function matching(string $folder, array $parts): array
    {
        $part = array_shift($parts);
        $found = [];

        foreach (@scandir($folder) ?: [] as $name) {
            if ($name[0] === '.' || ($part !== '*' && $part !== $name && !($part[0] === '*' && str_ends_with($name, substr($part, 1))))) {
                continue;
            }

            $path = $folder . '/' . $name;

            if ($parts === [] ? is_file($path) : is_dir($path)) {
                $found = array_merge($found, $parts === [] ? [$path] : self::matching($path, $parts));
            }

            if (count($found) >= 300) {
                break;
            }
        }

        return $found;
    }
}
