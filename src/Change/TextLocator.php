<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Finds words a person changed on the page in the source that printed them, and writes the new
 * words there, encoded for where they sit.
 *
 * The browser sends the text of one element before and after the edit. Only the words that
 * differ are replaced; the words around them are used to find the right place. The search
 * starts with the changed words alone and adds one word of context on each side until exactly
 * one place matches, so a short edit in a long paragraph still lands in the right sentence.
 *
 * What the page shows is not always what the source holds. Between two words the source may have
 * a line break and indentation, an inline tag (`<strong>`), or `&nbsp;`; a character may be an
 * entity (`&amp;`, `&#8217;`); and WordPress prints straight quotes, dashes and "..." as curly
 * quotes, en and em dashes and an ellipsis. The pattern accepts each of those.
 *
 * The person edited visible words, so only visible words are changed: never a tag or an HTML
 * comment, a script or a style, and in a template never code. Inside PHP only the inside of a
 * quoted string that the site can print is used, judged by PHP's own tokenizer: guessing from
 * the last "<?" and "?>" would take a comment or a line of code for page text, and the words
 * typed there would run.
 */
final class TextLocator
{
    /** The longest element text an edit may carry. */
    public const MAX = 2000;

    /** Matches counted before the search gives up on a pattern: more is "many" anyway. */
    private const MATCH_CAP = 50;

    /** Between two words inside the changed part: spaces, a non-breaking space, a line break tag. */
    private const GAP_PLAIN = '(?:\s|&nbsp;|&#0*160;|<br\s*/?>)+';

    /** Between context words, and between context and the changed part: inline tags allowed too. */
    private const GAP_TAGS = '(?:\s|&nbsp;|&#0*160;|<[^<>]{0,400}>)+';

    /**
     * How each character may be written in the source, for the ones that have more than one way.
     *
     * @var array<string, string>
     */
    private const SPELLINGS = [
        '&' => '(?:&amp;|&#0*38;|&#x0*26;|&)',
        '<' => '(?:&lt;|<)',
        '>' => '(?:&gt;|>)',
        '"' => '(?:&quot;|&#0*34;|"|“|”|&ldquo;|&rdquo;|&#0*822[01];)',
        "'" => "(?:&\#0*39;|&apos;|'|’|‘|&rsquo;|&lsquo;|&\#0*821[67];)",
        '’' => "(?:’|‘|&rsquo;|&lsquo;|&\#0*821[67];|&\#x201[89];|'|&\#0*39;|&apos;)",
        '‘' => "(?:’|‘|&rsquo;|&lsquo;|&\#0*821[67];|&\#x201[89];|'|&\#0*39;|&apos;)",
        '“' => '(?:“|”|&ldquo;|&rdquo;|&#0*822[01];|&#x201[cdCD];|"|&quot;|&#0*34;)',
        '”' => '(?:“|”|&ldquo;|&rdquo;|&#0*822[01];|&#x201[cdCD];|"|&quot;|&#0*34;)',
        '–' => '(?:–|&ndash;|&#0*8211;|&#x2013;|-)',
        '—' => '(?:—|&mdash;|&#0*8212;|&#x2014;|---|--)',
        '…' => '(?:…|&hellip;|&#0*8230;|&#x2026;|\.\.\.)',
        '×' => '(?:×|&times;|&#0*215;|x)',
        '©' => '(?:©|&copy;|&#0*169;)',
        '®' => '(?:®|&reg;|&#0*174;)',
        '™' => '(?:™|&trade;|&#0*8482;|\(tm\))',
        '€' => '(?:€|&euro;|&#0*8364;)',
        '£' => '(?:£|&pound;|&#0*163;)',
    ];

    /** Calls that run, open, query or follow what they are given, so their words are not page text. */
    private const USES_TEXT = '/^\\\\?(?:assert|create_function|call_user_func\w*|forward_static_call\w*|array_(?:map|filter|walk\w*|reduce)|u[ak]?sort|preg_\w+|system|exec|shell_exec|passthru|popen|proc_open|pcntl_exec|mail|header|fopen|file\w*|unlink|rename|copy|mkdir|query|multi_query|real_query|prepare|get_(?:results|var|row|col)|wp_redirect|wp_safe_redirect|unserialize|constant|define|ini_set|putenv|extract|parse_str)$/i';

