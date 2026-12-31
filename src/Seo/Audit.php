<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * Reads the site and says what keeps it from being found, each fault with its proof.
 *
 * Three ways, one reading: "audit" is the home page, the pages that matter most and a sample
 * of the sitemap; "page" is one page, as it is or as a draft would leave it; "monitor" reads the
 * pages of the report before it again and says what changed. It only fetches: nothing on the site is touched.
 */
final class Audit
{
    /** Pages read beside the ones that matter most. A sample, and the report says so. */
    public const SAMPLE = 20;

    private const SITEMAP_FILES = 10;
    private const SITEMAP_PAGES = 20_000;

    /** A site that turned this many pages away one after another is left alone. */
    private const REFUSALS = 3;

    /** Checks whose fix is new words. On more than BULK pages at once that is a rewrite, and the person's to decide. */
    private const REWRITES = ['title', 'titles', 'title-length', 'title-twice', 'description', 'description-twice', 'h1', 'h1-many', 'content'];
    public const BULK = 5;

    private const FILE = '/\.(?:jpe?g|png|gif|webp|avif|svg|ico|pdf|zip|gz|docx?|xlsx?|csv|mp[34]|webm|css|js|json|xml|txt)$/i';

    /** @var list<array<string, mixed>> check, status, evidence, tier, confidence, url */
    private array $results = [];

    /** @var array<string, array<string, mixed>> by address: what the pages said */
    private array $pages = [];

    /** @var list<string> every address this run set out to read */
    private array $planned = [];

    /** @var list<string> */
    private array $unknowns = [];

    /** @var list<string> */
    private array $notes = [];

    /** @var list<array{url: string, field: string, before: string, after: string, alarm: bool}> what the draft changes on its page */
    private array $changes = [];

    /** @var list<string> the checks the live page passes and the draft does not */
    private array $new = [];

    /** What an unpublished page cannot be held to: no visitor and no search engine gets an answer there yet. */
    private const PUBLISHED_ONLY = ['answers', 'chain', 'temporary', 'speed', 'canonical', 'canonical-away', 'sitemap-lists', 'https'];

    /** robots.txt as it was read, kept with the report. */
    private string $robotsText = '';

    private string $origin;
    private bool $test;

    /** @param ?Draft $draft for a page check: the draft that is on that page */
    public function __construct(private readonly SiteReader $reader, private readonly string $home, private readonly ?Draft $draft = null)
    {
        $parts = parse_url($home) ?: [];
        $this->origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $this->test = preg_match('/^(?:localhost|127\..*|\[::1\]|.*\.(?:test|localhost|local|example|invalid))$/i', (string) ($parts['host'] ?? '')) === 1;
    }

