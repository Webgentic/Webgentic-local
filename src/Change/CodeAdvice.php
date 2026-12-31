<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Three kinds of advice on a change, shown next to the diff before Approve.
 *
 *  - code: added lines that run another program, run text as code, decode hidden text, fetch
 *    from another site while the page loads, print what a visitor sent, or load a script or
 *    stylesheet from another host. Each is sometimes right; none should go live unread.
 *  - size: a change big enough that a quick read could miss something. Approve then asks the
 *    reviewer to say they have read it all, and the daemon checks that, not only the button.
 *  - asset: a picture, font, stylesheet or script the new lines point at that is neither in
 *    the site nor in the change.
 *
 * Like MarkupAdvice, only the lines a change ADDS are read, and where a value is built by PHP
 * or Twig the rule stays quiet: it may well be right when the page runs. Code and asset advice
 * never stop Approve; size advice only asks for the tick.
 */
final class CodeAdvice
{
    public const KIND_CODE = 'code';
    public const KIND_SIZE = 'size';
    public const KIND_ASSET = 'asset';
    /** Debugging left in: var_dump, console.log, a Twig dump, errors shown to visitors. */
    public const KIND_DEBUG = 'debug';
    /** A file that every page, or the whole site, depends on. */
    public const KIND_IMPACT = 'impact';
    /** A heavy picture, or an SVG picture that holds a script. */
    public const KIND_MEDIA = 'media';

    /** A new or changed picture larger than this is named: pages that show it load slowly. */
    public const HEAVY_PICTURE_BYTES = 500 * 1024;
    private const PICTURE = '/\.(?:png|jpe?g|gif|webp|avif|bmp|tiff?)$/i';

    /** A change of more files than this asks the reviewer to confirm. */
    public const MAX_FILES = 10;
    /** A file with more added and removed lines than this asks too. */
    public const MAX_LINES = 300;
    /** A file losing at least this many lines, and more than half of them, asks too. */
    public const MIN_REMOVED = 20;

    private const MAX_PER_FILE = 5;
    private const DYNAMIC = "\x01";
    private const PHP = SyntaxCheck::PHP;
    private const MARKUP = ['php', 'phtml', 'html', 'htm', 'twig', 'tpl'];
    private const SCRIPT = ['js', 'mjs'];
    private const STYLE = ['css', 'scss', 'less'];
    private const ASSET = '/\.(?:png|jpe?g|gif|svg|webp|avif|ico|bmp|woff2?|ttf|otf|eot|css|js|mjs|mp4|webm|pdf)$/i';

    /** Before a function name: not part of a longer name, a method or a namespaced call. */
    private const FN = '(?<![\w$>:\\\\])';

