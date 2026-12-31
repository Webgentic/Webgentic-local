<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * A page as it will be once a draft is published, for the check before Publish.
 *
 * Only the signed-in person's browser can open a draft, so it hands over the page it was given.
 * Which page is then judged:
 *
 *   site    the website rendered the draft itself, and says so in the page: that page
 *   words   it did not: the live page as a visitor gets it, with the draft's new words put in
 *   seen    visitors are turned away from the page (it is not published yet): the page the person sees
 *   live    there is no draft and visitors can open it, or the page is down: what a visitor gets
 *
 * What the page answers and the headers the server sends always come from the live page. The page
 * handed over is a stranger's text like any other: it is read, never run and never kept. What of
 * the draft could not be judged is named, and the verdict then says so.
 */
final class Draft
{
    /** What an unpublished page answers a visitor. Anything else that fails is a page that is down. */
    private const NOT_YET = [401, 403, 404, 410];

    /** The page with the draft's words in it may grow to this, and no further. */
    private const MOST = 2 * PageFacts::MAX_BYTES;

    public string $how = 'live';

    /** What a visitor gets instead of the page, in words; '' when they get it. */
    public string $visitors = '';

    /** Whether the website rendered the draft into the page that was handed over. */
    private bool $rendered = false;

    /** @var list<string> words of the draft that were not found on this page, so were not judged */
    private array $missed = [];

    /**
     * @param int $changeId 0 when no draft is on the page
     * @param string $page the page as the person's browser got it, '' when it sent none
     * @param list<array{before: string, after: string, as?: string, late?: bool}> $words what the draft changes. as: text (the
     *        default), markup, title (the page's title in a search result) or description. late: a website that renders
     *        drafts does not show this one either
     * @param list<string> $hidden files that show nothing before Publish, wherever the draft is seen
     * @param list<string> $partly what a website that does not render drafts shows only in part
     * @param list<string> $elsewhere other pages the draft changes
     */
    public function __construct(
        public readonly int $changeId,
        private readonly string $page,
        private readonly array $words = [],
        private readonly array $hidden = [],
        private readonly array $partly = [],
        private readonly array $elsewhere = []
    ) {
    }

    /**
     * @param array<string, mixed> $live what a visitor gets at the address (SiteReader::get)
     * @return array<string, mixed> the same, with the page to judge in it
     */
    public function over(array $live): array
    {
        $open = $live['status'] === 200 && !$live['left'] && Checks::same($live['final'], $live['url']);
        // Led somewhere else (to a sign-in page, say) while the person is given the page itself.
        $led = !$open && ($live['left'] || $live['status'] === 200);
        $this->rendered = $this->changeId > 0 && PageFacts::read($this->page, $live['url'], 'text/html; charset=utf-8')['preview'] === [(string) $this->changeId];

        if ($open) {
            $this->how = $this->changeId === 0 ? 'live' : ($this->rendered ? 'site' : 'words');
            $page = $this->rendered ? $this->page : PageFacts::utf8($live['body'], $live['type']);

            return $this->how === 'live' ? $live : ['body' => $this->put($page), 'type' => 'text/html; charset=utf-8'] + $live;
        }

        if (trim($this->page) === '' || (!$led && !in_array($live['status'], self::NOT_YET, true))) {
            return $live;
        }

        $this->how = 'seen';
        $this->visitors = $led ? 'visitors are led to ' . ($live['left'] ? $live['final'] : Audit::path($live['final'])) . ' instead' : 'visitors cannot open it, it answers ' . $live['status'];

        return [
            'status' => 200, 'final' => $live['url'], 'chain' => [['url' => $live['url'], 'status' => 200]], 'left' => false, 'error' => '',
            'robots' => [], 'type' => 'text/html; charset=utf-8', 'body' => $this->changeId > 0 ? $this->put($this->page) : $this->page, 'ms' => 0,
        ] + $live;
    }

    /**
     * The page's title and description in a search result, where the draft changes those. They are
     * put into what was read, and not into the page: a CMS writes them in its own way.
     *
     * @param array<string, mixed> $facts of the page over() gave
     * @return array<string, mixed>
     */
    public function facts(array $facts): array
    {
        foreach ($this->how === 'live' ? [] : $this->words as $pair) {
            $as = $pair['as'] ?? 'text';

            if ($as !== 'title' && $as !== 'description') {
                continue;
            }

            $now = self::plain($as === 'title' ? (string) ($facts['titles'][0] ?? '') : (string) $facts['description']);
            $before = self::plain($pair['before']);
            $after = self::plain($pair['after']);

            if (self::has($now, $before, $after)) {
                continue;
            }

            if ($before !== '' && !str_contains($now, $before)) {
                $this->miss($before, $after);

                continue;
            }

            // A title often has the site's name after it, and that part stays.
            $now = $before === '' ? $after : trim(str_replace($before, $after, $now));

            if ($as === 'title') {
                $facts['titles'] = $now === '' ? [] : [$now] + $facts['titles'];
            } else {
                $facts['description'] = $now;
            }
        }

        return $facts;
    }

