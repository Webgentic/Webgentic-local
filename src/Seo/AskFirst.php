<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * What a draft changes that nobody may publish without saying yes to exactly that: robots.txt, who
 * may list a page or train on it, canonical addresses, language versions, redirects, addresses,
 * many pages at once, and facts in the site's data that nothing on the site says.
 *
 * It holds the files and page content of a draft against what is live. It reads code and does not
 * run it, so it goes by what is there: a line about one of these that comes, goes or changes, or a
 * condition such a line stands under (Blocks). What it cannot tell apart, it asks. A line that only
 * moved, or was only written in another layout, is the same line.
 *
 * The other half of the rule is unfinished(): a draft that still says TO CONFIRM is not published
 * at all, because a page is no place to ask a question.
 *
 * Every answer is a row as the other checks before Publish have it (Change\SyntaxCheck). The kind of
 * a question starts with "ask-", and the person's yes names that kind.
 */
final class AskFirst
{
    public const PREFIX = 'ask-';

    /** A draft with one of these left in it is not published. */
    public const UNFINISHED = 'unfinished';

    /** More pages than this, given new words by the AI in one draft. */
    public const MANY = 5;

    /** Files a page, a header or an address can be written in. Styles, pictures and maps say nothing here. */
    private const READ = '/\.(?:php|phtml|inc|module|theme|html?|xhtml|twig|tpl|mustache|hbs|handlebars|liquid|latte|njk|ejs|erb|vue|svelte|astro|jsx|tsx|js|mjs|ts|md|mdx|markdown|ya?ml|json|neon|xml|conf|config)$/i';

    /** Files that are a page, or part of one. In some frameworks a script in one of these folders is a page too. */
    private const PAGE = '#\.(?:php|phtml|html?|xhtml|twig|tpl|mustache|hbs|handlebars|liquid|latte|njk|ejs|erb|vue|svelte|astro|jsx|tsx|md|mdx|markdown)$|(?:^|/)(?:pages|app|routes)/.*\.(?:js|ts|mjs)$#i';

    /** A part that pages share: one file of it is seen on as many pages as print it, so it is never counted as a page. */
    private const SHARED = '#(?:^|/)(?:includes?|inc|partials?|parts|template-parts|templates|layouts?|components|snippets)/|(?:^|/)(?:header|footer|nav|menu|sidebar|head)(?:[-.][^/]*)?$#i';

    /** What makes robots.txt, where it is no file of its own: robots.txt.liquid, robots.php, app/robots.ts. */
    private const ROBOTS = '#(?:^|/)robots(?:\.txt)?\.[a-z]+(?:\.[a-z]+)?$|(?:^|/)robots\.txt/#i';

    /** Files read as code from their first line, and files where each line stands under the ones further left. */
    private const SCRIPT = '/\.(?:js|mjs|ts|jsx|tsx)$/i';
    private const NESTED = '/\.(?:ya?ml|json|neon)$/i';

    /** A file that speaks of one of these more often than this cannot be told apart. */
    private const MOST = 500;

    /** A statement longer than this is held against the older one together with everything after it. */
    private const LONGEST = 20_000;

    private const UNREAD = 'The file could not be read well enough to tell.';

    /** The words each is known by. */
    private const WORDS = [
        'robots' => '\brobots_txt\b|\bdo_robots|\brobots\.txt\b',
        'noindex' => '\bname\s*=\s*["\']?(?:robots|googlebot|bingbot)\b|(?<![a-z])(?:noindex|nosnippet)|\bx-robots-tag\b|\bwp_robots|\bblog_public\b|(?<![a-z])robots["\']?\s*(?:[:=]|=>)',
        'canonical' => '(?<=[\w$>.:"\'@<=-])canonical|canonical(?=\w{0,40}["\']?\s*(?:[:=(]|=>))|canonical(?=["\'])',
        'language' => 'hreflang',
        'redirect' => '\bhttp-equiv\s*=\s*["\']?refresh\b|redirect\w{0,30}\s*\(|\bheader\s*\(\s*(?:sprintf\s*\(\s*)?["\'](?:location|refresh)\s*:|\b(?:with|set|add)?headers?(?:->set)?\s*\(\s*["\'](?:location|refresh)["\']|\bRedirectResponse\b|\bRedirect::|\b(?:redirects|rewrites)["\']?\s*:|\breturn\s+30[12378]\b|\bRewrite(?:Rule|Cond)\b|\bRedirect(?:Match|Permanent|Temp)?\s+(?:\d{3}\s+|permanent\s+|temp\s+)?[\/^]|\brewrite\s+[\^\/~(]|\blocation\.(?:replace|assign)\s*\(|\b(?:window|document|self|top)\.location\s*=[^=]|\blocation\.href\s*=[^=]|(?<![\w$.>-])location\s*=\s*["\'`](?:https?:|[\/.?#])',
    ];