    /**
     * Code cautions for one file.
     *
     * @param list<string> $siteHosts The site's own host names; an address on one of them is
     *                                not "another site".
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function code(FileDiff $diff, string $stagedBytes, array $siteHosts): array
    {
        if ($diff->isBinary || $diff->operation === FileDiff::DELETE) {
            return [];
        }

        $ext = FileKind::extension($diff->path);
        $isPhp = in_array($ext, self::PHP, true);
        $isMarkup = in_array($ext, self::MARKUP, true);
        $isScript = in_array($ext, self::SCRIPT, true);
        $isStyle = in_array($ext, self::STYLE, true);

        if ($ext === 'svg') {
            return self::svg($diff, $stagedBytes);
        }

        if (!$isPhp && !$isMarkup && !$isScript && !$isStyle) {
            return [];
        }

        $hosts = array_map('strtolower', $siteHosts);
        $found = [];
        $debug = [];

        foreach (MarkupAdvice::addedLines($diff, $stagedBytes) as $number => $text) {
            if (count($found) >= 50 || self::isComment($text, $ext)) {
                continue;
            }

            $left = self::debugProblem($text, $ext, $isPhp, $isMarkup, $isScript);

            if ($left !== null && count($debug) < 50) {
                $debug[$number] = 'Line ' . $number . ' ' . $left . '.';
            }

            $message = null;

            if ($isPhp) {
                $message = self::phpProblem($text);
            }

            if ($message === null && $isMarkup) {
                $message = self::markupProblem(self::mask($text), $hosts);
            }

            if ($message === null && ($isScript || $isMarkup)) {
                $message = self::scriptProblem($isMarkup ? self::mask($text) : $text, $hosts);
            }

            if ($message === null && ($isStyle || $isMarkup)) {
                $message = self::styleProblem($isMarkup ? self::mask($text) : $text, $hosts);
            }

            if ($message !== null) {
                $found[$number] = 'Line ' . $number . ' ' . $message . '.';
            }
        }

        return array_merge(
            self::limited($diff->path, self::KIND_CODE, $found),
            self::limited($diff->path, self::KIND_DEBUG, $debug)
        );
    }

    /**
     * Debugging left in an added line, in words, or null. A dump that returns its text instead
     * of printing it (print_r with true) is not one.
     */
    private static function debugProblem(string $text, string $ext, bool $isPhp, bool $isMarkup, bool $isScript): ?string
    {
        $fn = self::FN;

        if ($isPhp) {
            if (
                preg_match('/' . $fn . '(var_dump|print_r|var_export|debug_zval_dump|debug_print_backtrace)\s*\(/i', $text, $m) === 1
                && preg_match('/,\s*(?:true|1)\s*\)/i', $text) !== 1
            ) {
                return 'prints debugging output (' . strtolower($m[1]) . ') that visitors would see';
            }

            if (preg_match('/' . $fn . 'phpinfo\s*\(/i', $text) === 1) {
                return 'shows phpinfo(), which lists the server\'s settings to anyone who opens the page';
            }

            if (preg_match('/ini_set\s*\(\s*[\'"]display_errors[\'"]\s*,\s*[\'"]?(?:1|on|true|stdout)/i', $text) === 1) {
                return 'shows PHP errors to visitors (display_errors)';
            }
        }

        if ($ext === 'twig' && preg_match('/\{\{-?\s*(?:dump|kint|devel_dump)\s*\(/i', $text) === 1) {
            return 'prints debugging output (a Twig dump) on the page';
        }

        if ($isScript || $isMarkup) {
            $script = $isMarkup ? self::mask($text) : $text;

            // A statement of its own, not the word in a sentence.
            if (preg_match('/(?:^|[;{}])\s*debugger\s*(?:;|$)/', $script) === 1) {
                return 'stops the browser in its debugger (a leftover "debugger" line)';
            }

            // "window.console && console.log(...)" is logging someone guarded on purpose.
            if (
                preg_match('/\bconsole\.(?:log|debug|dir|table|trace)\s*\(/', $script) === 1
                && preg_match('/\bconsole\s*&&/', $script) !== 1
            ) {
                return 'writes to the browser console (console.log), usually left from testing';
            }

            // The browser's alert takes a message. alert({...}), or a call whose argument starts
            // on the next line, is a site's own pop-up widget (Magento's modal alert).
            if (preg_match('/(?<![\w$.])alert\s*\((?!\s*(?:\{|$))/', $script) === 1) {
                return 'shows a pop-up box (alert) to every visitor who reaches it';
            }
        }

        return null;
    }