    /** @return list<string> what of the draft was not judged, in words. Empty: all of it was. */
    public function unjudged(): array
    {
        if ($this->how === 'live' || $this->changeId === 0) {
            return [];
        }

        $out = [];
        $files = array_values(array_unique($this->rendered ? $this->hidden : array_merge($this->hidden, $this->partly)));
        $missed = array_map(static fn (string $w): string => '"' . Checks::cut($w, 60) . '"', array_values(array_unique($this->missed)));
        $files !== [] && $out[] = 'What ' . Checks::some($files, 5) . ' ' . (count($files) === 1 ? 'changes' : 'change') . ' on the page: that only shows after Publish.';
        $missed !== [] && $out[] = 'Words this draft changes that were not found on this page: ' . Checks::some($missed, 5) . '. They may belong to another page.';
        $this->elsewhere !== [] && $out[] = 'What this draft changes on other pages: ' . Checks::some(array_values(array_unique($this->elsewhere)), 10) . '. Audit those too before you publish it.';

        return $out;
    }

    /** What only a published page can tell. @return list<string> */
    public function unknowns(): array
    {
        return $this->how !== 'seen' ? [] : ['What search engines get at this address: ' . $this->visitors
            . '. It was read as you see it, signed in. The address, the canonical link, the headers, the speed and the sitemap can only be read once it is published: audit it again then.'];
    }

    // ------------------------------------------------------- the words, put into a page --

    /**
     * The draft's words put into a page: into its text only, never into a tag, a script or a
     * style. One pass over the page, however it is written; all the words at once, so that none is
     * put into another.
     */
    private function put(string $html): string
    {
        $html = substr($html, 0, PageFacts::MAX_BYTES);
        $text = [];
        $markup = [];

        foreach ($this->words as $pair) {
            $as = $pair['as'] ?? 'text';

            // The website rendered these. Looking for the old words again could only change others that read alike.
            if (($this->rendered && !($pair['late'] ?? false)) || !in_array($as, ['text', 'markup'], true)) {
                continue;
            }

            if ($as === 'markup') {
                $markup[trim($pair['before'])] = trim($pair['after']);
            } else {
                $text[] = [self::plain($pair['before']), self::plain($pair['after']), false];
            }
        }

        $html = $this->putMarkup($html, $markup);

        if ($text === []) {
            return $html;
        }

        // A piece of text shorter than all the old words holds none of them.
        $old = array_filter(array_map(static fn (array $one): int => strlen($one[0]), $text));
        $least = $old === [] ? PHP_INT_MAX : min($old);
        $low = strtolower($html);
        $size = strlen($html);
        $room = self::MOST - $size;
        $out = '';

        for ($at = 0; $at < $size;) {
            $tag = strpos($html, '<', $at);
            $tag = $tag === false ? $size : $tag;

            if ($tag > $at) {
                $words = substr($html, $at, $tag - $at);
                $out .= $tag - $at < $least ? $words : self::swap($words, $text, $room);
            }

            if ($tag === $size) {
                break;
            }

            $next = self::pastTag($low, $tag);
            $out .= substr($html, $tag, $next - $tag);
            $at = $next;
        }

        $whole = null;

        foreach ($text as [$before, $after, $found]) {
            if (!$found) {
                $whole ??= self::plain(strip_tags($html));
                self::has($whole, $before, $after) || $this->miss($before, $after);
            }
        }

        return $out;
    }

