<?php

declare(strict_types=1);

namespace Webgentic\Local\Plan;

use Webgentic\Local\Change\PreviewGate;
use Webgentic\Local\Change\PreviewSafety;
use Webgentic\Local\Cms\PageMarkup;

/**
 * What one press must not publish unread: a new outside address, a new amount of money, a new
 * long number such as a phone or bank account, or a change to program code. A plan shows a line of each thing, so such a thing is asked for alone.
 *
 * Code is not looked for by its looks: a list of tricks never ends. The page is read tag by tag as
 * a browser reads it, and what is not plain page content has to stay as it was, where it was.
 *
 * @phpstan-type Held array{says: string, before: int, after: int, words: string, between: list<list<string>>}
 */
final class Unasked
{
    private const ASK = 'Ask for it alone, so you can read it first';

    /** Stands for PHP where the page is read, with its number: the same PHP elsewhere is another page. */
    private const MARK = "\u{E001}";

    /** Elements of plain page content, besides those the AI may write into a page of a CMS. */
    private const TAGS = ['html', 'head', 'body', 'title', 'label', 'wbr', 'center', 'font', 'big'];

    /** The same for what a tag says, besides aria-*. */
    private const ATTRIBUTES = ['for', 'fetchpriority', 'align', 'valign', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'color', 'face', 'size'];

    /** What a tag says to a person: on any tag it may change. */
    private const WORDS = ['alt', 'title', 'aria-label', 'placeholder'];

    /** The files read as a page or its style. Any other is code or settings, whatever it holds. */
    private const PAGES = ['html', 'htm', 'xhtml', 'php', 'phtml', 'inc', 'module', 'theme', 'css', 'scss', 'sass', 'less', 'svg'];

    /** A template's tag. None runs past the next opening of its kind, so unclosed ones cost one reading. */
    private const TAG = '\{%(?:[^%{]++|%(?!\})|\{(?!%))*+%\}|<%(?:[^%<]++|%(?!>)|<(?!%))*+%>';

    private const BRACES = '\{\{(?:[^{}]++|\{(?!\{)|\}(?!\}))*+\}\}|\{!!(?:[^!{]++|!(?!!\})|\{(?!!!))*+!!\}';

    private const SHORTCODE = '\[/?[a-z_][^<>&/\[\]\x00-\x20=]*(?:[\s/][^\[\]]*)?\]';

    /** Where one of the above, or a template's comment, begins: one wrapped round an old one adds one. */
    private const OPENING = '\[\[\$|\[\(\$|\{[{%#]|\{!!|<%|\[/?(?=[\w-]*[a-z_])[\w-]';

    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'data', 'del', 'em', 'font', 'i', 'ins', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u', 'wbr'];

    private const ADDRESSES = ['href', 'src', 'srcset', 'poster', 'cite', 'action', 'formaction', 'data', 'background', 'ping', 'xlink:href'];

    /**
     * Why the new words of a field may not be kept, or null when they may.
     *
     * @param list<string> $ownHosts addresses on these are the site's own, except in a field of plain words
     * @param list<string>|null $codes the shortcodes the site has registered; null when it did not say
     * @param list<string> $numbers the site's own telephone numbers, as telephones() gives them
     */
    public static function problem(string $field, string $old, string $new, array $ownHosts = [], ?array $codes = null, array $numbers = []): ?string
    {
        try {
            $old = $field === 'css' || $codes === null ? $old : self::withoutFiller($old, $new, $codes);

            if (!self::same(self::code($old, $field === 'css'), self::code($new, $field === 'css')) || self::run($old, $field === 'css') !== self::run($new, $field === 'css')) {
                return self::ASK . ': it changes program code.';
            }

            $words = in_array($field, ['alt', 'title', 'name', 'search_title', 'search_description'], true);

            // An address only spoken of leads nowhere, so a link to it is as new as any.
            if (
                array_diff(self::addresses($new, $words, $words ? [] : $ownHosts), self::addresses($old, $words, [])) !== []
                || array_diff(self::links($new, $ownHosts, $field === 'css'), self::links($old, [], $field === 'css')) !== []
            ) {
                return self::ASK . ': it holds a new address.';
            }

            if (
                !self::among(self::amounts($new), self::amounts($old))
                || !self::among(self::amounts(self::seen($new)), self::amounts(self::seen($old)))
            ) {
                return self::ASK . ': it holds a new amount of money.';
            }

            if (array_diff(self::longNumbers($new, $field === 'css'), self::longNumbers($old, $field === 'css'), $field === 'css' ? [] : $numbers) !== []) {
                return self::ASK . ': it holds a new long number, such as a phone or account number.';
            }
        } catch (\UnexpectedValueException) {
            return self::ASK . ': it could not be read to the end.';
        }

        return null;
    }

    /**
     * The same for a whole file, by its path: script files and the code inside any other file.
     *
     * @param list<string> $ownHosts
     * @param list<string>|null $codes
     * @param list<string> $pages the addresses of this site's pages, each a path: see pointed()
     * @param list<string> $numbers as for problem()
     */
    public static function fileProblem(string $path, string $old, string $new, array $ownHosts = [], ?array $codes = null, array $pages = [], array $numbers = []): ?string
    {
        $path = strtolower($path);
        $kinds = explode('.', basename($path));
        $kind = count($kinds) > 1 ? array_pop($kinds) : '';

        // One line in this one can take the whole site out of the search engines.
        if (basename($path) === 'robots.txt') {
            return self::ASK . ': it says what search engines may read.';
        }

        // "a.js.php" prints a script and "a.blade.php" is a template, whatever they end in.
        if (!in_array($kind, self::PAGES, true) || array_intersect(array_slice($kinds, 1), ['js', 'mjs', 'cjs', 'ts', 'json', 'blade']) !== []) {
            return self::ASK . ': it changes program code.';
        }

        if (in_array($kind, ['html', 'php'], true) && self::pointed($old, $new, $pages)) {
            return null;
        }

        return self::problem(in_array($kind, ['css', 'scss', 'sass', 'less'], true) ? 'css' : 'file', $old, $new, $ownHosts, $codes, $numbers);
    }

