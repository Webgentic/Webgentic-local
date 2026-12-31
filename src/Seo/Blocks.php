<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * What a place in a file stands under: the conditions, functions and blocks that are open there, and
 * the ones above it that leave before it is reached ("if (...) { return; }"). And what kind of place
 * it is: code, markup, or a remark that nothing reads.
 *
 * It reads PHP, scripts, markup and the tags of the usual template languages in one pass, and runs
 * nothing. A file that is broken, or in a language it does not know, gives fewer conditions. It gives
 * the same ones for the same text, so a file held against its own older version still tells what changed.
 */
final class Blocks
{
    /** Markup: words between tags are for people. */
    public const TEXT = 'text';
    public const CODE = 'code';
    /** A remark. */
    public const ASIDE = 'aside';

    /** What the reader stops at, by what it is in. */
    private const STOPS = [
        self::TEXT => '/<\?(?!xml)(?:php\b|=)?|<!--(?!-?>)|<script\b|<style\b|\{%|\{\{(?:!?--)?|\{#(?!if|each|key|await)|\{[\/#:]?(?:if|elseif|else|foreach|for|while|block|each)\b|(?<![\w@.])@(?:if|elseif|else|unless|isset|empty|auth|guest|can|cannot|foreach|forelse|for|while|switch|case|default|env|production|end\w+)\b/i',
        'php' => '/[\'"`{}()\[\];,]|\?>|\/\*|\/\/|#(?!\[)|<<<|\b(?:if|elseif|else|for|foreach|while|switch|case|default|end(?:if|for|foreach|while|switch)|return|exit|die|continue|break|throw|wp_die|abort)\b/i',
        'script' => '/[\'"`{}()\[\];,]|<\?(?!xml)(?:php\b|=)?|<\/script|\/\*|\/\/|\b(?:if|else|for|while|switch|case|default|return|continue|break|throw)\b/i',
        self::ASIDE => '/-->|<\?(?!xml)(?:php\b|=)?/i',
        'style' => '/<\/style|<\?(?!xml)(?:php\b|=)?/i',
    ];

    private const REMARKS = ['/*', '//', '#', '<!--', '{#', '{{--', '{{!--'];

    private const LEAVES = ['return', 'exit', 'die', 'continue', 'break', 'throw', 'wp_die', 'abort'];

    /** Tags of a template that decide, in Twig, Liquid and the like. */
    private const DECIDES = '/^(?:if|ifequal|unless|for|case|switch|foreach|block|macro)$/';

    /** The most of a block's first line, or of a condition, that is kept as it is. */
    private const KEPT = 400;

    /** Deeper than this, or with more to stop at, is no page anybody wrote. */
    private const DEEPEST = 200;
    private const STEPS = 300_000;

    /** So many of the conditions above a place that leave are kept as they are. */
    private const ABOVE = 20;

    /** @var list<array{end: string, says: string, if: bool, leaves: bool, after: list<string>, from: int, deep: int, last: string, case: string, over: bool, asked: ?array{word: string, from: int, deep: int}}> */
    private array $open = [];

    /** @var list<array{string, int}> what the reader is in, innermost last, and how many blocks were open when it came in */
    private array $in;

    private int $deep = 0;

    /** @var ?array{word: string, from: int, deep: int} a condition whose brackets are still open */
    private ?array $asked = null;

    /** @var array<string, int> where the next of these marks is */
    private array $next = [];

    /** @var array<string, int> up to where a mark that opens something is not looked at, because nothing closes it */
    private array $dead = [];

    /** Up to where the last label of a case was read. */
    private int $label = -1;

    private function __construct(private readonly string $text, string $in, private readonly string $remarks)
    {
        $this->push('', '', 0, false);
        $this->in = [[$in, 1]];
    }

    /**
     * @param list<int> $places offsets in the text, rising
     * @param string $in 'text' for markup, 'php' or 'script' for code
     * @param string $remarks what begins a remark in the template language of the file: '{#', '{{--' or '{{!--', '' for none
     * @return ?list<array{kind: string, under: list<string>, after: list<string>, head: string, from: int, string: int}> for each
     *         place, with what its own statement says before it, where that begins, and where the string begins that it is
     *         in (-1: in none); null when it could not be read. The first line of a condition is its own, and the ones below
     *         it are those that were not so before an "else"
     */
    public static function at(string $text, array $places, string $in, string $remarks = ''): ?array
    {
        return (new self($text, $in, $remarks))->read($places);
    }