    /**
     * @param string $mode audit|page|monitor
     * @param list<string> $main whole addresses of the pages that matter most, the first the target
     * @param ?array<string, mixed> $before the report a monitor run is held against
     * @param ?\Closure $progress (int $done, int $total) => void
     * @return array<string, mixed> what Report writes down
     */
    public function run(string $mode, array $main, int $now, ?array $before = null, ?\Closure $progress = null): array
    {
        $said = 0;
        $tell = static function (int $total) use (&$said, $progress): void {
            $progress !== null && $progress(++$said, max($said, $total));
        };
        $main = array_values(array_unique(array_filter(array_map(PageFacts::normal(...), $main))));
        $robots = $this->robots();
        $sitemap = $this->sitemap($robots['sitemaps']);
        $others = match ($mode) {
            'page' => [],
            'monitor' => array_values(array_filter((array) ($before['planned'] ?? []), is_string(...))),
            default => self::sample($sitemap['pages'], $main, self::SAMPLE),
        };

        if ($mode === 'audit' && $others === [] && $main !== []) {
            // No sitemap: the pages the first one links to.
            $first = $this->reader->get($main[0]);
            $others = $first['status'] === 200 && !$first['left'] ? self::sample(PageFacts::read($first['body'], $first['final'], $first['type'])['links'], $main, self::SAMPLE) : [];
        }

        $all = array_values(array_unique(array_merge($main, $others)));
        $total = count($all) + 3;
        $refused = 0;

        foreach ($all as $url) {
            if ($refused >= self::REFUSALS) {
                $this->unknowns[] = 'The site turned ' . self::REFUSALS . ' pages away one after another, so the check stopped there: ' . Checks::count(count($all) - count($this->pages), 'page') . ' not read.';

                break;
            }

            $status = $this->page($url, in_array($url, $main, true), $robots, $sitemap);
            $refused = in_array($status, [0, 403, 429, 503], true) ? $refused + 1 : 0;
            $tell($total);
        }

        $this->planned = $all;
        $this->together($sitemap, $mode);
        $tell($total);

        if ($this->draft !== null && $this->draft->how !== 'live') {
            // A draft changes one page. What the site does elsewhere is the audit's to say.
            $this->results = array_values(array_filter($this->results, static fn (array $one): bool => in_array($one['url'], $all, true)));
            $said += 2;
        } elseif ($refused >= self::REFUSALS) {
            $this->unknowns[] = 'What an address that does not exist answers, and whether crawlers are turned away by name: nothing more was asked of a site that turns the check away.';
        } else {
            $this->madeUp();
            $tell($total);
            $this->crawlers($main[0] ?? $this->home, $robots['known']);
        }

        $tell($total);

        return $this->told($mode, $main, $now, $before, count($sitemap['pages']), $refused < self::REFUSALS);
    }

    // --------------------------------------------------------------- the site's files --

    /**
     * robots.txt, and whether it is known what it says: one that fails tells nothing about who is let
     * in, and the crawlers do not guess either.
     *
     * @return array{parsed: array<string, mixed>, sitemaps: list<string>, known: bool}
     */
    private function robots(): array
    {
        $url = $this->origin . '/robots.txt';
        $read = $this->reader->get($url);
        $text = $read['status'] === 200 && stripos(substr($read['body'], 0, 500), '<html') === false;
        $parsed = Robots::parse($text ? $read['body'] : '');

        $known = !$read['left'] && $read['status'] !== 0 && $read['status'] !== 429 && $read['status'] < 500;

        if (!$known) {
            $this->unknowns[] = 'Whether robots.txt keeps crawlers out: it ' . match (true) {
                $read['left'] => 'leads to another website',
                $read['status'] === 0 => 'could not be read (' . $read['error'] . ')',
                default => 'answers ' . $read['status'],
            } . '.';
        }

        if ($known || $read['status'] >= 500) {
            $this->add($url, 'robots', $read['status'] >= 500 ? Checks::FAIL : Checks::PASS, '/robots.txt answers ' . $read['status'] . ($text ? ' with ' . Checks::count(count($parsed['groups']), 'group') : '') . '.', 'blocker');
        }

        if ($known) {
            $named = $parsed['sitemaps'] !== [];
            $this->add($url, 'sitemap-named', $named ? Checks::PASS : Checks::FAIL, $named ? 'It names ' . Checks::some($parsed['sitemaps'], 3) . '.' : ($text ? 'No Sitemap line in /robots.txt.' : 'There is no robots.txt (it answers ' . $read['status'] . ($read['status'] === 200 ? ' with a web page' : '') . ').'), 'low');
        }

        $this->robotsText = $text ? $read['body'] : '';

        return ['parsed' => $parsed, 'sitemaps' => $parsed['sitemaps'], 'known' => $known];
    }

