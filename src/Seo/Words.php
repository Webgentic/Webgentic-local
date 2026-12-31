<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/** The words of a page, without its code: what a visitor sees, and what a search engine lists. */
final class Words
{
    /** What is on the page between its tags. */
    public static function shown(string $markup): string
    {
        $text = strip_tags((string) preg_replace('#<(script|style)\b(?:[^<]++|<(?!/\1\b))*+(?:</\1\b[^>]*+>?|\z)#i', ' ', $markup));

        return self::squash(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Everything a file of a page says to people: that, its description, what stands for a picture,
     * and the sentences in its code. How it looks, and its code itself, are not in it.
     */
    public static function of(string $path, string $file): string
    {
        $string = '"((?:[^"\\\\]++|\\\\.)*+)"|\'((?:[^\'\\\\]++|\\\\.)*+)\'';
        $script = preg_match('/\.(?:jsx|tsx|js|ts|mjs)$/i', $path) === 1;
        $says = [];

        if ($script) {
            preg_match_all('/>([^<>{}]+)</', $file, $m);
            $says = $m[1];
        } else {
            $says[] = self::shown($file);
        }

        preg_match_all('/\s(?:content|alt|title|placeholder|aria-label)\s*=\s*(?:' . $string . ')/i', $file, $m);
        array_push($says, ...$m[1], ...$m[2]);
        preg_match_all('/<\?(?:php\b|=)(?:[^?]++|\?(?!>))*+(?:\?>|\z)/i', $script ? '' : $file, $code);

        foreach ($script ? [$file] : $code[0] as $part) {
            preg_match_all('/' . $string . '/', $part, $m);

            foreach (array_merge($m[1], $m[2]) as $one) {
                // A sentence, and not the names of classes or a line of SQL with no word of its own.
                if (str_contains($one, ' ') && preg_match('/\p{Lu}\p{Ll}|\p{L}[.!?,](?:\s|$)/u', $one) === 1) {
                    $says[] = strip_tags($one);
                }
            }
        }

        return self::squash(implode(' ', $says));
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
