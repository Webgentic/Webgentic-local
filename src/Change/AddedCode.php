<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * The elements a change adds to a page (script, meta, link, noscript), read with an HTML parser,
 * and the same elements looked for in a page a visitor gets. Nothing is compared as loose words:
 * an element is a tag name, its attributes and, inside a script or noscript, its text.
 */
final class AddedCode
{
    /** Files whose bytes can hold markup that reaches a page. */
    private const HELD_IN = '/\.(?:php|phtml|inc|module|theme|html?|twig|tpl)$/i';

    private const TAGS = ['script', 'meta', 'link', 'noscript'];

    /**
     * What a change adds, from every file it alters, as it was and as it is.
     *
     * @param list<array{path: string, before: ?string, after: ?string}> $files
     * @return array{elements: list<array{tag: string, attrs: array<string, string>, text: string}>, unreadable: bool, alone: bool}
     *         unreadable when something added cannot be read whole; alone when these elements are all the change does
     */
    public static function of(array $files): array
    {
        $old = $new = $oldPieces = $newPieces = [];
        $alone = $files !== [];

        foreach ($files as $file) {
            $alone = $alone && self::onlyAdds($file['path'], $file['before'], $file['after']);

            if (preg_match(self::HELD_IN, $file['path']) !== 1) {
                continue;
            }

            foreach ([[$file['before'], &$old, &$oldPieces], [$file['after'], &$new, &$newPieces]] as [$bytes, &$into, &$pieces]) {
                foreach (self::chunks((string) $bytes) as $chunk) {
                    [$whole, $cut] = self::split($chunk);

                    foreach ($whole as $source) {
                        if (!class_exists(\DOMDocument::class)) {
                            $pieces[] = $source;
                        }

                        foreach (self::elements($source) as $element) {
                            // A value a template fills in is not known here.
                            if (preg_match('/\{\{|\{%|<\?/', implode(' ', $element['attrs']) . ' ' . $element['text']) === 1) {
                                $pieces[] = $source;
                            } else {
                                $into[] = $element;
                            }
                        }
                    }

                    array_push($pieces, ...$cut);
                }
            }

            unset($into, $pieces);
        }

        return [
            'elements' => self::without($new, $old),
            'unreadable' => self::without($newPieces, $oldPieces) !== [] || self::printsByCall($files),
            'alone' => $alone,
        ];
    }

    /**
     * The elements of a page, or of one piece of markup. What stands in a comment, a template, a
     * noscript or a text box is not an element of the page.
     *
     * @return list<array{tag: string, attrs: array<string, string>, text: string}>
     */
    public static function elements(string $html): array
    {
        if (trim($html) === '' || !class_exists(\DOMDocument::class)) {
            return [];
        }

        $document = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $found = [];

        // One query for the four names: walking every element by name takes the square of their number.
        $wanted = '//*[self::' . implode(' or self::', self::TAGS) . ']';

        foreach ((new \DOMXPath($document))->query($wanted) ?: [] as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($node->nodeName);

            for ($up = $node->parentNode; $up !== null; $up = $up->parentNode) {
                if (in_array(strtolower($up->nodeName), ['template', 'noscript', 'textarea'], true)) {
                    continue 2;
                }
            }

            $element = ['tag' => $tag, 'attrs' => self::attributes($node), 'text' => ''];

            if ($tag === 'script') {
                $element['text'] = self::folded($node->textContent);
            } elseif ($tag === 'noscript') {
                foreach ($node->getElementsByTagName('*') as $inner) {
                    $element['text'] .= '<' . strtolower($inner->nodeName) . ' ' . json_encode(self::attributes($inner)) . '>';
                }

                $element['text'] .= self::folded($node->textContent);
            }

            if ($element['attrs'] !== [] || $element['text'] !== '') {
                $found[] = $element;
            }
        }

        return $found;
    }