    /**
     * The telephone numbers a published page shows, digits only: what a "tel:" link leads to and
     * says, and a number that a word for telephoning stands just before. Only what a visitor reads
     * counts, so no PHP, script, style or comment, and no number of an account or an order.
     *
     * @param list<string> $links the addresses the page links to
     * @return list<string>
     */
    public static function telephones(string $page, array $links = []): array
    {
        $numbers = [];
        $add = static function (string $number) use (&$numbers): void {
            $number = (string) preg_replace('/\D+/', '', $number);

            if (strlen($number) >= 6 && strlen($number) <= 15) {
                $numbers[$number] = $number;
            }
        };

        // The subscriber's own number: an extension or a pause after it is not part of it.
        $dial = static fn (string $href): string => (string) strtok(rawurldecode(substr($href, 4)), ';,?#');

        foreach ($links as $link) {
            if (stripos($link, 'tel:') === 0) {
                $add($dial($link));
            }
        }

        $html = '';

        foreach (\PhpToken::tokenize($page) as $token) {
            $html .= $token->is(T_INLINE_HTML) ? $token->text : ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO]) ? ' | ' : '');
        }

        try {
            $seen = '';
            $dialled = null;

            foreach (PreviewGate::tokens($html) as $token) {
                if ($token['kind'] === 'text') {
                    if (array_intersect(explode(' ', $token['inside']), ['script', 'style', 'template']) === []) {
                        $seen .= $token['text'];
                        $dialled = $dialled === null ? null : $dialled . $token['text'];
                    }
                } elseif ($token['kind'] === 'tag') {
                    [$name, $attributes] = self::tag($token['text']);

                    if ($name === 'a') {
                        $label = $dialled === null ? '' : trim((string) preg_replace(['/\p{Pd}/u', '/[\s\p{Z}\p{Cf}]+/u'], ['-', ' '], self::read($dialled)));

                        // A label with anything else in it is left to the words round it, below.
                        if (preg_match('~^\+?[\d ()-]++$~D', $label) === 1) {
                            $add($label);
                        }

                        $href = trim($attributes['href'] ?? '');
                        $dialled = $token['text'][1] !== '/' && stripos($href, 'tel:') === 0 ? '' : null;

                        if ($dialled !== null) {
                            $add($dial($href));
                        }
                    }

                    $seen .= in_array($name, self::INLINE, true) ? '' : ' | ';
                }
            }

            $plain = self::sure(preg_replace(['/\p{Pd}/u', '/[\s\p{Z}\p{Cf}]+/u'], ['-', ' '], self::read($seen)));
            // Only joining words, or "Sam on" and the like, may stand between; and a number that goes on
            // after a dot, a stroke or a bracket is not cut short.
            self::sure(preg_match_all('~\b(?:telephone|phone|tel|mobile|call|ring)\b\.?'
                . '((?:[ :/-]|\b(?:us|me|on|at|now|today|free|number|or|text|and|fax)\b|\bno\b\.?)*+(?:(?:[\p{L}\']++ ){1,3}on[ :]++)?+)'
                . '(\+?\d(?:[ -]?\d)++)(?![./]\d|\) ?\d)~iu', $plain, $found, PREG_SET_ORDER));

            foreach ($found as [, $between, $number]) {
                if (preg_match('~acc|sort|code|ref|order|card|invoice|number of|vat|reg|iban|lot|book|quot~i', $between) !== 1) {
                    $add($number);
                }
            }
        } catch (\UnexpectedValueException) {
            // A page that cannot be read to the end gives no number.
            return array_map('strval', array_values($numbers));
        }

        return array_map('strval', array_values($numbers));
    }

    /**
     * Is the one difference that links which led nowhere ("#"), in a menu kept as blocks or on an
     * <a>, now lead to pages of this site? Compared byte for byte: all else is as it was.
     *
     * @param list<string> $pages
     */
    private static function pointed(string $old, string $new, array $pages): bool
    {
        // The addresses links hold, at the odd places, and everything between them.
        $split = '~(?<="url":"|\shref=")([^"<>\s]*+)(?=")~';
        $was = preg_split($split, $old, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        $now = preg_split($split, $new, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($was === false || $now === false || count($was) !== count($now)) {
            return false;
        }

        $changed = false;

        foreach ($was as $at => [$piece, $from]) {
            if ($now[$at] === $piece) {
                continue;
            }

            // A path on this site and nothing a text or a program could read as more than that.
            if (
                $at % 2 === 0 || $piece !== '#' || !in_array($now[$at], $pages, true)
                || preg_match('~^/(?!/)[A-Za-z0-9._%/-]*+(?:\?(?:page_id|p)=[0-9]++)?$~D', $now[$at]) !== 1
                || !self::linkAt($old, $from)
            ) {
                return false;
            }

            $changed = true;
        }

        return $changed;
    }

    /** Is the address that starts at this byte of a file a link of the page, and not a part of its code? */
    private static function linkAt(string $file, int $from): bool
    {
        $before = '';

        foreach (\PhpToken::tokenize($file) as $token) {
            $page = $token->is(T_INLINE_HTML);

            if ($token->pos + strlen($token->text) > $from) {
                if (!$page) {
                    return false;
                }

                $before .= substr($token->text, 0, $from - $token->pos);

                break;
            }

            $before .= $page ? $token->text : "\x01";
        }

        foreach (['script', 'style', 'textarea', 'template'] as $name) {
            if (substr_count(strtolower($before), '<' . $name) > substr_count(strtolower($before), '</' . $name)) {
                return false;
            }
        }

        $comment = strrpos($before, '<!--');
        $open = $comment === false ? '' : substr($before, $comment);

        // In a comment only a menu's own entry is a link.
        if ($open !== '' && !str_contains($open, '-->')) {
            return preg_match('~^<!--\s+wp:navigation-(?:link|submenu)\s+\{.*"url":"$~sD', $open) === 1;
        }

        // And on the page only a plain one: a script may hang on an <a> that says more.
        $end = strpos($file, '>', $from);

        if ($end === false || preg_match('~<a\s(?:[^<>]*\s)?href="$~iD', $before, $start) !== 1) {
            return false;
        }

        $tag = $start[0] . substr($file, $from, $end - $from + 1);

        return !str_contains($tag, "\x01") && strpos($tag, '<', 1) === false && self::isPlain('a', self::tag($tag)[1], true);
    }

    /**
     * Does the new text hold fewer links or buttons than the old, or has one gone for another?
     * One that lost the address it led to counts as a link gone.
     */
    public static function takesOff(string $old, string $new): bool
    {
        try {
            [$links, $presses, $leading] = self::presses($old);
            [$linksLeft, $pressesLeft, $leadingLeft] = self::presses($new);
        } catch (\UnexpectedValueException) {
            return true;
        }

        return $linksLeft < $links || $pressesLeft < $presses || $leadingLeft < $leading || self::oneGone($old, $new);
    }

    /**
     * Is there a link or button whose words no other holds now? It is still there when one has its
     * words (pointed elsewhere), leads where it led (worded anew, but not emptied) or differs by a letter or two
     * (spelling). Each one in the new text answers for one in the old.
     */
    private static function oneGone(string $old, string $new): bool
    {
        try {
            $gone = array_filter(self::named($old), static fn (array $one): bool => $one[0] !== '');
            $left = self::named($new);
        } catch (\UnexpectedValueException) {
            return true;
        }

        $leads = static fn (array $one): bool => !in_array($one[1], ['', '#'], true);
        // Those that led somewhere first: each takes one that still does, never a dead one.
        uasort($gone, static fn (array $a, array $b): int => $leads($b) <=> $leads($a));
        $same = [
            static fn (array $a, array $b): bool => $a[0] === $b[0],
            static fn (array $a, array $b): bool => $b[0] !== '' && !in_array($a[1], ['', '#'], true) && $a[1] === $b[1],
            // Only short words: the time this takes grows with one length times the other.
            static fn (array $a, array $b): bool => max(strlen($a[0]), strlen($b[0])) <= 500 && levenshtein($a[0], $b[0]) <= min(2, intdiv(strlen($a[0]), 4)),
        ];

        foreach ($same as $is) {
            foreach ($gone as $at => $one) {
                foreach ($left as $key => $other) {
                    if ((!$leads($one) || $leads($other)) && $is($one, $other)) {
                        unset($gone[$at], $left[$key]);
                        break;
                    }
                }
            }
        }

        return $gone !== [];
    }

    /** @return list<array{0: string, 1: string}> each link and button: its words, in small letters, and its address */
    private static function named(string $text): array
    {
        $all = [];
        $open = null;
        $one = static fn (string $words, string $address): array => [
            // What is not seen is not a word.
            mb_strtolower(trim((string) self::sure(preg_replace(['~\p{Cf}+~u', '~[\s\p{Z}]+~u'], ['', ' '], self::read($words))))), trim($address),
        ];

        foreach (PreviewGate::tokens(self::parts($text)[2]) as $token) {
            if ($token['kind'] === 'comment' && self::sure(preg_match('~^<!--\s*wp:(?:navigation-link|social-link|navigation-submenu)\s~', $token['text'])) === 1) {
                $all[] = $one(self::setting($token['text'], 'label') ?: self::setting($token['text'], 'service'), self::setting($token['text'], 'url'));
            } elseif ($token['kind'] === 'text' && $open !== null) {
                $open[0] .= $token['text'];
            } elseif ($token['kind'] === 'tag') {
                [$name, $attributes] = self::tag($token['text']);
                $closes = $token['text'][1] === '/';

                if ($open !== null && $name === 'img') {
                    $open[0] .= ' ' . ($attributes['alt'] ?? '');
                } elseif (!$closes && $name === 'a' && $attributes !== [] && array_diff(array_keys($attributes), ['name', 'id']) === []) {
                    // A named place in the page, not a link: its words are the page's own.
                    continue;
                } elseif (in_array($name, ['a', 'button'], true)) {
                    if ($open !== null) {
                        $all[] = $one(...$open);
                    }

                    $open = $closes ? null : ['', (string) ($attributes['href'] ?? '')];
                } elseif (!$closes && ($name === 'area' || ($name === 'input' && in_array(strtolower($attributes['type'] ?? ''), ['submit', 'button', 'image'], true)))) {
                    $all[] = $one((string) ($attributes['value'] ?? $attributes['alt'] ?? ''), (string) ($attributes['href'] ?? ''));
                }
            }
        }

        if ($open !== null) {
            $all[] = $one(...$open);
        }

        return $all;
    }

    /** One setting of a block, from its comment; '' when it has none. */
    private static function setting(string $comment, string $name): string
    {
        if (self::sure(preg_match('~"' . $name . '":("(?:[^"\\\\]++|\\\\.)*+")~', $comment, $found)) !== 1) {
            return '';
        }

        return (string) json_decode($found[1]);
    }

    /** @return array{0: int, 1: int, 2: int} the links with an address, all links and buttons, the links that lead somewhere */
    public static function presses(string $text): array
    {
        $links = $presses = $leading = 0;

        foreach (PreviewGate::tokens(self::parts($text)[2]) as $token) {
            // A menu kept as blocks has its links in comments.
            if ($token['kind'] === 'comment' && self::sure(preg_match('~^<!--\s*wp:(?:navigation-link|social-link|navigation-submenu)\s~', $token['text'])) === 1) {
                $links++;
                $presses++;
                $leading += in_array(trim(self::setting($token['text'], 'url')), ['', '#'], true) ? 0 : 1;
            }

            if ($token['kind'] !== 'tag' || $token['text'][1] === '/') {
                continue;
            }

            [$name, $attributes] = self::tag($token['text']);

            if (
                in_array($name, ['a', 'area', 'button'], true)
                || ($name === 'input' && in_array(strtolower($attributes['type'] ?? ''), ['submit', 'button', 'image'], true))
            ) {
                $presses++;
                $links += isset($attributes['href']) ? 1 : 0;
                // "#" and nothing lead nowhere: a link given one of them has lost its address.
                $leading += in_array(trim($attributes['href'] ?? ''), ['', '#'], true) ? 0 : 1;
            }
        }

        return [$links, $presses, $leading];
    }

    /**
     * The old text without the filler that the new one takes out: "[Write something about it
     * here]" or "[TBC: pay rate]". That is words of plain letters in brackets, on the page as
     * words, that no shortcode of the site reads: three or more, or two with a colon. A mark
     * between words has a space after it. Anything else in brackets stays code.
     *
     * @param list<string> $codes
     */
    private static function withoutFiller(string $old, string $new, array $codes): string
    {
        // Bytes, not characters: a page that is not UTF-8 is read as before.
        $word = '[A-Za-z]++(?:(?:\'|\xE2\x80\x99)[A-Za-z]++)*+';
        self::sure(preg_match_all('~(?<!\[)\[' . $word . '(?:[,:;.?!]?+ ' . $word . ')++[.?!]?+\](?!\])~', $old, $found, PREG_OFFSET_CAPTURE));
        $codes = array_map(strtolower(...), $codes);
        $gone = [];

        foreach ($found[0] as $at => [$filler, $from]) {
            $ahead = '.' . substr($old, 0, $from);

            // Not after a bracket still open: that may be a shortcode's, with markup between.
            if (
                (substr_count($filler, ' ') > 1 || str_contains($filler, ':'))
                && !str_contains($new, $filler) && !self::reads($codes, substr($filler, 1, -1))
                && (int) strrpos($ahead, '[') <= (int) strrpos($ahead, ']')
            ) {
                $gone[] = [$from, strlen($filler)];
            }
        }

        // A page that holds the marker itself cannot be marked: nothing on it counts as filler.
        if ($gone === [] || str_contains($old, "\u{E002}") || self::sure(preg_match('~\{\{|\{%|<%|\{!!~', $old)) === 1) {
            return $old;
        }

        // Each is marked and the page read: only one that stands as words may go.
        $marked = $old;

        foreach (array_reverse($gone, true) as $key => [$from, $size]) {
            $marked = substr_replace($marked, "\u{E002}" . $key . "\u{E002}", $from, $size);
        }

        $plain = [];

        foreach (PreviewGate::tokens(self::parts($marked)[1]) as $token) {
            if ($token['kind'] !== 'text' || array_diff(explode(' ', $token['inside']), ['']) !== []) {
                continue;
            }

            self::sure(preg_match_all('~\x{E002}(\d+)\x{E002}~u', $token['text'], $marks, PREG_OFFSET_CAPTURE));

            foreach ($marks[1] as $n => [$key]) {
                // Inside another bracket it is a part of that one.
                $before = substr($token['text'], 0, $marks[0][$n][1]);

                if ((int) strrpos('.' . $before, '[') <= (int) strrpos('.' . $before, ']')) {
                    $plain[] = (int) $key;
                }
            }
        }

        rsort($plain);

        foreach ($plain as $key) {
            // A space, not nothing: what stood on each side must not join into a tag.
            $old = substr_replace($old, ' ', ...$gone[$key]);
        }

        return $old;
    }

    /**
     * Would WordPress read these words in brackets as one of its shortcodes? It takes a name at
     * the start with anything after it but a letter, a digit, "_" or "-": "[gallery: x]" is one.
     *
     * @param list<string> $codes in small letters
     */
    private static function reads(array $codes, string $inside): bool
    {
        $inside = strtolower($inside);

        foreach ($codes as $code) {
            if (str_starts_with($inside, $code) && self::sure(preg_match('/^[a-z0-9_-]/', substr($inside, strlen($code)))) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the server or a template runs though it reads as words: [shortcodes], {{ }} and {% %}.
     *
     * @return list<string>
     */
    private static function run(string $text, bool $sheet): array
    {
        // In a stylesheet "[hidden]" picks elements.
        self::sure(preg_match_all('~' . ($sheet ? '' : self::SHORTCODE . '|') . self::BRACES . '|' . self::TAG . '~i', $text, $found));
        self::sure(preg_match_all('~' . ($sheet ? '\{[{%]|\{!!|<%' : self::OPENING) . '~i', $text, $openings));

        // WordPress reads a shortcode on to its first "]", over any "[" in it. Only up to the last
        // "]", so that each opening there finds one and the text is read once.
        $end = strrpos($text, ']');
        self::sure(preg_match_all('~\[/?(?=[\w-]*[a-z_])[\w-]++[^\]]*+\]~i', $sheet || $end === false ? '' : substr($text, 0, $end + 1), $whole));

        return [...$found[0], ...$openings[0], ...$whole[0]];
    }

    /**
     * What a pattern gave. One that gave up has not found "nothing", so no answer is made of it.
     *
     * @template T
     * @param T|null|false $given
     * @return T
     */
    private static function sure(mixed $given): mixed
    {
        if ($given === null || $given === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new \UnexpectedValueException('A text could not be read to the end.');
        }

        return $given;
    }

    /** Read as a browser reads it: entities with or without their semicolon, and backslashes as slashes. */
    private static function read(string $text): string
    {
        return str_replace('\\', '/', self::sure(PageMarkup::decoded($text)));
    }

    /**
     * The addresses an attribute holds, each whole, as a browser takes it: with no tab or line end
     * in it and nothing unseen round it.
     *
     * @return list<string>
     */
    private static function held(string $attribute, string $value): array
    {
        $value = self::read($value);
        $all = in_array($attribute, ['srcset', 'ping'], true) ? self::sure(preg_split('/[\s,]+/', $value)) : [$value];

        return array_map(static fn (string $one): string => trim(str_replace(["\t", "\r", "\n"], '', $one), "\x00..\x20"), $all);
    }

    /**
     * Those that lead to another website, or anywhere that is not a page.
     *
     * @param list<string> $all
     * @param list<string> $ownHosts
     * @return list<string>
     */
    private static function outside(array $all, array $ownHosts): array
    {
        return array_values(array_filter($all, static fn (string $a): bool => self::sure(preg_match('~^(?:https?:)?/{2,}([^/?#@:]+)(?::\d+)?(?:[/?#]|$)~iD', $a, $at)) !== 1
            || !in_array(strtolower($at[1]), $ownHosts, true)));
    }

    /**
     * @param list<string> $ownHosts
     * @return list<string>
     */
    private static function addresses(string $text, bool $bare, array $ownHosts): array
    {
        $end = '[^\s"\'<>()]*';
        self::sure(preg_match_all('~(?:https?|ftp):/*' . $end . '|(?<![:\w/])/{2,}(?=[^\s"\'<>()/])' . $end . '|\bwww\.' . $end
            . '|\b(?:mailto|tel|sms|javascript|vbscript):(?=\S)' . $end . '|\bdata:[\w-]+/' . $end . '|[\w.+-]+@[\w-]+(?:\.[\w-]+)+'
            . ($bare ? '|\b(?:[a-z0-9-]+\.)+(?:com|net|org|io|co|uk|eu|de|fr|info|biz|shop|store|online|site|xyz|app|dev|ai|me|ly|to|ru|cn)\b' . $end : '')
            . '~i', self::read($text), $found));

        return self::outside(array_map(static fn (string $a): string => rtrim($a, '.,;:!?'), $found[0]), $ownHosts);
    }

    /**
     * Where the tags and styles of a page lead or load from, each with what holds it. The whole
     * value is the address, whatever it is made to look like.
     *
     * @param list<string> $ownHosts
     * @return list<string>
     */
    private static function links(string $text, array $ownHosts, bool $sheet): array
    {
        $all = [];
        $styles = $sheet ? [$text] : [];

        foreach (PreviewGate::tokens(self::parts($text)[1]) as $token) {
            if (!$sheet && $token['kind'] === 'text' && in_array('style', explode(' ', $token['inside']), true)) {
                $styles[] = $token['text'];
            }

            [$name, $attributes] = $token['kind'] === 'tag' ? self::tag($token['text']) : ['', []];

            if (!$sheet && isset($attributes['style'])) {
                $styles[] = $attributes['style'];
            }

            $shared = $name === 'meta' && self::sure(preg_match('/:(?:url|image)$/iD', $attributes['name'] ?? $attributes['property'] ?? '')) === 1;

            foreach ($attributes as $attribute => $value) {
                foreach (in_array($attribute, self::ADDRESSES, true) || ($shared && $attribute === 'content') ? self::held($attribute, $value) : [] as $one) {
                    if (self::sure(preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $one)) === 1) {
                        $all[$attribute][] = $one;
                    }
                }
            }
        }

        foreach ($styles as $style) {
            // A key begins with two characters that say how the style was read.
            foreach (array_keys(PreviewSafety::cssAddresses(self::sure(PageMarkup::decoded($style)))) as $key) {
                $all['url'][] = substr((string) $key, 2);
            }
        }

        $links = [];

        foreach ($all as $attribute => $some) {
            array_push($links, ...array_map(static fn (string $one): string => $attribute . ' ' . $one, self::outside($some, $ownHosts)));
        }

        return $links;
    }

    /** @return list<string> */
    private static function amounts(string $text): array
    {
        $number = '\d+(?:[.,]\d+)*';
        self::sure(preg_match_all('~(?:[£$€¥₹]|\b(?:GBP|USD|EUR))\s*' . $number . '|' . $number
            . '\s*(?:[£€]|(?:GBP|USD|EUR|pounds?|pence|euros?|dollars?)\b)|(?<![\d.,])(?!(?:720|1080|1440|2160|4320)\s*p\b)\d+(?:\.\d+)?\s*p(?!\.m\b)\b~iu', self::read($text), $found));

        return array_map(static fn (string $a): string => strtolower(self::sure(preg_replace('/\s+/u', '', $a))), $found[0]);
    }

    /**
     * Runs of six digits or more, spaces and dashes left out, among what a person reads: where a
     * phone number, account or sort code would be. Dates and years are not such numbers, and in a
     * stylesheet only a quoted text is read, as colours and layers are long numbers too.
     *
     * @return list<string>
     */
    private static function longNumbers(string $text, bool $sheet): array
    {
        $quoted = '~"[^"\\n]*+"|\'[^\'\\n]*+\'~';
        $read = '';

        foreach ($sheet ? [['kind' => 'text', 'text' => $text, 'inside' => 'style']] : PreviewGate::tokens(self::parts($text)[2]) as $token) {
            if ($token['kind'] === 'text') {
                $inside = explode(' ', $token['inside']);

                if (in_array('style', $inside, true)) {
                    self::sure(preg_match_all($quoted, $token['text'], $found));
                    $read .= ' | ' . implode(' | ', $found[0]) . ' | ';
                } elseif (!in_array('script', $inside, true)) {
                    $read .= $token['text'];
                }
            } elseif ($token['kind'] === 'tag') {
                [$name, $attributes] = self::tag($token['text']);

                foreach ([...self::WORDS, ...($name === 'meta' ? ['content'] : [])] as $said) {
                    $read .= ' | ' . ($attributes[$said] ?? '') . ' | ';
                }

                $read .= in_array($name, self::INLINE, true) ? '' : ' | ';
            }
        }

        $year = '(?:19|20)\d\d';
        $month = '(?:0?[1-9]|1[0-2])';
        $day = '(?:0?[1-9]|[12]\d|3[01])';
        $plain = self::sure(preg_replace(['/\p{Pd}/u', '/[\s\p{Z}\p{Cf}]+/u'], ['-', ' '], self::read($read)));
        $plain = self::sure(preg_replace([
            "~(?<!\\d)(?:$year([- /])$month\\1$day|$day([- ])$month\\2$year|$month-$day-$year)(?!\\d)~",
            "~(?<!\\d)$year(?:(?: ?- ?| )$year)+(?!\\d)~",
            "~(?<!\\d)$year - | - $year(?!\\d)~",
        ], ' | ', $plain));
        self::sure(preg_match_all('/\d{6,}/', str_replace([' ', '-'], '', $plain), $found));

        return $found[0];
    }

    /** The words as they stand on the screen: a tag inside a line leaves no gap, any other does. */
    private static function seen(string $text): string
    {
        $seen = '';

        foreach (PreviewGate::tokens(self::parts($text)[2]) as $token) {
            $seen .= match ($token['kind']) {
                'text' => $token['text'],
                'tag' => in_array(self::tag($token['text'])[0], self::INLINE, true) ? '' : ' | ',
                default => '',
            };
        }

        return $seen;
    }

    /**
     * Are these all among those, as often and in the same order? Some may be gone.
     *
     * @param list<string> $some
     * @param list<string> $all
     */
    private static function among(array $some, array $all): bool
    {
        $at = 0;

        foreach ($some as $one) {
            while ($at < count($all) && $all[$at] !== $one) {
                $at++;
            }

            if ($at++ >= count($all)) {
                return false;
            }
        }

        return true;
    }

    /**
     * All that is not plain page content, in order: the PHP, and what stands on the page round it.
     *
     * @return list<Held>
     */
    private static function code(string $text, bool $sheet): array
    {
        [$php, $page, $printed] = self::parts($text);

        // PHP may print half of a script or a tag, so the page is read with what it prints too.
        return [self::one($php), ...self::working($page, $sheet), self::one(''), ...($page === $printed ? [] : self::working($printed, $sheet))];
    }

    /** @return array{0: string, 1: string, 2: string} the PHP; the page with marks for it; the page with its texts and marks for the rest */
    private static function parts(string $text): array
    {
        $php = $page = $printed = '';
        $run = $marks = 0;
        $inside = false;
        $quote = '"';

        foreach (\PhpToken::tokenize($text) as $token) {
            if ($token->is(T_INLINE_HTML)) {
                // "<?" alone is PHP on a server that allows short tags.
                $php .= self::sure(preg_match('/<\?(?!xml\s+version\s*=).*/s', $token->text, $short)) === 1 ? $short[0] : '';
                $page .= $token->text;
                $printed .= $token->text;
                $inside = false;

                continue;
            }

            $quote = $token->is(T_START_HEREDOC) ? (str_contains($token->text, "'") ? "'" : '') : ($token->is(T_END_HEREDOC) ? '"' : $quote);
            $php .= $token->text;
            $page .= $inside ? '' : self::MARK . ++$run . self::MARK;
            $inside = true;
            $printed .= match (true) {
                $token->is(T_CONSTANT_ENCAPSED_STRING) => self::printed(substr(ltrim($token->text, 'bB'), 1, -1), substr($token->text, -1)),
                // In a text between <<<'X' and X nothing is an escape.
                $token->is(T_ENCAPSED_AND_WHITESPACE) => $quote === "'" ? $token->text : self::printed($token->text, $quote),
                $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, '.']) => '',
                default => self::MARK . ++$marks . self::MARK,
            };
        }

        // A browser takes every line end for the same one. PHP does not.
        return [$php, ...str_replace(["\r\n", "\r"], "\n", [$page, $printed])];
    }

    /** A text in PHP as PHP prints it: any other backslash stays. $quote is what it stands in, '' for a heredoc. */
    private static function printed(string $text, string $quote): string
    {
        if ($quote === "'") {
            return strtr($text, ['\\\\' => '\\', "\\'" => "'"]);
        }

        $plain = ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', $quote => $quote];

        return self::sure(preg_replace_callback(
            '/\\\\(?:([0-7]{1,3})|x([0-9a-f]{1,2})|(?-i:u)\{([0-9a-f]{1,6})\}|([nrtvef\\\\$' . $quote . ']))/i',
            static fn (array $m): string => match (true) {
                ($m[4] ?? '') !== '' => $plain[$m[4]] ?? $m[0],
                ($m[3] ?? '') !== '' => (string) mb_chr((int) hexdec($m[3]), 'UTF-8'),
                ($m[2] ?? '') !== '' => chr((int) hexdec($m[2])),
                default => chr((int) octdec($m[1]) & 255),
            },
            $text
        ));
    }

    /** @return Held */
    private static function one(string $says): array
    {
        return ['says' => $says, 'before' => 0, 'after' => 0, 'words' => '', 'between' => []];
    }

    /**
     * Every piece of a page that is not plain words or a plain tag, exactly as it is written, with
     * the number of the place between two pieces of PHP that it stands in; and last what plain
     * content stands between one piece of PHP and the next.
     *
     * @return list<Held>
     */
    private static function working(string $page, bool $sheet): array
    {
        $held = $seen = $open = $within = [];
        $between = [[]];
        $last = '';
        $script = $tags = 0;
        $data = false;

        foreach (PreviewGate::tokens($page) as $token) {
            $text = $token['text'];

            // What an element is known by: all that follows it, up to the first words.
            foreach ($open as $key => $at) {
                $held[$at]['words'] .= trim($text);

                if (($token['kind'] === 'text' && trim($text) !== '') || strlen($held[$at]['words']) > 500) {
                    unset($open[$key]);
                }
            }

            if ($token['kind'] === 'text') {
                foreach (self::sure(preg_split('~' . self::MARK . '\d+' . self::MARK . '|' . self::TAG . '|' . self::BRACES . ($sheet ? '' : '|' . self::SHORTCODE) . '~i', $text)) as $part => $words) {
                    if ($part > 0) {
                        $between[] = [];
                    }

                    if (trim($words) !== '') {
                        $between[count($between) - 1][] = mb_strtolower(trim($words), 'UTF-8');
                    }
                }

                if (trim($text) === '') {
                    continue;
                }

                if (!self::isWords($text, explode(' ', $token['inside']), $last) || $script > 0) {
                    $held[] = self::one(count($between) . ($data && $script > 0 ? self::shape($text) : $text));
                }

                continue;
            }

            if ($token['kind'] !== 'tag') {
                for ($marks = intdiv(substr_count($text, self::MARK), 2); $marks > 0; $marks--) {
                    $between[] = [];
                    $held[] = self::one(count($between) . $text);
                }

                if ($token['kind'] !== 'comment' || !self::sure([PreviewGate::comment($text)])[0]) {
                    $held[] = self::one(count($between) . $text);
                }

                continue;
            }

            [$name, $attributes] = self::tag($text);
            $closing = $text[1] === '/';
            $last = ($closing ? '/' : '') . $name;
            $script = $name === 'script' || str_ends_with($name, ':script') ? max(0, $script + ($closing ? -1 : 1)) : $script;
            $content = in_array($name, [...PageMarkup::TAGS, ...self::TAGS], true);
            $data = $name === 'script' && !$closing ? strtolower($attributes['type'] ?? '') === 'application/ld+json' : $data;
            // By itself, so that "<p>" is not a thing that was moved.
            $between[count($between) - 1][] = isset($attributes['href']) || isset($attributes['src']) ? $text : '';

            $within[$name] ??= [];
            $tags++;

            if ($closing) {
                $opened = array_pop($within[$name]) ?? -1;

                // Where something that works ends matters as much as where it begins, and with a
                // handler how much it holds.
                if (!$content || $opened >= 0) {
                    $held[] = self::one(count($between) . $last . ($opened > 0 ? ' ' . $tags - $opened : ''));
                }

                continue;
            }

            $seen[$name] = ($seen[$name] ?? 0) + 1;
            // In a drawing, a list to choose from and the like a browser may read a tag as another one.
            $works = $token['inside'] !== '' || !self::isPlain($name, $attributes, $content);
            $handles = self::sure(preg_grep('/^(?:on[a-z]|@|x-on:|v-on:|hx-on)/', array_map(strval(...), array_keys($attributes)))) !== [];
            // All of a page stands in its body, so that one is not counted.
            $within[$name][] = !$works ? -1 : ($handles && !in_array($name, ['html', 'body'], true) ? $tags : 0);

            if (!$works) {
                continue;
            }

            foreach ($handles ? [] : self::WORDS as $word) {
                if (!str_contains($attributes[$word] ?? '', self::MARK) && !self::hasTag($attributes[$word] ?? '')) {
                    unset($attributes[$word]);
                }
            }

            if ($content) {
                $open[] = count($held);
            }

            // Of an element that is only ever listed here, the order says where it stands.
            $held[] = ['before' => $content ? $seen[$name] : 0, 'name' => $name] + self::one(count($between) . $name . ' ' . serialize($attributes));
        }

        $held = array_map(static fn (array $one): array => $one['before'] === 0 ? $one : ['after' => $seen[$one['name']] - $one['before']] + $one, $held);

        return [...$held, ['between' => $between] + self::one('')];
    }

    /**
     * Is it the same code, on the same elements? A handler on the next element says the same and
     * does something else. So an element has as many of its kind before and after it as it had; or,
     * where one was added or taken away on one side of it, the same after it. And what stood behind
     * a condition in PHP may not go elsewhere: see stays().
     *
     * @param list<Held> $was
     * @param list<Held> $now
     */
    private static function same(array $was, array $now): bool
    {
        if (array_column($was, 'says') !== array_column($now, 'says')) {
            return false;
        }

        foreach ($now as $at => $one) {
            $stands = (int) ($one['before'] === $was[$at]['before']) + (int) ($one['after'] === $was[$at]['after']);

            if ($stands === 0 || ($stands === 1 && $one['words'] !== $was[$at]['words']) || !self::stays($was[$at]['between'], $one['between'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Does the content between the pieces of PHP stay between the same ones? Content is added or
     * taken away, not both; nothing taken from one place stands in another; and a line of three
     * words or more is not said in a second place as well, as it may be for members only.
     *
     * @param list<list<string>> $was
     * @param list<list<string>> $now
     */
    private static function stays(array $was, array $now): bool
    {
        if (count($was) !== count($now)) {
            return false;
        }

        $moved = array_map(static fn (array $is, array $had): int => count($is) <=> count($had), $now, $was);

        if (in_array(1, $moved, true) && in_array(-1, $moved, true)) {
            return false;
        }

        // Too many to compare is not the same as nothing moved.
        if (count(array_filter($now, static fn (array $new, int $at): bool => $new !== $was[$at], ARRAY_FILTER_USE_BOTH)) * array_sum(array_map(count(...), $was)) > 200000) {
            return false;
        }

        foreach ($now as $to => $new) {
            $all = implode("\n", $new);
            $old = implode("\n", $was[$to]);

            // A number must not arrive from another place (a door code, say), however the words round it change.
            $numbers = $new === $was[$to] ? [] : array_diff(self::numbers($all), self::numbers($old));

            foreach ($new === $was[$to] ? [] : $was as $from => $pieces) {
                if ($from !== $to && array_intersect($numbers, self::numbers(implode("\n", $pieces))) !== []) {
                    return false;
                }

                foreach ($from === $to ? [] : array_unique($pieces) as $piece) {
                    $line = $piece !== '' && $piece[0] !== '<' && self::sure(preg_match('/\S\s+\S+\s+\S/', $piece)) === 1;
                    // A short word such as "In" turns up inside many others, so it has to match a whole piece.
                    $said = $line || self::sure(preg_match('/^[^<]*\d/', $piece)) === 1 ? str_contains($all, $piece) : $piece !== '' && in_array($piece, $new, true);

                    if ($said && !str_contains($old, $piece) && ($line || !in_array($piece, $now[$from], true))) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** JSON as it is built, without the words a person reads in it. What is not JSON stays as written. */
    private static function shape(string $json): string
    {
        $data = json_decode($json);

        return json_last_error() === JSON_ERROR_NONE && !str_contains($json, self::MARK)
            ? 'ld+json ' . self::sure(json_encode(self::masked($data, '')))
            : $json;
    }

    /**
     * A text that says something becomes "*". Its key, what it is, where it is, what leads anywhere,
     * a price and a number stay as they are.
     */
    private static function masked(mixed $value, string $key): mixed
    {
        if (preg_match('/^(?:@.*|url|sameAs|address|value)$|price|currency/i', $key) === 1) {
            return $value;
        }

        if (is_object($value) || is_array($value)) {
            $all = [];

            foreach ((array) $value as $name => $one) {
                $all[$name] = self::masked($one, is_string($name) ? $name : $key);
            }

            return is_object($value) ? (object) $all : $all;
        }

        $stays = !is_string($value) || str_contains($value, '<') || self::amounts($value) !== []
            || self::sure(preg_match('~^[\d\s.,+()-]*$|^\s*(?:/|[a-z][a-z0-9+.-]*:(?=\S))|://|www\.|@~i', $value)) === 1;

        return $stays ? $value : '*';
    }

    /** @return list<string> */
    private static function numbers(string $text): array
    {
        self::sure(preg_match_all('/\d{4,}/', $text, $found));

        return $found[0];
    }

    /** @return array{0: string, 1: array<array-key, string>} the name of a tag, and what it says, as written */
    private static function tag(string $source): array
    {
        $from = $source[1] === '/' ? 2 : 1;
        $size = strcspn($source, " \t\n\f/>", $from);

        return [strtolower(substr($source, $from, $size)), PreviewSafety::attributes($source, $from + $size)[0]];
    }

    /** Something that is a tag as soon as a browser reads the text round it otherwise. */
    private static function hasTag(string $text): bool
    {
        return self::sure(preg_match('~<[a-z/!?]~i', $text)) === 1;
    }

    /**
     * A tag that shows something and does nothing: on the list, and so is all it says.
     *
     * @param array<array-key, string> $attributes
     */
    private static function isPlain(string $name, array $attributes, bool $content): bool
    {
        $all = implode(' ', [...array_keys($attributes), ...$attributes]);

        if (str_contains($all, self::MARK) || self::hasTag($all)) {
            return false;
        }

        $names = array_map(strval(...), array_keys($attributes));

        // What a search engine or a shared link shows, and which address is the page's own.
        if ($name === 'meta') {
            // With both, one reader goes by the one and another by the other.
            return in_array($names, [['name', 'content'], ['content', 'name'], ['property', 'content'], ['content', 'property']], true)
                && self::sure(preg_match('/^(?:description|keywords|(?:og|twitter):(?:title|description|site_name|type|locale|card|url|image|image:(?:alt|width|height)))$/iD', $attributes['name'] ?? $attributes['property'] ?? '')) === 1;
        }

        if ($name === 'link') {
            return array_diff($names, ['rel', 'href', 'hreflang']) === [] && in_array(strtolower($attributes['rel'] ?? ''), ['canonical', 'alternate'], true);
        }

        foreach ($names as $one) {
            if (!in_array($one, [...PageMarkup::ATTRIBUTES, ...self::ATTRIBUTES], true) && self::sure(preg_match('/^aria-[a-z]+$/D', $one)) !== 1) {
                return false;
            }

            // A comma may be a part of an address. Where each stands apart there is one reading only.
            if ($one === 'srcset' && self::sure(preg_match('~^\s*[^\s,()@]+(?:\s+[\d.]+[wx])?(?:\s*,\s+[^\s,()@]+(?:\s+[\d.]+[wx])?)*\s*$~D', self::read($attributes[$one]))) !== 1) {
                return false;
            }

            foreach (in_array($one, self::ADDRESSES, true) ? self::held($one, $attributes[$one]) : [] as $address) {
                if (self::sure(preg_match('~^(?!(?:https?|mailto|tel|sms):)[a-z][a-z0-9+.-]*:~i', $address)) === 1) {
                    return false;
                }
            }
        }

        return $content;
    }

    /**
     * Words a person reads, or a style, and not something a browser runs.
     *
     * @param list<string> $inside what the text stands in, as PreviewGate tells it
     */
    private static function isWords(string $text, array $inside, string $last): bool
    {
        // After "<!--<script" a script does not end where it seems to.
        if (in_array('script', $inside, true) && self::sure(preg_match('/<!--.*<script/is', $text)) === 1) {
            throw new \UnexpectedValueException('A script could not be read to its end.');
        }

        // In a drawing a script is a tag like any other.
        if (array_intersect($inside, ['svg', 'math']) !== []) {
            return in_array($last, ['title', 'desc', 'text', 'tspan', '/tspan', 'a', 'style'], true) && !self::hasTag($text);
        }

        return array_diff($inside, ['', 'title', 'textarea', 'style', 'select', 'template']) === []
            && (array_intersect($inside, ['title', 'textarea']) === [] || !self::hasTag($text));
    }
}