    /**
     * An SVG picture is markup: a script or an on...= handler in it runs when the file is
     * opened on its own, at the site's address. Read only the lines a change adds.
     *
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private static function svg(FileDiff $diff, string $stagedBytes): array
    {
        $found = [];

        foreach (MarkupAdvice::addedLines($diff, $stagedBytes) as $number => $text) {
            if (preg_match('/<script\b/i', $text) === 1) {
                $found[$number] = 'Line ' . $number . ': this picture (SVG) holds a script, which runs when someone opens the file on its own.';
            } elseif (preg_match('/<[a-z][\w:-]*\b[^>]*\son[a-z]{3,}\s*=/i', $text) === 1) {
                $found[$number] = 'Line ' . $number . ': this picture (SVG) has an on...= handler, a script that runs when someone opens the file.';
            } elseif (preg_match('/(?:href|src)\s*=\s*["\']?\s*javascript:/i', $text) === 1) {
                $found[$number] = 'Line ' . $number . ': this picture (SVG) has a javascript: link.';
            } elseif (preg_match('/<foreignObject\b/i', $text) === 1) {
                $found[$number] = 'Line ' . $number . ': this picture (SVG) holds a web page inside it (foreignObject).';
            }
        }

        return self::limited($diff->path, self::KIND_MEDIA, $found);
    }

    /**
     * A new or changed picture that is heavy for a web page, or null.
     *
     * @return array{path: string, kind: string, status: string, line: ?int, message: string}|null
     */
    public static function heavyPicture(FileDiff $diff, int $bytes): ?array
    {
        if ($diff->operation === FileDiff::DELETE || preg_match(self::PICTURE, $diff->path) !== 1 || $bytes <= self::HEAVY_PICTURE_BYTES) {
            return null;
        }

        $size = $bytes >= 1048576
            ? number_format($bytes / 1048576, 1) . ' MB'
            : (string) (int) round($bytes / 1024) . ' KB';

        return self::caution(
            $diff->path,
            self::KIND_MEDIA,
            null,
            'This picture is ' . $size . '. Pages that show it load slowly, most of all on phones; '
            . 'a picture for the web is usually under 300 KB.'
        );
    }

    /**
     * A file the whole site depends on, in words, or null. These change nothing on their own
     * that the other checks miss; they say where a small mistake has the widest reach.
     *
     * @param string $cms The adapter id: wordpress, drupal, magento2 or plainphp.
     */
    public static function impact(string $cms, string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        $name = strtolower(basename($path));

        if ($name === '.htaccess' || $name === 'web.config' || $name === '.user.ini' || $name === 'php.ini') {
            return 'This file tells the web server how to answer every address; a mistake here can take the whole site offline.';
        }

        if ($name === 'composer.json' || $name === 'package.json') {
            return 'This file lists what the site is built from; nothing changes until someone runs an install, and then the next install uses it.';
        }

        if ($cms === 'wordpress') {
            if (preg_match('#(?:^|/)wp-content/themes/[^/]+/functions\.php$#i', $path) === 1) {
                return 'This file runs on every page of the site; a PHP mistake here stops every page.';
            }

            if (preg_match('#(?:^|/)wp-content/themes/[^/]+/(?:header|footer)\.php$#i', $path) === 1) {
                return 'This file is part of every page that uses this theme.';
            }

            if (preg_match('#(?:^|/)wp-content/mu-plugins/[^/]+\.php$#i', $path) === 1) {
                return 'This file is a must-use plugin: it runs on every request, the admin included.';
            }

            if (preg_match('#(?:^|/)wp-content/themes/[^/]+/theme\.json$#i', $path) === 1) {
                return 'This file sets the colours, fonts and spacing the whole theme uses.';
            }
        }

        if ($cms === 'drupal') {
            if (preg_match('/\.(?:info|libraries|services|routing|permissions|links\.menu)\.yml$/i', $name) === 1) {
                return 'This file is read when Drupal rebuilds its cache; a mistake here can stop the whole site.';
            }

            if (preg_match('/\.(?:theme|module)$/i', $name) === 1) {
                return 'This file runs on every page; a PHP mistake here stops every page.';
            }

            if ($name === 'html.html.twig' || $name === 'page.html.twig') {
                return 'This file is part of every page that uses this theme.';
            }
        }

        if ($cms === 'magento2') {
            if ($name === 'di.xml') {
                return 'This file changes how Magento builds its classes; it needs a compile, and a mistake can stop the whole shop.';
            }

            if ($name === 'requirejs-config.js' || ($name === 'default.xml' && str_contains($path, '/layout/'))) {
                return 'This file applies to every page of the shop.';
            }

            if (in_array($name, ['registration.php', 'module.xml', 'theme.xml', 'events.xml', 'routes.xml'], true)) {
                return 'This file is how Magento finds and wires this module or theme; a mistake can stop the whole shop.';
            }
        }

        if ($cms === 'plainphp' && ($path === 'index.php' || $path === 'public/index.php')) {
            return 'This is the first file every request runs.';
        }

        return null;
    }

