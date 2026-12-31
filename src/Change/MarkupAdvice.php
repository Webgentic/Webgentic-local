<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Accessibility cautions for markup a change adds.
 *
 * These are advice, not faults: they are shown next to the diff and never stop Approve. Only
 * lines the change ADDS are looked at, so an old problem in a file the agent merely edited is
 * not blamed on the agent. Each rule works on one line (a tag that runs over several lines is
 * read as far as its closing ">"), and where a value is built by PHP or Twig the rule stays
 * quiet: the value may well be there when the page runs.
 */
final class MarkupAdvice
{
    private const EXTENSIONS = ['php', 'phtml', 'html', 'htm', 'twig', 'tpl'];
    private const MAX_PER_FILE = 5;

    /** Stands in for a PHP or Twig expression so its ">" and quotes cannot confuse a tag match. */
    private const DYNAMIC = "\x01";

    public static function applies(string $path): bool
    {
        return in_array(FileKind::extension($path), self::EXTENSIONS, true);
    }

    /**
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function cautions(FileDiff $diff, string $stagedBytes): array
    {
        if (!self::applies($diff->path) || $diff->isBinary || $diff->operation === FileDiff::DELETE) {
            return [];
        }

        $added = self::addedLines($diff, $stagedBytes);
        $found = [];
        $lastHeading = null;

        foreach ($added as $number => $text) {
            $window = $text;

            // A tag may run on to the next added lines.
            for ($next = $number + 1; $next <= $number + 4 && isset($added[$next]) && !str_contains($window, '>'); $next++) {
                $window .= ' ' . $added[$next];
            }

            $window = self::mask($window);
            $message = self::imageProblem($window)
                ?? self::linkProblem($window, 'a', 'A link')
                ?? self::linkProblem($window, 'button', 'A button')
                ?? self::inputProblem($window);

            if ($message !== null) {
                $found[$number] = str_replace('{line}', (string) $number, $message);
            }

            if (preg_match_all('/<h([1-6])\b/i', self::mask($text), $headings) > 0) {
                foreach ($headings[1] as $level) {
                    $level = (int) $level;

                    if ($lastHeading !== null && $level > $lastHeading + 1 && !isset($found[$number])) {
                        $found[$number] = 'A heading on line ' . $number . ' jumps from h' . $lastHeading . ' to h' . $level . '.';
                    }

                    $lastHeading = $level;
                }
            }
        }

        $results = [];

        foreach ($found as $number => $message) {
            if (count($results) >= self::MAX_PER_FILE) {
                $results[] = self::caution($diff->path, null, 'and ' . (count($found) - self::MAX_PER_FILE) . ' more places');

                break;
            }

            $results[] = self::caution($diff->path, $number, $message);
        }

        return $results;
    }

    /**
     * The added lines with their line numbers in the new file.
     *
     * @return array<int, string>
     */
    public static function addedLines(FileDiff $diff, string $stagedBytes): array
    {
        $lines = [];

        if ($diff->operation === FileDiff::ADD) {
            foreach (preg_split('/\r\n|\n|\r/', $stagedBytes) ?: [] as $index => $text) {
                $lines[$index + 1] = $text;
            }

            return $lines;
        }

        $number = 0;

        foreach (explode("\n", $diff->unified) as $row) {
            if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $row, $m) === 1) {
                $number = (int) $m[1];
                continue;
            }

            if ($number === 0 || $row === '') {
                continue;
            }

            $mark = $row[0];

            if ($mark === '+') {
                $lines[$number++] = substr($row, 1);
            } elseif ($mark === ' ') {
                $number++;
            }
        }

        return $lines;
    }

    /** Replace PHP and Twig expressions with a marker. */
    private static function mask(string $text): string
    {
        $text = (string) preg_replace('/<\?(?:php|=)?.*?\?>/s', self::DYNAMIC, $text);
        $text = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}/s', self::DYNAMIC, $text);

        return $text;
    }

    private static function imageProblem(string $window): ?string
    {
        if (preg_match_all('/<img\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', $window, $tags) < 1) {
            return null;
        }

        foreach ($tags[1] as $attributes) {
            if (!self::has($attributes, 'alt') && !self::unsure($attributes)) {
                return 'An image on line {line} has no alt text, so screen readers cannot describe it.';
            }
        }

        return null;
    }

    private static function linkProblem(string $window, string $tag, string $label): ?string
    {
        if (preg_match_all('/<' . $tag . '\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*?)<\/' . $tag . '\s*>/is', $window, $matches, PREG_SET_ORDER) < 1) {
            return null;
        }

        foreach ($matches as $match) {
            $attributes = $match[1];
            $inner = $match[2];

            if ($tag === 'a' && !self::has($attributes, 'href')) {
                continue;
            }

            if (
                self::has($attributes, 'aria-label') || self::has($attributes, 'aria-labelledby')
                || self::has($attributes, 'title') || self::unsure($attributes)
            ) {
                continue;
            }

            if (self::hasText($inner)) {
                continue;
            }

            return $label . ' on line {line} has no text a screen reader can read.';
        }

        return null;
    }

    private static function inputProblem(string $window): ?string
    {
        if (preg_match_all('/<input\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', $window, $tags, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        foreach ($tags[1] as [$attributes, $offset]) {
            if (self::unsure($attributes)) {
                continue;
            }

            if (
                preg_match('/(?<![\w-])type\s*=\s*["\']?(\w+)/i', $attributes, $type) === 1
                && in_array(strtolower($type[1]), ['hidden', 'submit', 'button', 'image'], true)
            ) {
                continue;
            }

            if (
                self::has($attributes, 'id') || self::has($attributes, 'aria-label')
                || self::has($attributes, 'aria-labelledby') || self::has($attributes, 'title')
            ) {
                continue;
            }

            $before = substr($window, 0, (int) $offset);
            $lastOpen = strripos($before, '<label');

            if ($lastOpen !== false && stripos($before, '</label', $lastOpen) === false) {
                continue;
            }

            return 'A form field on line {line} may have no label.';
        }

        return null;
    }

    private static function has(string $attributes, string $name): bool
    {
        return preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/i', $attributes) === 1;
    }

    /** A PHP or Twig expression sits between the attributes, so what they say is not known. */
    private static function unsure(string $attributes): bool
    {
        $outsideQuotes = (string) preg_replace(['/"[^"]*"/', '/\'[^\']*\'/'], '', $attributes);

        return str_contains($outsideQuotes, self::DYNAMIC);
    }

    /** Whether the inside of a link or button shows anything a screen reader would say. */
    private static function hasText(string $inner): bool
    {
        if (str_contains($inner, self::DYNAMIC)) {
            return true;
        }

        if (preg_match_all('/<img\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', $inner, $images) > 0) {
            foreach ($images[1] as $attributes) {
                if (preg_match('/(?<![\w-])alt\s*=\s*(?:"[^"]+"|\'[^\']+\')/i', $attributes) === 1 || self::unsure($attributes)) {
                    return true;
                }
            }
        }

        if (preg_match('/(?<![\w-])aria-label\s*=\s*["\'][^"\']+/i', $inner) === 1) {
            return true;
        }

        $text = html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);

        return trim($text) !== '';
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    private static function caution(string $path, ?int $line, string $message): array
    {
        return ['path' => $path, 'kind' => 'a11y', 'status' => SyntaxCheck::CAUTION, 'line' => $line, 'message' => $message];
    }
}