    /**
     * @param list<int> $places
     * @return ?list<array{kind: string, under: list<string>, after: list<string>, head: string, from: int, string: int}>
     */
    private function read(array $places): ?array
    {
        $out = [];
        $at = 0;
        $size = strlen($this->text);

        for ($steps = 0; count($out) < count($places); $steps++) {
            $found = preg_match(self::STOPS[$this->now()], $this->text, $m, PREG_OFFSET_CAPTURE, $at);

            if ($found === false || count($this->open) > self::DEEPEST || $steps > self::STEPS) {
                return null;
            }

            [$word, $from] = $found === 1 ? $m[0] : ['', $size + 1];

            // A place before the next stop is under what is open now.
            while (count($out) < count($places) && $places[count($out)] < $from) {
                $out[] = $this->state($this->now(), $places[count($out)]);
            }

            if ($found !== 1) {
                break;
            }

            $code = in_array($this->now(), ['php', 'script'], true);
            $at = $this->step(strtolower($word), $from, $from + strlen($word));

            // One inside what was just read in one go: a string, a remark, a tag of a template.
            while (count($out) < count($places) && $places[count($out)] < $at) {
                $aside = in_array($word, self::REMARKS, true);
                $out[] = $this->state($aside ? self::ASIDE : self::CODE, $code ? $from : 0, $code && !$aside ? $from : -1);
            }
        }

        return $out;
    }

    private function now(): string
    {
        return $this->in[count($this->in) - 1][0];
    }

    /** @return array{kind: string, under: list<string>, after: list<string>, head: string, from: int, string: int} */
    private function state(string $in, int $place, int $string = -1): array
    {
        $under = [];
        $after = [];

        foreach ($this->open as $one) {
            foreach ([$one['says'], $one['case']] as $says) {
                $says === '' || $under[] = $says;
            }

            array_push($after, ...$one['after']);
        }

        $kind = match ($in) {
            self::TEXT => self::TEXT,
            self::ASIDE, 'style' => self::ASIDE,
            default => self::CODE,
        };

        [$from, $head] = $kind === self::CODE ? $this->head($place) : [0, ''];

        return ['kind' => $kind, 'under' => $under, 'after' => $after, 'head' => $head, 'from' => $from, 'string' => $string];
    }

    /**
     * What the statement a place stands in says before it, from the last comma that is not between brackets.
     *
     * @return array{int, string} where that begins, and what it says
     */
    private function head(int $place): array
    {
        $from = max($this->open[count($this->open) - 1]['from'], $place - 2000);

        if ($from >= $place || preg_match_all('/\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"|[^\'"()\[\],]++|./s', substr($this->text, $from, $place - $from), $m) === false) {
            return [0, ''];
        }

        $says = [];
        $deep = 0;
        $from = $place;

        foreach (array_reverse($m[0]) as $one) {
            $deep += $one === ')' || $one === ']' ? 1 : ($one === '(' || $one === '[' ? -1 : 0);

            if ($one === ',' && $deep <= 0) {
                break;
            }

            $from -= strlen($one);
            // Markup in a string of its own is another line of the page.
            $says[] = strlen($one) > 1 && ($one[0] === "'" || $one[0] === '"') && str_contains($one, '<') ? "''" : $one;
        }

        return [$from, self::squash(implode('', array_reverse($says)))];
    }

    /** Take one stop, and say where to read on. */
    private function step(string $word, int $from, int $to): int
    {
        if (str_starts_with($word, '<?')) {
            $this->enter('php');
            $this->fresh($to);

            return $to;
        }

        return match ($this->now()) {
            self::TEXT => $this->markup($word, $from, $to),
            self::ASIDE, 'style' => $this->leave($to),
            default => $this->code($word, $from, $to),
        };
    }

    private function enter(string $in): void
    {
        $this->in[] = [$in, count($this->open)];
    }