    /**
     * The addresses the site's sitemap lists, and whether all of it could be read.
     *
     * @param list<string> $named the ones robots.txt names; without any, the usual three are tried
     * @return array{url: string, pages: list<string>, whole: bool}
     */
    private function sitemap(array $named): array
    {
        $names = $named !== [] ? array_slice(array_values(array_unique($named)), 0, self::SITEMAP_FILES)
            : [$this->origin . '/sitemap.xml', $this->origin . '/wp-sitemap.xml', $this->origin . '/sitemap_index.xml'];
        $pages = [];
        $nested = [];
        $found = '';
        $unread = [];
        $whole = count(array_unique($named)) <= self::SITEMAP_FILES;

        foreach ($names as $name) {
            $one = $this->sitemapFile($name);

            if (is_string($one)) {
                $one !== '' && $unread[] = $name . ' ' . $one;
                // One that robots.txt names should be there. Of the usual three, two never are.
                $whole = $whole && $named === [] && $one === '';

                continue;
            }

            $found = $found ?: $name;
            $whole = $whole && $one['whole'];

            if ($one['index']) {
                $nested = array_merge($nested, $one['locs']);
            } else {
                $pages = array_merge($pages, $one['locs']);
            }

            if ($named === []) {
                break;
            }
        }

        foreach (array_slice(array_unique($nested), 0, self::SITEMAP_FILES) as $name) {
            $one = count($pages) < self::SITEMAP_PAGES ? $this->sitemapFile($name) : '';
            $whole = $whole && is_array($one) && $one['whole'] && !$one['index'];
            is_string($one) && $one !== '' && $unread[] = $name . ' ' . $one;
            $pages = array_merge($pages, is_string($one) || $one['index'] ? [] : $one['locs']);
        }

        $whole = $whole && count(array_unique($nested)) <= self::SITEMAP_FILES && count($pages) < self::SITEMAP_PAGES;
        $pages = array_values(array_unique(array_filter(array_map(PageFacts::normal(...), array_slice($pages, 0, self::SITEMAP_PAGES)), fn (?string $u): bool => $u !== null && $this->reader->owns($u))));

        if ($pages === [] && $unread !== []) {
            $this->unknowns[] = 'What the sitemap lists: ' . Checks::some($unread, 3) . '.';

            return ['url' => $found, 'pages' => [], 'whole' => false];
        }

        // One address for the check, wherever the file is: next month it may be at another.
        $this->add($this->origin . '/sitemap.xml', 'sitemap', $pages !== [] ? Checks::PASS : Checks::FAIL, match (true) {
            $pages !== [] => $found . ' lists ' . Checks::count(count($pages), 'page') . ($whole ? '' : ' in the part that was read') . '.',
            $found !== '' => $found . ' lists no page of this site.',
            default => 'No sitemap at ' . Checks::some($names, 3) . '.',
        }, 'medium');

        return ['url' => $found, 'pages' => $pages, 'whole' => $whole && $found !== ''];
    }

    /** @return string|array{index: bool, locs: list<string>, whole: bool} '' when there is none there, or in words why that is not known */
    private function sitemapFile(string $url): string|array
    {
        $read = $this->reader->get($url);
        $index = str_contains($read['body'], '<sitemapindex');

        if ($read['left']) {
            return 'is on another website';
        }

        if (in_array($read['status'], [0, 401, 403, 429], true) || $read['status'] >= 500) {
            return $read['status'] === 0 ? 'could not be read (' . $read['error'] . ')' : 'answers ' . $read['status'];
        }

        if (str_starts_with($read['body'], "\x1F\x8B")) {
            return 'is packed, and was not opened';
        }

        if ($read['status'] !== 200 || (!$index && !str_contains($read['body'], '<urlset'))) {
            return '';
        }

        return ['index' => $index, 'locs' => self::locs($read['body']), 'whole' => strlen($read['body']) < PageFacts::MAX_BYTES];
    }

