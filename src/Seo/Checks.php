<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * What is checked, on a page and on the site as a whole, and how each fault reads.
 *
 * Every check returns what it saw, pass or fail, so a report can always say on what it stands.
 * What could not be looked at comes back as "unknown", never as a pass.
 */
final class Checks
{
    public const PASS = 'pass';
    public const FAIL = 'fail';
    /** Worth telling, and neither right nor wrong. */
    public const NOTE = 'note';
    public const UNKNOWN = 'unknown';

    /**
     * check => [gate, scorecard area, the fault in plain words, why it matters, the smallest fix, how to see it is mended,
     *           whether the fix is the person's to decide, who can make it]
     *
     * @var array<string, array{string, string, string, string, string, string, bool, string}>
     */
    private const WORDS = [
        'answers' => ['crawl', 'crawl', 'The page does not open', 'Nobody can reach it, and neither can a search engine.', 'Bring the page back, or take it out of the sitemap and out of the links that lead to it.', 'The page answers 200.', true, 'host'],
        'left' => ['crawl', 'crawl', 'The address leads to another website', 'People and search engines who follow it leave this site.', 'Point the address at the right page of this site, if it was not meant.', 'The address answers 200 on this site.', true, 'host'],
        'chain' => ['crawl', 'crawl', 'The address is redirected more than once', 'Every extra step is slower, and search engines give up on long chains.', 'Point the first address straight at the last one.', 'One redirect at most leads to the page.', true, 'host'],
        'temporary' => ['crawl', 'crawl', 'A redirect says it is temporary', 'Search engines may keep the old address instead of the new one.', 'Make it a permanent redirect (301), if the move is for good.', 'The redirect answers 301 or 308.', true, 'host'],
        'https' => ['crawl', 'crawl', 'The page is not on https', 'Browsers call it not secure, and search engines prefer the secure address.', 'Serve the site on https and send http to it.', 'The address ends up on https.', true, 'host'],
        'http' => ['crawl', 'crawl', 'The site also answers on http', 'The same pages exist at two addresses, and one of them is called not secure.', 'Send every http address to its https one with a permanent redirect.', 'The http address answers 301 and leads to https.', true, 'host'],
        'indexable' => ['index', 'crawl', 'The page tells search engines not to list it', 'It cannot appear in search or in AI answers.', 'Take the noindex away, if the page is meant to be found. Ask first: it is often there on purpose.', 'The page says no noindex, in its HTML or its headers.', true, 'host'],
        'canonical' => ['index', 'crawl', 'The page does not say which address is its own', 'Copies of it at other addresses (with a filter or a tracking code) can be listed instead.', 'Add one canonical link that names the page\'s own full address.', 'The page has one canonical link, to itself.', true, 'draft'],
        'canonicals' => ['index', 'crawl', 'The page names several addresses as its own', 'Search engines may then ignore all of them.', 'Keep one canonical link, to the page\'s own address.', 'The page has one canonical link, to itself.', true, 'draft'],
        'canonical-away' => ['index', 'crawl', 'The page names another page as the real one', 'Search engines list the other address and leave this page out.', 'Let the canonical link name the page itself, if it is meant to be found on its own.', 'The canonical link names the page itself.', true, 'draft'],
        'content' => ['render', 'render', 'The page has little text in its own HTML', 'Most AI crawlers run no scripts, so what is not in the HTML does not exist for them. A short page is no fault by itself: compare it with what you see in the browser.', 'Have the server write the page\'s text, or say more on the page if there is more to say.', 'The page\'s HTML holds its main text.', false, 'draft'],
        'shell' => ['render', 'render', 'The page is empty until a script fills it', 'Most AI crawlers run no scripts and see an empty page, and Google reads it later than other pages.', 'Have the server write the page\'s text into the HTML.', 'The page\'s HTML holds its main text.', false, 'host'],
        'title' => ['relevance', 'content', 'The page has no title', 'The title is the line people press in the results.', 'Give it a title of its own that starts with what the page is about.', 'The page has one title of 15 to 65 characters.', false, 'draft'],
        'titles' => ['relevance', 'content', 'The page has several titles', 'Search engines pick one, perhaps the wrong one.', 'Keep one title.', 'The page has one title.', false, 'draft'],
        'title-length' => ['relevance', 'content', 'The title is very short or very long', 'A long one is cut off in the results, and a short one says too little.', 'Aim for about 50 to 60 characters, the main words first.', 'The title has 15 to 65 characters.', false, 'draft'],
        'title-twice' => ['relevance', 'content', 'Several pages have the same title', 'People and search engines cannot tell them apart, so the pages compete with each other.', 'Give each page a title of its own.', 'No two pages read share a title.', false, 'draft'],
        'description' => ['relevance', 'content', 'The page has no description', 'Search engines then pick any sentence of the page to show under its title.', 'Write one or two sentences that say what the page offers.', 'The page has a description.', false, 'draft'],
        'description-twice' => ['relevance', 'content', 'Several pages have the same description', 'It cannot be right for all of them, so search engines pass it over.', 'Write one for each page.', 'No two pages read share a description.', false, 'draft'],
        'h1' => ['relevance', 'content', 'The page has no main heading', 'The main heading tells people and search engines what the page is about.', 'Make the heading that says what the page is about its h1.', 'The page has one h1.', false, 'draft'],
        'h1-many' => ['relevance', 'content', 'The page has several main headings', 'It is less clear what the page is about.', 'Keep one h1 and make the others h2.', 'The page has one h1.', false, 'draft'],
        'placeholder' => ['relevance', 'content', 'Unfinished words are on the page', 'Visitors see a note that was meant for you.', 'Put the real words in, or take the sentence out.', 'The page holds no placeholder.', false, 'draft'],
        'language' => ['relevance', 'content', 'The page does not say which language it is in', 'Search engines and screen readers have to guess.', 'Set the language on the html tag.', 'The html tag has a lang.', false, 'draft'],
        'alt' => ['relevance', 'content', 'Pictures have no description', 'People who cannot see them, and image search, do not know what they show.', 'Describe each picture that means something. Leave the description empty on decoration.', 'Every picture has an alt attribute.', false, 'draft'],
        'hreflang' => ['index', 'crawl', 'The list of language versions leaves this page out', 'Search engines ignore a list that does not name the page it is on.', 'Let every language version list all of them, itself included.', 'The page names itself among its language versions.', true, 'draft'],
        'viewport' => ['experience', 'render', 'The page is not set up for phones', 'It shows as a tiny desktop page on a phone, and most people search on one.', 'Add the viewport tag to the page\'s head.', 'The page has a viewport tag.', false, 'draft'],
        'speed' => ['experience', 'render', 'The server is slow to answer', 'People leave before the page shows, and search engines read fewer pages.', 'Cache the page, or find what slows the server. The Speed job says what the page itself weighs.', 'The page answers in under 800 ms.', false, 'host'],
        'sizes' => ['experience', 'render', 'Pictures do not say how big they are', 'The page jumps while it loads.', 'Give each picture its width and height.', 'Every picture has a width and a height.', false, 'draft'],
        'schema-broken' => ['entity', 'entity', 'A block of structured data cannot be read', 'Search engines ignore a broken block as a whole.', 'Correct the JSON.', 'Every block of structured data can be read.', false, 'draft'],
        'schema' => ['entity', 'entity', 'The page has no structured data in its HTML', 'It tells search engines plainly who you are and what the page is.', 'Add the type that fits the page. Only state what the page itself shows.', 'The page\'s HTML holds structured data.', false, 'draft'],
        'schema-claims' => ['entity', 'entity', 'The structured data states a fact the page does not show', 'Search engines can take the page\'s stars or prices away for it, and it may simply be wrong.', 'Show the fact on the page, or take it out of the structured data. Do not guess the right value.', 'Every fact in the structured data is on the page.', false, 'draft'],
        'share' => ['entity', 'entity', 'The page has no picture or title for sharing', 'A link to it in a chat or on social media shows bare.', 'Add an Open Graph title and picture.', 'The page has og:title and og:image.', false, 'draft'],
        'links' => ['authority', 'links', 'The page links to hardly any other page', 'Links between your pages help people go on, and help search engines find the rest.', 'Link to the pages that belong with it, with words that say where the link goes.', 'The page links to three other pages or more.', false, 'draft'],
        'orphan' => ['authority', 'links', 'No page links to this one', 'Search engines take a page nobody links to as unimportant, and people never come across it.', 'Link to it from a page that belongs with it.', 'Another page links to it.', false, 'draft'],
        'robots' => ['crawl', 'crawl', 'The robots.txt file fails', 'Google stops reading the whole site while it does.', 'Find why the server fails on /robots.txt.', '/robots.txt answers 200 or 404.', false, 'host'],
        'robots-blocks' => ['crawl', 'crawl', 'robots.txt keeps search engines away from the page', 'A page they may not open cannot be found by what it says.', 'Take the line that blocks it out of robots.txt, if it was not meant.', 'robots.txt lets the search crawlers open the page.', true, 'host'],
        'sitemap' => ['crawl', 'crawl', 'The site has no sitemap that can be read', 'Search engines find new pages later.', 'Turn on the sitemap of your CMS and name it in robots.txt.', 'The sitemap answers 200 and lists pages.', false, 'host'],
        'sitemap-named' => ['crawl', 'crawl', 'robots.txt does not say where the sitemap is', 'Not every search engine looks for it elsewhere.', 'Add a line to robots.txt: Sitemap: and its full address.', 'robots.txt has a Sitemap line.', false, 'draft'],
        'sitemap-lists' => ['crawl', 'crawl', 'The sitemap leaves this page out', 'Search engines take the sitemap as your list of pages worth reading.', 'Let the sitemap list it. In a CMS this is a setting of the page or its type.', 'The sitemap lists the page.', false, 'host'],
        'missing' => ['index', 'crawl', 'An address that does not exist answers as if it did', 'Every mistyped address can then be listed as a page of its own.', 'Answer 404 for addresses that do not exist.', 'A made-up address answers 404.', false, 'host'],
        'ai-blocked' => ['crawl', 'ai', 'robots.txt keeps AI search away from the page', 'These assistants cannot show or cite the site in their answers.', 'Let the ones you want to be found in open the site.', 'robots.txt lets the assistants\' search crawlers open the page.', true, 'host'],
        'refused' => ['crawl', 'ai', 'The server turns some crawlers away', 'What cannot open the page cannot list or cite it.', 'Look for a firewall or security plugin that refuses them by name.', 'The page answers 200 to each crawler\'s name.', true, 'host'],
        'starved' => ['render', 'ai', 'Some crawlers are given a shorter page than people', 'Showing crawlers something else than people is against the search engines\' rules.', 'Find what changes the page for them, and give everyone the same one.', 'Every crawler\'s name gets the same text.', true, 'host'],
    ];