    private function leave(int $to): int
    {
        if (count($this->in) > 1) {
            [$in, $open] = array_pop($this->in);

            // What a script left open ends with it. PHP goes on after the markup in between.
            while ($in === 'script' && count($this->open) > $open) {
                $this->drop();
            }
        }

        return $to;
    }

    // ------------------------------------------------------------- markup --

    private function markup(string $word, int $from, int $to): int
    {
        if ($word === '<!--' || $word === '<style') {
            $this->enter($word === '<style' ? 'style' : self::ASIDE);

            return $to;
        }

        if ($word === '<script') {
            $this->enter('script');

            // Its own tag is no code. One with code in it is read as far as that.
            $end = $to + strcspn($this->text, '><', $to);
            $this->fresh($end + 1);

            return $end;
        }

        if ($word === '{#' || strlen($word) > 3 && str_ends_with($word, '--')) {
            // In any other file these are words of the page, and what is between them is live.
            $close = $word === '{#' ? '#}' : '--}}';
            $end = $word === $this->remarks ? $this->closing($close, $to) : null;

            return $end === null ? $to : $end + strlen($close);
        }

        if ($word === '{%' || $word === '{{') {
            $end = $this->closing($word === '{%' ? '%}' : '}}', $to);

            if ($end === null) {
                return $to;
            }

            $tag = trim(substr($this->text, $to, $end - $to), " \t\r\n-~");
            $word === '{%' ? $this->tag($tag) : $this->handlebars($tag);

            return $end + 2;
        }

        if ($word[0] === '{') {
            $end = $this->stop('/[}\r\n]/', $to) ?? strlen($this->text);

            if (($this->text[$end] ?? '') !== '}') {
                return $to;
            }

            $this->template(ltrim($word, '{/#:'), $word[1] === '/', substr($this->text, $from + 1, $end - $from - 1), '{');

            return $end + 1;
        }

        // Blade: the word, and what it asks between brackets.
        $name = substr($word, 1);
        $end = preg_match('/\G\s*(\((?:[^()\'"]++|\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"|(?1))*+\))/s', substr($this->text, $to, 2000), $m) === 1 ? $to + strlen($m[0]) : $to;
        $ends = str_starts_with($name, 'end');
        $bare = in_array($name, ['else', 'default', 'auth', 'guest', 'production'], true);

        if ($ends || $bare || $end > $to) {
            $this->template($ends ? substr($name, 3) : $name, $ends, substr($this->text, $from, $end - $from), '@');
        }

        return $end;
    }

    /** Twig, Liquid, Jinja: the words between {% and %}. */
    private function tag(string $tag): void
    {
        $name = strtolower(substr($tag, 0, strcspn($tag, " \t\r\n(")));
        $ends = str_starts_with($name, 'end');
        $name = $ends ? substr($name, 3) : $name;

        // A block with its words in the same tag has no end of its own: {% block title 'Hello' %}.
        if ($name !== 'block' || $ends || preg_match('/^block\s+\w+$/i', $tag) === 1) {
            $this->template($name, $ends, $tag, '%');
        }
    }

    private function handlebars(string $tag): void
    {
        $first = $tag[0] ?? '';

        if ($first === '#' || $first === '^') {
            $this->push('{{', self::squash($tag), 0, true);
        } elseif ($first === '/') {
            $this->close('{{');
        } elseif (str_starts_with($tag, 'else')) {
            $this->turn('{{', $tag);
        }
    }

    private function template(string $name, bool $ends, string $says, string $of): void
    {
        if ($ends) {
            $this->close($of . $name);
        } elseif (in_array($name, ['else', 'elseif', 'elsif', 'elif', 'when', 'case', 'default'], true) && !($of === '%' && $name === 'case')) {
            $this->turn($of, $says);
        } elseif ($of !== '%' || preg_match(self::DECIDES, $name) === 1) {
            $this->push($of . $name, self::squash($says), 0, true);
        }
    }

    /** The other half of the innermost condition of a template. */
    private function turn(string $of, string $says): void
    {
        for ($i = count($this->open) - 1; $i > 0; $i--) {
            if (str_starts_with($this->open[$i]['end'], $of)) {
                $this->open[$i]['case'] = self::squash($says);

                return;
            }
        }
    }