    /** Where code gives an address to a page: the address is what is between the quotes. */
    private const ROUTE = '/(?:\bRoute::\w+\s*\(\s*|#\[Route\s*\(\s*(?:path:\s*)?|@Route\s*\(\s*|\badd_rewrite_rule\s*\(\s*|["\'](?:slug|rewrite|url_key|permalink_structure)["\']\s*(?:=>|:)\s*)["\']([^"\'\r\n]{1,200})/i';

    /** The same in the lines a page begins with, and in a file of settings. */
    private const FRONT = '/^(?:(?:[ \t]*(?:-[ \t]+)?)(?:slug|permalink)|url)[ \t]*[:=][ \t]*["\']?([^"\'\r\n]{1,200})/mi';

    /** The person pressed a button of a form: where they go then is not where an address leads. */
    private const POSTED = '/REQUEST_METHOD["\']\]?\s*\)?\s*={2,3}\s*["\']POST["\']|["\']POST["\']\s*={2,3}\s*\$_SERVER|(?<!!)(?<!! )\bisset\s*\(\s*\$_POST\b|!\s*empty\s*\(\s*\$_POST\b|^(?:else)?if\s*\(\s*\$_POST\b|(?<![!\w$>] )(?<![!\w$>])\$\w+->(?:isMethod\s*\(\s*["\']post["\']|isPost\s*\()/i';

    /** The same, of a condition that leaves when no form was sent. */
    private const NOT_POSTED = '/^if\s*\(\s*(?:\$_SERVER\[["\']REQUEST_METHOD["\']\]\s*!==?\s*["\']POST["\']|!\s*isset\s*\(\s*\$_POST[^()]*\)|empty\s*\(\s*\$_POST[^()]*\)|!\s*\$_POST(?:\[[^\]]*\])?)\s*\)$/i';

    /** The person pressed something: a button's own code, or what a script does when it is pressed. */
    private const PRESSED = '/\s(?:on|@|v-on:|x-on:)(?:click|submit|change|input|dblclick|key(?:down|up|press)|mousedown|touchstart|pointerdown)[.\w]*\s*=\s*(?:"[^"]*|\'[^\']*)$/i';
    private const PRESSES = '/\bon(?:Click|Submit|Change|Press)\s*[=:]|(?:addEventListener|\.on|\.one)\s*\(\s*["\'](?:click|submit|change)["\']|\.(?:click|submit|change)\s*\(\s*(?:async\b|function\b|\()/';

    private const SAYS = [
        'robots' => 'This changes robots.txt, which tells search engines and other crawlers what to leave alone.',
        'training' => 'This changes which AI companies may train on what your site says. That is a business decision.',
        'noindex' => 'This changes whether search engines may list a page, or what they may show of it.',
        'canonical' => 'This changes which address search engines take as the real one for a page.',
        'language' => 'This changes which language versions of a page search engines are told about.',
        'redirect' => 'This changes where an address leads.',
        'address' => 'This changes or takes away an address. Links to it from elsewhere, and its place in search, go with it.',
        'many' => 'This writes new words on many pages at once.',
        'facts' => 'Search engines are told a fact here that was not found on your site. Only you know whether it is right.',
    ];