    /** @return list<string> */
    private static function locs(string $xml): array
    {
        $out = [];
        $at = 0;

        while (($from = strpos($xml, '<loc>', $at)) !== false && ($to = strpos($xml, '</loc>', $from)) !== false && count($out) < self::SITEMAP_PAGES) {
            $out[] = trim(html_entity_decode(trim(str_replace(['<![CDATA[', ']]>'], '', substr($xml, $from + 5, min(2000, $to - $from - 5)))), ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $at = $to;
        }

        return $out;
    }

    /**
     * Pages from every part of the site, not the first twenty of one: one from each folder in
     * turn. The same list gives the same pages next month.
     *
     * @param list<string> $from
     * @param list<string> $not
     * @return list<string>
     */
    public static function sample(array $from, array $not, int $most): array
    {
        $folders = [];
        $had = array_fill_keys(array_map(static fn (string $u): string => rtrim($u, '/'), $not), true);

        foreach ($from as $url) {
            $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');

            if (!isset($had[rtrim($url, '/')]) && preg_match(self::FILE, $path) !== 1) {
                $had[rtrim($url, '/')] = true;
                $parts = explode('/', trim($path, '/'));
                $folders[count($parts) > 1 ? $parts[0] : ''][] = $url;
            }
        }

        $out = [];

        while ($folders !== [] && count($out) < $most) {
            foreach ($folders as $name => $urls) {
                $out[] = array_shift($urls);

                if ($urls === []) {
                    unset($folders[$name]);
                } else {
                    $folders[$name] = $urls;
                }

                if (count($out) >= $most) {
                    break;
                }
            }
        }

        return array_values(array_filter($out));
    }

    // --------------------------------------------------------------------- the pages --

    /**
     * @param array{parsed: array<string, mixed>, sitemaps: list<string>, known: bool} $robots
     * @param array{url: string, pages: list<string>, whole: bool} $sitemap
     */
    private function page(string $url, bool $main, array $robots, array $sitemap): int
    {
        $live = $this->reader->get($url);
        $read = $this->draft === null ? $live : $this->draft->over($live);
        $how = $this->draft?->how;
        $facts = self::facts($read);

        if ($facts !== null && $this->draft !== null) {
            $facts = $this->draft->facts($facts);
        }

        $checked = Checks::page($read, $facts, $main, $this->test);

        if ($how === 'site' || $how === 'words') {
            $was = self::facts($live);
            $this->changes = Monitor::page(self::snapshot($url, $live, $was, null), self::snapshot($url, $read, $facts, null));
            // The same fault with another proof is the draft's own: a new title that is too long, too. Not where
            // the proof is a count that any new word changes.
            $failing = static fn (array $results): array => array_map(
                static fn (array $one): string => $one['check'] . (in_array($one['check'], ['content', 'shell', 'speed'], true) ? '' : "\0" . $one['evidence']),
                array_filter($results, static fn (array $one): bool => $one['status'] === Checks::FAIL)
            );
            $new = array_diff($failing($checked), $failing(Checks::page($live, $was, $main, $this->test)));
            $this->new = array_values(array_unique(array_map(static fn (string $one): string => explode("\0", $one, 2)[0], $new)));
        }

        foreach ($checked as $one) {
            if ($how !== 'seen' || !in_array($one['check'], self::PUBLISHED_ONLY, true)) {
                $this->results[] = $one + ['url' => $url];
            }
        }

        if ($this->draft !== null) {
            array_push($this->unknowns, ...$this->draft->unjudged(), ...$this->draft->unknowns());
        }

        if ($facts !== null && $facts['cut']) {
            $this->unknowns[] = 'All of ' . self::path($url) . ': only the first ' . intdiv(PageFacts::MAX_BYTES, 1_000_000) . ' MB of it was read.';
        }

        // A crawler has to get past robots.txt at every step of the way there.
        $access = [];

        foreach ($robots['known'] ? $read['chain'] : [] as $step) {
            foreach (Crawlers::access($robots['parsed'], self::path($step['url'])) as $i => $bot) {
                $access[$i] = isset($access[$i]) && !$access[$i]['allowed'] ? $access[$i] : $bot;
            }
        }

        $shut = static fn (callable $which): array => array_values(array_filter($access, static fn (array $bot): bool => !$bot['allowed'] && $which($bot)));
        $say = static fn (array $bots): string => implode('; ', array_map(static fn (array $bot): string => $bot['token'] . ' (' . $bot['rule'] . ', in the group for ' . $bot['group'] . ')', $bots)) . '.';

        if ($facts !== null && $robots['known']) {
            $engines = $shut(static fn (array $bot): bool => in_array($bot['token'], ['Googlebot', 'Bingbot'], true));
            $this->add($url, 'robots-blocks', $engines === [] ? Checks::PASS : Checks::FAIL, $engines === [] ? 'robots.txt lets Googlebot and Bingbot open it.' : 'Kept out: ' . $say($engines), $main ? 'blocker' : 'high');
            $assistants = $shut(static fn (array $bot): bool => $bot['kind'] !== 'training' && !in_array($bot['token'], ['Googlebot', 'Bingbot'], true));
            $this->add($url, 'ai-blocked', $assistants === [] ? Checks::PASS : Checks::FAIL, $assistants === [] ? 'robots.txt lets every search and assistant crawler open it.' : 'Kept out: ' . $say($assistants), 'high');
        }

        if ($facts !== null && $main && $how !== 'seen' && $sitemap['pages'] !== []) {
            $listed = in_array(rtrim($read['final'], '/'), array_map(static fn (string $u): string => rtrim($u, '/'), $sitemap['pages']), true);

            if ($listed || $sitemap['whole']) {
                $this->add($url, 'sitemap-lists', $listed ? Checks::PASS : Checks::FAIL, $listed ? 'The sitemap lists it.' : $sitemap['url'] . ' lists ' . Checks::count(count($sitemap['pages']), 'page') . ', and not ' . $read['final'] . '.', 'medium');
            }
        }

        $this->pages[$url] = self::snapshot($url, $read, $facts, $robots['known'] ? $access : null) + ['main' => $main, 'facts' => $facts];

        return $read['status'];
    }

    /** @param array<string, mixed> $read @return ?array<string, mixed> null when what came is not a page */
    private static function facts(array $read): ?array
    {
        $isPage = $read['status'] === 200 && !$read['left'] && ($read['type'] === '' || preg_match('#^\s*(?:text/html|application/xhtml)#i', $read['type']) === 1);

        return $isPage ? PageFacts::read($read['body'], $read['final'], $read['type']) : null;
    }

    /**
     * What is held against next month's reading, field by field.
     *
     * @param array<string, mixed> $read
     * @param ?array<string, mixed> $facts
     * @param ?list<array<string, mixed>> $access null when it is not known whom robots.txt lets in
     * @return array<string, mixed>
     */
    public static function snapshot(string $url, array $read, ?array $facts, ?array $access): array
    {
        $types = $facts === null ? [] : array_merge($facts['marked'], ...array_map(static fn (array $b): array => $b['types'] ?? [], $facts['jsonld']));
        sort($types);

        return [
            'url' => $url, 'status' => $read['status'], 'final' => $read['final'], 'steps' => max(0, count($read['chain']) - 1),
            'noindex' => $facts === null ? [] : PageFacts::noindex($facts, $read['robots']),
            'canonical' => $facts['canonical'] ?? [], 'title' => $facts['titles'][0] ?? '', 'description' => (string) ($facts['description'] ?? ''),
            'h1' => $facts['h1'] ?? [], 'types' => array_values(array_unique($types)), 'words' => $facts['mainWords'] ?? 0,
            'shut' => $access === null ? null : array_values(array_map(static fn (array $bot): string => $bot['token'], array_filter($access, static fn (array $bot): bool => !$bot['allowed']))),
        ];
    }

    /** What only shows when the pages are laid side by side. */
    private function together(array $sitemap, string $mode): void
    {
        // A page that is not listed, or says another page is the real one, may share its words.
        $listed = array_filter($this->pages, static fn (array $p): bool => $p['facts'] !== null && $p['noindex'] === []
            && ($p['canonical'] === [] || Checks::same($p['canonical'][0], $p['final'])));

        foreach (count($listed) > 1 ? ['title' => ['title-twice', 'high'], 'description' => ['description-twice', 'medium']] : [] as $field => [$check, $tier]) {
            $by = [];

            foreach ($listed as $url => $page) {
                $words = mb_strtolower(trim((string) $page[$field]));
                $words !== '' && $by[$words][$page['final']] = $url;
            }

            foreach ($by as $same) {
                $same = array_values($same);
                $words = Checks::cut((string) $this->pages[$same[0]][$field]);

                foreach ($same as $url) {
                    $this->add($url, $check, count($same) > 1 ? Checks::FAIL : Checks::PASS, count($same) > 1 ? '"' . $words . '" on ' . Checks::count(count($same), 'page') . '.' : 'No other page read has it.', $tier);
                }
            }
        }

        if ($mode === 'page') {
            return;
        }

        $plain = static fn (string $url): string => rtrim($url, '/');
        $read = array_filter($this->pages, static fn (array $p): bool => $p['facts'] !== null && !$p['facts']['cut']);

        if (!$sitemap['whole'] || array_diff(array_map($plain, $sitemap['pages']), array_map($plain, array_merge(array_keys($read), array_column($read, 'final')))) !== []) {
            $this->unknowns[] = 'Whether some pages have no link to them: that needs every page the sitemap lists, and not all were read.';

            return;
        }
        $home = $plain((string) PageFacts::normal($this->home));

        foreach ($read as $url => $page) {
            if ($plain($page['final']) === $home || $plain($url) === $home) {
                continue;
            }

            $from = array_filter($read, static fn (array $other): bool => $other['url'] !== $url
                && array_intersect([$plain($page['final']), $plain($url)], array_map($plain, $other['facts']['links'])) !== []);
            $this->add($url, 'orphan', $from === [] ? Checks::FAIL : Checks::PASS, $from === [] ? 'None of the other ' . Checks::count(count($read) - 1, 'page') . ' links to it.' : Checks::count(count($from), 'page') . ' link to it.', 'medium');
        }
    }

    // ------------------------------------------------------------- the site as a whole --

    private function madeUp(): void
    {
        $base = rtrim($this->home, '/');
        $url = $base . '/no-such-page-' . substr(md5($base), 0, 8);
        $read = $this->reader->get($url);

        if (!$read['left'] && !in_array($read['status'], [200, 404, 410], true)) {
            // Refused, or failed: that is no page either.
            $this->unknowns[] = 'What an address that does not exist answers: a made-up one ' . ($read['status'] === 0 ? 'gave no page (' . $read['error'] . ')' : 'was answered ' . $read['status']) . '.';
        } else {
            $good = !$read['left'] && $read['status'] !== 200;
            $this->add($url, 'missing', $good ? Checks::PASS : Checks::FAIL, 'A made-up address answers ' . $read['status'] . (count($read['chain']) > 1 ? ' after leading to ' . $read['final'] : '') . '.', 'high');
        }

        if (!$this->test && str_starts_with($this->home, 'https://') && parse_url($this->home, PHP_URL_PORT) === null) {
            $http = 'http' . substr($this->home, 5);
            $read = $this->reader->get($http);

            if ($read['status'] === 0) {
                $this->unknowns[] = 'What the site does on http (' . $read['error'] . ').';
            } else {
                $good = !$read['left'] && str_starts_with($read['final'], 'https://');
                $this->add($http, 'http', $good ? Checks::PASS : Checks::FAIL, $http . ' leads to ' . $read['final'] . ' (' . $read['status'] . ').', 'high');
            }
        }

        $llms = $this->reader->get($this->origin . '/llms.txt');
        $this->notes[] = $llms['status'] === 200 && stripos(substr($llms['body'], 0, 500), '<html') === false
            ? 'There is an llms.txt (' . strlen($llms['body']) . ' bytes). No search engine or assistant has said it uses it; if you keep it, its facts must match the pages.'
            : 'There is no llms.txt, and none is needed: no search engine or assistant has said it uses it.';
    }

    /** Is a crawler refused by its name, or shown another page? Asked of one page only. */
    private function crawlers(string $url, bool $known): void
    {
        $page = $this->pages[(string) PageFacts::normal($url)] ?? null;
        $training = $page === null ? [] : array_values(array_intersect(Crawlers::training(), $page['shut'] ?? []));
        $known && $this->notes[] = $training === []
            ? 'robots.txt keeps no AI training crawler out. That is your decision either way, and it changes nothing about search.'
            : 'robots.txt keeps these AI training crawlers out: ' . implode(', ', $training) . '. That is your decision, and it changes nothing about search.';

        if ($page === null || $page['facts'] === null) {
            $this->unknowns[] = 'Whether the server turns crawlers away by name: the page itself could not be read.';

            return;
        }

        $refused = [];
        $starved = [];
        $compared = 0;

        $as = fn (string $token): array => $this->reader->get($page['final'], 'Mozilla/5.0 (compatible; ' . $token . '/1.0)');

        foreach (Crawlers::TRIED as $token) {
            $read = $as($token);

            if ($read['status'] !== 200) {
                $refused[] = $token;
            } elseif ($page['words'] > 150) {
                $compared++;
                $words = PageFacts::read($read['body'], $read['final'], $read['type'])['mainWords'];
                $words < $page['words'] / 2 && $starved[] = $token . ' ' . $words;
            }
        }

        // Asked again as anybody: a site that now turns everyone away says nothing about crawlers.
        if ($refused !== [] && $this->reader->get($page['final'])['status'] !== 200) {
            $this->unknowns[] = 'Whether the server turns crawlers away by name: while that was tried, it began to turn everybody away.';

            return;
        }

        // And each one a second time, while anybody is let in: one slow answer is no refusal.
        foreach ($refused as $i => $token) {
            $read = $as($token);
            $refused[$i] = $read['status'] === 200 ? '' : $token . ' ' . ($read['status'] ?: '(' . $read['error'] . ')');
        }

        $refused = array_values(array_filter($refused));

        $this->add($url, 'refused', $refused === [] ? Checks::PASS : Checks::FAIL, $refused === []
            ? 'All ' . count(Crawlers::TRIED) . ' names tried got the page.'
            : 'Turned away: ' . implode(', ', $refused) . '. Only the name was tried, from the website\'s own server.', 'high', 'likely');
        $compared > 0 && $this->add($url, 'starved', $starved === [] ? Checks::PASS : Checks::FAIL, $starved === []
            ? $compared . ' of ' . count(Crawlers::TRIED) . ' names compared, each got about the same text as a visitor.'
            : 'Words in the main part, against ' . $page['words'] . ' for a visitor: ' . implode(', ', $starved) . '.', 'high', 'likely');
        $this->unknowns[] = 'Whether a firewall refuses the real crawlers by their network address: only their names were tried, from this server. The server\'s or CDN\'s logs say.';
    }

    // -------------------------------------------------------------------- the telling --

    private function add(string $url, string $check, string $status, string $evidence, string $tier, string $confidence = 'confirmed'): void
    {
        Checks::words($check);
        $this->results[] = ['check' => $check, 'status' => $status, 'evidence' => $evidence, 'tier' => $tier, 'confidence' => $confidence, 'url' => $url];
    }

    /**
     * @param list<string> $main
     * @param ?array<string, mixed> $before
     * @return array<string, mixed>
     */
    private function told(string $mode, array $main, int $now, ?array $before, int $listed, bool $finished): array
    {
        $findings = self::findings($this->results);

        // What the draft adds comes before what the live page has already, but nothing before a blocker.
        if ($this->new !== []) {
            $place = fn (Finding $f): int => $f->tier === 'blocker' ? 0 : (in_array($f->check, $this->new, true) ? 1 : 2);
            usort($findings, static fn (Finding $a, Finding $b): int => $place($a) <=> $place($b));
        }

        $score = Scorecard::of($this->results, $findings);
        $read = array_filter($this->pages, static fn (array $p): bool => $p['facts'] !== null);
        $confirm = [];

        foreach ($read as $url => $page) {
            foreach ($page['facts']['claims'] as $claim) {
                if (!$claim['seen']) {
                    $confirm[] = self::path($url) . ': the structured data says ' . $claim['key'] . ' "' . Checks::cut($claim['value']) . '", and the page does not show it. Is it right?';
                }
            }
        }

        $out = [
            'mode' => $mode, 'site' => $this->home, 'target' => $main[0] ?? $this->home, 'at' => $now,
            'read' => count($read), 'asked' => count($this->pages), 'listed' => $listed, 'main' => $main,
            // Whole: every page of the plan was asked for, and something was read. Only then can the next
            // report be held against this one.
            'planned' => $this->planned, 'whole' => $finished && $read !== [],
            'score' => $score, 'findings' => $findings, 'results' => $this->results,
            'pages' => array_values(array_map(static function (array $page): array {
                // The page's own words stay out of what is kept.
                if ($page['facts'] !== null) {
                    unset($page['facts']['text'], $page['facts']['links'], $page['facts']['preview']);
                }

                return $page;
            }, $this->pages)),
            'notes' => $this->notes, 'confirm' => array_slice(array_values(array_unique($confirm)), 0, 50), 'unknowns' => array_merge($this->unknowns, Report::NEVER_MEASURED),
            'robots' => $this->robotsText, 'since' => null, 'changes' => $this->changes, 'gone' => [], 'past' => [],
            // Which page was judged, when it was not the live one alone.
            'draft' => $this->draft === null || $this->draft->how === 'live' ? null : [
                'change_id' => $this->draft->changeId, 'how' => $this->draft->how, 'new' => $this->new,
                'visitors' => $this->draft->visitors, 'whole' => $this->draft->unjudged() === [],
            ],
        ];

        if ($mode === 'monitor' && $before !== null) {
            $out = Monitor::compare($before, $out);
        }

        $out['verdict'] = Report::verdict($out);

        return $out;
    }

    /**
     * One finding for each fault, with every page it was seen on, not one for each page.
     *
     * @param list<array<string, mixed>> $results
     * @return list<Finding>
     */
    public static function findings(array $results): array
    {
        $groups = [];
        // On how many pages, main ones and others together.
        $pages = [];

        foreach ($results as $one) {
            if ($one['status'] === Checks::FAIL) {
                $groups[$one['check'] . ' ' . $one['tier']][] = $one;
                $pages[$one['check']][$one['url']] = true;
            }
        }

        $findings = [];

        foreach ($groups as $group) {
            $first = $group[0];
            $words = Checks::words($first['check']);
            // The same thing seen on several pages is said once, with their names before it.
            $seen = [];

            foreach ($group as $one) {
                $seen[$one['evidence']][] = self::path($one['url']);
            }

            $lines = array_map(static fn (array $paths, string $evidence): string => Checks::some($paths, 5) . ': ' . $evidence, $seen, array_map(strval(...), array_keys($seen)));
            $findings[] = new Finding(
                $first['check'],
                $words['gate'],
                $first['tier'],
                $first['confidence'],
                array_values(array_unique(array_column($group, 'url'))),
                $words['issue'],
                Checks::some($lines, 5, ' '),
                $words['why'],
                $words['fix'],
                $words['verify'],
                $words['needs_yes'] || (count($pages[$first['check']]) > self::BULK && in_array($first['check'], self::REWRITES, true)),
                $words['who']
            );
        }

        usort($findings, Finding::order(...));
        $n = [];

        return array_map(static function (Finding $f) use (&$n): Finding {
            $letter = strtoupper($f->tier[0]);
            $n[$letter] = ($n[$letter] ?? 0) + 1;

            return $f->with(id: $letter . $n[$letter]);
        }, $findings);
    }

    public static function path(string $url): string
    {
        $parts = parse_url($url) ?: [];

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