    /** Calls whose text is shown to a visitor, one lower-case word included. */
    private const SHOWS_TEXT = '/^\\\\?(?:__|_e|_x|_ex|_n|t|esc_(?:html|attr)(?:__|_e|_x))$/';

    /** One lower-case word, or a name: what code calls a function, a key or a setting by. */
    private const NAME = '/^\\\\?[a-z_][a-z0-9_:\\\\]*$/';

    /**
     * Split an edit into the tokens before the change, the old and new changed tokens, and the
     * tokens after. A token is a word (letters and digits, with an apostrophe inside, as in
     * "it's") or one other character, and remembers whether a space came before it. Null when
     * nothing changed, or the edit empties the text.
     *
     * @return array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>}|null
     */
    public static function split(string $before, string $after): ?array
    {
        $old = self::tokens($before);
        $new = self::tokens($after);

        if ($old === [] || $new === [] || $old === $new) {
            return null;
        }

        $n = count($old);
        $m = count($new);
        $start = 0;

        while ($start < $n && $start < $m && $old[$start] === $new[$start]) {
            $start++;
        }

        $end = 0;

        while ($end < $n - $start && $end < $m - $start && $old[$n - 1 - $end] === $new[$m - 1 - $end]) {
            $end++;
        }

        $oldMid = array_slice($old, $start, $n - $start - $end);
        $newMid = array_slice($new, $start, $m - $start - $end);

        // Words only added, or only removed: a neighbour becomes part of the change, so there is
        // something in the source to find, and a removal takes its space with it.
        if ($oldMid === [] || $newMid === []) {
            if ($end > 0) {
                $token = $old[$n - $end];
                $oldMid[] = $token;
                $newMid[] = $token;
                $end--;
            } elseif ($start > 0) {
                $token = $old[$start - 1];
                array_unshift($oldMid, $token);
                array_unshift($newMid, $token);
                $start--;
            } else {
                return null;
            }
        }

        return [
            'prefix' => array_slice($old, 0, $start),
            'old' => $oldMid,
            'new' => $newMid,
            'suffix' => array_slice($old, $n - $end),
        ];
    }

    /**
     * The tokens of a text, with any kind of space (the non-breaking one included) between them.
     *
     * @return list<array{t: string, s: bool}>
     */
    public static function tokens(string $text): array
    {
        $text = (string) preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]/u', ' ', $text);
        $count = preg_match_all("/(\s*)([\p{L}\p{N}]+(?:['’][\p{L}\p{N}]+)*|[^\s\p{L}\p{N}])/u", trim($text), $parts, PREG_SET_ORDER);

        if (!$count) {
            return [];
        }

        $tokens = [];

        foreach ($parts as $i => $part) {
            $tokens[] = ['t' => $part[2], 's' => $i > 0 && $part[1] !== ''];
        }

