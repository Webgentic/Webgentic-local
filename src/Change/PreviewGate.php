<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use Webgentic\Local\Cms\PageMarkup;

/**
 * The strict half of the preview rule. PreviewSafety looks for what is known to be dangerous;
 * a list like that is never finished. This asks the other question of the part that CHANGED:
 * is it plain words, or plainly written content markup, in a place where a browser reads it as
 * that? Anything else waits for Publish.
 *
 * The code is the same before and after, so the printed pieces line up one to one. They are
 * read in order, because a tag, a comment or a script opened in one piece is still open in the
 * next one.
 *
 * @phpstan-type Token array{kind: string, text: string, inside: string}
 * @phpstan-type Was array{
 *     source: string,
 *     name: string,
 *     attributes: list<array{0: string, 1: string}>,
 *     inside: string,
 *     stands: bool,
 *     used: bool
 * }
 */
final class PreviewGate
{
    /** Elements a browser reads as text up to their own closing tag. */
    private const RAW = [
        'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript',
        'plaintext',
    ];

    /** Elements parsed as markup, in which new markup can still mean something else. */
    private const HOLDING = ['svg', 'math', 'template', 'select'];

    /** Elements that do something without being seen, so taking one out is more than an edit. */
    private const WORKING = ['script', 'style', 'link', 'meta', 'base', 'noscript', 'template'];

