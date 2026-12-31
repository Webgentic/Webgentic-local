<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

/**
 * The fonts the site uses, and changing one everywhere it is used. A change waits for review, like
 * the colours in LookTools. Every value that reaches a file is one of the fixed choices below or a
 * font list the site's own stylesheets already hold, so nothing a person or a page sends can be
 * read as code. Part of Handler.
 */
trait FontTools
{
    /** Fonts every computer already has: nothing is downloaded. */
    private const FONT_CHOICES = [
        ['Arial', 'Arial, Helvetica, sans-serif'],
        ['The device\'s own', 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif'],
        ['Verdana', 'Verdana, Geneva, sans-serif'],
        ['Trebuchet', '"Trebuchet MS", "Lucida Grande", Tahoma, sans-serif'],
        ['Georgia', 'Georgia, "Times New Roman", serif'],
        ['Palatino', '"Palatino Linotype", Palatino, "Book Antiqua", serif'],
        ['Times New Roman', '"Times New Roman", Times, serif'],
        ['Courier', '"Courier New", Courier, monospace'],
    ];

    private const FONT_GENERIC = '(?:serif|sans-serif|monospace|system-ui|cursive)';

    /**
     * The font lists the site's stylesheets use, the most used first, and the fonts on offer.
     *
     * @return array<string, mixed>
     */
    private function siteFonts(): array
    {
        $found = $this->fontsInSite()['found'];
        $fonts = [];

        foreach (array_slice($found, 0, 12, true) as $one) {
            $fonts[] = [
                'value' => $one['value'],
                'name' => self::fontName($one['value']),
                'count' => $one['count'],
                'files' => count($one['files']),
                'where' => array_slice(array_keys($one['where']), 0, 3),
            ];
        }

        return ['fonts' => $fonts, 'choices' => $this->fontChoices($fonts)];
    }

    /**
     * The fixed fonts, then the site's own that are not among them.
     *
     * @param list<array<string, mixed>> $fonts
     * @return list<array{value: string, name: string}>
     */
    private function fontChoices(array $fonts): array
    {
        $out = [];

        foreach (self::FONT_CHOICES as [$name, $value]) {
            $out[$value] = ['value' => $value, 'name' => $name];
        }

        $have = array_map(static fn (array $one): string => self::fontSame($one[1]), self::FONT_CHOICES);

        foreach ($fonts as $one) {
            if (!in_array(self::fontSame($one['value']), $have, true)) {
                $out[$one['value']] = ['value' => $one['value'], 'name' => $one['name']];
            }
        }

        return array_values($out);
    }

    /**
     * Every font declaration in the site's own stylesheets.
     *
     * The same list written another way ('Open Sans',serif and "Open Sans", serif) is one font.
     *
     * @return array{found: array<string, array{value: string, count: int, files: array<string, true>, where: array<string, true>}>, files: array<string, array{bytes: string, hits: list<array{0: int, 1: int, 2: string}>}>}
     */
    private function fontsInSite(): array
    {
        $found = [];
        $files = [];
        $read = 0;

        foreach ($this->styleFiles() as $path => $full) {
            $bytes = @file_get_contents($full);

            if (!is_string($bytes) || ++$read > self::COLOUR_FILES_MAX || !self::scanCss($bytes)['whole']) {
                continue;
            }

            $hits = [];

            foreach (self::fontScan($bytes) as [$at, $length, $value, $where]) {
                $same = self::fontSame($value);
                $hits[] = [$at, $length, $same];
                $found[$same]['value'] ??= $value;
                $found[$same]['count'] = ($found[$same]['count'] ?? 0) + 1;
                $found[$same]['files'][(string) $path] = true;
                $found[$same]['where'] ??= [];

                if ($where !== '') {
                    $found[$same]['where'][$where] = true;
                }
            }

            if ($hits !== []) {
                $files[(string) $path] = ['bytes' => $bytes, 'hits' => $hits];
            }
        }

        uksort($found, static fn (string $a, string $b): int => [$found[$b]['count'], $a] <=> [$found[$a]['count'], $b]);

        return ['found' => $found, 'files' => $files];
    }

    /**
     * Where a stylesheet sets a font list: offset and length of the value, the value with its
     * spaces collapsed, and a plain word for what it applies to. Comments, strings, @font-face
     * blocks, icon fonts and values that are not a plain list (inherit, var(...)) are left out.
     *
     * @return list<array{0: int, 1: int, 2: string, 3: string}>
     */
    private static function fontScan(string $css): array
    {
        $out = [];
        $stack = [];
        $start = 0;
        $end = strlen($css);
        $at = 0;

        while (($at += strcspn($css, "/\"'\\{};(", $at)) < $end) {
            $char = $css[$at];

            if ($char === '/' && ($css[$at + 1] ?? '') === '*') {
                $close = strpos($css, '*/', $at + 2);
                $at = $close === false ? $end : $close + 2;
                continue;
            }

            if ($char === '/') {
                $at++;
                continue;
            }

            if ($char === '"' || $char === "'") {
                if (preg_match('/\G(?:[^\\\\\r\n' . $char . ']++|\\\\(?:\r\n|.))*+' . $char . '/s', $css, $m, 0, $at + 1) !== 1) {
                    return $out;
                }

                $at += strlen($m[0]) + 1;
                continue;
            }

            if ($char === '\\') {
                $at += 2;
                continue;
            }

            if ($char === '(') {
                if ($at >= 3 && strtolower(substr($css, $at - 3, 3)) === 'url' && preg_match('/\G\s*["\']/', $css, $m, 0, $at + 1) !== 1) {
                    $close = strpos($css, ')', $at);
                    $at = $close === false ? $end : $close + 1;
                    continue;
                }

                $at++;
                continue;
            }

            if ($char === '{') {
                $stack[] = trim((string) preg_replace('~/\*.*?\*/~s', ' ', substr($css, $start, $at - $start)));
            } else {
                $skip = false;

                foreach ($stack as $selector) {
                    $skip = $skip || stripos($selector, '@font-face') === 0;
                }

                if (!$skip && $stack !== []) {
                    $one = self::fontDeclaration($css, $start, $at, (string) end($stack));

                    if ($one !== null) {
                        $out[] = $one;
                    }
                }

                if ($char === '}') {
                    array_pop($stack);
                }
            }

            $start = ++$at;
        }

        return $out;
    }

    /** @return array{0: int, 1: int, 2: string, 3: string}|null */
    private static function fontDeclaration(string $css, int $from, int $to, string $selector): ?array
    {
        $text = substr($css, $from, $to - $from);

        if (
            preg_match('~^((?:\s|/\*.*?\*/)*)(font-family|font|--[\w-]+)(\s*:\s*)(.*?)(\s*!\s*important)?\s*$~is', $text, $m) !== 1
            || str_contains($m[4], '/*')
        ) {
            return null;
        }

        // "font: italic 700 16px/1.5 Georgia, serif": the list is what comes after the size.
        if (strtolower($m[2]) === 'font') {
            if (preg_match('~^([^()"\',]*?(?:^|\s)(?:[\d.]+(?:px|r?em|%|pt|vw|vh|ch|ex)|xx?-small|small|medium|xx?-large|large|smaller|larger)(?:\s*/\s*[\w.%-]+)?\s+)(\D.*)$~is', $m[4], $short) !== 1) {
                return null;
            }

            $m[3] .= $short[1];
            $m[4] = $short[2];
        }

        $value = self::fontNormal($m[4]);

        if ($value === null || preg_match('~icon|icomoon|awesome|fontello|glyph|material|symbols|themify|etmodules|^["\']?(?:slick|fa|bb|star|woocommerce|genericons|feather|elegant\w*)["\']?\s*(?:,|$)~i', $value) === 1) {
            return null;
        }

        // A name of the site's own ("--body"): only when it can be nothing but a font list, not
        // "400 16px/1.5 Georgia, serif", where the size would be lost.
        if (
            str_starts_with($m[2], '--')
            && (preg_match('~(?:^|,)\s*' . self::FONT_GENERIC . '\s*(?:,|$)~i', $value) !== 1
                || preg_match('~[\d/]|\b(?:small|medium|large|smaller|larger|italic|oblique|bold|bolder|lighter)\s~i', (string) preg_replace('~"[^"]*"|\'[^\']*\'~', '', $value)) === 1)
        ) {
            return null;
        }

        return [$from + strlen($m[1] . $m[2] . $m[3]), strlen($m[4]), $value, self::fontWhere($selector)];
    }

    /** A font list with its spaces collapsed; null when it is not a plain list of families. */
    private static function fontNormal(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        if (
            $value === '' || strlen($value) > 300
            || preg_match('/^(?:inherit|initial|unset|revert|revert-layer)$/iD', $value) === 1
            || preg_match('/[;{}()<>\\\\]|\/\*|\bvar\b|\benv\b/i', $value) === 1
        ) {
            return null;
        }

        return $value;
    }

    /** One font list however it is written: no quotes, no spaces round the commas, small letters. */
    private static function fontSame(string $value): string
    {
        return strtolower((string) preg_replace('/\s*,\s*/', ',', str_replace(['"', "'"], '', $value)));
    }

    /** "Georgia, "Times New Roman", serif" as Georgia. */
    private static function fontName(string $value): string
    {
        return trim(trim(explode(',', $value)[0]), "\"' ");
    }

    /** What a selector covers, in plain words. */
    private static function fontWhere(string $selector): string
    {
        foreach (explode(',', $selector) as $part) {
            $part = trim($part);

            if ($part === '' || $part[0] === '@') {
                continue;
            }

            if (preg_match('/\bh[1-6]\b/i', $part) === 1) {
                return 'headings';
            }

            if (preg_match('/^(?:html|body|:root|\*)$/i', $part) === 1) {
                return 'the whole page';
            }

            if (preg_match('/^(?:button|input|select|textarea)\b|\.btn\b|\.button\b/i', $part) === 1) {
                return 'buttons';
            }

            return strlen($part) > 40 ? substr($part, 0, 40) : $part;
        }

        return '';
    }
}