    /** @return array{gate: string, area: string, issue: string, why: string, fix: string, verify: string, needs_yes: bool, who: string} */
    public static function words(string $check): array
    {
        $w = self::WORDS[$check] ?? throw new \InvalidArgumentException('There is no check called ' . $check);

        return ['gate' => $w[0], 'area' => $w[1], 'issue' => $w[2], 'why' => $w[3], 'fix' => $w[4], 'verify' => $w[5], 'needs_yes' => $w[6], 'who' => $w[7]];
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::WORDS);
    }

    /**
     * One page, as SiteReader fetched it.
     *
     * @param array<string, mixed> $read SiteReader::get()
     * @param ?array<string, mixed> $facts PageFacts::read(), null when there was no page to read
     * @param bool $money one of the pages that matter most: a fault here weighs more
     * @param bool $test the site has an address only this machine knows, so https is not asked of it
     * @return list<array{check: string, status: string, evidence: string, tier: string, confidence: string}>
     */
    public static function page(array $read, ?array $facts, bool $money, bool $test = false): array
    {
        $out = [];
        $say = static function (string $check, string $status, string $evidence, string $tier = 'low', string $confidence = 'confirmed') use (&$out): void {
            self::words($check);
            $out[] = ['check' => $check, 'status' => $status, 'evidence' => $evidence, 'tier' => $tier, 'confidence' => $confidence];
        };
        // A page longer than is read may hold what was not found in the part that was.
        $missing = $facts !== null && $facts['cut'] ? self::UNKNOWN : self::FAIL;
        $steps = implode(', then ', array_map(static fn (array $c): string => $c['status'] . ' ' . $c['url'], $read['chain']));

        if ($read['left']) {
            $say('left', self::FAIL, 'Redirects: ' . $steps . '. It leads to ' . $read['final'] . '.', $money ? 'blocker' : 'high');

            return $out;
        }

        if ($read['status'] !== 200 || $facts === null) {
            $say('answers', self::FAIL, match (true) {
                $read['status'] === 0 => 'No page: ' . $read['error'] . '.',
                $read['status'] !== 200 => 'It answers ' . $read['status'] . (count($read['chain']) > 1 ? ' (' . $steps . ')' : '') . '.',
                default => 'It answers 200 with something that is not a page (' . ($read['type'] ?: 'no type given') . ').',
            }, $money ? 'blocker' : 'high');

            return $out;
        }

        $hops = count($read['chain']) - 1;
        $say('answers', self::PASS, 'It answers 200' . ($hops > 0 ? ' after ' . self::count($hops, 'redirect') : '') . '.');
        $say('chain', $hops > 1 ? self::FAIL : self::PASS, $hops > 1 ? $steps . '.' : self::count($hops, 'redirect') . '.', 'medium');
        $temporary = array_filter(array_slice($read['chain'], 0, -1), static fn (array $c): bool => in_array($c['status'], [302, 303, 307], true));

        if ($temporary !== []) {
            $say('temporary', self::FAIL, $steps . '.', 'medium', 'likely');
        }

        if (!$test) {
            $https = str_starts_with($read['final'], 'https://');
            $say('https', $https ? self::PASS : self::FAIL, 'The page ends up at ' . $read['final'] . '.', 'high');
        }

        // May it be listed, and as which address?
        $noindex = PageFacts::noindex($facts, $read['robots']);
        $say('indexable', $noindex === [] ? self::PASS : self::FAIL, $noindex === []
            ? 'No noindex (meta robots: ' . ($facts['robots'] ?? 'none') . '; X-Robots-Tag: ' . (implode(' | ', $read['robots']) ?: 'none') . ').'
            : implode('; ', $noindex) . '.', $money ? 'blocker' : 'high');
        $canonical = $facts['canonical'];

        if (count($canonical) > 1) {
            $say('canonicals', self::FAIL, count($canonical) . ' canonical links: ' . self::some($canonical, 4) . '.', 'high');
        } elseif ($canonical === []) {
            // A page that asks not to be listed needs none.
            $noindex === [] && $say('canonical', $missing, 'No canonical link in the page\'s HTML.', 'medium');
        } else {
            $own = self::same($canonical[0], $read['final']);
            $say($own ? 'canonical' : 'canonical-away', $own ? self::PASS : self::FAIL, 'The canonical link names ' . (trim($canonical[0]) ?: 'nothing') . ($own ? '.' : ', the page is ' . $read['final'] . '.'), $money ? 'blocker' : 'high', $own ? 'confirmed' : 'likely');
        }

        if ($facts['hreflang'] !== []) {
            $named = array_filter($facts['hreflang'], static fn (array $l): bool => self::same($l['href'], $read['final'])) !== [];
            $say('hreflang', $named ? self::PASS : self::FAIL, 'Language versions listed: ' . self::some(array_column($facts['hreflang'], 'lang'), 12) . '.', 'medium');
        }

        // Is there a page without running its scripts?
        $seen = $facts['mainWords'] . ' words in the main part, ' . self::count(count($facts['h1']), 'h1', 'h1') . ', ' . count($facts['h2']) . ' h2';

        if ($facts['appShell']) {
            $say('shell', self::FAIL, $seen . ', and an empty holder that a script fills.', $money ? 'blocker' : 'high');
        } else {
            $say('content', $facts['mainWords'] < PageFacts::THIN ? $missing : self::PASS, $seen . '.', $money ? 'medium' : 'low', 'likely');
        }

        // What it says it is about.
        $title = $facts['titles'][0] ?? '';
        $long = mb_strlen($title);

        if ($title === '') {
            $say('title', self::FAIL, 'No title in the page\'s HTML.', 'high');
        } else {
            $say('title', self::PASS, '"' . self::cut($title) . '".');
            count($facts['titles']) > 1 && $say('titles', self::FAIL, count($facts['titles']) . ' title tags: "' . self::some(array_map(self::cut(...), $facts['titles']), 3, '", "') . '".', 'medium');
            $say('title-length', $long < 15 || $long > 65 ? self::FAIL : self::PASS, '"' . self::cut($title) . '" has ' . $long . ' characters.', 'low');
        }

        $described = mb_strlen(trim((string) $facts['description']));
        $say('description', $described === 0 ? self::FAIL : self::PASS, $described === 0 ? 'No meta description in the page\'s HTML.' : $described . ' characters.', 'medium');
        $h1 = count($facts['h1']);
        $say($h1 > 1 ? 'h1-many' : 'h1', match (true) {
            $h1 === 1 => self::PASS, $h1 === 0 => $missing, default => self::FAIL
        }, $h1 === 0 ? 'No h1 in the page\'s HTML.' : '"' . self::some(array_map(self::cut(...), $facts['h1']), 3, '", "') . '".', $h1 > 1 ? 'low' : 'medium');
        $left = self::placeholder($facts['text']);
        $say('placeholder', $left === '' ? self::PASS : self::FAIL, $left === '' ? 'No placeholder in the page\'s words.' : 'The page says "' . $left . '".', 'high');
        $say('language', $facts['lang'] === null ? self::FAIL : self::PASS, $facts['lang'] === null ? 'The html tag has no lang.' : 'lang="' . self::cut($facts['lang']) . '".', 'low');

        if ($facts['images'] > 0) {
            $say('alt', $facts['imagesNoAlt'] === 0 ? self::PASS : self::FAIL, $facts['imagesNoAlt'] . ' of ' . self::count($facts['images'], 'picture') . ' without an alt attribute.', 'low');
            $say('sizes', $facts['imagesNoSize'] === 0 ? self::PASS : self::FAIL, $facts['imagesNoSize'] . ' of ' . self::count($facts['images'], 'picture') . ' without a width and height.', 'low');
        }

        // Is it usable?
        $say('viewport', $facts['viewport'] === null ? self::FAIL : self::PASS, $facts['viewport'] === null ? 'No viewport tag in the page\'s HTML.' : self::cut($facts['viewport']) . '.', 'high');
        $say('speed', $read['ms'] < 800 ? self::PASS : self::FAIL, number_format($read['ms']) . ' ms for the whole HTML, asked once from the website\'s own server.', $read['ms'] < 1800 ? 'medium' : 'high', 'likely');

        // Is it clear who speaks, and is what it states true to the page?
        $broken = array_filter($facts['jsonld'], static fn (array $block): bool => !$block['ok']);
        $types = array_values(array_unique(array_merge(...array_map(static fn (array $block): array => $block['types'] ?? [], $facts['jsonld']), ...[$facts['marked']])));

        if ($facts['jsonld'] !== []) {
            $say('schema-broken', $broken === [] ? self::PASS : self::FAIL, $broken === [] ? self::count(count($facts['jsonld']), 'block') . ' read.' : count($broken) . ' of ' . self::count(count($facts['jsonld']), 'block') . ' cannot be read: ' . (string) (reset($broken)['error'] ?? '') . '.', 'medium');
        }

        if ($types !== [] || $broken === []) {
            $say('schema', $types === [] ? $missing : self::PASS, $types === [] ? 'No structured data in the page\'s HTML. A script may add some later.' : 'Types: ' . self::some($types, 12) . '.', 'medium', $types === [] ? 'likely' : 'confirmed');
        }

        if ($facts['claims'] !== []) {
            $hidden = array_values(array_filter($facts['claims'], static fn (array $c): bool => !$c['seen']));
            $say('schema-claims', $hidden === [] ? self::PASS : $missing, $hidden === []
                ? self::count(count($facts['claims']), 'fact') . ' looked for, each found among the page\'s words.'
                : 'Not found in the page\'s words: ' . self::some(array_map(static fn (array $c): string => $c['key'] . ' "' . self::cut($c['value']) . '"', $hidden), 5) . '.', 'medium', 'likely');
        }

        $shared = $facts['og']['title'] !== null && $facts['og']['image'] !== null;
        $say('share', $shared ? self::PASS : self::FAIL, 'og:title ' . ($facts['og']['title'] !== null ? 'yes' : 'no') . ', og:image ' . ($facts['og']['image'] !== null ? 'yes' : 'no') . '.', 'low');
        $say('links', $facts['internalLinks'] >= 3 ? self::PASS : $missing, self::count($facts['internalLinks'], 'link') . ' to this site in the page\'s HTML.', 'medium');

        return $out;
    }

    /** Is the address written on the page the page's own? A slash at the end makes no difference. */
    public static function same(string $href, string $final): bool
    {
        $whole = static fn (?string $url): string => $url === null ? '' : rtrim(explode('#', $url, 2)[0], '/');

        return trim($href) !== '' && $whole(PageFacts::resolve($href, $final)) === $whole(PageFacts::normal($final));
    }

    /** A note left for the person in charge, or filler, that is still in a text. */
    public static function placeholder(string $text): string
    {
        // With its colon: "CALL TO CONFIRM" is something a shop says.
        foreach (['TO CONFIRM:', '[TO CONFIRM', 'Lorem ipsum', 'lorem ipsum', 'LOREM IPSUM'] as $mark) {
            $at = strpos($text, $mark);

            if ($at !== false) {
                return trim(self::cut(mb_strcut($text, $at, 200), 60));
            }
        }

        return '';
    }

    public static function count(int $n, string $one, ?string $many = null): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many ?? $one . 's');
    }

    /** @param list<string> $list */
    public static function some(array $list, int $most, string $glue = ', '): string
    {
        $more = count($list) - $most;

        return implode($glue, array_slice($list, 0, $most)) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    public static function cut(string $text, int $most = 120): string
    {
        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most)) . ' (cut)' : $text;
    }
}
