<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * The tags of a template that are the page's own markup, with where each of their attributes is.
 *
 * A change made by hand writes a person's words into a tag. A tag that a PHP or template string
 * prints, or a script, or another tag's attribute, is not markup: the quotes of the new words
 * would end the string, and the words could run as code. So the file is read the way PHP reads it
 * (its own tokenizer) and then as HTML from the start. What cannot be read for certain is left
 * out, and the change is left to the AI: leaving a tag out is safe, a wrong one is not.
 */
final class PlainMarkup
{
    /** Elements whose inside is text, not tags. */
    private const RAW = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /** Elements with no inside. */
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    /** Elements whose closing tag may be left out. */
    private const OPTIONAL = ['li', 'p', 'dt', 'dd', 'option', 'optgroup', 'tr', 'td', 'th', 'thead', 'tbody', 'tfoot', 'colgroup', 'rt', 'rp'];

    /**
     * Each attribute: 'at' where its name starts, 'from' and 'to' its value, 'end' past the value
     * and its quote, 'quote' the quote or ''. 'mixed' when template code prints in the tag
     * outside an attribute's value, so there may be attributes that are not listed.
     *
     * @return list<array{name: string, offset: int, length: int, mixed: bool, attributes: array<string, array{at: int, from: int, to: int, end: int, quote: string}>}>
     */
    public static function tags(string $bytes, string $path = ''): array
    {
        $mask = self::mask($bytes, $path);

        if ($mask === null) {
            return [];
        }

        $tags = [];
        $at = 0;

        while (($at = strpos($mask, '<', $at)) !== false) {
            if (substr_compare($mask, '<!--', $at, 4) === 0) {
                $end = strpos($mask, '-->', $at + 4);
            } elseif (preg_match('#\G<[a-z][^\s/><"\'=\0]*#i', $mask, $m, 0, $at) === 1) {
                $tag = self::tag($mask, $at, $m[0]);

                // Not HTML that can be followed: nothing after this is certain.
                if ($tag === null) {
                    break;
                }

                $tags[] = $tag;
                $at += $tag['length'];

                if (!in_array($tag['name'], self::RAW, true)) {
                    continue;
                }

                $end = stripos($mask, '</' . $tag['name'], $at);
            } else {
                $at++;

                continue;
            }

            if ($end === false) {
                break;
            }

            $at = $end + 1;
        }

        return $tags;
    }