    /** @param array<string, string> $markup before => after */
    private function putMarkup(string $html, array $markup): string
    {
        $words = static fn (string $one): string => trim(html_entity_decode(strip_tags($one), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $room = self::MOST - strlen($html);
        $pairs = [];

        foreach ($markup as $before => $after) {
            $before = (string) $before;

            if (self::has($html, $before, $after)) {
                continue;
            }

            $times = $before === '' ? 0 : substr_count($html, $before);
            $more = $times * max(0, strlen($after) - strlen($before));

            if ($times === 0 || $more > $room) {
                $this->miss($words($before) ?: $before, $words($after) ?: $after);

                continue;
            }

            $room -= $more;
            $pairs[$before] = $after;
        }

        // All at once: two sections that change places are both there afterwards. Not with strtr(), which
        // reads a whole section at every place that could begin one. Where two begin, the longer counts.
        uksort($pairs, static fn (string|int $a, string|int $b): int => strlen((string) $a) <=> strlen((string) $b));
        $places = [];

        foreach ($pairs as $before => $after) {
            $before = (string) $before;

            for ($at = strpos($html, $before); $at !== false; $at = strpos($html, $before, $at + strlen($before))) {
                $places[$at] = $before;
            }
        }

        ksort($places);
        $out = '';
        $done = 0;

        foreach ($places as $at => $before) {
            if ($at >= $done) {
                $out .= substr($html, $done, $at - $done) . $pairs[$before];
                $done = $at + strlen($before);
            }
        }

        return $out . substr($html, $done);
    }

    /**
     * Whether these pairs of words are all that differs between two pieces of markup.
     *
     * @param list<array{before: string, after: string}> $words
     */
    public static function covers(array $words, string $before, string $after): bool
    {
        $tags = static fn (string $html): array|false => preg_match_all('/<[^>]*+>/', $html, $m) === false ? false : $m[0];
        $pairs = [];

        foreach ($words as $pair) {
            $pairs[self::plain($pair['before'])] = self::plain($pair['after']);
        }

        return $words !== [] && $tags($before) !== false && $tags($before) === $tags($after) && strtr(self::plain(strip_tags($before)), $pairs) === self::plain(strip_tags($after));
    }

    /** Where the tag, comment, script or style that begins at $tag ends. */
    private static function pastTag(string $low, int $tag): int
    {
        $size = strlen($low);

        if (substr_compare($low, '<!--', $tag, 4) === 0) {
            $end = strpos($low, '-->', $tag);

            return $end === false ? $size : $end + 3;
        }

        $from = $tag;

        if (preg_match('/\G<(script|style|title|textarea|template)\b/', $low, $m, 0, $tag) === 1) {
            // Its own end tag, whole: "</scripture>" is not the end of a script.
            do {
                $from = strpos($low, '</' . $m[1], $from + 1);

                if ($from === false) {
                    return $size;
                }
            } while (!in_array($low[$from + 2 + strlen($m[1])] ?? '>', ['>', '/', ' ', "\t", "\n", "\r", "\f"], true));
        }

        $end = strpos($low, '>', $from);

        return $end === false ? $size : $end + 1;
    }

    /** @param list<array{string, string, bool}> $text before, after, and whether it was found */
    private static function swap(string $words, array &$text, int &$room): string
    {
        if (trim($words) === '') {
            return $words;
        }

        $plain = self::plain($words);
        $pairs = [];

        foreach ($text as $i => [$before, $after]) {
            if ($before === '' || !str_contains($plain, $before)) {
                continue;
            }

            if (self::has($plain, $before, $after)) {
                $text[$i][2] = true;
            } else {
                $pairs[$before] = $after;
                $room -= substr_count($plain, $before) * max(0, strlen($after) - strlen($before));

                // No page grows like this from a real draft.
                if ($room < 0) {
                    return $words;
                }

                $text[$i][2] = true;
            }
        }

        if ($pairs === []) {
            return $words;
        }

        // The spaces at its ends keep it apart from the words before and after it.
        return (ctype_space($words[0]) ? ' ' : '') . htmlspecialchars(strtr($plain, $pairs), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . (ctype_space($words[-1]) ? ' ' : '');
    }

    /** Words that were only taken away are named by what they were. */
    private function miss(string $before, string $after): void
    {
        $words = $after !== '' ? $after : $before;

        // Taken away, and not on the page: there is nothing left to judge where the website showed the draft.
        if ($words !== '' && ($after !== '' || !$this->rendered)) {
            $this->missed[] = $words;
        }
    }

    /** Whether the new words are in the text already. Where the new ones hold the old, both are there. */
    private static function has(string $text, string $before, string $after): bool
    {
        return $after !== '' && str_contains($text, $after) && ($before === '' || !str_contains($text, $before) || str_contains($after, $before));
    }

    /** Words as a person reads them: a CMS writes the same quotes, dashes and spaces in many ways. */
    private static function plain(string $text): string
    {
        $text = strtr(html_entity_decode(mb_scrub($text, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{A0}" => ' ',
        ]);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