    /**
     * @param list<array{path: string, before: ?string, after: ?string}> $files as text. null: there is no such file on that side
     * @param list<array{path: string, page: string, field: string, before: string, after: string}> $content page content of the CMS
     * @param bool $byAi the AI wrote the words. Where the person gave the words and the places themselves, many pages and
     *        facts are not asked again
     * @param \Closure(): iterable<string> $site what the person wrote, and the text of the site's files: read only when a fact
     *        is looked for. What the draft itself says is no source for what it says
     * @return list<array{path: string, kind: string, status: string, line: null, message: string}>
     */
    public static function of(array $files, array $content, bool $byAi, \Closure $site): array
    {
        $asks = [];
        $facts = [];
        $pages = [];
        $words = '';

        foreach ($files as $file) {
            $words .= "\n" . (string) $file['before'];
        }

        foreach ($content as $row) {
            $words .= "\n" . $row['before'];
        }

        foreach ($files as $file) {
            [$path, $before, $after] = [$file['path'], (string) $file['before'], (string) $file['after']];

            if ($file['before'] === $file['after']) {
                continue;
            }

            if (strtolower(basename($path)) === 'robots.txt') {
                self::robots($path, $file['before'], $file['after'], $asks);
            } elseif (preg_match(self::ROBOTS, $path) === 1) {
                $says = self::differ(self::rules($before), self::rules($after));
                $says === [] || $asks['robots'][$path] = $says;
                // Which rule goes with which name is not told here, so every one the file names is.
                $bots = $says === [] ? [] : array_values(array_filter(Crawlers::training(), static fn (string $bot): bool => stripos($before . "\n" . $after, $bot) !== false));
                $bots === [] || $asks['training'][$path] = ['For ' . Checks::some($bots, 10) . '.'];
            } elseif (RuleFiles::isOne($path) && !(RuleFiles::isList($path) && preg_match(self::READ, $path) === 1)) {
                self::ruled($path, $before, $after, $asks);
            } elseif (preg_match(self::READ, $path) === 1) {
                if ($file['after'] === null && preg_match(self::PAGE, $path) === 1) {
                    $asks['address'][$path][] = 'Takes away ' . basename($path) . '. If visitors open it by its own address, that address stops working.';
                } else {
                    self::addresses($path, $before, $after, $asks);
                }

                self::lines($path, $before, $after, $asks);
                RuleFiles::isList($path) && self::ruled($path, $before, $after, $asks);

                if ($file['after'] !== null) {
                    preg_match(self::PAGE, $path) !== 1 || Words::of($path, $before) === Words::of($path, $after) || $pages[$path] = true;
                    $facts[$path] = Facts::added(self::text($before), self::text($after));
                }
            }
        }

        foreach ($content as $row) {
            if ($row['before'] === $row['after']) {
                continue;
            }

            if ($row['field'] === 'status') {
                if ($row['before'] === 'publish') {
                    $asks['address'][$row['path']][] = 'Takes ' . $row['page'] . ' off the site.';
                }

                continue;
            }

            // A product's short description is shown with its markup, so it is read as content is.
            if ($row['field'] === 'content' || $row['field'] === 'excerpt') {
                self::lines($row['path'], $row['before'], $row['after'], $asks);
                $facts[$row['path']] = Facts::added(self::text($row['before']), self::text($row['after']));
            } elseif (!in_array($row['field'], ['title', 'search_title', 'search_description', 'category', 'picture', 'alt', 'weight', 'name'], true)) {
                // A field this was not told about may well be an address.
                $asks['address'][$row['path']][] = 'Changes "' . $row['field'] . '" of ' . $row['page'] . '.';
            }

            if (
                in_array($row['field'], ['title', 'search_title', 'search_description'], true)
                || (($row['field'] === 'content' || $row['field'] === 'excerpt') && Words::of('', $row['before']) !== Words::of('', $row['after']))
            ) {
                $pages[$row['page']] = true;
            }
        }

        if ($byAi && count($pages) > self::MANY) {
            $shared = preg_grep(self::SHARED, array_map('strval', array_keys($pages))) !== [];
            $asks['many'][''][] = 'New words ' . ($shared ? 'in ' . count($pages) . ' files, parts that pages share among them' : 'on ' . count($pages) . ' pages or page files') . ': ' . Checks::some(array_map(static fn (string|int $one): string => (string) $one, array_keys($pages)), 8) . '.';
        }

        foreach ($byAi ? self::unknown($facts, $words, $site) : [] as $path => $new) {
            $asks['facts'][$path] = array_map(static fn (array $one): string => $one[0] . ' "' . Checks::cut($one[1], 80) . '"', $new);
        }

        $rows = [];

        foreach (array_keys(self::SAYS) as $about) {
            foreach ($asks[$about] ?? [] as $path => $says) {
                $rows[] = self::about($about, (string) $path, Checks::some(array_values(array_unique($says)), 6));
            }
        }

        return $rows;
    }

