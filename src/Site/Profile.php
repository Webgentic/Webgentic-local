<?php

declare(strict_types=1);

namespace Webgentic\Local\Site;

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cms\AdapterInterface;

/**
 * A short map of the site, built from the files by code, not by the AI.
 *
 * Every request to the AI otherwise starts with a search through the theme to find which
 * template prints the header or where the colours live. Doing that search once here, and
 * handing the result over with each request, saves it. The owner sees the same text in
 * Settings, so they can tell what the AI has been told about their site.
 *
 * The map only names paths the deny-list lets the agent read and that sit inside the adapter's
 * content paths, so it can never reveal a file the agent could not open itself.
 */
final class Profile
{
    private const TEMPLATE_EXTENSIONS = ['php', 'phtml', 'twig', 'html', 'htm', 'liquid'];
    private const STYLE_EXTENSIONS = ['css', 'scss'];

    private const MAX_TEMPLATES = 60;
    private const MAX_STYLESHEETS = 30;
    private const MAX_SCRIPTS = 20;
    private const MAX_PROPERTIES = 40;
    private const MAX_HEX = 8;
    private const MAX_FONTS = 5;
    private const MAX_CSS_BYTES = 409600;
    private const MAX_DEPTH = 10;
    // A runaway tree (a vendored monorepo outside a skipped folder) must not stall a request.
    private const MAX_VISITED = 8000;

    /** @var list<string> */
    private const SKIPPED_DIRECTORIES = [
        'node_modules', 'vendor', '.git', 'cache', 'caches', '.cache', 'bower_components',
    ];

    /**
     * Roles of the usual WordPress theme files, by path inside the theme folder.
     *
     * @var array<string, string>
     */
    private const THEME_ROLES = [
        'header.php' => 'the header on every page',
        'footer.php' => 'the footer on every page',
        'functions.php' => 'theme functions',
        'front-page.php' => 'the home page',
        'home.php' => 'the blog page',
        'index.php' => 'the fallback template for any page',
        'page.php' => 'a single page',
        'single.php' => 'a single post',
        'archive.php' => 'lists of posts (archives)',
        '404.php' => 'the page not found page',
        'sidebar.php' => 'the sidebar',
        'search.php' => 'search results',
        'comments.php' => 'the comments area',
        'parts/header.html' => 'the header on every page',
        'parts/footer.html' => 'the footer on every page',
    ];