    // --------------------------------------------------------------- code --

    private function code(string $word, int $from, int $to): int
    {
        if ($word === "'" || $word === '"' || $word === '`') {
            return $this->string($word, $to);
        }

        if ($word === '/*') {
            $end = $this->closing('*/', $to);
            // The markup around a script does not know its remarks: the script ends all the same, and PHP runs.
            $out = $this->now() === 'script' ? $this->stop('~</script|<\?(?!xml)~i', $to) : null;

            return $out !== null && ($end === null || $out < $end) ? $this->aside($from, $out) : ($end === null ? $to : $this->aside($from, $end + 2));
        }

        if ($word === '//' || $word === '#') {
            // "https://" is no remark, and in a script "#" is not one either.
            if ($word === '//' && ($this->text[$from - 1] ?? '') === ':') {
                return $to;
            }

            return $this->aside($from, $this->stop($this->now() === 'php' ? '/[\r\n]|\?>/' : '~[\r\n]|</script|<\?(?!xml)~i', $to) ?? strlen($this->text));
        }

        if ($word === '<<<') {
            if (preg_match('/\G[ \t]*["\']?(\w{1,60})["\']?\r?\n/', $this->text, $m, 0, $to) !== 1 || isset($this->dead['<<<'])) {
                return $to;
            }

            if (preg_match('/^[ \t]*' . $m[1] . '\b/m', $this->text, $end, PREG_OFFSET_CAPTURE, $to + strlen($m[0])) !== 1) {
                $this->dead['<<<'] = strlen($this->text);

                return $to;
            }

            return $end[0][1] + strlen($end[0][0]);
        }

        if ($word === '?>' || $word === '</script') {
            // A statement ends where its code ends.
            $this->ended($to);

            return $this->leave($to);
        }

        if (preg_match('/^\w/', $word) === 1) {
            // $if, ->if, ::if and if: in an object are names.
            $before = $this->text[$from - 1] ?? '';

            return $before === '$' || $before === '>' || $before === '.' || ($before === ':' && ($this->text[$from - 2] ?? '') === ':') ? $to : $this->word($word, $from, $to);
        }

        return $this->mark($word, $from, $to);
    }

    /** Past a remark. One above a statement is no part of it. */
    private function aside(int $from, int $to): int
    {
        $begins = $this->open[count($this->open) - 1]['from'];

        if ($begins + strspn($this->text, " \t\r\n", $begins, max(0, $from - $begins)) === $from) {
            $this->fresh($to);
        }

        return $to;
    }

    private function mark(string $mark, int $from, int $to): int
    {
        $top = count($this->open) - 1;

        if ($mark === '(' || $mark === '[') {
            $this->deep++;
        } elseif ($mark === ')' || $mark === ']') {
            $this->deep = max($this->open[$top]['deep'], $this->deep - 1);

            if ($this->asked !== null && $mark === ')' && $this->deep <= $this->asked['deep']) {
                $asked = $this->asked;
                $this->asked = null;

                return $this->begins(self::squash(substr($this->text, $asked['from'], $to - $asked['from'])), $asked['word'], $to);
            }
        } elseif ($mark === ',') {
            $this->deep === $this->open[$top]['deep'] && $this->fresh($to);
        } elseif ($mark === ';') {
            // The two in for (;;) end nothing.
            $this->asked === null && $this->ended($to);
        } elseif ($mark === '{') {
            $head = $this->open[$top]['from'];
            $this->push('}', self::squash(substr($this->text, max($head, $from - self::KEPT), $from - max($head, $from - self::KEPT))), $to, false);
        } else {
            $this->close('}');
            // An object or a function between brackets: the statement around it goes on.
            $this->deep <= $this->open[count($this->open) - 1]['deep'] ? $this->ended($to) : $this->fresh($to);
        }

        return $to;
    }

