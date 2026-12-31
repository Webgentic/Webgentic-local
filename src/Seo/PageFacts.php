<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * What a crawler that runs no JavaScript finds in one page's HTML. Most AI crawlers are like
 * that, so the raw HTML is the page they get.
 *
 * The page is somebody else's text: it is read once from start to end, tag by tag, and never
 * matched against a pattern that could go back over it, so a broken or hostile page takes as
 * long to read as any other of its size.
 */
final class PageFacts
{
    public const MAX_BYTES = 2_000_000;

    /** Under this many words in the main part, a page counts as having no content of its own. */
    public const THIN = 120;

    /** What a browser does not show as words of the page. `<title>` is read before this is asked. */
    private const UNSEEN = ['script', 'style', 'noscript', 'template', 'svg', 'textarea', 'iframe', 'noembed', 'xmp'];

    /** Of those, the ones whose inside is plain text: one that is never closed runs to the end of the page. */
    private const RAW = ['title', 'script', 'style', 'textarea', 'iframe', 'noembed', 'xmp'];

    /** What may stand in a head. Anything else begins the body, also when nobody wrote <body>. */
    private const HEAD = ['html', 'head', 'title', 'base', 'link', 'meta', 'style', 'script', 'noscript', 'template'];

    /** Tags that do not part the words around them: 12<sup>.99</sup> is one number. */
    private const INLINE = ['abbr', 'b', 'bdi', 'bdo', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr'];

    private const SPACE = " \t\n\r\f";

    /** Facts of a business that must be on the page itself when its structured data states them. */
    private const CLAIMS = [
        'price' => 'number', 'lowPrice' => 'number', 'highPrice' => 'number', 'ratingValue' => 'number',
        'reviewCount' => 'number', 'ratingCount' => 'number', 'telephone' => 'phone',
        'streetAddress' => 'words', 'postalCode' => 'words',
    ];

    private const MAX_CLAIMS = 60;

    /** Of one kind of tag that a page has once, or a few times. */
    private const MAX_TAGS = 50;

    /** The longest address that is looked at. Browsers and servers give up at about this length too. */
    private const MAX_ADDRESS = 2048;
    private const MAX_LINKS = 500;

    /** Directives of a robots tag that take a value after a colon, so the colon names no crawler. */
    private const VALUED = ['max-snippet', 'max-image-preview', 'max-video-preview', 'unavailable_after'];

    private string $html;
    private string $low;
    private int $at = 0;

    /** @var array<string, true> tags with no closing tag left in the page */
    private array $unclosed = [];

    private function __construct(string $html)
    {
        $this->html = $html;
        $this->low = strtolower($html);
    }

    /**
     * @return array{
     *     titles: list<string>, description: ?string, robots: ?string, noindex: list<string>,
     *     canonical: list<string>, hreflang: list<array{lang: string, href: string}>, lang: ?string, viewport: ?string,
     *     og: array{title: ?string, description: ?string, image: ?string, type: ?string},
     *     h1: list<string>, h2: list<string>, h3count: int,
     *     jsonld: list<array{ok: bool, types?: list<string>, error?: string}>, marked: list<string>,
     *     claims: list<array{key: string, value: string, seen: bool}>,
     *     words: int, mainWords: int, tables: int, images: int, imagesNoAlt: int, imagesNoSize: int,
     *     internalLinks: int, externalLinks: int, links: list<string>, appShell: bool, text: string, cut: bool
     * } cut: the page is longer than is read, so what was not found may be in the rest
     */
    public static function read(string $html, string $pageUrl, string $contentType = ''): array
    {
        return ['cut' => strlen($html) >= self::MAX_BYTES] + (new self(self::utf8(substr($html, 0, self::MAX_BYTES), $contentType)))->facts($pageUrl);
    }

    /**
     * Where a page asks not to be indexed: the tag or header that says so, word for word.
     *
     * "max-image-preview:none" is no noindex, and a header may speak to one crawler only.
     *
     * @param array{noindex: list<string>} $facts
     * @param list<string> $headers the page's X-Robots-Tag headers
     * @return list<string>
     */
    public static function noindex(array $facts, array $headers): array
    {
        $found = $facts['noindex'];

        foreach ($headers as $value) {
            if (self::saysNoindex($value)) {
                $found[] = 'X-Robots-Tag: ' . $value;
            }
        }

        return $found;
    }

    public static function saysNoindex(string $value): bool
    {
        $for = '';

        foreach (explode(',', strtolower($value)) as $part) {
            $part = trim($part);
            $colon = strpos($part, ':');

            // A crawler's name is one word, so the hour in a date names none.
            if ($colon !== false && preg_match('/^[a-z0-9_-]+$/', trim(substr($part, 0, $colon))) === 1 && !in_array(trim(substr($part, 0, $colon)), self::VALUED, true)) {
                $for = trim(substr($part, 0, $colon));
                $part = trim(substr($part, $colon + 1));
            }

            if (in_array($part, ['noindex', 'none'], true) && in_array($for, ['', 'robots', 'googlebot', 'bingbot'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Words, counted the way people do; a script without spaces by its characters, two to a word. */
    public static function words(string $text): int
    {
        $dense = (int) preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $text);

        if ($dense > 0) {
            $text = (string) preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', ' ', $text);
        }

        return intdiv($dense, 2) + (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'\x{2019}-]*/u', $text);
    }

    /** An address on a page, whole: relative ones from the page's own. Null when it is none. */
    public static function resolve(string $href, string $base): ?string
    {
        $href = trim($href);
        $from = parse_url($base);

        if (!is_array($from) || !isset($from['scheme'], $from['host'])) {
            return null;
        }

        $origin = $from['scheme'] . '://' . $from['host'] . (isset($from['port']) ? ':' . $from['port'] : '');

        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $href, $m) === 1) {
            return in_array(strtolower($m[1]), ['http', 'https'], true) && is_array(parse_url($href)) ? self::normal($href) : null;
        }

        if (str_starts_with($href, '//')) {
            return self::normal($from['scheme'] . ':' . $href);
        }

        $path = $from['path'] ?? '/';

        return self::normal(match (true) {
            $href === '' => $origin . $path . (isset($from['query']) ? '?' . $from['query'] : ''),
            $href[0] === '/' => $origin . $href,
            $href[0] === '?' => $origin . $path . $href,
            $href[0] === '#' => $origin . $path . (isset($from['query']) ? '?' . $from['query'] : '') . $href,
            default => $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $href,
        });
    }

    /** The same address written one way: host in small letters, no default port, no ./ or ../, nothing but plain signs. */
    public static function normal(string $url): ?string
    {
        $parts = parse_url((string) preg_replace_callback('/[^\x21-\x7E]/', static fn (array $m): string => rawurlencode($m[0]), trim($url)));

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $out = [];
        $path = $parts['path'] ?? '/';

        foreach (explode('/', $path) as $i => $piece) {
            if ($piece === '..') {
                if (count($out) > 1) {
                    array_pop($out);
                }
            } elseif ($piece !== '.' || $i === 0) {
                $out[] = $piece;
            }
        }

        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $out[] = '';
        }

        return $scheme . '://' . strtolower($parts['host'])
            . ($port !== null && $port !== (['http' => 80, 'https' => 443][$scheme] ?? null) ? ':' . $port : '')
            . implode('/', $out)
            . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /** The host an address is on, without www, for "is this the same site?". */
    public static function site(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return (str_starts_with($host, 'www.') ? substr($host, 4) : $host) . (isset($parts['port']) && !in_array($parts['port'], [80, 443], true) ? ':' . $parts['port'] : '');
    }

    // ------------------------------------------------------------------- the reading --

    /** @return array<string, mixed> */
    private function facts(string $pageUrl): array
    {
        $f = [
            'titles' => [], 'description' => null, 'robots' => null, 'preview' => [], 'noindex' => [], 'canonical' => [], 'hreflang' => [],
            'lang' => null, 'viewport' => null, 'og' => ['title' => null, 'description' => null, 'image' => null, 'type' => null],
            'h1' => [], 'h2' => [], 'h3count' => 0, 'jsonld' => [], 'marked' => [], 'claims' => [], 'words' => 0, 'mainWords' => 0,
            'tables' => 0, 'images' => 0, 'imagesNoAlt' => 0, 'imagesNoSize' => 0, 'internalLinks' => 0, 'externalLinks' => 0,
            'links' => [], 'appShell' => false, 'text' => '',
        ];
        $base = null;
        $site = self::site($pageUrl);
        $length = strlen($this->html);
        $inHead = false;
        $inBody = false;
        $main = 0;
        $hasMain = false;
        $heading = null;
        // An empty holder such as <div id="root"> that a script fills: open until anything is in it.
        $holder = false;
        $shell = false;
        $text = '';
        $mainText = '';
        $phones = [];
        $claims = [];
        $links = [];
        $keep = static function (?array $heading) use (&$f): void {
            $words = $heading === null ? '' : self::squash($heading['text']);

            if ($words === '') {
                return;
            }

            if ($heading['level'] === 3) {
                $f['h3count']++;
            } elseif (count($f['h' . $heading['level']]) < 100) {
                $f['h' . $heading['level']][] = mb_substr($words, 0, 300);
            }
        };
        $say = static function (string $words) use (&$text, &$mainText, &$heading, &$main, &$holder, &$inHead, &$inBody): void {
            if (trim($words) !== '') {
                $inBody = $inBody || $inHead;
                $inHead = false;
                $holder = false;
            }

            $words = str_contains($words, '&') ? html_entity_decode($words, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $words;
            $text .= $words;

            if ($main > 0) {
                $mainText .= $words;
            }

            if ($heading !== null && strlen($heading['text']) < 2000) {
                $heading['text'] .= $words;
            }
        };

        while ($this->at < $length) {
            $lt = strpos($this->html, '<', $this->at);

            if ($lt === false) {
                $say(substr($this->html, $this->at));

                break;
            }

            if ($lt > $this->at) {
                $say(substr($this->html, $this->at, $lt - $this->at));
            }

            $next = $this->low[$lt + 1] ?? '';

            if ($next === '!' || $next === '?') {
                $comment = substr($this->low, $lt, 4) === '<!--';
                $end = $comment ? strpos($this->low, '-->', $lt + 4) : strpos($this->low, '>', $lt + 1);

                if ($end === false) {
                    break;
                }

                $this->at = $end + ($comment ? 3 : 1);

                continue;
            }

            $closing = $next === '/';
            $from = $lt + ($closing ? 2 : 1);
            $first = $this->low[$from] ?? '';

            if ($first < 'a' || $first > 'z') {
                // Not a tag: a "<" somebody wrote as a word.
                $this->at = $lt + 1;

                continue;
            }

            $size = strcspn($this->low, self::SPACE . '/>', $from);
            $tag = $size > 40 ? '' : substr($this->low, $from, $size);
            $this->at = $from + $size;
            $read = $this->attributes();

            if ($read === null) {
                break;
            }

            [$attr, $selfClosed] = $read;

            if (!in_array($tag, self::INLINE, true)) {
                $say(' ');
            }

            if ($closing) {
                if ($tag === 'head') {
                    $inHead = false;
                } elseif ($tag === 'main') {
                    $main = max(0, $main - 1);
                } elseif ($heading !== null && $tag === 'h' . $heading['level']) {
                    $keep($heading);
                    $heading = null;
                } elseif ($tag === 'div' && $holder) {
                    $shell = true;
                    $holder = false;
                }

                continue;
            }

            if (isset($attr['itemtype']) && count($f['marked']) < 100) {
                foreach (preg_split('/\s+/', trim(substr($attr['itemtype'], 0, 500)), 5) ?: [] as $type) {
                    $f['marked'][] = (string) preg_replace('#^.*[/\#]#', '', mb_scrub($type));
                }
            }

            if ($tag === 'title' || $tag === 'script' || (in_array($tag, self::UNSEEN, true) && !$selfClosed)) {
                $inside = $this->inside($tag);

                if ($tag === 'title' && !$inBody && count($f['titles']) < self::MAX_TAGS && $inside !== null && self::decode($inside) !== '') {
                    $f['titles'][] = mb_substr(self::decode($inside), 0, 1000);
                } elseif ($tag === 'script' && $inside !== null && count($f['jsonld']) < self::MAX_TAGS && strtolower(trim(explode(';', $attr['type'] ?? '')[0])) === 'application/ld+json') {
                    $f['jsonld'][] = self::data($inside, $claims);
                }

                continue;
            }

            if ($holder && $tag !== 'div') {
                $holder = false;
            }

            if ($inHead && !in_array($tag, self::HEAD, true)) {
                $inHead = false;
                $inBody = true;
            }

            switch ($tag) {
                case 'html':
                    $f['lang'] ??= ($attr['lang'] ?? '') !== '' ? $attr['lang'] : null;
                    break;
                case 'head':
                    $inHead = !$inBody;
                    break;
                case 'body':
                    $inBody = true;
                    break;
                case 'main':
                    $hasMain = true;
                    $main++;
                    break;
                case 'base':
                    // The first one holds.
                    $base ??= isset($attr['href']) && strlen($attr['href']) <= self::MAX_ADDRESS ? self::resolve($attr['href'], $pageUrl) : null;
                    break;
                case 'meta':
                    foreach (array_unique([strtolower($attr['name'] ?? ''), strtolower($attr['property'] ?? '')]) as $name) {
                        self::meta($f, $name, $attr['content'] ?? null);
                    }
                    break;
                case 'link':
                    $rel = preg_split('/\s+/', strtolower(substr($attr['rel'] ?? '', 0, 200))) ?: [];
                    $to = $attr['href'] ?? '';
                    $to = trim($to) === '' || strlen($to) > self::MAX_ADDRESS ? substr($to, 0, 200) : self::resolve($to, $base ?? $pageUrl) ?? $to;

                    if (in_array('canonical', $rel, true)) {
                        if (count($f['canonical']) < self::MAX_TAGS) {
                            $f['canonical'][] = $to;
                        }
                    } elseif (($attr['hreflang'] ?? '') !== '' && in_array('alternate', $rel, true) && count($f['hreflang']) < 300) {
                        $f['hreflang'][] = ['lang' => $attr['hreflang'], 'href' => $to];
                    }
                    break;
                case 'h1':
                case 'h2':
                case 'h3':
                    // A heading in a heading: the page forgot to close the first.
                    $keep($heading);
                    $heading = ['level' => (int) $tag[1], 'text' => ''];
                    break;
                case 'table':
                    $f['tables']++;
                    break;
                case 'img':
                    $f['images']++;
                    $f['imagesNoAlt'] += isset($attr['alt']) ? 0 : 1;
                    $f['imagesNoSize'] += isset($attr['width'], $attr['height']) ? 0 : 1;

                    if ($heading !== null && ($attr['alt'] ?? '') !== '') {
                        $heading['text'] .= ' ' . mb_strcut($attr['alt'], 0, 1000) . ' ';
                    }
                    break;
                case 'a':
                    $href = $attr['href'] ?? '';

                    if (preg_match('/^tel:/i', $href) === 1) {
                        count($phones) < 200 && $phones[] = mb_strcut($href, 4, 60);
                    } elseif ($href !== '' && $href[0] !== '#' && strlen($href) <= self::MAX_ADDRESS && ($to = self::resolve($href, $base ?? $pageUrl)) !== null) {
                        if (self::site($to) === $site) {
                            $f['internalLinks']++;
                            $to = explode('#', $to, 2)[0];

                            if (count($links) < self::MAX_LINKS) {
                                $links[$to] = true;
                            }
                        } else {
                            $f['externalLinks']++;
                        }
                    }
                    break;
                case 'div':
                    $holder = in_array($attr['id'] ?? '', ['root', 'app', '__next', '__nuxt'], true);
                    break;
            }
        }

        $keep($heading);
        $all = self::squash($text);
        $own = $hasMain ? self::squash($mainText) : $all;
        $f['words'] = self::words($all);
        $f['mainWords'] = $hasMain ? self::words($own) : $f['words'];
        $f['links'] = array_map('strval', array_keys($links));
        $f['marked'] = array_values(array_unique($f['marked']));
        $f['appShell'] = $shell && $f['mainWords'] < self::THIN;
        $f['claims'] = self::seen($claims, $all, $phones);
        $f['text'] = $own;

        return $f;
    }

    /** @param array<string, mixed> $f */
    private static function meta(array &$f, string $name, ?string $content): void
    {
        if ($content === null) {
            return;
        }

        if (in_array($name, ['robots', 'googlebot', 'bingbot'], true)) {
            // Each tag is asked by itself, and one noindex among them holds.
            if (self::saysNoindex($content) && count($f['noindex']) < 5) {
                $f['noindex'][] = 'meta ' . $name . ': ' . mb_substr($content, 0, 200);
            }

            if ($name === 'robots' && strlen((string) $f['robots']) < 500) {
                $f['robots'] = ($f['robots'] === null ? '' : $f['robots'] . ', ') . mb_substr($content, 0, 200);
            }
        } elseif ($name === 'webgentic-preview' && count($f['preview']) < 5) {
            // The website's own plugin says which draft it rendered into this page.
            $f['preview'][] = mb_substr($content, 0, 20);
        } elseif ($name === 'description' || $name === 'viewport') {
            $f[$name] ??= $content;
        } elseif (in_array($name, ['og:title', 'og:description', 'og:image', 'og:type'], true)) {
            $f['og'][substr($name, 3)] ??= $content;
        }
    }

    /**
     * The attributes of the tag being read, and whether it closed itself; the first of two with
     * one name holds. Null when the page ends inside the tag.
     *
     * @return array{array<string, string>, bool}|null
     */
    private function attributes(): ?array
    {
        $found = [];
        $length = strlen($this->html);

        while (true) {
            $this->at += strspn($this->html, self::SPACE . '/', $this->at);

            if ($this->at >= $length) {
                return null;
            }

            if ($this->html[$this->at] === '>') {
                $this->at++;

                return [$found, $this->html[$this->at - 2] === '/'];
            }

            $size = max(1, strcspn($this->html, self::SPACE . '/>=', $this->at));
            $name = $size > 60 ? '' : substr($this->low, $this->at, $size);
            $this->at += $size;
            $this->at += strspn($this->html, self::SPACE, $this->at);
            $value = '';

            if (($this->html[$this->at] ?? '') === '=') {
                $this->at++;
                $this->at += strspn($this->html, self::SPACE, $this->at);
                $quote = $this->html[$this->at] ?? '';

                if ($quote === '"' || $quote === "'") {
                    $end = strpos($this->html, $quote, $this->at + 1);

                    if ($end === false) {
                        return null;
                    }

                    $value = substr($this->html, $this->at + 1, $end - $this->at - 1);
                    $this->at = $end + 1;
                } else {
                    $size = strcspn($this->html, self::SPACE . '>', $this->at);
                    $value = substr($this->html, $this->at, $size);
                    $this->at += $size;
                }
            }

            if ($name !== '' && !isset($found[$name])) {
                $found[$name] = self::decode($value);
            }
        }
    }

    /** What stands between an opening tag just read and its closing one; null when it has none. */
    private function inside(string $tag): ?string
    {
        $end = isset($this->unclosed[$tag]) ? false : $this->at - 1;

        // </scripture> closes no script.
        do {
            $end = $end === false ? false : strpos($this->low, '</' . $tag, $end + 1);
        } while ($end !== false && strcspn($this->low, self::SPACE . '/>', $end + 2 + strlen($tag), 1) !== 0);

        if ($end === false) {
            $this->unclosed[$tag] = true;

            if (in_array($tag, self::RAW, true)) {
                $this->at = strlen($this->html);
            }

            return null;
        }

        $inside = substr($this->html, $this->at, $end - $this->at);
        $this->at = $end;

        return $inside;
    }

    /**
     * One block of structured data.
     *
     * @param list<array{key: string, value: string}> $claims added to
     * @return array{ok: bool, types?: list<string>, error?: string}
     */
    private static function data(string $json, array &$claims): array
    {
        try {
            $data = json_decode(trim($json), true, 100, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $types = [];
        $top = static function (mixed $x) use (&$top, &$types): void {
            if (!is_array($x)) {
                return;
            }

            if (array_is_list($x)) {
                array_walk($x, static fn (mixed $one) => $top($one));

                return;
            }

            foreach ((array) ($x['@type'] ?? []) as $type) {
                if (is_string($type) && count($types) < 100) {
                    $types[] = $type;
                }
            }

            $top($x['@graph'] ?? null);
        };
        $top($data);

        if (is_array($data)) {
            array_walk_recursive($data, static function (mixed $value, string|int $key) use (&$claims): void {
                if (isset(self::CLAIMS[$key]) && is_scalar($value) && !is_bool($value) && trim((string) $value) !== '' && count($claims) < self::MAX_CLAIMS) {
                    $claims[] = ['key' => (string) $key, 'value' => mb_substr(self::squash((string) $value), 0, 200)];
                }
            });
        }

        return ['ok' => true, 'types' => $types];
    }

    /**
     * Which stated facts are in the words people see.
     *
     * @param list<array{key: string, value: string}> $claims
     * @param list<string> $phones numbers behind the page's call links
     * @return list<array{key: string, value: string, seen: bool}>
     */
    private static function seen(array $claims, string $text, array $phones): array
    {
        if ($claims === []) {
            return [];
        }

        $numbers = [];
        preg_match_all('/\d+(?:[.,]\d+)*/', $text, $plain);
        preg_match_all('/(?<!\d)\d{1,3}(?:[ \x{A0}\x{202F}]\d{3})+(?!\d)/u', $text, $spaced);

        foreach (array_merge($plain[0], (array) preg_replace('/[^\d]/', '', $spaced[0])) as $number) {
            foreach (self::numbers($number) as $reading) {
                $numbers[$reading] = true;
            }
        }

        $digits = (string) preg_replace('/[\s().+\x{2010}-\x{2015}\/-]/u', '', $text . ' x ' . implode(' x ', $phones));
        $letters = self::letters($text);
        $out = [];

        foreach ($claims as $claim) {
            $value = $claim['value'];
            $seen = match (self::CLAIMS[$claim['key']]) {
                'number' => array_filter(self::numbers((string) preg_replace('/[^\d.,]/', '', $value)), static fn (string $n): bool => isset($numbers[$n])) !== [],
                'phone' => array_filter(self::phones($value), static fn (string $n): bool => str_contains($digits, $n)) !== [],
                default => ($own = self::letters($value)) !== '' && str_contains($letters, $own),
            };
            $out[$claim['key'] . "\0" . $value] = $claim + ['seen' => $seen];
        }

        return array_values($out);
    }

    /**
     * A written number as the amounts it can mean: "1,299.00" is 1299, and "1.299" is that in
     * half of Europe and a little over one elsewhere.
     *
     * @return list<string>
     */
    private static function numbers(string $written): array
    {
        $means = [];

        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $written) === 1) {
            $means[] = str_replace(',', '', $written);
        }

        if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/', $written) === 1) {
            $means[] = str_replace(['.', ','], ['', '.'], $written);
        }

        if (preg_match('/^\d+(?:[.,]\d+)?$/', $written) === 1) {
            $means[] = str_replace(',', '.', $written);
        }

        return array_values(array_unique(array_map(static function (string $n): string {
            $n = str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
            $n = ltrim($n, '0');

            return $n === '' || $n[0] === '.' ? '0' . $n : $n;
        }, $means)));
    }

    /**
     * The digits by which a phone number can be told: without the 0 people leave out from abroad,
     * and, when it is written with its country, without that (one to three digits).
     *
     * @return list<string>
     */
    private static function phones(string $written): array
    {
        $digits = (string) preg_replace('/\D/', '', $written);
        $own = ltrim($digits, '0');
        $abroad = str_starts_with(trim($written), '+') || str_starts_with($digits, '00');

        return array_values(array_filter([$own, ...($abroad ? [substr($own, 1), substr($own, 2), substr($own, 3)] : [])], static fn (string $n): bool => strlen($n) >= 6));
    }

    private static function letters(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    private static function decode(string $text): string
    {
        return self::squash(str_contains($text, '&') ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text);
    }

    private static function squash(string $text): string
    {
        // Control characters and the ones that turn the writing round go with the spaces: what is
        // read here is shown in a terminal and in a report.
        return trim((string) preg_replace('/[\s\x{00}-\x{1F}\x{7F}-\x{A0}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text));
    }

    /** The page in UTF-8, from the encoding its header or its first lines name. */
    public static function utf8(string $html, string $contentType): string
    {
        if (preg_match('/charset\s*=\s*["\']?([\w-]{1,40})/i', $contentType . ' ' . substr($html, 0, 2048), $m) === 1 && !in_array(strtolower($m[1]), ['utf-8', 'utf8'], true)) {
            try {
                return (string) mb_convert_encoding($html, 'UTF-8', $m[1]);
            } catch (\ValueError) {
                // An encoding this PHP does not know: read as UTF-8 below.
            }
        }

        return mb_scrub($html, 'UTF-8');
    }
}