    /**
     * @param list<string> $inUse The folders of the theme the site uses, as the CMS says them (the theme, then
     *                            the one it is a child of): only those themes are mapped, and the others are
     *                            named. Empty when the CMS does not say: every theme is mapped, newest first.
     * @return array{text: string, files: int, built_at_hash: string}
     */
    public static function build(
        AdapterInterface $adapter,
        string $appRoot,
        DenyList $deny,
        int $maxBytes = 6000,
        array $inUse = []
    ): array {
        $root = rtrim(str_replace('\\', '/', $appRoot), '/');
        $realRoot = realpath($root);
        $isWordPress = $adapter->id() === 'wordpress';
        $unused = [];

        $units = $realRoot === false ? [] : self::units($adapter, $root, $realRoot, $isWordPress, $inUse, $unused);

        /** @var array<string, true> $seen */
        $seen = [];
        $templatesByUnit = [];
        $styles = [];
        $scripts = [];
        $themeJson = [];
        $looked = [];
        $visited = 0;

        foreach ($units as $unit) {
            $files = [];
            self::walk($unit['abs'], $unit['rel'], $adapter, $deny, $files, $visited, 0);

            foreach ($files as $file) {
                if (isset($seen[$file['rel']])) {
                    continue;
                }

                $extension = strtolower(pathinfo($file['rel'], PATHINFO_EXTENSION));
                $kind = null;

                if ($unit['theme'] && $file['rel'] === $unit['rel'] . '/theme.json') {
                    $kind = 'themejson';
                } elseif (in_array($extension, self::STYLE_EXTENSIONS, true)) {
                    $kind = 'style';
                } elseif ($extension === 'js') {
                    $kind = 'script';
                } elseif (
                    in_array($extension, self::TEMPLATE_EXTENSIONS, true)
                    && self::isTemplate($file['rel'], $extension, $unit, $isWordPress)
                ) {
                    $kind = 'template';
                }

                if ($kind === null) {
                    continue;
                }

                $seen[$file['rel']] = true;
                $looked[] = $file['rel'] . ':' . $file['size'] . ':' . $file['mtime'];

                if ($kind === 'style') {
                    $styles[] = $file;
                } elseif ($kind === 'script') {
                    $scripts[] = $file;
                } elseif ($kind === 'themejson') {
                    $themeJson[] = ['unit' => $unit, 'file' => $file];
                } else {
                    $templatesByUnit[$unit['rel']][] = $file;
                }
            }
        }

        sort($looked, SORT_STRING);
        // The same files give another map when the CMS says which theme is in use, so that is part of what it was made from.
        $roles = array_map(static fn (array $unit): string => $unit['use'] . ':' . $unit['rel'], array_filter($units, static fn (array $unit): bool => $unit['use'] > 0));
        $hash = sha1(implode("\n", $looked) . ($roles === [] ? '' : "\nin use: " . implode(',', $roles) . "\nnot in use: " . implode(',', $unused)));

        $lines = ['Site map for the AI, built by Webgentic from the files (not the database).'];

        foreach ($units as $unit) {
            $templates = $templatesByUnit[$unit['rel']] ?? [];

            if ($templates === []) {
                continue;
            }

            usort($templates, static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']));
            $lines[] = '';
            $lines[] = 'Templates in ' . ($unit['rel'] === '' ? '. (site root)' : $unit['rel'])
                . (['', ' (the theme the site uses)', ' (the theme it is a child of)'][$unit['use']] ?? '') . ':';

            foreach (array_slice($templates, 0, self::MAX_TEMPLATES) as $file) {
                $role = $unit['theme'] ? self::roleOf(substr($file['rel'], strlen($unit['rel']) + 1)) : null;
                $lines[] = '- ' . self::clean($file['rel']) . ($role !== null ? ' (' . $role . ')' : '');
            }

            if (count($templates) > self::MAX_TEMPLATES) {
                $lines[] = '- ... and ' . (count($templates) - self::MAX_TEMPLATES) . ' more';
            }
        }

        if ($unused !== []) {
            $lines[] = '';
            $lines[] = 'Themes that are installed and not in use: ' . self::clean(implode(', ', array_slice($unused, 0, 20)))
                . (count($unused) > 20 ? ' and ' . (count($unused) - 20) . ' more' : '') . '.';
        }

        // Biggest first, because the large stylesheet is nearly always the main one.
        usort($styles, static fn (array $a, array $b): int => [$b['size'], $a['rel']] <=> [$a['size'], $b['rel']]);

        if ($styles !== []) {
            $lines[] = '';
            $lines[] = 'Stylesheets:';

            foreach (array_slice($styles, 0, self::MAX_STYLESHEETS) as $file) {
                $lines[] = '- ' . self::clean($file['rel']) . ' ('
                    . number_format($file['size'] / 1024, 1, '.', '') . ' KB)';
            }
        }

        $design = self::designLines(self::styleFilesInUnitOrder($styles, $units));

        if ($design !== []) {
            $lines[] = '';
            $lines[] = 'Colours and fonts in use:';
            array_push($lines, ...$design);
        }

        foreach ($themeJson as $entry) {
            $block = self::themeJsonLines($entry['unit']['rel'], $entry['file']['abs']);

            if ($block !== []) {
                $lines[] = '';
                array_push($lines, ...$block);
            }
        }

        $chosen = self::chooseScripts($scripts);

        if ($chosen !== []) {
            $lines[] = '';
            $lines[] = 'Scripts:';

            foreach ($chosen as $file) {
                $lines[] = '- ' . self::clean($file['rel']);
            }
        }

        return [
            'text' => self::fit($lines, $maxBytes),
            'files' => count($looked),
            'built_at_hash' => $hash,
        ];
    }

    /**
     * The folders to map. A WordPress themes folder is split into one unit per theme. When the CMS
     * says which theme the site uses ($inUse), only that theme and the one it is a child of are
     * mapped, in that order, and the names of the others go into $unused. When it does not, or names
     * no folder that is there, every theme is mapped, newest first: a guess at the one being worked on.
     *
     * @param list<string> $inUse
     * @param list<string> $unused
     * @return list<array{abs: string, rel: string, theme: bool, plugin: bool, use: int}> use: 1 the theme in use, 2 the one it is a child of, 0 anything else
     */
    private static function units(AdapterInterface $adapter, string $root, string $realRoot, bool $isWordPress, array $inUse = [], array &$unused = []): array
    {
        $units = [];
        $inUse = array_values(array_unique(array_map(static fn (mixed $one): string => is_string($one) ? trim(str_replace('\\', '/', $one), '/') : '', $inUse)));
        $realRoot = str_replace('\\', '/', $realRoot);

        foreach ($adapter->contentPaths() as $relative) {
            $relative = trim(str_replace('\\', '/', $relative), '/');
            $relative = $relative === '.' ? '' : $relative;
            $abs = $relative === '' ? $root : $root . '/' . $relative;

            if (!is_dir($abs)) {
                continue;
            }

            $real = realpath($abs);

            // A content folder that resolves outside the site is not ours to describe.
            if ($real === false || !self::inside(str_replace('\\', '/', $real), $realRoot)) {
                continue;
            }

            $kind = $isWordPress ? basename($relative) : '';

            if ($kind === 'themes' || $kind === 'plugins') {
                $children = [];

                foreach (self::sortedEntries($abs) as $name) {
                    $child = $abs . '/' . $name;

                    if (is_dir($child) && !is_link($child) && !in_array($name, self::SKIPPED_DIRECTORIES, true)) {
                        $children[] = ['name' => $name, 'time' => self::freshness($child)];
                    }
                }

                usort(
                    $children,
                    static fn (array $a, array $b): int => [$b['time'], $a['name']] <=> [$a['time'], $b['name']]
                );

                // The place of each theme among the ones in use. Every one of them has to be a folder here, or none
                // is believed: with the theme missing, the one it is a child of would be taken for the theme in use.
                $place = static fn (array $child): int|false => $kind === 'themes' ? array_search($relative . '/' . $child['name'], $inUse, true) : false;
                $known = array_filter($children, static fn (array $child): bool => $place($child) !== false);
                $known = count($known) === count($inUse) ? $known : [];

                if ($known !== []) {
                    usort($known, static fn (array $a, array $b): int => $place($a) <=> $place($b));
                    array_push($unused, ...array_map(static fn (array $child): string => $child['name'], array_udiff($children, $known, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']))));
                    sort($unused, SORT_STRING);
                    $children = array_values($known);
                }

                foreach ($children as $child) {
                    $units[] = [
                        'abs' => $abs . '/' . $child['name'],
                        'rel' => $relative . '/' . $child['name'],
                        'theme' => $kind === 'themes',
                        'plugin' => $kind === 'plugins',
                        'use' => $known === [] ? 0 : min((int) $place($child) + 1, 2),
                    ];
                }

                continue;
            }

            $units[] = [
                'abs' => $abs,
                'rel' => $relative,
                'theme' => false,
                'plugin' => $isWordPress && $kind === 'mu-plugins',
                'use' => 0,
            ];
        }

        return $units;
    }

    /** Newest mtime of a folder and its top-level files: editing a file does not touch the folder's own. */
    private static function freshness(string $dir): int
    {
        $newest = (int) @filemtime($dir);

        foreach (self::sortedEntries($dir) as $name) {
            if (is_file($dir . '/' . $name)) {
                $newest = max($newest, (int) @filemtime($dir . '/' . $name));
            }
        }

        return $newest;
    }

    /** @return list<string> */
    private static function sortedEntries(string $dir): array
    {
        $names = @scandir($dir);

        if ($names === false) {
            return [];
        }

        $names = array_values(array_filter($names, static fn (string $n): bool => $n !== '.' && $n !== '..'));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Collect every file below $abs that the agent may read.
     *
     * @param list<array{rel: string, abs: string, size: int, mtime: int}> $out
     */
    private static function walk(
        string $abs,
        string $rel,
        AdapterInterface $adapter,
        DenyList $deny,
        array &$out,
        int &$visited,
        int $depth
    ): void {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        foreach (self::sortedEntries($abs) as $name) {
            if (++$visited > self::MAX_VISITED) {
                return;
            }

            $path = $abs . '/' . $name;
            $childRel = $rel === '' ? $name : $rel . '/' . $name;

            // Links are skipped outright: following one is how a map would leak a file from
            // outside the site.
            if (is_link($path)) {
                continue;
            }

            if (is_dir($path)) {
                if (
                    in_array($name, self::SKIPPED_DIRECTORIES, true)
                    || self::ignored($childRel, $adapter)
                    || !$deny->mayRead($path)->allowed
                ) {
                    continue;
                }

                self::walk($path, $childRel, $adapter, $deny, $out, $visited, $depth + 1);

                continue;
            }

            if (!is_file($path) || !$deny->mayRead($path)->allowed) {
                continue;
            }

            $out[] = [
                'rel' => $childRel,
                'abs' => $path,
                'size' => (int) @filesize($path),
                'mtime' => (int) @filemtime($path),
            ];
        }
    }

    private static function ignored(string $rel, AdapterInterface $adapter): bool
    {
        foreach ($adapter->ignorePaths() as $ignore) {
            $ignore = trim(str_replace('\\', '/', $ignore), '/');

            if ($ignore === $rel || (!str_contains($ignore, '/') && basename($rel) === $ignore)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this file a template worth listing? On WordPress, a plugin's ordinary PHP is code,
     * not a template, and would crowd the map out.
     *
     * @param array{abs: string, rel: string, theme: bool, plugin: bool} $unit
     */
    private static function isTemplate(string $rel, string $extension, array $unit, bool $isWordPress): bool
    {
        if (!$isWordPress || !$unit['plugin'] || $extension !== 'php') {
            return true;
        }

        return preg_match('#/(templates|views|template-parts)/#', '/' . $rel) === 1;
    }

    private static function roleOf(string $inTheme): ?string
    {
        if (isset(self::THEME_ROLES[$inTheme])) {
            return self::THEME_ROLES[$inTheme];
        }

        if (str_starts_with($inTheme, 'template-parts/')) {
            return 'a reusable part of a page';
        }

        if (str_starts_with($inTheme, 'templates/') && str_ends_with($inTheme, '.html')) {
            return 'a block theme template';
        }

        if (str_starts_with($inTheme, 'parts/') && str_ends_with($inTheme, '.html')) {
            return 'a block theme part';
        }

        return null;
    }

    /**
     * Stylesheets in the order the units were mapped (the newest theme first), then by path,
     * so "first value wins" favours the theme being worked on.
     *
     * @param list<array{rel: string, abs: string, size: int, mtime: int}> $styles
     * @param list<array{abs: string, rel: string, theme: bool, plugin: bool}> $units
     * @return list<array{rel: string, abs: string, size: int, mtime: int}>
     */
    private static function styleFilesInUnitOrder(array $styles, array $units): array
    {
        $order = static function (array $file) use ($units): int {
            foreach ($units as $index => $unit) {
                if ($unit['rel'] === '' || str_starts_with($file['rel'], $unit['rel'] . '/')) {
                    return $index;
                }
            }

            return count($units);
        };

        usort($styles, static fn (array $a, array $b): int => [$order($a), $a['rel']] <=> [$order($b), $b['rel']]);

        return $styles;
    }

    /**
     * @param list<array{rel: string, abs: string, size: int, mtime: int}> $styles
     * @return list<string>
     */
    private static function designLines(array $styles): array
    {
        /** @var array<string, string> $properties */
        $properties = [];
        /** @var array<string, int> $hex */
        $hex = [];
        /** @var array<string, int> $fonts */
        $fonts = [];

        foreach ($styles as $file) {
            $css = @file_get_contents($file['abs'], false, null, 0, self::MAX_CSS_BYTES);

            if ($css === false || $css === '') {
                continue;
            }

            $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);

            if (strtolower(pathinfo($file['rel'], PATHINFO_EXTENSION)) === 'scss') {
                $css = (string) preg_replace('#^\s*//.*$#m', '', $css);
            }

            if (preg_match_all('/(--[A-Za-z0-9_-]+)\s*:\s*([^;{}]+)/', $css, $found, PREG_SET_ORDER) > 0) {
                foreach ($found as $match) {
                    $name = $match[1];
                    $value = trim($match[2]);

                    if (isset($properties[$name]) || count($properties) >= self::MAX_PROPERTIES) {
                        continue;
                    }

                    if (self::isColourValue($value) || self::isFontProperty($name, $value)) {
                        $properties[$name] = $value;
                    }
                }
            }

            // Only declaration values are searched, so an id selector such as "#add" is not
            // mistaken for a colour.
            if (preg_match_all('/:\s*([^;{}]+)[;}]/', $css, $declarations) > 0) {
                foreach ($declarations[1] as $value) {
                    $pattern = '/#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})(?![0-9a-zA-Z_-])/';

                    if (preg_match_all($pattern, $value, $colours) > 0) {
                        foreach ($colours[1] as $colour) {
                            $colour = strtolower(strlen($colour) === 3
                                ? $colour[0] . $colour[0] . $colour[1] . $colour[1] . $colour[2] . $colour[2]
                                : $colour);
                            $hex['#' . $colour] = ($hex['#' . $colour] ?? 0) + 1;
                        }
                    }
                }
            }

            if (preg_match_all('/font-family\s*:\s*([^;}]+)/i', $css, $families) > 0) {
                foreach ($families[1] as $family) {
                    $family = trim($family);

                    if ($family !== '' && !str_starts_with(strtolower($family), 'var(')) {
                        $fonts[$family] = ($fonts[$family] ?? 0) + 1;
                    }
                }
            }
        }

        $lines = [];

        foreach ($properties as $name => $value) {
            $lines[] = '- ' . self::clean($name) . ': ' . self::clean($value);
        }

        if ($hex !== []) {
            uksort($hex, static fn (string $a, string $b): int => [$hex[$b], $a] <=> [$hex[$a], $b]);
            $parts = [];

            foreach (array_slice($hex, 0, self::MAX_HEX, true) as $colour => $count) {
                $parts[] = $colour . ' (' . $count . ')';
            }

            $lines[] = 'Most used colours: ' . implode(', ', $parts);
        }

        if ($fonts !== []) {
            uksort($fonts, static fn (string $a, string $b): int => [$fonts[$b], $a] <=> [$fonts[$a], $b]);
            $lines[] = 'Most used font-family values:';

            foreach (array_slice($fonts, 0, self::MAX_FONTS, true) as $family => $count) {
                $lines[] = '- ' . self::clean((string) $family) . ' (' . $count . ')';
            }
        }

        return $lines;
    }

    private static function isColourValue(string $value): bool
    {
        return preg_match('/^(#[0-9a-fA-F]{3,8}|(rgb|rgba|hsl|hsla)\s*\()/i', $value) === 1;
    }

    private static function isFontProperty(string $name, string $value): bool
    {
        if (
            preg_match('/font|family/i', $name) !== 1
            || preg_match('/size|weight|height|spacing|style/i', $name) === 1
        ) {
            return false;
        }

        return str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "'");
    }

    /**
     * @return list<string>
     */
    private static function themeJsonLines(string $themeRel, string $abs): array
    {
        $raw = @file_get_contents($abs, false, null, 0, self::MAX_CSS_BYTES);
        $data = $raw === false ? null : json_decode($raw, true);

        if (!is_array($data)) {
            return [];
        }

        $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        $color = is_array($settings['color'] ?? null) ? $settings['color'] : [];
        $typography = is_array($settings['typography'] ?? null) ? $settings['typography'] : [];

        $colours = [];

        foreach (self::listOf($color['palette'] ?? null) as $entry) {
            if (is_array($entry) && is_string($entry['slug'] ?? null) && is_string($entry['color'] ?? null)) {
                $colours[] = self::clean($entry['slug']) . ' ' . self::clean($entry['color']);
            }
        }

        $names = [];

        foreach (self::listOf($typography['fontFamilies'] ?? null) as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $names[] = self::clean($entry['name']);
            }
        }

        if ($colours === [] && $names === []) {
            return [];
        }

        $lines = ['theme.json in ' . $themeRel . ':'];

        if ($colours !== []) {
            $lines[] = 'Palette: ' . implode(', ', array_slice($colours, 0, 40));
        }

        if ($names !== []) {
            $lines[] = 'Font families: ' . implode(', ', array_slice($names, 0, 20));
        }

        return $lines;
    }

    /**
     * theme.json writes a palette either as a list or as {"theme": [...]}, depending on the
     * level it is set at.
     *
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        if (array_is_list($value)) {
            return $value;
        }

        foreach (['theme', 'custom', 'default'] as $key) {
            if (isset($value[$key]) && is_array($value[$key]) && array_is_list($value[$key])) {
                return $value[$key];
            }
        }

        return [];
    }

    /**
     * Prefer ordinary scripts; fall back to minified ones only when nothing else exists.
     *
     * @param list<array{rel: string, abs: string, size: int, mtime: int}> $scripts
     * @return list<array{rel: string, abs: string, size: int, mtime: int}>
     */
    private static function chooseScripts(array $scripts): array
    {
        $plain = array_values(array_filter(
            $scripts,
            static fn (array $f): bool => !str_ends_with(strtolower($f['rel']), '.min.js')
        ));
        $chosen = $plain !== [] ? $plain : $scripts;
        usort($chosen, static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']));

        return array_slice($chosen, 0, self::MAX_SCRIPTS);
    }

    /**
     * Join the lines, dropping whole lines from the end so the text never exceeds the budget.
     *
     * @param list<string> $lines
     */
    private static function fit(array $lines, int $maxBytes): string
    {
        $text = implode("\n", $lines);

        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        $marker = '(cut short)';
        $kept = [];
        $length = strlen($marker);

        foreach ($lines as $line) {
            // +1 for the newline that separates this line from the next.
            if ($length + strlen($line) + 1 > $maxBytes) {
                break;
            }

            $kept[] = $line;
            $length += strlen($line) + 1;
        }

        $kept[] = $marker;

        return implode("\n", $kept);
    }

    /** File names and CSS values go into a prompt, so strip anything that could break a line. */
    private static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);

        return strlen($value) > 120 ? substr($value, 0, 120) . '...' : $value;
    }

    private static function inside(string $path, string $root): bool
    {
        $root = rtrim($root, '/');

        return $path === $root || str_starts_with($path, $root . '/');
    }
}