    private function word(string $word, int $from, int $to): int
    {
        $top = count($this->open) - 1;

        if (in_array($word, self::LEAVES, true)) {
            $tried = false;

            for ($i = $top; $i >= 0; $i--) {
                $one = $this->open[$i];

                if (preg_match('/^(?:if|else)/i', $one['says']) === 1) {
                    $this->open[$i]['leaves'] = true;
                    break;
                }

                if ($one['case'] !== '') {
                    // What this case does ends here, and the others are reached as before. Out of a try it only may: its catch goes on.
                    if (!$tried) {
                        $this->open[$i]['over'] = true;
                    } elseif (!$one['over']) {
                        $this->open[$i]['case'] = self::short($one['case'] . ' ' . $word);
                    }

                    break;
                }

                $tried = $tried || strcasecmp($one['says'], 'try') === 0;

                // These two leave a loop, and what follows the loop is reached as before.
                $loop = $word === 'break' || $word === 'continue';
                // Nothing more of this block is reached. A try or a bare block takes the one around it along, a function does not.
                $loop || $this->after($i, $word);

                if ($one['if'] || preg_match($loop ? '/^(?:try|finally)?$/i' : '/^(?:try|finally|do)?$/i', $one['says']) !== 1) {
                    break;
                }
            }

            return $to;
        }

        if (str_starts_with($word, 'end')) {
            $this->close($word);
            $this->ended($to);

            return $to;
        }

        if ($word === 'case' || $word === 'default') {
            // Read once, however many of these words stand in it.
            if ($from < $this->label) {
                return $to;
            }

            // A::B and 'a:b' go on.
            preg_match('/\G(?:[^:;{}"\'\r\n]++|::|"(?:[^"\\\\\r\n]++|\\\\.)*+"|\'(?:[^\'\\\\\r\n]++|\\\\.)*+\')*+/', $this->text, $m, 0, $to);
            $end = $this->label = $to + strlen($m[0] ?? '');

            if (($this->text[$end] ?? '') === ':') {
                // One label under another, or one whose code goes on into the next: both lead here.
                $says = self::squash(substr($this->text, $from, $end - $from));
                $this->open[$top]['case'] = $this->open[$top]['over'] ? $says : self::short(ltrim($this->open[$top]['case'] . ' ' . $says));
                $this->open[$top]['over'] = false;
                $this->fresh($end + 1);
            }

            return $to;
        }

        if ($word === 'else') {
            // else if (...): its own condition comes next.
            return preg_match('/\G\s*if\b/i', $this->text, $m, 0, $to) === 1 ? $to : $this->begins('', 'else', $to);
        }

        // while (...); of a do has nothing under it, and that is seen where its brackets end.
        if ($this->asked === null && preg_match('/\G\s*\(/', $this->text, $m, 0, $to) === 1) {
            $this->asked = ['word' => $word, 'from' => $from, 'deep' => $this->deep];
        }

        return $to;
    }

    /** What the condition before an "else" said. One that ends with a word is still open there. */
    private function otherwise(bool $still): string
    {
        $top = count($this->open) - 1;

        if ($still && $this->open[$top]['end'] === 'endif') {
            $said = $this->open[$top]['says'];
            $this->close('endif');

            return $said;
        }

        return $this->open[$top]['last'];
    }

    /** A condition is complete: under it is a block, everything up to its end word, or one statement. */
    private function begins(string $says, string $word, int $to): int
    {
        $next = $to + strspn($this->text, " \t\r\n", $to);
        $mark = $this->text[$next] ?? '';

        if ($word === 'elseif' || $word === 'else' || ($word === 'if' && $this->follows())) {
            $says = ($word === 'else' ? 'else' : $says) . "\n" . self::squash('not ' . $this->otherwise($mark === ':'));
            $word = 'if';
        }

        if ($mark === '{') {
            $this->push('}', $says, $next + 1, true);

            return $next + 1;
        }

        if ($mark === ':' && $this->now() === 'php') {
            $this->push('end' . $word, $says, $next + 1, true);

            return $next + 1;
        }

        if ($mark !== ';') {
            $this->push(';', $says, $to, true);
        }

        return $to;
    }

    /** Whether this "if (...)" comes after an else. */
    private function follows(): bool
    {
        return preg_match('/\G\s*else\b/i', $this->text, $m, 0, $this->open[count($this->open) - 1]['from']) === 1;
    }

    // ------------------------------------------------------------- blocks --