    /**
     * Is this added element on the page: the same name and text, and every attribute it was given.
     *
     * @param array{tag: string, attrs: array<string, string>, text: string} $wanted
     * @param list<array{tag: string, attrs: array<string, string>, text: string}> $page
     */
    public static function on(array $wanted, array $page): bool
    {
        foreach ($page as $element) {
            // A type can stop a script from running, so it must be the one the change gave, or none.
            if (
                $element['tag'] === $wanted['tag'] && $element['text'] === $wanted['text']
                && ($element['attrs']['type'] ?? null) === ($wanted['attrs']['type'] ?? null)
                && array_diff_assoc($wanted['attrs'], $element['attrs']) === []
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private static function attributes(\DOMElement $node): array
    {
        $attrs = [];

        foreach ($node->attributes ?? [] as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = trim((string) $attribute->nodeValue);
            $attrs[$name] = strcasecmp($value, $name) === 0 ? '' : $value;
        }

        ksort($attrs);

        return $attrs;
    }

    private static function folded(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @param list<mixed> $new
     * @param list<mixed> $old
     * @return list<mixed> what the new side has more of
     */
    private static function without(array $new, array $old): array
    {
        $old = array_map(serialize(...), $old);
        $more = [];

        foreach ($new as $one) {
            $at = array_search(serialize($one), $old, true);

            if ($at === false) {
                $more[] = $one;
            } else {
                unset($old[$at]);
            }
        }

        return $more;
    }

    /**
     * The runs of markup a file holds: what is outside PHP, and each string of it. A PHP comment
     * is neither.
     *
     * @return list<string>
     */
    private static function chunks(string $bytes): array
    {
        $chunks = [];
        $outside = '';

        foreach (@token_get_all($bytes) as $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $outside .= $token[1];

                continue;
            }

            $chunks[] = $outside;
            $outside = '';

            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $quote = $token[1][0] === 'b' ? $token[1][1] : $token[1][0];
                $inner = substr($token[1], strpos($token[1], $quote) + 1, -1);
                $chunks[] = $quote === "'" ? strtr($inner, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($inner);
            } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $chunks[] = stripcslashes($token[1]);
            }
        }

        $chunks[] = $outside;

        return array_values(array_filter($chunks, static fn (string $one): bool => str_contains($one, '<')));
    }

    /**
     * @return array{0: list<string>, 1: list<string>} the elements written out whole, and the beginnings of the others
     */
    private static function split(string $chunk): array
    {
        $whole = $cut = [];
        $at = 0;

        // A comment and a template are passed over where they come first; inside a script they are its own text.
        while (preg_match('#<!--.*?-->|<template\b.*?</template\s*>|<(script|meta|link|noscript)(?![a-z0-9-])#is', $chunk, $open, PREG_OFFSET_CAPTURE, $at) === 1) {
            $start = $open[0][1];
            $at = $start + strlen($open[0][0]);

            if (!isset($open[1])) {
                continue;
            }

            $tag = strtolower($open[1][0]);
            $end = null;

            if (preg_match('/\G(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>/', $chunk, $rest, 0, $at) === 1) {
                $end = $at + strlen($rest[0]);

                if ($tag === 'script' || $tag === 'noscript') {
                    $end = preg_match('#</' . $tag . '\s*>#i', $chunk, $close, PREG_OFFSET_CAPTURE, $end) === 1 ? $close[0][1] + strlen($close[0][0]) : null;
                }
            }

            if ($end === null) {
                $cut[] = substr($chunk, $start, 300);
            } else {
                $whole[] = substr($chunk, $start, $end - $start);
                $at = $end;
            }
        }

        return [$whole, $cut];
    }

    /**
     * A call that has the CMS write a script tag itself: the element is nowhere in the change.
     *
     * @param list<array{path: string, before: ?string, after: ?string}> $files
     */
    private static function printsByCall(array $files): bool
    {
        $count = static fn (?string $bytes): int => (int) preg_match_all('/\bwp_(?:enqueue_script|add_inline_script|print_script_tag|print_inline_script_tag)\s*\(/', (string) $bytes);

        foreach ($files as $file) {
            if ($count($file['after']) > $count($file['before'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a file only gained elements and what prints them. What is allowed is named here;
     * anything else, a line taken away, a second place, a style, is more than that.
     */
    private static function onlyAdds(string $path, ?string $before, ?string $after): bool
    {
        if ($after === null || preg_match(self::HELD_IN, $path) !== 1) {
            return false;
        }

        $lines = static fn (?string $bytes): array => array_values(array_filter(array_map('trim', explode("\n", (string) $bytes)), static fn (string $one): bool => $one !== ''));
        $old = $lines($before);
        $new = $lines($after);
        $top = 0;

        while ($top < count($old) && ($new[$top] ?? null) === $old[$top]) {
            $top++;
        }

        $tail = 0;

        while ($top + $tail < count($old) && $top + $tail < count($new) && $old[count($old) - 1 - $tail] === $new[count($new) - 1 - $tail]) {
            $tail++;
        }

        if ($top + $tail < count($old)) {
            return false;
        }

        $added = implode("\n", array_slice($new, $top, count($new) - $top - $tail));

        foreach (self::split($added)[0] as $source) {
            $added = str_replace($source, ' ', $added);
        }

        $left = preg_replace(
            [
                '#<!--.*?-->|/\*.*?\*/|^//[^\n]*#ms',
                '/\badd_action\s*\(\s*([\'"])wp_(?:head|footer|body_open)\1/',
                '/\b(?:static\s+)?function\s*\(\s*\)(?:\s*:\s*void)?/',
                '/<\?php\b|\?>|\becho\b|\\\\n|\b\d+\b|[\'"{}();.,]/',
            ],
            ' ',
            $added
        );

        return $left !== null && trim($left) === '';
    }
}