        return $tokens;
    }

    /**
     * The changed tokens as text: the new words to write, or the old ones to show a person.
     *
     * @param list<array{t: string, s: bool}> $tokens
     */
    public static function text(array $tokens): string
    {
        $out = '';

        foreach ($tokens as $i => $token) {
            $out .= ($i > 0 && $token['s'] ? ' ' : '') . $token['t'];
        }

        return $out;
    }

    /**
     * The search pattern with $k tokens of context on each side (or all there are). The changed
     * tokens are the named group "mid".
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     */
    public static function pattern(array $split, int $k): string
    {
        $left = $k > 0 ? array_slice($split['prefix'], -$k) : [];
        $right = $k > 0 ? array_slice($split['suffix'], 0, $k) : [];
        $pattern = '(?<mid>' . self::run($split['old'], true) . ')';

        if ($left !== []) {
            $pattern = self::run($left, false) . self::gap($split['old'][0]['s'], false) . $pattern;
        }

        if ($right !== []) {
            $pattern .= self::gap($right[0]['s'], false) . self::run($right, false);
        }

        // Whole words only: "View" is not the end of "Preview", nor a PHP variable's name.
        return '~(?<![\p{L}\p{N}_$\\\\])' . $pattern . '(?![\p{L}\p{N}_])~u';
    }

    /**
     * Tokens joined by what may stand between them in the source.
     *
     * @param list<array{t: string, s: bool}> $tokens
     */
    private static function run(array $tokens, bool $changed): string
    {
        $out = '';

        foreach ($tokens as $i => $token) {
            $out .= ($i > 0 ? self::gap($token['s'], $changed) : '') . self::token($token['t']);
        }

        return $out;
    }

    /**
     * What stands between two tokens. A space on the page: spaces, a line break, &nbsp;, or
     * (outside the changed part) inline tags. No space: nothing, or (outside) only tags, as in
     * `<strong>harbour</strong>.`. Inside the changed part no tag is crossed, except a line break,
     * so the replacement never drops a tag.
     */
    private static function gap(bool $space, bool $changed): string
    {
        if ($changed) {
            return $space ? self::GAP_PLAIN : '';
        }

        return $space ? self::GAP_TAGS : '(?:<[^<>]{0,400}>)*';
    }

    /** One token as a pattern: each character either as itself or in its other spellings. */
    private static function token(string $word): string
    {
        $out = '';

        foreach (mb_str_split($word) as $char) {
            $out .= self::SPELLINGS[$char] ?? preg_quote($char, '~');
        }

        return $out;
    }

    /**
     * A plain word from the changed part, to narrow the files worth reading: the longest run of
     * letters and digits. Empty when there is none of three or more.
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     */
    public static function keyword(array $split): string
    {
        // The changed tokens first; a changed comma has none, so then the nearest words around it.
        foreach ([$split['old'], array_slice($split['suffix'], 0, 3), array_slice($split['prefix'], -3)] as $tokens) {
            $best = '';

            foreach ($tokens as $token) {
                if (preg_match('/^[\p{L}\p{N}]{3,}$/u', $token['t']) === 1 && mb_strlen($token['t']) > mb_strlen($best)) {
                    $best = $token['t'];
                }
            }

            if ($best !== '') {
                return $best;
            }
        }

        return '';
    }

    /**
     * Find the one place in $sources (name => bytes) that holds the changed words.
     *
     * "one": the name, and the byte offset and length of the changed words. "none": nowhere.
     * "many": in more than one place even with all the words around them.
     *
     * @param array{prefix: list<string>, old: list<string>, new: list<string>, suffix: list<string>} $split
     * @param array<string, string> $sources
     * @return array{status: string, name?: string, offset?: int, length?: int, count?: int}
     */
    public static function locate(array $split, array $sources): array
    {
        $found = self::candidates($split, $sources);

        return match (count($found)) {
            0 => ['status' => 'none'],
            1 => ['status' => 'one', 'name' => $found[0][0], 'offset' => $found[0][1], 'length' => $found[0][2]],
            default => ['status' => 'many', 'count' => count($found)],
        };
    }

    /**
     * Every place that holds the changed words, with as much of the text around them as any place
     * matches: the name, and the byte offset and length of the changed words.
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     * @param array<string, string> $sources
     * @return list<array{0: string, 1: int, 2: int}>
     */
    public static function candidates(array $split, array $sources): array
    {
        $most = max(count($split['prefix']), count($split['suffix']));
        $previous = [];

        for ($k = 0; $k <= $most; $k++) {
            $found = self::matches(self::pattern($split, $k), $sources);

            if ($found === null) {
                return [];
            }

            if (count($found) === 1) {
                return $found;
            }

            if ($found === []) {
                // More words around the change cannot match where fewer did not.
                return $previous;
            }

            $previous = $found;
        }

        return $previous;
    }

    /** Words compared on each side of a place. */
    private const NEAR_WORDS = 24;

    /** How far ahead one place must be to be the one: about one more word right beside it. */
    private const NEAR_LEAD = 4;

    /**
     * Which of several places a person clicked, from the words the page shows either side of it.
     *
     * Words right beside the place count most; words further off count too, because a template may
     * print something between them. Those too close to the best to tell apart are all returned.
     *
     * @param array<int|string, array{0: string, 1: string}> $around The source before each place, and after it.
     * @return list<int|string> The keys of the best places. Every key when the page gave no help.
     */
    public static function nearest(array $around, string $before, string $after): array
    {
        $left = array_slice(array_reverse(self::words($before)), 0, self::NEAR_WORDS);
        $right = array_slice(self::words($after), 0, self::NEAR_WORDS);
        $scores = [];

        foreach ($around as $key => [$head, $tail]) {
            // Enough of the source to hold those words with their tags, cut where a tag ends.
            $head = array_reverse(self::words(self::visible((string) preg_replace('/^[^<>]*>/', '', substr($head, -8000)))));
            $tail = self::words(self::visible(substr($tail, 0, 8000)));
            $scores[$key] = self::alike($left, $head) + self::alike($right, $tail);
        }

        $best = $scores === [] ? 0 : max($scores);

        return array_keys(array_filter($scores, static fn (int $score): bool => $score > $best - self::NEAR_LEAD));
    }

    /**
     * @param list<string> $page
     * @param list<string> $source
     */
    private static function alike(array $page, array $source): int
    {
        $source = array_slice($source, 0, self::NEAR_WORDS * 3);
        $run = 0;

        while (isset($page[$run], $source[$run]) && $page[$run] === $source[$run]) {
            $run++;
        }

        // The longest list of words both have in the same order.
        $row = array_fill(0, count($source) + 1, 0);

        foreach ($page as $word) {
            $diagonal = 0;

            foreach ($source as $i => $other) {
                $above = $row[$i + 1];
                $row[$i + 1] = $word === $other ? $diagonal + 1 : max($above, $row[$i]);
                $diagonal = $above;
            }
        }

        return $run * 3 + $row[count($source)];
    }

    /** @return list<string> The words of a text, in lower case. */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(mb_scrub($text, 'UTF-8')), $found);

        return $found[0];
    }

    /** Roughly what a source prints: no code, comments or tags. Words in a PHP string stay. */
    private static function visible(string $source): string
    {
        $source = (string) preg_replace(['~<(script|style)\b.*?(</\1>|$)~is', '~<!--.*?(-->|$)~s'], ' ', $source);
        $source = (string) preg_replace_callback('~<\?(?:php|=)?(.*?)(\?>|$)~s', static function (array $m): string {
            preg_match_all('~\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"~s', $m[1], $strings);

            return ' ' . implode(' ', array_merge($strings[1], $strings[2])) . ' ';
        }, $source);

        return html_entity_decode((string) preg_replace('~<[^<>]*(>|$)~', ' ', $source), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param array<string, string> $sources
     * @return list<array{0: string, 1: int, 2: int}>|null Null when the pattern could not run.
     */
    private static function matches(string $pattern, array $sources, bool $textOnly = true): ?array
    {
        $found = [];

        foreach ($sources as $name => $bytes) {
            $count = @preg_match_all($pattern, $bytes, $sets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            if ($count === false) {
                return null;
            }

            foreach ($sets as $set) {
                $mid = $set['mid'];

                if ($textOnly && !self::isText((string) $name, $bytes, (int) $mid[1], strlen((string) $mid[0]))) {
                    continue;
                }

                $found[] = [(string) $name, (int) $mid[1], strlen((string) $mid[0])];

                if (count($found) > self::MATCH_CAP) {
                    return $found;
                }
            }
        }

        return $found;
    }

    /**
     * Whether the changed words are in the files, but nowhere as words on a page.
     *
     * @param array{prefix: list<array{t: string, s: bool}>, old: list<array{t: string, s: bool}>, new: list<array{t: string, s: bool}>, suffix: list<array{t: string, s: bool}>} $split
     * @param array<string, string> $sources
     */
    public static function inCodeOnly(array $split, array $sources): bool
    {
        $pattern = self::pattern($split, 0);

        return self::matches($pattern, $sources) === [] && !empty(self::matches($pattern, $sources, false));
    }

    /**
     * Whether two versions of a PHP file differ only in page text and in what strings say. New
     * words can end a heredoc, which no escaping of the words themselves prevents.
     */
    public static function onlyTextChanged(string $before, string $after): bool
    {
        $shape = static fn (string $code): array => array_map(
            static fn (\PhpToken $t): string => $t->id . ($t->is([T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) ? '' : $t->text),
            \PhpToken::tokenize($code)
        );

        return $shape($before) === $shape($after);
    }

    /** Whether these bytes of a source are words a visitor reads. */
    private static function isText(string $name, string $bytes, int $offset, int $length): bool
    {
        if (in_array(FileKind::extension($name), ['md', 'txt'], true)) {
            return !self::insideTag($bytes, $offset);
        }

        if (SyntaxCheck::kindOf($name) === 'php' || preg_match('~<\?(?:php|=)~i', $bytes) === 1) {
            $printed = self::printedUpTo($bytes, $offset, $length);
        } else {
            $printed = self::inTemplateCode($bytes, $offset) ? null : substr($bytes, 0, $offset);
        }

        if ($printed === null || self::insideTag($printed, strlen($printed))) {
            return false;
        }

        foreach (['script', 'style'] as $element) {
            $open = strripos($printed, '<' . $element);

            if ($open !== false && $open >= (int) strripos($printed, '</' . $element)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the offset is in a comment or an expression of a template, outside a string it shows. */
    private static function inTemplateCode(string $bytes, int $offset): bool
    {
        if (preg_match_all('~\{[{%#]|[}%#]\}~', substr($bytes, 0, $offset), $marks, PREG_OFFSET_CAPTURE) < 1) {
            return false;
        }

        [$mark, $at] = end($marks[0]);

        if ($mark[0] !== '{') {
            return false;
        }

        $quote = '';
        $from = 0;

        for ($i = $at + 2; $i < $offset; $i++) {
            if ($quote === '' && ($bytes[$i] === '"' || $bytes[$i] === "'")) {
                [$quote, $from] = [$bytes[$i], $i + 1];
            } elseif ($bytes[$i] === '\\') {
                $i++;
            } elseif ($bytes[$i] === $quote) {
                $quote = '';
            }
        }

        if ($mark === '{#' || $quote === '') {
            return true;
        }

        $end = strpos($bytes, $quote, $offset);

        return $end === false || (preg_match(self::NAME, substr($bytes, $from, $end - $from)) === 1
            && preg_match('~\G.\s*\|\s*t(?:rans)?\b~s', $bytes, $unused, 0, $end) !== 1);
    }

    /** @var array{string, list<\PhpToken>} The last file read, as every place in it asks again. */
    private static array $read = ['', []];

    /** @return list<\PhpToken> */
    private static function phpTokens(string $bytes): array
    {
        if (self::$read[0] !== $bytes) {
            self::$read = [$bytes, \PhpToken::tokenize($bytes)];
        }

        return self::$read[1];
    }

    /**
     * For a place in a PHP file that is page text, what the file prints before it, as far as that
     * can be told. Null for code, a comment, or a string the code makes some other use of.
     */
    private static function printedUpTo(string $bytes, int $offset, int $length): ?string
    {
        $html = '';

        foreach (self::phpTokens($bytes) as $at => $token) {
            $end = $token->pos + strlen($token->text);
            $inline = $token->is(T_INLINE_HTML);

            // Short tags this PHP does not read: the website's may, so nothing after is certain.
            if ($inline && preg_match('~<\?(?!xml\s)~i', $token->text) === 1) {
                return null;
            }

            if ($end <= $offset) {
                $html .= $inline ? $token->text : '';
                continue;
            }

            if ($inline) {
                // Words that run on past the text are partly code.
                return $offset + $length <= $end ? $html . substr($token->text, 0, $offset - $token->pos) : null;
            }

            // Inside the quotes: the quote marks themselves are code.
            $inside = $token->is(T_CONSTANT_ENCAPSED_STRING)
                ? $offset > $token->pos && $offset + $length < $end
                : $token->is(T_ENCAPSED_AND_WHITESPACE) && $offset >= $token->pos && $offset + $length <= $end;

            return $inside && self::isShown(self::phpTokens($bytes), $at)
                ? $html . substr($token->text, 0, $offset - $token->pos)
                : null;
        }

        return null;
    }

    /**
     * Whether the string at $at is one the site may print, not one the code runs, queries, opens
     * or looks something up by.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isShown(array $tokens, int $at): bool
    {
        $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $before = [];
        $depth = 0;
        $calls = [];
        $quote = null;

        for ($i = $at - 1; $i >= 0 && !$tokens[$i]->is([';', '{', '}', T_OPEN_TAG, T_CLOSE_TAG]); $i--) {
            $token = $tokens[$i];

            if ($token->is($skip)) {
                continue;
            }

            if ($token->is([T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                return false;
            }

            $quote ??= $token->is(['"', '`', T_START_HEREDOC]) ? $token->text : null;

            if ($token->is(')')) {
                $depth++;
            } elseif ($token->is('(')) {
                if ($depth === 0) {
                    for ($j = $i - 1; $j >= 0 && $tokens[$j]->is($skip); $j--) {
                    }

                    $calls[] = $j >= 0 ? $tokens[$j]->text : '';
                } else {
                    $depth--;
                }
            }

            $before[] = $token;
        }

        foreach ($calls as $call) {
            if (preg_match(self::USES_TEXT, $call) === 1) {
                return false;
            }
        }

        for ($next = $at + 1; isset($tokens[$next]) && $tokens[$next]->is($skip); $next++) {
        }

        $after = $tokens[$next] ?? null;
        $text = $tokens[$at]->is(T_CONSTANT_ENCAPSED_STRING) ? substr($tokens[$at]->text, 1, -1) : $tokens[$at]->text;

        if (
            ($tokens[$at]->is(T_ENCAPSED_AND_WHITESPACE) && $quote === '`')
            || $after?->is(T_DOUBLE_ARROW) === true
            || (isset($before[0]) && $before[0]->is('[') && $after?->is(']') === true)
            || preg_match('/^\s*(?:select\s.+\sfrom|insert\s+into|update\s+\S+\s+set|delete\s+from)\s/is', $text) === 1
        ) {
            return false;
        }

        return preg_match(self::NAME, $text) !== 1
            || preg_match(self::SHOWS_TEXT, $calls[0] ?? '') === 1
            || (isset($before[0]) && $before[0]->is([T_ECHO, T_PRINT]))
            || (!isset($before[0]) && $i >= 0 && $tokens[$i]->is(T_OPEN_TAG_WITH_ECHO));
    }

    /**
     * Is the offset inside an HTML tag or comment (an attribute value, a block comment's
     * settings)? PHP blocks are not tags: words in a PHP string are printed on the page.
     */
    public static function insideTag(string $bytes, int $offset): bool
    {
        $head = substr($bytes, 0, $offset);
        $open = strrpos($head, '<');

        if ($open === false) {
            return false;
        }

        $close = strrpos($head, '>');

        if ($close !== false && $close > $open) {
            return false;
        }

        return substr($head, $open + 1, 1) !== '?';
    }

    /**
     * The kind of place the offset is in, which decides how new words are written there:
     * "php" inside a PHP block, "twig" inside a Twig expression, otherwise "markup".
     */
    public static function regionAt(string $bytes, int $offset): string
    {
        $head = substr($bytes, 0, $offset);

        if (str_contains($head, '<?')) {
            foreach (self::phpTokens($bytes) as $token) {
                if ($token->pos + strlen($token->text) > $offset) {
                    if (!$token->is(T_INLINE_HTML)) {
                        return 'php';
                    }

                    break;
                }
            }
        }

        $last = static function (string $needle) use ($head): int {
            $at = strrpos($head, $needle);

            return $at === false ? -1 : $at;
        };
        $twigOpen = max($last('{{'), $last('{%'));

        if ($twigOpen >= 0 && max($last('}}'), $last('%}')) < $twigOpen) {
            return 'twig';
        }

        return 'markup';
    }

    /**
     * New words, written so they show as typed and can never become markup or code.
     *
     * $format: "html" for a template or page content, "text" for a plain text or Markdown file.
     * $region: from regionAt(). $file: the file's extension, or "wordpress" for page content.
     */
    public static function encode(string $words, string $format, string $region, string $file): string
    {
        if ($format === 'text') {
            return $words;
        }

        // In page text a quote is just a character; in a PHP or Twig string it would end it.
        $flags = $region === 'markup' ? ENT_NOQUOTES : ENT_QUOTES;
        $out = htmlspecialchars($words, $flags | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        if ($region === 'php') {
            $out = strtr($out, ['$' => '&#36;', '\\' => '&#92;']);
        }

        if ($file === 'twig' || $region === 'twig') {
            $out = strtr($out, ['{' => '&#123;', '}' => '&#125;']);
        }

        if ($file === 'wordpress') {
            // Square brackets would make a shortcode, which WordPress runs.
            $out = strtr($out, ['[' => '&#91;', ']' => '&#93;']);
        }

        return $out;
    }
}