    /**
     * What stops a draft: a fact it asks for, in words that would be on the page.
     *
     * @param list<array{path: string, before: ?string, after: ?string}> $texts files and page content alike
     * @return list<array{path: string, kind: string, status: string, line: null, message: string}>
     */
    public static function unfinished(array $texts): array
    {
        $rows = [];

        foreach ($texts as $text) {
            $marks = static fn (?string $of): array => preg_match_all('/(?:\bTO CONFIRM:|\[TO CONFIRM)[^<>"\r\n]{0,80}/u', (string) $of, $m) > 0 ? array_map('trim', $m[0]) : [];
            // One the live page has already was not put there by this draft. One more of the same was.
            $new = array_values(array_unique(self::less($marks(self::text($text['after'])), $marks(self::text($text['before'])))));

            if ($new !== []) {
                $rows[] = self::row($text['path'], self::UNFINISHED, 'failed', 'It still says "' . implode('", "', array_slice($new, 0, 3)) . '". Tell the AI the fact, or have the sentence taken out.');
            }
        }

        return $rows;
    }

    /**
     * The questions of these rows, for a person who has not said yes to them.
     *
     * @param list<array{path: string, kind: string, status: string, line: ?int, message: string}> $rows
     * @param list<string> $yes the kinds the person said yes to
     * @return list<string> what each one says
     */
    public static function open(array $rows, array $yes): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row['message'],
            array_filter($rows, static fn (array $row): bool => str_starts_with($row['kind'], self::PREFIX) && !in_array($row['kind'], $yes, true))
        ));
    }

    /**
     * The same for somebody outside, who is told what it is about and in which file, and not what the site says there.
     *
     * @param list<array{path: string, kind: string, status: string, line: ?int, message: string}> $rows
     * @return list<string>
     */
    public static function outside(array $rows): array
    {
        $paths = [];

        foreach ($rows as $row) {
            $about = substr($row['kind'], strlen(self::PREFIX));

            if (str_starts_with($row['kind'], self::PREFIX) && isset(self::SAYS[$about])) {
                $paths[self::SAYS[$about]][] = $row['path'];
            }
        }

        return array_map(
            static fn (string $says, array $in): string => $says . (array_filter($in) === [] ? '' : ' (' . Checks::some(array_values(array_unique(array_filter($in))), 6) . ')'),
            array_keys($paths),
            $paths
        );
    }

    /** Whether a row of a draft's checks is one of these. */
    public static function isOne(mixed $check): bool
    {
        $kind = is_array($check) ? (string) ($check['kind'] ?? '') : '';

        return $kind === self::UNFINISHED || str_starts_with($kind, self::PREFIX);
    }

    /** @return list<string> every kind there is */
    public static function kinds(): array
    {
        return array_map(static fn (string $about): string => self::PREFIX . $about, array_keys(self::SAYS));
    }

    /** One about this, for what was seen some other way than in the files. */
    public static function about(string $about, string $path, string $says): array
    {
        return self::row($path, self::PREFIX . $about, 'caution', self::SAYS[$about] . ' ' . $says . (preg_match('/[.!?]$/', $says) === 1 ? '' : '.'));
    }

    /** @return array{path: string, kind: string, status: string, line: null, message: string} */
    public static function row(string $path, string $kind, string $status, string $message): array
    {
        return ['path' => $path, 'kind' => $kind, 'status' => $status, 'line' => null, 'message' => $message];
    }

    private static function text(?string $bytes): string
    {
        $bytes = (string) $bytes;
        $wide = ["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'][substr($bytes, 0, 2)] ?? '';

        return $wide === '' ? mb_scrub($bytes, 'UTF-8') : (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', $wide);
    }

    /**
     * The lines of a robots.txt, without its remarks.
     *
     * @return list<string>
     */
    private static function rules(string $txt): array
    {
        $kept = [];

        foreach (preg_split('/\r\n|\r|\n/', self::text($txt)) ?: [] as $line) {
            $line = self::squash(preg_replace('/(?:^|\s)#.*$/', '', $line) ?? $line);
            $line === '' || $kept[] = (string) preg_replace('/^([a-z-]+) ?: ?/i', '$1: ', $line);
        }

        return $kept;
    }

    /** @param array<string, array<string, list<string>>> $asks */
    private static function robots(string $path, ?string $before, ?string $after, array &$asks): void
    {
        [$old, $new] = [self::rules((string) $before), self::rules((string) $after)];
        $map = static fn (string $line): bool => stripos($line, 'sitemap:') === 0;
        $rule = static fn (string $line): bool => !$map($line);
        $says = self::differ(array_values(array_filter($old, $rule)), array_values(array_filter($new, $rule)));

        // One more line that names a sitemap asks nothing. One that goes, or names another, does.
        foreach (self::less(array_filter($old, $map), array_filter($new, $map)) as $gone) {
            $says[] = 'Takes out: ' . Checks::cut($gone, 140);
        }

        if ($before === null) {
            array_unshift($says, 'The site gets a robots.txt of its own, in place of any that its CMS makes.');
        } elseif ($after === null) {
            array_unshift($says, 'The file goes.');
        }

        if ($says === []) {
            return;
        }

        $asks['robots'][$path] = $says;
        [$was, $is] = [Robots::parse((string) $before), Robots::parse((string) $after)];
        $changed = array_values(array_filter(Crawlers::training(), static fn (string $bot): bool => Robots::rulesFor($was, $bot)['rules'] != Robots::rulesFor($is, $bot)['rules']));

        if ($changed !== []) {
            $asks['training'][$path] = ['For ' . Checks::some($changed, 10) . '.'];
        }
    }

    /**
     * A file of a server's or a host's rules.
     *
     * @param array<string, array<string, list<string>>> $asks
     */
    private static function ruled(string $path, string $before, string $after, array &$asks): void
    {
        [$was, $is] = [RuleFiles::read($path, self::text($before)), RuleFiles::read($path, self::text($after))];

        if ($was === null || $is === null) {
            $asks['redirect'][$path] = [self::UNREAD];

            return;
        }

        foreach (array_keys($was + $is) as $about) {
            $says = self::differ($was[$about] ?? [], $is[$about] ?? []);
            $says === [] || $asks[$about][$path] = $says;
        }
    }

    /**
     * Lines about being listed, canonical addresses, languages and redirects that came or went. A
     * line that changed did both.
     *
     * @param array<string, array<string, list<string>>> $asks
     */
    private static function lines(string $path, string $before, string $after, array &$asks): void
    {
        [$was, $is] = [self::found($path, self::text($before)), self::found($path, self::text($after))];

        foreach (array_keys(self::WORDS) as $about) {
            // Where these come in the page says nothing, so another order is the same.
            $says = $was[$about] === null || $is[$about] === null ? [self::UNREAD] : self::differ($was[$about], $is[$about], false);
            $says === [] || $asks[$about][$path] = $says;
        }
    }

    /**
     * Every line about one of these, and after a zero byte the sign of what it stands under.
     *
     * @return array<string, ?list<string>> by what it is about; null when that could not be read
     */
    private static function found(string $path, string $text): array
    {
        $places = [];

        foreach (self::WORDS as $about => $pattern) {
            $places[$about] = self::places($pattern, $text);
        }

        $all = array_values(array_unique(array_column(array_merge(...array_values(array_map(static fn (?array $some): array => $some ?? [], $places))), 0)));
        sort($all);
        $at = $all === [] ? [] : self::under($path, $text, $all);
        $given = $all === [] ? [] : self::given($text);
        $out = [];

        foreach ($places as $about => $some) {
            $out[$about] = $some === null || $at === null ? ($some === [] ? [] : null) : [];
            $read = 0;

            foreach ($out[$about] === null ? [] : $some as [$from, $size]) {
                $where = $at[$from];

                // Two of the words in one line are one line, and a remark is read by nobody.
                if ($from < $read || $where['kind'] === Blocks::ASIDE) {
                    continue;
                }

                // In code only a string has a tag in it, and in a script that makes markup the code itself.
                $tag = $where['kind'] !== Blocks::CODE || preg_match(self::SCRIPT, $path) === 1 ? 0 : ($where['string'] < 0 ? $from : $where['string']);
                [$start, $piece, $whole] = self::piece($text, $from, $size, min($from, $where['from']), $tag);

                // Words for people: an article may be about any of these.
                if ($where['kind'] === Blocks::TEXT && $piece[0] !== '<') {
                    continue;
                }

                $read = $whole ? $start + strlen($piece) : strlen($text);

                if ($about === 'redirect' && self::isPressed($where, substr($text, $start, $from - $start))) {
                    continue;
                }

                $under = implode("\n", [...$where['under'], "\0", ...$where['after'], "\0", $where['head'], self::named($piece, $text)]);

                foreach (preg_match_all('/\$(\w+)/', $under . (string) preg_replace('/^\s*\$\w+/', '', $piece), $m) > 0 ? array_unique($m[1]) : [] as $name) {
                    $under .= "\n" . ($given[$name] ?? '');
                }

                $out[$about][] = self::squash((string) preg_replace('/^\?(?:php\b|=)?/', '', $piece)) . "\0" . sha1($under . ($whole ? '' : substr($text, $start)));
            }
        }

        return $out;
    }

    /** @return ?list<array{int, int}> where a pattern is found, and how long that is; null when it is found too often */
    private static function places(string $pattern, string $text): ?array
    {
        $out = [];
        $at = 0;

        while (($found = preg_match('/' . $pattern . '/i', $text, $m, PREG_OFFSET_CAPTURE, $at)) === 1) {
            $out[] = [$m[0][1], strlen($m[0][0])];
            $at = $m[0][1] + strlen($m[0][0]);

            if (count($out) > self::MOST) {
                return null;
            }
        }

        return $found === false ? null : $out;
    }

    /**
     * What each place stands under, by the kind of file.
     *
     * @param list<int> $places
     * @return ?array<int, array{kind: string, under: list<string>, after: list<string>, head: string, from: int, string: int}>
     */
    private static function under(string $path, string $text, array $places): ?array
    {
        $front = preg_match(self::NESTED, $path) === 1 ? strlen($text) : self::front($path, $text);
        $in = preg_match(self::SCRIPT, $path) === 1 ? 'script' : (preg_match('/\.conf$/i', $path) === 1 ? 'php' : Blocks::TEXT);
        $later = array_values(array_filter($places, static fn (int $at): bool => $at >= $front));
        $remarks = preg_match('/\.(?:(blade\.php)|(hbs|handlebars|mustache)|twig|njk)$/i', $path, $m) !== 1 ? '' : (($m[1] ?? '') !== '' ? '{{--' : (($m[2] ?? '') !== '' ? '{{!--' : '{#'));
        $read = $later === [] ? [] : Blocks::at($text, $later, $in, $remarks);

        if ($read === null) {
            return null;
        }

        $out = array_combine($later, $read);
        $open = [];
        $line = 0;

        // Settings: a line belongs to the ones above it that begin further left.
        foreach (array_filter($places, static fn (int $at): bool => $at < $front) as $at) {
            for (; $line <= $at; $line = $end + 1) {
                $end = $line + strcspn($text, "\n", $line);
                $says = substr($text, $line, min(400, $end - $line));
                $deep = strspn($says, " \t-");

                if (trim($says) !== '') {
                    while ($open !== [] && $open[count($open) - 1][0] >= $deep) {
                        array_pop($open);
                    }

                    $open[] = [$deep, trim($says)];
                }
            }

            $out[$at] = ['kind' => ltrim($open[count($open) - 1][1] ?? '')[0] === '#' ? Blocks::ASIDE : Blocks::CODE, 'under' => array_column(array_slice($open, 0, -1), 1), 'after' => [], 'head' => '', 'from' => 0, 'string' => 0];
        }

        return $out;
    }

    /** How far the settings go that a page begins with: between two lines of --- or +++, or up to a line of ==. */
    private static function front(string $path, string $text): int
    {
        if (preg_match('/\.(?:md|mdx|markdown|html?|njk|liquid|astro)$/i', $path) !== 1) {
            return 0;
        }

        if (preg_match('/\A(---|\+\+\+)[ \t]*\r?\n/', $text, $m) === 1) {
            return (int) strpos($text, "\n" . $m[1], strlen($m[1]));
        }

        if (preg_match('/^==[ \t]*\r?$/m', $text, $m, PREG_OFFSET_CAPTURE) === 1 || preg_match('/\A\w[\w -]*[ \t]*[:=]/', $text) !== 1) {
            return $m === [] ? 0 : $m[0][1];
        }

        // Settings with nothing around them: up to the first line that is empty or is none.
        return preg_match('/\A(?:[ \t]*[\w-][^:=<\r\n]*[:=][^\r\n]*(?:\r?\n|\z))+/', $text, $m) === 1 ? strlen($m[0]) : 0;
    }

    /**
     * What code gives each name in this file. Markup put together in a name is not a condition.
     *
     * @return array<string, string>
     */
    private static function given(string $text): array
    {
        $out = [];
        preg_match_all('/\$(\w+)\s*(?:\[[^\]\r\n]{0,80}\]\s*)?(?:\?\?)?=(?![=>])([^;\r\n]{0,400})/', $text, $m, PREG_SET_ORDER);

        foreach ($m as [, $name, $value]) {
            if (!str_contains($value, '<')) {
                $out[$name] = sha1(($out[$name] ?? '') . self::squash($value));
            }
        }

        return $out;
    }

    /**
     * Whether a redirect only answers a press: where a form sends the visitor after its button, and
     * where a button leads, is no redirect of an address.
     *
     * @param array{kind: string, under: list<string>, after: list<string>, head: string, from: int, string: int} $where
     * @param string $before what its own tag or statement says before it
     */
    private static function isPressed(array $where, string $before): bool
    {
        if (preg_match(self::PRESSED, $before) === 1) {
            return true;
        }

        if ($where['kind'] !== Blocks::CODE) {
            return false;
        }

        foreach ($where['under'] as $says) {
            // Its own condition is the first line. One with an "or" is met without a form too.
            $own = explode("\n", $says, 2)[0];

            if (preg_match(self::PRESSES, $own) === 1 || (preg_match(self::POSTED, $own) === 1 && preg_match('/\|\||\bor\b|!\s*\(/i', $own) !== 1)) {
                return true;
            }
        }

        return preg_grep(self::NOT_POSTED, $where['after']) !== [];
    }

    /**
     * The whole tag, or the whole statement with the block it opens, that a word stands in. Of a
     * list, the one entry.
     *
     * @param int $least where its statement or entry begins, when that is known
     * @param int $tag no tag it is in begins before this
     * @return array{int, string, bool} where it begins, what it says, and whether its end was found
     */
    private static function piece(string $text, int $at, int $size, int $least = 0, int $tag = 0): array
    {
        $from = max($tag, $at - 600);
        $head = substr($text, $from, $at - $from);
        $code = '<\?.*?\?>|\{\{.*?\}\}|\{%.*?%\}|[-=]>';

        if (preg_match_all('/<(?=[a-z])/i', $head, $m, PREG_OFFSET_CAPTURE) > 0) {
            $open = $m[0][count($m[0]) - 1][1];

            if (
                !str_contains((string) preg_replace('/' . $code . '/s', '', substr($head, $open)), '>')
                && preg_match('/^<(?:' . $code . '|[^>])*+>/s', substr($text, $from + $open, 3000), $whole) === 1
                && $from + $open + strlen($whole[0]) >= $at + $size
            ) {
                return [$from + $open, $whole[0], true];
            }
        }

        $left = preg_match('/(?:[-=]>|[^;{}<>\n])*$/', substr($text, max(0, $at - 300), min($at, 300)), $m) === 1 ? strlen($m[0]) : 0;
        $start = max($at - $left, $least);
        $so = substr($text, $start, $at + $size - $start);
        $deep = max(0, substr_count($so, '(') + substr_count($so, '[') + substr_count($so, '{') - substr_count($so, ')') - substr_count($so, ']'));
        $end = min(strlen($text), $at + self::LONGEST);
        $block = str_contains($so, '{');

        for ($i = $at + $size; $i < $end; $i++) {
            $c = $text[$i];

            // The name of a class says nothing about what is in it.
            if ($c === '{' && $deep === 0 && preg_match('/\b(?:class|interface|trait|enum|namespace)\s+\w[^;]*$/i', substr($text, $start, $i - $start)) === 1) {
                break;
            }

            if ($c === '(' || $c === '[' || $c === '{') {
                $deep++;
                $block = $block || $c === '{';
            } elseif ($c === ')' || $c === ']') {
                $deep = max(0, $deep - 1);
            } elseif ($c === '}') {
                if (--$deep < 0) {
                    break;
                }

                if ($deep === 0 && $block) {
                    $i++;
                    break;
                }
            } elseif ($c === ',' && $deep === 0 && preg_match('/\G,\s*(?:["\'][\w-]+["\']\s*(?:=>|:)|\w+\s*:|\])/', $text, $m, 0, $i) === 1) {
                break;
            } elseif ($deep === 0 && ($c === ';' || $c === "\n" || ($c === '?' && ($text[$i + 1] ?? '') === '>'))) {
                break;
            }
        }

        return [$start, substr($text, $start, $i - $start), $i < $end || $end === strlen($text)];
    }

    /** What the function does that a hook names, when it is in the same file. */
    private static function named(string $piece, string $text): string
    {
        if (
            preg_match('/\badd_(?:filter|action)\s*\([^,]+,\s*(?:\[[^\]]*,\s*|array\s*\([^)]*,\s*)?["\'](\w{1,100})["\']/i', $piece, $m) !== 1
            || preg_match('/\bfunction\s+' . $m[1] . '\s*\([^{};]{0,500}\{/i', $text, $f, PREG_OFFSET_CAPTURE) !== 1
        ) {
            return '';
        }

        [$from, $piece, $whole] = self::piece($text, $f[0][1], strlen($f[0][0]));

        return $whole ? $piece : substr($text, $from);
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * What is in one list and not in the other, in words. After a zero byte: what a line stands under.
     *
     * @param list<string> $was
     * @param list<string> $is
     * @param bool $order whether another order of the same lines is a change
     * @return list<string>
     */
    private static function differ(array $was, array $is, bool $order = true): array
    {
        $line = static fn (string $one): string => Checks::cut(explode("\0", $one, 2)[0], 140);
        $gone = array_fill_keys(array_map($line, self::less($was, $is)), true);
        $come = array_fill_keys(array_map($line, self::less($is, $was)), true);
        $says = [];

        foreach (array_keys($come) as $one) {
            $says[] = (isset($gone[$one]) ? 'Changes this, or when it counts: ' : 'Adds: ') . $one;
        }

        foreach (array_keys(array_diff_key($gone, $come)) as $one) {
            $says[] = 'Takes out: ' . $one;
        }

        return $says === [] && $order && $was !== $is ? ['Puts its lines in another order.'] : $says;
    }

    /**
     * What is in the first list more often than in the second.
     *
     * @param array<string> $from
     * @param array<string> $take
     * @return list<string>
     */
    private static function less(array $from, array $take): array
    {
        $times = array_count_values($take);

        return array_values(array_filter($from, static function (string $one) use (&$times): bool {
            $times[$one] = ($times[$one] ?? 0) - 1;

            return $times[$one] < 0;
        }));
    }

    /** @param array<string, array<string, list<string>>> $asks */
    private static function addresses(string $path, string $before, string $after, array &$asks): void
    {
        $given = static function (string $text) use ($path): array {
            // The slug in a block theme's markup names a part of the theme, never the address of a page.
            $text = (string) preg_replace('/<!--\s*wp:(?:pattern|template-part)\s[^>]*?-->/', '', self::text($text));
            preg_match_all(self::ROUTE, $text, $m);
            preg_match_all(self::FRONT, preg_match('/\.(?:ya?ml|neon)$/i', $path) === 1 ? $text : substr($text, 0, self::front($path, $text)), $n);

            return array_map('trim', array_merge($m[1] ?? [], $n[1] ?? []));
        };
        $now = $given($after);

        // A new address takes nothing away. One that is not given any more does.
        foreach (array_diff($given($before), $now) as $gone) {
            $asks['address'][$path][] = 'The address "' . Checks::cut($gone, 120) . '" is not given to a page here any more.';
        }
    }

    /**
     * The facts that nothing on the site says either.
     *
     * @param array<string, list<array{string, string}>> $facts
     * @param \Closure(): iterable<string> $site
     * @return array<string, list<array{string, string}>>
     */
    private static function unknown(array $facts, string $words, \Closure $site): array
    {
        // More than anybody states about one business: these are asked without a look.
        if (array_sum(array_map('count', $facts)) > Facts::MOST) {
            return array_filter($facts);
        }

        $left = static function (string $text) use (&$facts): bool {
            $text = self::text($text);

            foreach ($facts as $path => $some) {
                $facts[$path] = Facts::unsaid($text, $some);
            }

            $facts = array_filter($facts);

            return $facts !== [];
        };

        if ($left($words)) {
            foreach ($site() as $text) {
                if (!$left($text)) {
                    break;
                }
            }
        }

        return $facts;
    }
}