    /**
     * Size cautions for a whole change. Approve asks for a confirmation when this is not empty.
     *
     * @param list<FileDiff>          $diffs
     * @param callable(string): ?int  $liveLines The number of lines in the live file, or null
     *                                           when there is none.
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function size(array $diffs, callable $liveLines): array
    {
        $results = [];

        if (count($diffs) > self::MAX_FILES) {
            $results[] = self::caution('', self::KIND_SIZE, null, 'This change touches ' . count($diffs) . ' files.');
        }

        foreach ($diffs as $diff) {
            if ($diff->isBinary) {
                continue;
            }

            $message = null;
            $changed = $diff->linesAdded + $diff->linesRemoved;

            if ($diff->operation === FileDiff::DELETE) {
                if ($diff->linesRemoved >= self::MIN_REMOVED) {
                    $message = 'Deletes this file (' . $diff->linesRemoved . ' lines).';
                }
            } elseif ($diff->operation === FileDiff::MODIFY && $diff->linesRemoved >= self::MIN_REMOVED) {
                $old = $liveLines($diff->path);

                if ($old !== null && $old > 0 && $diff->linesRemoved * 2 > $old) {
                    $message = 'Removes ' . $diff->linesRemoved . ' of its ' . $old . ' lines.';
                }
            }

            if ($message === null && $changed > self::MAX_LINES) {
                $message = 'Changes ' . $changed . ' lines.';
            }

            if ($message !== null) {
                $results[] = self::caution($diff->path, self::KIND_SIZE, null, $message);
            }
        }

        return $results;
    }

    /**
     * Files the added lines point at that are not in the site or the change.
     *
     * A root-relative address ("/images/a.png") is looked for under the document root. A
     * relative one is looked for beside a plain .css file only: in a template it depends on the
     * page's own address, and a LESS or Sass partial is compiled somewhere else, so neither is
     * guessed at. Magento resolves a stylesheet's addresses through its theme fallback, so the
     * caller turns relative addresses off there. An address that climbs out of the site is not
     * looked for at all.
     *
     * @param callable(string, bool): bool $exists A clean relative path, and whether it is
     *                                              relative to the document root (true) or to
     *                                              the application root (false).
     * @param bool $relative Whether relative addresses in a .css file are looked for.
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function missing(FileDiff $diff, string $stagedBytes, callable $exists, bool $relative = true): array
    {
        if ($diff->isBinary || $diff->operation === FileDiff::DELETE) {
            return [];
        }

        $ext = FileKind::extension($diff->path);
        $isStyle = in_array($ext, self::STYLE, true);
        $isMarkup = in_array($ext, self::MARKUP, true);

        if (!$isStyle && !$isMarkup) {
            return [];
        }

        $found = [];
        $asked = [];

        foreach (MarkupAdvice::addedLines($diff, $stagedBytes) as $number => $text) {
            if (count($found) >= 50 || self::isComment($text, $ext)) {
                continue;
            }

            $masked = self::mask($text);
            $refs = [];

            if (preg_match_all('/url\(\s*([\'"]?)([^\'")\s]+)\1\s*\)/i', $masked, $m) > 0) {
                $refs = $m[2];
            }

            if ($isMarkup && preg_match_all('/\b(?:src|href|poster|data-src)\s*=\s*(["\'])([^"\']+)\1/i', $masked, $m) > 0) {
                $refs = array_merge($refs, $m[2]);
            }

            foreach ($refs as $ref) {
                $clean = self::localRef($ref, $diff->path, $relative && $ext === 'css');

                if ($clean === null) {
                    continue;
                }

                $key = ($clean[1] ? 'd:' : 'a:') . $clean[0];

                if (!isset($asked[$key])) {
                    $asked[$key] = $exists($clean[0], $clean[1]);
                }

                if (!$asked[$key] && !isset($found[$number])) {
                    $found[$number] = 'Line ' . $number . ' points at ' . $ref . ', which is not in the site or in this change.';
                }
            }
        }

        return self::limited($diff->path, self::KIND_ASSET, $found);
    }

    /**
     * A local address as [clean relative path, from the document root?], or null when it is
     * not one to look for.
     *
     * @return array{0: string, 1: bool}|null
     */
    public static function localRef(string $ref, string $filePath, bool $relativeAllowed): ?array
    {
        $ref = trim($ref);

        if (
            $ref === '' || str_contains($ref, self::DYNAMIC)
            || preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i', $ref) === 1
            || preg_match('/[{}$<>@%\\\\]|\.\.\.|\x00/', rawurldecode($ref)) === 1
        ) {
            return null;
        }

        $ref = (string) preg_replace('/[?#].*$/s', '', $ref);
        $ref = rawurldecode($ref);

        if (preg_match(self::ASSET, $ref) !== 1) {
            return null;
        }

        $fromDoc = $ref[0] === '/';

        if (!$fromDoc && !$relativeAllowed) {
            return null;
        }

        // Magento serves /static/version123/... from pub/static/...
        $ref = (string) preg_replace('#^/static/version\d+/#', '/static/', $ref);
        $joined = $fromDoc ? $ref : (str_contains($filePath, '/') ? dirname($filePath) . '/' : '') . $ref;
        $parts = [];

        foreach (explode('/', $joined) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }

                array_pop($parts);
                continue;
            }