    private function push(string $end, string $says, int $from, bool $if): void
    {
        $this->open[] = ['end' => $end, 'says' => $says, 'if' => $if, 'leaves' => false, 'after' => [], 'from' => $from, 'deep' => $this->deep, 'last' => '', 'case' => '', 'over' => false, 'asked' => $this->asked];
        $this->asked = null;
    }

    /** Close the innermost block that ends so, with everything left open in it. */
    private function close(string $end): void
    {
        // A brace too many in a script ends nothing around the script.
        $least = $this->now() === 'script' ? $this->in[count($this->in) - 1][1] : 1;

        for ($i = count($this->open) - 1; $i >= $least && $this->open[$i]['end'] !== $end; $i--) {
            // Nor does one end a block of the template around it.
            if ($end === '}' && $this->open[$i]['end'] !== ';') {
                return;
            }
        }

        while ($i >= $least && count($this->open) > $i) {
            $this->drop();
        }
    }

    private function drop(): void
    {
        $one = array_pop($this->open);
        $top = count($this->open) - 1;
        $this->deep = $one['deep'];
        // A function in a condition ended, and the condition goes on.
        $this->asked = $one['asked'];

        if ($one['if']) {
            $this->open[$top]['last'] = $one['says'];

            // What comes after it is reached only when it was not so.
            if ($one['leaves']) {
                $this->after($top, $one['says']);
            }
        }
    }

    /** The rest of a block is reached only when this was not so. */
    private function after(int $block, string $says): void
    {
        $after = &$this->open[$block]['after'];
        count($after) < self::ABOVE ? $after[] = $says : $after[self::ABOVE - 1] = sha1($after[self::ABOVE - 1] . $says);
    }

    /** A statement ended here, and with it a condition over that one statement. */
    private function ended(int $to): void
    {
        while (($this->open[count($this->open) - 1]['end']) === ';') {
            $this->drop();
        }

        $this->deep = $this->open[count($this->open) - 1]['deep'];
        $this->fresh($to);
    }

    /** The next statement begins here. */
    private function fresh(int $to): void
    {
        $this->open[count($this->open) - 1]['from'] = $to;
    }

    // -------------------------------------------------------------- reading --

    /** Past a string. One that nothing closes is none: an apostrophe in words, or a broken file. */
    private function string(string $quote, int $to): int
    {
        if (($this->dead[$quote] ?? 0) > $to) {
            return $to;
        }

        // In a script only `these` go over more than one line.
        $line = $this->now() === 'script' && $quote !== '`' ? '\r\n' : '';

        if (preg_match('/\G(?:[^' . $quote . '\\\\' . $line . ']++|\\\\.)*+' . $quote . '/s', $this->text, $m, 0, $to) === 1) {
            return $to + strlen($m[0]);
        }

        $this->dead[$quote] = $line === '' ? strlen($this->text) : $to + strcspn($this->text, "\r\n", $to);

        return $to;
    }

    /** Where the first of these is from here on. Looked for once, however many marks stand before it. */
    private function stop(string $marks, int $to): ?int
    {
        if (isset($this->dead[$marks]) || ($this->next[$marks] ?? -1) >= $to) {
            return $this->next[$marks] ?? null;
        }

        if (preg_match($marks, $this->text, $m, PREG_OFFSET_CAPTURE, $to) === 1) {
            return $this->next[$marks] = $m[0][1];
        }

        unset($this->next[$marks]);

        $this->dead[$marks] = strlen($this->text);

        return null;
    }

    private function closing(string $mark, int $to): ?int
    {
        if (isset($this->dead[$mark])) {
            return null;
        }

        $end = strpos($this->text, $mark, $to);

        if ($end === false) {
            $this->dead[$mark] = strlen($this->text);

            return null;
        }

        return $end;
    }

    /** In one line. A long one keeps its beginning, and a sign of what the rest says. */
    private static function squash(string $says): string
    {
        return self::short(trim((string) preg_replace('/\s+/', ' ', $says), ' ,'));
    }

    private static function short(string $says): string
    {
        return strlen($says) <= self::KEPT ? $says : substr($says, 0, self::KEPT) . ' #' . substr(sha1($says), 0, 12);
    }
}