    /**
     * The elements of a template whose start and end are both written out in it, in the order
     * they start. 'open' is where the opening tag ends, 'close' where the closing one starts,
     * 'parent' the start of the element it is in (-1 for none).
     *
     * One that template code opens twice, or that another file closes, is left out, and so is
     * everything around it: cutting there would break the page.
     *
     * @return list<array{name: string, start: int, open: int, close: int, end: int, parent: int}>
     */
    public static function elements(string $bytes, string $path = ''): array
    {
        $mask = self::mask($bytes, $path);

        if ($mask === null) {
            return [];
        }

        $tags = array_column(self::tags($bytes, $path), null, 'offset');
        $found = [];
        $stack = [];
        $at = 0;

        while (($at = strpos($mask, '<', $at)) !== false) {
            if (substr_compare($mask, '<!--', $at, 4) === 0) {
                $end = strpos($mask, '-->', $at + 4);

                if ($end === false) {
                    break;
                }

                $at = $end + 3;
            } elseif (isset($tags[$at])) {
                $tag = $tags[$at];
                $open = $at + $tag['length'];
                $one = [
                    'name' => $tag['name'],
                    'start' => $at,
                    'open' => $open,
                    'close' => $open,
                    'end' => $open,
                    'parent' => $stack === [] ? -1 : $stack[count($stack) - 1]['start'],
                ];
                $drawing = array_filter($stack, static fn (array $in): bool => in_array($in['name'], ['svg', 'math'], true)) !== []
                    || in_array($tag['name'], ['svg', 'math'], true);

                if (in_array($tag['name'], self::VOID, true) || ($drawing && $mask[$open - 2] === '/')) {
                    $found[] = $one;
                    $at = $open;
                } elseif (in_array($tag['name'], self::RAW, true)) {
                    $close = stripos($mask, '</' . $tag['name'], $open);
                    $end = $close === false ? false : strpos($mask, '>', $close);

                    if ($close === false || $end === false) {
                        break;
                    }

                    $found[] = ['close' => $close, 'end' => $end + 1] + $one;
                    $at = $end + 1;
                } else {
                    $stack[] = $one + ['sound' => true];
                    $at = $open;
                }
            } elseif (preg_match('#\G</([a-z][^\s/>\0]*)\s*>#i', $mask, $m, 0, $at) === 1) {
                self::closed($stack, $found, strtolower($m[1]), $at, $at + strlen($m[0]));
                $at += strlen($m[0]);
            } elseif (preg_match('#\G</?[a-z]#i', $mask, $m, 0, $at) === 1) {
                // A tag that cannot be followed: nothing after this is certain.
                break;
            } else {
                $at++;
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $found;
    }

    /**
     * A closing tag: the element it ends, when that is the one that is open.
     *
     * @param list<array<string, mixed>> $stack
     * @param list<array<string, mixed>> $found
     */
    private static function closed(array &$stack, array &$found, string $name, int $at, int $end): void
    {
        $match = null;

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            if ($stack[$i]['name'] === $name) {
                $match = $i;
                break;
            }
        }

        // Closes something opened elsewhere (or in the other half of an "if"): whatever is
        // open here does not end where it seems to.
        if ($match === null) {
            foreach ($stack as $i => $one) {
                $stack[$i]['sound'] = false;
            }

            return;
        }

        $sound = $stack[$match]['sound'];

        for ($i = count($stack) - 1; $i > $match; $i--) {
            $sound = $sound && in_array($stack[$i]['name'], self::OPTIONAL, true);
        }

        $one = $stack[$match];
        $stack = array_slice($stack, 0, $match);

        if (!$sound) {
            foreach ($stack as $i => $outer) {
                $stack[$i]['sound'] = false;
            }

            return;
        }

        unset($one['sound']);
        $found[] = ['close' => $at, 'end' => $end] + $one;
    }

    /** Whether some bytes are written out in the file, with no template code in them. */
    public static function isPlain(string $bytes, int $from, int $length, string $path = ''): bool
    {
        $mask = self::mask($bytes, $path);

        return $mask !== null && substr($mask, $from, $length) === substr($bytes, $from, $length);
    }

    /**
     * The same file with every byte of PHP and template code as a NUL. Null when the file is not
     * one whose code can be told from its markup.
     */
    public static function mask(string $bytes, string $path): ?string
    {
        // A script or data that a template prints; Blade and October sections, which are not read here.
        if (
            preg_match('/\.(?:js|css|json|xml|txt|csv|blade)\.[a-z]+$/i', $path) === 1 || str_contains($bytes, "\0")
            || preg_match('/^==\s*$/m', $bytes) === 1
        ) {
            return null;
        }

        $mask = '';

        foreach (@token_get_all($bytes) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $mask .= is_array($token) && $token[0] === T_INLINE_HTML ? $text : str_repeat("\0", strlen($text));
        }

        // A short tag this PHP does not read as code, but the site's may.
        if (strlen($mask) !== strlen($bytes) || preg_match('/<\?(?!xml\b)/i', $mask) === 1) {
            return null;
        }

        $code = [
            '/\{\{--.*?--\}\}/s',
            '/\{#.*?#\}/s',
            '/\{%-?\s*(schema|javascript|stylesheet|comment|verbatim|raw)\b.*?\{%-?\s*end\1\s*-?%\}/s',
            '/\{%.*?%\}/s',
            '/\{!!.*?!!\}/s',
            '/\{\{.*?\}\}\}?/s',
        ];

        if (preg_match('/\.tpl$/i', $path) === 1) {
            $code[] = '/\{[^{}\s][^{}]*\}/';
        }

        $mask = preg_replace_callback($code, static fn (array $m): string => str_repeat("\0", strlen($m[0])), $mask);

        return is_string($mask) && strlen($mask) === strlen($bytes) ? $mask : null;
    }

    /**
     * One opening tag. Null when it is not written as one.
     *
     * @return array{name: string, offset: int, length: int, mixed: bool, attributes: array<string, array{at: int, from: int, to: int, end: int, quote: string}>}|null
     */
    private static function tag(string $mask, int $offset, string $open): ?array
    {
        $size = strlen($mask);
        $at = $offset + strlen($open);
        $mixed = ($mask[$at] ?? '') === "\0";
        $attributes = [];

        while (true) {
            $gap = strspn($mask, " \t\r\n\f/\0", $at);
            $mixed = $mixed || str_contains(substr($mask, $at, $gap), "\0");
            $at += $gap;

            if ($at >= $size) {
                return null;
            }

            if ($mask[$at] === '>') {
                return [
                    'name' => strtolower(substr($open, 1)),
                    'offset' => $offset,
                    'length' => $at + 1 - $offset,
                    'mixed' => $mixed,
                    'attributes' => $attributes,
                ];
            }

            $start = $at;
            $at += strcspn($mask, " \t\r\n\f/>\"'<=\0", $at);

            if ($at === $start) {
                return null;
            }

            $name = strtolower(substr($mask, $start, $at - $start));
            $after = $at + strspn($mask, " \t\r\n\f", $at);
            $attribute = ['at' => $start, 'from' => $at, 'to' => $at, 'end' => $at, 'quote' => ''];

            if (($mask[$after] ?? '') === '=') {
                $at = $after + 1;
                $at += strspn($mask, " \t\r\n\f", $at);
                $quote = $mask[$at] ?? '';

                if ($quote === '"' || $quote === "'") {
                    $close = strpos($mask, $quote, $at + 1);

                    if ($close === false) {
                        return null;
                    }

                    $attribute = ['from' => $at + 1, 'to' => $close, 'end' => $close + 1, 'quote' => $quote] + $attribute;
                } else {
                    $close = $at + strcspn($mask, " \t\r\n\f>\"'<", $at);
                    $attribute = ['from' => $at, 'to' => $close, 'end' => $close] + $attribute;
                }

                $at = $attribute['end'];
            } elseif (($mask[$at] ?? '') === "\0") {
                // Code prints the rest of this attribute's name.
                $mixed = true;
            }

            // A browser reads the first of two attributes with one name.
            $attributes[$name] ??= $attribute;
        }
    }
}