            $parts[] = $part;
        }

        return $parts === [] ? null : [implode('/', $parts), $fromDoc];
    }

    private static function phpProblem(string $text): ?string
    {
        $fn = self::FN;
        $rules = [
            '/' . $fn . '(?:exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec)\s*\(/i' => 'runs another program on the server',
            '/' . $fn . '(?:eval|assert|create_function)\s*\(/i' => 'runs text as PHP code',
            '/' . $fn . '(?:include|require)(?:_once)?\s*\(?\s*[\'"]?(?:https?|ftp):\/\//i' => 'includes code from another site',
            '/' . $fn . '(?:include|require)(?:_once)?\s*\(?\s*\$_(?:GET|POST|REQUEST|COOKIE|SERVER)\b/i' => 'includes a file a visitor can name',
            '/' . $fn . '(?:file_get_contents|fopen|file|readfile|fsockopen|curl_init)\s*\(\s*[\'"](?:https?|ftp):\/\//i' => 'fetches from another site every time the page loads',
            '/' . $fn . 'base64_decode\s*\(/i' => 'decodes hidden text (base64), the way injected code often hides',
            '/(?:echo|print)\s*\(?\s*\$_(?:GET|POST|REQUEST|COOKIE)\b/i' => 'prints what a visitor sent without escaping it',
        ];

        foreach ($rules as $pattern => $message) {
            if (preg_match($pattern, $text) === 1) {
                return $message;
            }
        }

        return null;
    }

    /** @param list<string> $hosts */
    private static function markupProblem(string $text, array $hosts): ?string
    {
        if (preg_match('/<script\b[^>]*\bsrc\s*=\s*["\']?((?:https?:)?\/\/[^"\'\s>]+)/i', $text, $m) === 1) {
            $host = self::externalHost($m[1], $hosts);

            if ($host !== null) {
                return 'loads a script from ' . $host;
            }
        }

        if (preg_match_all('/<link\b[^>]*>/i', $text, $tags) > 0) {
            foreach ($tags[0] as $tag) {
                if (
                    preg_match('/\brel\s*=\s*["\']?[^"\'>]*\b(?:stylesheet|modulepreload)\b/i', $tag) === 1
                    && preg_match('/\bhref\s*=\s*["\']?((?:https?:)?\/\/[^"\'\s>]+)/i', $tag, $m) === 1
                ) {
                    $host = self::externalHost($m[1], $hosts);

                    if ($host !== null) {
                        return 'loads a stylesheet from ' . $host;
                    }
                }
            }
        }

        if (preg_match('/<iframe\b[^>]*\bsrc\s*=\s*["\']?((?:https?:)?\/\/[^"\'\s>]+)/i', $text, $m) === 1) {
            $host = self::externalHost($m[1], $hosts);

            if ($host !== null) {
                return 'shows a page from ' . $host . ' in a frame';
            }
        }

        if (preg_match('/<[a-z][\w-]*\b[^>]*\son[a-z]{3,}\s*=/i', $text) === 1) {
            return 'adds an inline script (an on...= attribute)';
        }

        return null;
    }

    /** @param list<string> $hosts */
    private static function scriptProblem(string $text, array $hosts): ?string
    {
        if (preg_match('/\.(?:innerHTML|outerHTML)\s*\+?=(?!=)/', $text) === 1) {
            return 'writes HTML from a script (innerHTML), which runs any markup put into it';
        }

        if (preg_match('/\bdocument\.write(?:ln)?\s*\(/', $text) === 1) {
            return 'uses document.write, which slows the page and can run injected markup';
        }

        if (preg_match('/(?<![\w$.])eval\s*\(|\bnew\s+Function\s*\(/', $text) === 1) {
            return 'runs text as JavaScript code';
        }

        if (preg_match('/\b(?:fetch|open|sendBeacon)\s*\(\s*(?:[\'"`]|[\'"`][A-Z]+[\'"`]\s*,\s*[\'"`])((?:https?:)?\/\/[^\/\'"`\s]+)/', $text, $m) === 1) {
            $host = self::externalHost($m[1], $hosts);

            if ($host !== null) {
                return 'sends requests to ' . $host;
            }
        }

        return null;
    }

    /** @param list<string> $hosts */
    private static function styleProblem(string $text, array $hosts): ?string
    {
        if (preg_match('/@import\s+(?:url\(\s*)?["\']?((?:https?:)?\/\/[^"\')\s]+)/i', $text, $m) === 1) {
            $host = self::externalHost($m[1], $hosts);

            if ($host !== null) {
                return 'loads a stylesheet from ' . $host;
            }
        }

        if (preg_match('/url\(\s*["\']?((?:https?:)?\/\/[^"\')\s]+)/i', $text, $m) === 1) {
            $host = self::externalHost($m[1], $hosts);

            if ($host !== null) {
                return 'loads a file from ' . $host;
            }
        }

        return null;
    }

    /**
     * The host of an absolute address when it is not the site's own, else null.
     *
     * @param list<string> $hosts
     */
    public static function externalHost(string $url, array $hosts): ?string
    {
        $host = parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host);
        $bare = (string) preg_replace('/^www\./', '', $host);

        foreach ($hosts as $own) {
            if ($own !== '' && ($host === $own || $bare === preg_replace('/^www\./', '', $own))) {
                return null;
            }
        }

        return $host;
    }

    /** A line that is plainly a comment in this kind of file. A CSS "#id" is a selector. */
    private static function isComment(string $text, string $ext): bool
    {
        $pattern = match (true) {
            in_array($ext, self::STYLE, true) => '/^\s*\/\*/',
            in_array($ext, self::SCRIPT, true) => '/^\s*(?:\/\/|\/\*|\*(?!\s*[{,]))/',
            in_array($ext, self::PHP, true) => '/^\s*(?:\/\/|#(?!\[)|\/\*|\*(?!\s*[{,])|<!--)/',
            // A Twig comment block: "{#" and the " * " lines of a docblock inside it. Drupal's
            // templates document their variables this way, examples such as {{ dump(x) }} included.
            $ext === 'twig' => '/^\s*(?:\{#|\*|<!--)/',
            default => '/^\s*<!--/',
        };

        return preg_match($pattern, $text) === 1;
    }

    /** Replace PHP and Twig expressions with a marker, as MarkupAdvice does. */
    private static function mask(string $text): string
    {
        $text = (string) preg_replace('/<\?(?:php|=)?.*?(?:\?>|$)/s', self::DYNAMIC, $text);

        return (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/s', self::DYNAMIC, $text);
    }

    /**
     * @param array<int, string> $found
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private static function limited(string $path, string $kind, array $found): array
    {
        $results = [];

        foreach ($found as $number => $message) {
            if (count($results) >= self::MAX_PER_FILE) {
                $results[] = self::caution($path, $kind, null, 'and ' . (count($found) - self::MAX_PER_FILE) . ' more places');

                break;
            }

            $results[] = self::caution($path, $kind, $number, $message);
        }

        return $results;
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    private static function caution(string $path, string $kind, ?int $line, string $message): array
    {
        return ['path' => $path, 'kind' => $kind, 'status' => SyntaxCheck::CAUTION, 'line' => $line, 'message' => $message];
    }
}