    private const VOID = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track',
        'wbr',
    ];

    /** What a new or changed attribute may be called, besides aria-*. */
    private const ATTRIBUTES = [
        'class', 'id', 'href', 'src', 'alt', 'title', 'width', 'height', 'loading', 'datetime',
        'lang', 'dir', 'role', 'style',
    ];

    /** A tag written plainly: its name, then attributes set apart by spaces. */
    private const PLAIN = '~^<(/?)([a-zA-Z][a-zA-Z0-9-]*)'
        . '((?:[ \t\r\n]+[^\s"\'<>/=`]+(?:=(?:"[^"<]*"|\'[^\'<]*\'|[^\s"\'<>=`]+))?)*+)'
        . '[ \t\r\n]*/?>$~D';

    /**
     * May the difference between these pieces be shown before approval?
     *
     * @param list<string> $old  Markup pieces of the live file.
     * @param list<string> $new  Markup pieces of the staged file.
     * @param list<array{raw: ?string, calls: list<array{0: int, 1: bool, 2: bool}>}> $meta For PHP, about
     *     each new piece: the string as written, and every printf() call around it with whether
     *     the piece is its format and whether all of that format is written out.
     * @param bool         $html An HTML template, in which WordPress runs shortcodes.
     */
    public static function allows(
        array $old,
        array $new,
        array $meta = [],
        bool $html = false
    ): bool {
        if (count($old) !== count($new)) {
            return false;
        }

        $live = self::liveAddresses($old);
        // Between two pieces stands PHP or Twig, which may print something of its own.
        $code = count($new) > 1;
        // How many "{" from earlier pieces still stand open, and whether one ended mid-character.
        $brace = 0;
        $cut = false;
        $was = ['pending' => '', 'open' => [], 'split' => false];
        $now = $was;

        foreach ($new as $index => $piece) {
            $before = $old[$index];
            $pendingWas = $was['pending'];
            $pendingNow = $now['pending'];
            $split = $now['split'];
            $oldTokens = self::read($before, $was);
            $newTokens = self::read($piece, $now);

            // What follows has to be read in the same place as before: a tag moved into an earlier
            // piece could otherwise put a script round words that did not change.
            if (
                array_filter($was['open']) !== array_filter($now['open'])
                || ($was['pending'] === '') !== ($now['pending'] === '')
            ) {
                return false;
            }

            $within = $brace;
            $halved = $cut;
            $brace = self::depth(self::plain($piece), $brace);
            $cut = preg_match('/&[#\w]*$/D', $piece) === 1;

            if ($before === $piece) {
                continue;
            }

            // A front-end library would run what stands between two pieces of "{{ }}".
            if ($within > 0 || $halved || ($code && $cut)) {
                return false;
            }

            // A backslash means something to PHP that is not on the page.
            $raw = $meta[$index]['raw'] ?? null;

            $rest = (string) preg_replace('/\\\\[nt"\'\\\\$]/', '', $raw ?? '');

            if (str_contains($rest, '\\')) {
                return false;
            }

            foreach ($meta[$index]['calls'] ?? [] as [$call, $format, $whole]) {
                if (!self::formatted($old, $new, $meta, $index, $call, $format, $whole)) {
                    return false;
                }
            }

            // PHP printing inside a quoted value: judged as that attribute. An address has to be
            // the whole value; other words cannot leave the quotes they are in.
            $open = '~^<([a-z][a-z0-9]*)'
                . '(?:\s+[^\s"\'<>/=`]+(?:=(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>=`]+))?)*?'
                . '\s+([a-z-]+)=(["\'])$~iD';

            if (
                $pendingNow !== '' && $pendingNow === $pendingWas
                && preg_match($open, $pendingNow, $at) === 1
                && !str_contains($piece, $at[3])
                && (!in_array(strtolower($at[2]), ['href', 'src'], true)
                    || (str_starts_with($new[$index + 1] ?? '', $at[3])
                        && str_starts_with($old[$index + 1] ?? '', $at[3])))
            ) {
                $tag = strtolower($at[1]);
                $name = strtolower($at[2]);

                // Inside an SVG and the like, only a class.
                $plain = array_filter($now['open']) === [] && in_array($tag, PageMarkup::TAGS, true);

                if (
                    ($name !== 'class' && !$plain) || $name === 'style'
                    || !self::attribute($tag, $name, $piece, $live, $code) || ($html && self::code($piece))
                ) {
                    return false;
                }

                continue;
            }

            if (!self::changed($oldTokens, $newTokens, $live, $split, $html)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Judge what is left of one piece after what is the same at its start and end.
     *
     * @param list<Token>         $old
     * @param list<Token>         $new
     * @param array<string, true> $live
     */
    private static function changed(
        array $old,
        array $new,
        array $live,
        bool $split,
        bool $html
    ): bool {
        $start = 0;
        $oldEnd = count($old);
        $newEnd = count($new);

        while ($start < $oldEnd && $start < $newEnd && $old[$start] === $new[$start]) {
            $start++;
        }

        while ($oldEnd > $start && $newEnd > $start && $old[$oldEnd - 1] === $new[$newEnd - 1]) {
            $oldEnd--;
            $newEnd--;
        }

        $old = array_slice($old, $start, $oldEnd - $start);
        $new = array_slice($new, $start, $newEnd - $start);
        $pool = [];

        // A script, a style and what they hold stay as they are; words round them may change.
        if (
            array_values(array_filter($old, self::works(...)))
            !== array_values(array_filter($new, self::works(...)))
        ) {
            return false;
        }

        $quiet = static fn (array $token): bool => !self::works($token);
        $old = array_values(array_filter($old, $quiet));
        $new = array_values(array_filter($new, $quiet));

        foreach ($old as $token) {
            // Half a tag or comment, and "<!doctype" and the like, have to stay as they are.
            if ($token['kind'] === 'part' || $token['kind'] === 'other') {
                return false;
            }

            if ($token['kind'] === 'tag') {
                $opens = preg_match(self::PLAIN, $token['text'], $tag) === 1 && $tag[1] === '';
                $said = $opens ? self::attributesOf($tag[3]) : [];
                preg_match('~^</?([a-zA-Z][^\s/>]*)~', $token['text'], $name);
                $pool[] = [
                    'source' => $token['text'],
                    'name' => strtolower($name[1] ?? ''),
                    'attributes' => $said,
                    'inside' => $token['inside'],
                    // A second value of one name was never in use, so it cannot be kept.
                    'stands' => $opens && count(array_unique(array_column($said, 0))) === count($said),
                    'used' => false,
                ];
            }
        }

        // First the tags that only moved, so that a changed copy cannot stand in for one.
        $moved = [];
        $places = [];

        foreach ($pool as $at => $was) {
            $places[$was['inside'] . "\0" . $was['source']][] = $at;
        }

        // Words and comments that stand there already too, each as often as it does.
        $words = array_count_values(array_column(array_filter(
            $old,
            static fn (array $token): bool => $token['kind'] !== 'tag' && $token['inside'] === ''
        ), 'text'));

        foreach ($new as $index => $token) {
            $key = $token['inside'] . "\0" . $token['text'];

            if ($token['kind'] === 'tag' && ($places[$key] ?? []) !== []) {
                $pool[array_shift($places[$key])]['used'] = $moved[$index] = true;
            } elseif (
                $token['kind'] !== 'tag' && $token['inside'] === '' && !$split
                && ($words[$token['text']] ?? 0) > 0
            ) {
                $words[$token['text']]--;
                $moved[$index] = true;
            }
        }

        // The rest by all but the class, and by what may not change in them.
        $left = [];

        foreach ($pool as $at => $was) {
            if (!$was['used'] && $was['stands']) {
                foreach ([false, true] as $listed) {
                    $left[self::shape($was['name'], $was['inside'], $was['attributes'], $listed)][] = $at;
                }
            }
        }

        foreach ($new as $index => $token) {
            $text = $token['text'];

            if (isset($moved[$index]) || ($token['kind'] === 'text' && trim($text) === '')) {
                continue;
            }

            $classOnly = false;

            if ($token['kind'] === 'tag') {
                [$fits, $classOnly] = self::tag($token, $pool, $left, $live, $html);

                if (!$fits) {
                    return false;
                }
            } elseif ($token['kind'] === 'text') {
                if (
                    preg_match('/[<>\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1
                    || ($split && preg_match('/=|&#|&colon/i', $text) === 1)
                    || self::braces($text)
                    || ($html && (self::code($text) || preg_match('~https?://~i', self::plain($text)) === 1))
                ) {
                    return false;
                }
            } elseif (
                $token['kind'] !== 'comment' || !self::comment($text)
                || ($html && self::code($text))
            ) {
                return false;
            }

            if ($token['inside'] !== '') {
                $words = $token['kind'] === 'text'
                    && preg_match('/^(?:title|textarea)$/', $token['inside']) === 1;
                $class = $classOnly
                    && array_diff(explode(' ', $token['inside']), self::HOLDING) === [];

                if (!$words && !$class) {
                    return false;
                }
            }
        }

        // Taking words or markup out of an icon changes it just as much.
        foreach ($old as $token) {
            if (
                $token['kind'] === 'text' && $token['inside'] !== '' && trim($token['text']) !== ''
                && preg_match('/^(?:title|textarea)$/', $token['inside']) !== 1
            ) {
                return false;
            }
        }

        foreach ($pool as $was) {
            if (!$was['used'] && $was['inside'] !== '') {
                return false;
            }
        }

        return self::balance($old) === self::balance($new);
    }

    /**
     * One new or changed tag. It may stand in for one live tag of its kind, once, and keep what
     * that one said; everything else it says has to be on the list.
     *
     * @param Token               $token
     * @param list<Was>           $pool
     * @param array<string, list<int>> $left Which of them are still there, by shape().
     * @param array<string, true> $live
     * @return array{0: bool, 1: bool} whether it may be shown, and whether only its class differs
     */
    private static function tag(
        array $token,
        array &$pool,
        array &$left,
        array $live,
        bool $html
    ): array {
        if (preg_match(self::PLAIN, $token['text'], $tag) !== 1) {
            return [false, false];
        }

        $name = strtolower($tag[2]);
        $ordinary = in_array($name, PageMarkup::TAGS, true);

        if ($tag[1] === '/') {
            return [$ordinary && trim($tag[3]) === '', false];
        }

        $attributes = self::attributesOf($tag[3]);

        // The browser takes the first of two, so a second one hides what it says.
        if (count(array_unique(array_column($attributes, 0))) !== count($attributes)) {
            return [false, false];
        }

        $kept = [];
        $classOnly = $found = false;
        // The nearest live tag first: the same but for its class.
        foreach ([false, true] as $listed) {
            $shape = self::shape($name, $token['inside'], $attributes, $listed);

            while (($left[$shape] ?? []) !== []) {
                $at = array_shift($left[$shape]);

                if (!$pool[$at]['used']) {
                    $pool[$at]['used'] = true;
                    $kept = $pool[$at]['attributes'];
                    $classOnly = !$listed;
                    $found = true;
                    break 2;
                }
            }
        }

        if (!$found && self::without($attributes, true) !== []) {
            return [false, false];
        }

        if (!$ordinary && !$classOnly) {
            return [false, false];
        }

        $styles = '';

        foreach ($kept as [$attribute, $written]) {
            $styles .= $attribute === 'style' ? ';' . self::unquoted($written) : '';
        }

        $declared = self::declarations($styles);

        foreach ($attributes as [$attribute, $written]) {
            if (in_array([$attribute, $written], $kept, true)) {
                continue;
            }

            if ($written === '' || ($written[0] !== '"' && $written[0] !== "'")) {
                return [false, false];
            }

            $value = self::unquoted($written);

            if ($attribute === 'style') {
                foreach (array_diff(array_map(trim(...), explode(';', $value)), $declared, ['']) as $one) {
                    if (!self::declaration($one)) {
                        return [false, false];
                    }
                }
            } elseif (!self::attribute($name, $attribute, $value, $live) || ($html && self::code($value))) {
                return [false, false];
            }
        }

        return [true, $classOnly];
    }

    /** @param array<string, true> $live */
    private static function attribute(
        string $tag,
        string $name,
        string $value,
        array $live,
        bool $code = false
    ): bool {
        if (!self::listed($name)) {
            return false;
        }

        $address = $name === 'href' || $name === 'src';

        // After something the code printed, "@other.example" would make it another website.
        if ($address && $code && preg_match('~^[/?#]~', $value) !== 1) {
            return false;
        }

        // An address the live file had on the same kind of element may stay.
        if ($address && isset($live[$tag . ' ' . $name . ' ' . $value])) {
            return true;
        }

        if (preg_match('/[<>\\\\\x00-\x1F\x7F]/', $value) === 1 || self::braces($value)) {
            return false;
        }

        // AngularJS runs what a class says after "ng-init:" and the like.
        if ($name === 'class') {
            return preg_match('~^[\w\s:/.%!@#,\[\]()&;-]*$~u', $value) === 1
                && preg_match('~(?<![\w-])(?:(?:x|data)[-_:])?ng(?:[-_:]|(?-i:[A-Z]))~i', self::plain($value)) !== 1;
        }

        if (!$address) {
            return true;
        }

        $address = PageMarkup::decoded(mb_scrub($value, 'UTF-8'));

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $address) === 1 || $address !== trim($address)) {
            return false;
        }

        // This website, a place on this page, a telephone or an email address.
        return preg_match('~^(?:/(?!/)|#|tel:|mailto:|(?!/)[^:/?#]*(?:[/?#]|$))~D', $address) === 1;
    }

    /**
     * What a live style says, one thing at a time. Inside a comment, quotes or brackets a ";" ends
     * nothing, so where that cannot be told nothing counts as said.
     *
     * @return list<string>
     */
    private static function declarations(string $style): array
    {
        // Brackets of any kind keep a ";" inside them, so what follows it was never a declaration.
        if (preg_match('~/\*|["\'\\\\\[\]{}]~', $style) === 1) {
            return [];
        }

        $said = [''];
        $depth = 0;

        foreach (preg_split('/([;()])/', $style, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
            $depth += ['(' => 1, ')' => -1][$part] ?? 0;

            if ($depth < 0) {
                return [];
            }

            if ($part === ';' && $depth === 0) {
                $said[] = '';
            } else {
                $said[count($said) - 1] .= $part;
            }
        }

        return $depth === 0 ? array_map(trim(...), $said) : [];
    }

    /** How many braces are open after these words. In order: one that shuts first opens nothing later. */
    private static function depth(string $words, int $depth): int
    {
        preg_match_all('/[{}]/', $words, $found);

        foreach ($found[0] as $brace) {
            $depth = $brace === '{' ? $depth + 1 : max(0, $depth - 1);
        }

        return $depth;
    }

    /** A style that only sets colours, sizes and names: no address, no code, no shortcode. */
    private static function declaration(string $text): bool
    {
        $function = '~(?:\b(?:rgba?|hsla?|var|calc|clamp|min|max)|(?<![\w-]))\([\w\s#.,%+*-]*\)~i';

        for ($depth = 0; $depth < 5; $depth++) {
            $text = (string) preg_replace($function, '1', $text);
        }

        return preg_match('~^[a-z-]+\s*:[\w\s#.,%+!-]*$~iD', $text) === 1;
    }

    /** A plain comment, or the marker of one of WordPress's content blocks. */
    public static function comment(string $source): bool
    {
        if (
            preg_match('/^<!--([^>]*)-->$/D', $source, $comment) !== 1
            || str_contains($comment[1], '--')
        ) {
            return false;
        }

        // Server includes, Knockout bindings and old conditional comments all run.
        if (preg_match('~^(?:#|\s*/?ko\b|\[)~', $comment[1]) === 1) {
            return false;
        }

        if (preg_match('~^\s*/?wp:(?:core/)?([a-z0-9/-]+)~', $comment[1], $block) !== 1) {
            return preg_match('~^\s*/?wp:~i', $comment[1]) !== 1;
        }

        // Its settings can name a file elsewhere, which WordPress writes into the page.
        $elsewhere = '~//|\\\\|url\(|"bindings"|"(?:url|href|feedURL)"\s*:\s*"(?![/#])|\b(?:https?|wss?|ftp|data|javascript|vbscript|file|blob)[ ]*:~i';

        if (preg_match($elsewhere, $comment[1]) === 1) {
            return false;
        }

        // An embed asks another website for its contents.
        return $block[1] !== 'embed' && in_array($block[1], PageMarkup::BLOCKS, true);
    }

    /** Vue, AngularJS and the like run what stands between braces in a page, however it is written. */
    private static function braces(string $text): bool
    {
        return strpbrk(self::plain($text), '{}') !== false;
    }

    /** Words as a browser reads them. */
    private static function plain(string $text): string
    {
        return PageMarkup::decoded(mb_scrub($text, 'UTF-8'));
    }

    /**
     * A tag of an element that works unseen, or anything inside one a browser reads as text.
     *
     * @param Token $token
     */
    private static function works(array $token): bool
    {
        $raw = array_diff(self::RAW, ['title', 'textarea']);

        return array_intersect(explode(' ', $token['inside']), [...$raw, 'template']) !== []
            || ($token['kind'] === 'tag'
                && preg_match('~^</?([a-zA-Z][^\s/>]*)~', $token['text'], $name) === 1
                && in_array(strtolower($name[1]), [...$raw, ...self::WORKING], true));
    }

    /** A shortcode, which WordPress runs wherever it stands in an HTML template. "[1]" is none. */
    private static function code(string $text): bool
    {
        $text = PageMarkup::decoded(mb_scrub($text, 'UTF-8'));

        return preg_match('~\[/?\d*[A-Za-z_-]~', $text) === 1;
    }

    /**
     * printf() builds the page from its format and arguments, so reading them apart is only
     * right while the format keeps its placeholders and tags, and no argument can reach a tag.
     *
     * @param list<string> $old
     * @param list<string> $new
     * @param list<array{raw: ?string, calls: list<array{0: int, 1: bool, 2: bool}>}> $meta
     */
    private static function formatted(
        array $old,
        array $new,
        array $meta,
        int $index,
        int $call,
        bool $isFormat,
        bool $whole
    ): bool {
        $placeholder = '~%(?:\d+\$)?(?:\'.|[-+ 0#])*(?:\*|\d+)?(?:\.(?:\*|\d*))?[a-zA-Z%]?~s';

        if (!$isFormat && (str_contains($new[$index], '<') || !$whole)) {
            return false;
        }

        // The format as PHP puts it together: it may be written as several strings.
        $was = $format = '';

        foreach ($meta as $other => $about) {
            if (in_array([$call, true, $whole], $about['calls'], true)) {
                $was .= $old[$other];
                $format .= $new[$other];
            }
        }

        if ($isFormat) {
            preg_match_all($placeholder, $was, $before);
            preg_match_all($placeholder, $format, $after);

            // Its words may change; what it fills in and its tags may not.
            if ($before[0] !== $after[0] || self::tagsOf($was) !== self::tagsOf($format)) {
                return false;
            }
        }

        // Words in a format with nothing to fill in are only words.
        if ($isFormat && !str_contains($format, '%')) {
            return true;
        }

        // A format held in a variable cannot be read, and %c makes a character from a number.
        preg_match_all($placeholder, $format, $used);

        if ($used[0] === [] || preg_grep('/c$/D', $used[0]) !== []) {
            return false;
        }

        // Read as a browser reads it, what is filled in has to land in ordinary words.
        $state = ['pending' => '', 'open' => [], 'split' => false];

        foreach ($isFormat ? [] : self::read(str_replace('%%', '', $format), $state) as $token) {
            $words = $token['kind'] === 'text' && !self::braces($token['text'])
                && preg_match('/^(?:title|textarea)?$/D', $token['inside']) === 1;

            if (!$words && str_contains($token['text'], '%')) {
                return false;
            }
        }

        return true;
    }

    /** @return list<Token> All but the words. */
    private static function tagsOf(string $format): array
    {
        $state = ['pending' => '', 'open' => [], 'split' => false];
        $tags = static fn (array $token): bool => $token['kind'] !== 'text';

        return array_values(array_filter(self::read($format, $state), $tags));
    }

    /**
     * The tags a run of tokens leaves unclosed or closes without opening. "</li><li>" in the
     * middle of a list leaves the list as it was, so such a pair cancels out.
     *
     * @param list<Token> $tokens
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function balance(array $tokens): array
    {
        $closes = [];
        $opens = [];

        foreach ($tokens as $token) {
            if (
                $token['kind'] !== 'tag'
                || preg_match('~^<(/?)([a-zA-Z][^\s/>]*)~', $token['text'], $tag) !== 1
            ) {
                continue;
            }

            $name = strtolower($tag[2]);

            if (in_array($name, self::VOID, true)) {
                continue;
            }

            if ($tag[1] === '') {
                $opens[] = $name;
            } elseif (end($opens) === $name) {
                array_pop($opens);
            } else {
                $closes[] = $name;
            }
        }

        while ($closes !== [] && $opens !== [] && end($closes) === $opens[0]) {
            array_pop($closes);
            array_shift($opens);
        }

        return [$closes, $opens];
    }

    /**
     * A whole text cut up as read() does it, for a check that asks something else of the pieces.
     *
     * @return list<Token>
     */
    public static function tokens(string $markup): array
    {
        $state = ['pending' => '', 'open' => [], 'split' => false];

        return self::read($markup, $state);
    }

    /**
     * One piece cut into text, whole tags, comments, other "<!" markup and halves of any of
     * these, each with the elements it sits in. The state is carried on to the next piece.
     *
     * @param array{pending: string, open: array<string, int>, split: bool} $state
     * @return list<Token>
     */
    private static function read(string $piece, array &$state): array
    {
        // What an earlier piece left unfinished is read again with this one.
        $carried = strlen($state['pending']);
        $markup = $state['pending'] . $piece;
        $state['pending'] = '';
        $length = strlen($markup);
        $tokens = [];
        $text = 0;
        $at = 0;
        $inside = static fn (array $open): string => implode(' ', array_keys(array_filter($open)));
        $add = static function (
            string $kind,
            int $from,
            int $to
        ) use (
            &$tokens,
            &$state,
            $markup,
            $carried,
            $inside
        ): void {
            $from = max($from, $carried);

            if ($to > $from) {
                $tokens[] = [
                    'kind' => $kind,
                    'text' => substr($markup, $from, $to - $from),
                    'inside' => $inside($state['open']),
                ];
            }
        };

        while ($at < $length) {
            $raw = array_key_first(
                array_intersect_key(array_filter($state['open']), array_flip(self::RAW))
            );
            $foreign = ($state['open']['svg'] ?? 0) + ($state['open']['math'] ?? 0) > 0;

            if ($raw !== null) {
                $close = $at;

                while (
                    ($close = stripos($markup, '</' . $raw, $close)) !== false
                    && strspn($markup, " \t\r\n\f/>", $close + strlen($raw) + 2, 1) === 0
                ) {
                    $close++;
                }

                if ($close === false || $raw === 'plaintext') {
                    $add('text', $at, $length);

                    return $tokens;
                }

                $add('text', $at, $close);
                $state['open'][$raw] = 0;
                $at = $text = $close;
            }

            $from = strpos($markup, '<', $at);

            if ($from === false) {
                break;
            }

            $next = $markup[$from + 1] ?? '';
            $after = $markup[$from + 2] ?? '';

            if (!in_array($next, ['!', '?', '/', ''], true) && !ctype_alpha($next)) {
                $at = $from + 1;
                continue;
            }

            $add('text', $text, $from);
            $kind = 'other';
            $end = false;
            $closing = false;
            $name = '';

            if (substr($markup, $from, 4) === '<!--') {
                $kind = 'comment';

                $ends = '/\G-?>|--!?>/';

                if (preg_match($ends, $markup, $found, PREG_OFFSET_CAPTURE, $from + 4) === 1) {
                    $end = $found[0][1] + strlen($found[0][0]);
                }
            } elseif ($foreign && substr($markup, $from, 9) === '<![CDATA[') {
                $close = strpos($markup, ']]>', $from + 9);
                $end = $close === false ? false : $close + 3;
            } elseif (ctype_alpha($next) || ($next === '/' && ctype_alpha($after))) {
                $kind = 'tag';
                $closing = $next === '/';
                $start = $from + ($closing ? 2 : 1);
                $size = strcspn($markup, " \t\r\n\f/>", $start);
                $name = strtolower(substr($markup, $start, $size));
                [, $stop, $closed] = PreviewSafety::attributes($markup, $start + $size);
                $end = $closed ? $stop : false;
            } else {
                $close = strpos($markup, '>', $from + 1);
                $end = $close === false ? false : $close + 1;
            }

            if ($end === false) {
                $state['pending'] = substr($markup, $from);
                $state['split'] = true;
                $add('part', $from, $length);

                return $tokens;
            }

            // The rest of something opened in an earlier piece is only a half here.
            $add($from < $carried ? 'part' : $kind, $from, $end);

            if ($kind === 'tag') {
                $selfClosed = ($foreign || $name === 'svg' || $name === 'math') && $markup[$end - 2] === '/';

                $raw = in_array($name, self::RAW, true) && !$foreign;

                if ($raw || in_array($name, self::HOLDING, true)) {
                    if ($closing) {
                        $state['open'][$name] = max(0, ($state['open'][$name] ?? 0) - 1);
                    } elseif (!$selfClosed) {
                        $state['open'][$name] = ($state['open'][$name] ?? 0) + 1;
                    }
                }
            }

            $at = $text = $end;
        }

        $add('text', $text, $length);

        return $tokens;
    }

    /**
     * Every address a tag of the live file has, with the element and attribute that holds it.
     * What only stands in a comment or a script is not in use.
     *
     * @param list<string> $pieces
     * @return array<string, true>
     */
    private static function liveAddresses(array $pieces): array
    {
        $live = [];
        $state = ['pending' => '', 'open' => [], 'split' => false];

        foreach ($pieces as $piece) {
            foreach (self::read($piece, $state) as $token) {
                if (
                    $token['kind'] !== 'tag'
                    || preg_match('~^<([a-zA-Z][^\s/>]*)~', $token['text'], $tag) !== 1
                ) {
                    continue;
                }

                [$attributes] = PreviewSafety::attributes($token['text'], strlen($tag[0]));

                foreach (['href', 'src'] as $name) {
                    if (isset($attributes[$name])) {
                        $live[strtolower($tag[1]) . ' ' . $name . ' ' . $attributes[$name]] = true;
                    }
                }
            }
        }

        return $live;
    }

    /** @return list<array{0: string, 1: string}> Name and value as written, quotes and all. */
    private static function attributesOf(string $source): array
    {
        $pattern = '~([^\s"\'<>/=`]+)(?:=("[^"]*"|\'[^\']*\'|[^\s"\'<>=`]+))?~';
        preg_match_all($pattern, $source, $found, PREG_SET_ORDER);

        return array_map(static fn (array $m): array => [strtolower($m[1]), $m[2] ?? ''], $found);
    }

    /**
     * What has to stay the same for one tag to stand in for another.
     *
     * @param list<array{0: string, 1: string}> $attributes
     */
    private static function shape(string $name, string $inside, array $attributes, bool $listed): string
    {
        return (int) $listed . $name . "\0" . $inside . "\0" . serialize(self::without($attributes, $listed));
    }

    /** What a new or changed attribute may be called. */
    private static function listed(string $name): bool
    {
        return in_array($name, self::ATTRIBUTES, true) || preg_match('/^aria-[a-z]+$/D', $name) === 1;
    }

    /**
     * The attributes without the class, or without every one on the list.
     *
     * @param list<array{0: string, 1: string}> $attributes
     * @return list<array{0: string, 1: string}>
     */
    private static function without(array $attributes, bool $listed): array
    {
        return array_values(array_filter(
            $attributes,
            static fn (array $a): bool => $listed ? !self::listed($a[0]) : $a[0] !== 'class'
        ));
    }

    private static function unquoted(string $written): string
    {
        $quoted = $written !== '' && ($written[0] === '"' || $written[0] === "'");

        return $quoted ? substr($written, 1, -1) : $written;
    }
}
