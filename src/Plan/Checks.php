<?php

declare(strict_types=1);

namespace Webgentic\Local\Plan;

/**
 * What code alone can find wrong with a site: plain reading of the rows ContentBridge::things()
 * gives, for every kind of content alike. The AI reads the result and writes the plan; nothing
 * here decides what is done.
 */
final class Checks
{
    /** A description shorter than this many characters says almost nothing. */
    private const THIN = 120;

    /** A picture above this many bytes is slow on a phone. */
    private const HEAVY = 1572864;

    private const PLACEHOLDER = '/lorem ipsum|dolor sit amet|coming soon|\b(?-i:TODO)\b|\bTB[CD]\b|placeholder|\binsert (your )?(text|description|content)\b'
        . '|\b(text|description|content) (goes )?here\b|\bsample (page|text|product)\b|\btest product\b|\bxxx+\b'
        // A blank left to fill in: "[Write something here]". A shortcode has no space after its first word.
        . '|\[(write|add|insert|enter|type|describe|put|your)\s[^\]]{0,120}\]/iu';

    /**
     * Each check by the name a plan gives after ALL:, with what it means and the references it
     * found. "mine" is false for what the AI cannot put right: that is for the owner.
     *
     * @param array<string, mixed> $things items, pictures and more, as ContentBridge::things() gives them
     * @return array<string, array{what: string, refs: list<string>, mine: bool}>
     */
    public static function run(array $things): array
    {
        $found = [];

        foreach (
            [
            'no_words' => 'no words at all',
            'no_category' => 'in no category',
            'broken_links' => 'a link to an address that no page of this site has (a redirect may still answer it)',
            'empty_links' => 'a link or button that goes nowhere',
            'placeholder_words' => 'placeholder words left in',
            'same_title' => 'the same name as another',
            'same_words' => 'the same words as another',
            'thin_words' => 'almost no words',
            'no_short_description' => 'no short description',
            'no_search_description' => 'no description for search results',
            'no_alt' => 'a picture with no description',
            'capitals_title' => 'a name written all in capitals',
            'heading_skips' => 'headings that skip a level',
            'no_search_title' => 'no search title of its own (the name is shown instead, which is often fine)',
            ] as $name => $what
        ) {
            $found[$name] = ['what' => $what, 'refs' => [], 'mine' => true];
        }

        $found['no_picture'] = ['what' => 'a product with no picture', 'refs' => [], 'mine' => false];
        $found['heavy_picture'] = ['what' => 'a picture over 1.5 MB, which the server itself can make lighter', 'refs' => [], 'mine' => true];

        $items = array_values(array_filter((array) ($things['items'] ?? []), 'is_array'));
        // With some of the site unlisted, an address that is not here may still be there.
        $known = (int) ($things['more'] ?? 0) > 0 || !is_array($things['others'] ?? null) ? null
            : self::addresses([...$items, ...array_map(static fn (mixed $url): array => ['url' => $url], $things['others'])], (array) ($things['pictures'] ?? []));
        // The folder the site lives in: a link from the root to outside it is another program's.
        $home = rtrim((string) parse_url((string) ($things['home'] ?? ''), PHP_URL_PATH), '/') . '/';
        // False when another plugin writes what a search result says: not ours to fill.
        $search = ($things['search'] ?? true) !== false;
        $titles = [];
        $words = [];

        foreach ($items as $item) {
            $ref = (string) ($item['ref'] ?? '');
            $type = (string) ($item['type'] ?? strstr($ref, '/', true));
            $title = self::plain((string) ($item['title'] ?? ''));
            $text = self::plain((string) ($item['words'] ?? ''));
            $length = (int) ($item['length'] ?? mb_strlen($text));
            // A page builder's content cannot be written from here, so no content reference is named.
            $writable = (string) ($item['builder'] ?? '') === '';
            // The pages a shop fills by itself have no words of their own, and that is right. A website that says it
            // has left those out itself (left_out) has ordinary pages only, whatever their address.
            $system = ($things['left_out'] ?? false) !== true && $type === 'page' && preg_match('#/(cart|basket|checkout|my-account|shop)/?$#i', (string) ($item['url'] ?? '')) === 1;

            if ($title !== '') {
                $titles[$type . ' ' . mb_strtolower($title)][] = $ref . '/title';

                if (mb_strtoupper($title) === $title && preg_match_all('/\p{Lu}/u', $title) >= 4) {
                    $found['capitals_title']['refs'][] = $ref . '/title';
                }

                if (preg_match(self::PLACEHOLDER, $title) === 1) {
                    $found['placeholder_words']['refs'][] = $ref . '/title';
                }
            }

            if ($writable && !$system) {
                if ($length === 0) {
                    // Blocks or pictures with no words are a page that works.
                    if (($item['shows'] ?? false) !== true) {
                        $found['no_words']['refs'][] = $ref . '/content';
                    }
                } else {
                    if ($length < self::THIN && preg_match('/\[[a-z_]+[^\]]*\]/i', $text) !== 1) {
                        $found['thin_words']['refs'][] = $ref . '/content';
                    }

                    if ($text !== '') {
                        $words[$type . ' ' . $length . ' ' . ((string) ($item['hash'] ?? '') ?: mb_strtolower($text))][] = $ref . '/content';
                    }

                    if (preg_match(self::PLACEHOLDER, $text) === 1) {
                        $found['placeholder_words']['refs'][] = $ref . '/content';
                    }
                }
            }

            if ($type === 'product' && array_key_exists('excerpt', $item) && self::plain((string) $item['excerpt']) === '') {
                $found['no_short_description']['refs'][] = $ref . '/excerpt';
            }

            foreach ($search ? ['search_description' => 'no_search_description', 'search_title' => 'no_search_title'] : [] as $field => $check) {
                // Absent or null means the site keeps no such field.
                if (isset($item[$field]) && trim((string) $item[$field]) === '') {
                    $found[$check]['refs'][] = $ref . '/' . $field;
                }
            }

            if ($type === 'product' && (bool) ($item['uncategorised'] ?? false)) {
                $found['no_category']['refs'][] = $ref . '/category';
            }

            if ($type === 'product' && array_key_exists('picture', $item) && (int) $item['picture'] === 0) {
                $found['no_picture']['refs'][] = $ref;
            }

            if (!$writable) {
                continue;
            }

            $level = 1;

            foreach ((array) ($item['headings'] ?? []) as $next) {
                if ((int) $next > $level + 1) {
                    $found['heading_skips']['refs'][] = $ref . '/content';

                    break;
                }

                $level = (int) $next;
            }

            foreach ((array) ($item['links'] ?? []) as $link) {
                $link = trim((string) $link);

                if ($link === '' || $link === '#') {
                    $found['empty_links']['refs'][] = $ref . '/content';
                } elseif ($known !== null && self::isGone($link, $known, $home)) {
                    $found['broken_links']['refs'][] = $ref . '/content';
                }
            }
        }

        foreach (['same_title' => $titles, 'same_words' => $words] as $check => $sets) {
            foreach ($sets as $set) {
                if (count($set) > 1) {
                    array_push($found[$check]['refs'], ...$set);
                }
            }
        }

        foreach ((array) ($things['pictures'] ?? []) as $picture) {
            if (!is_array($picture)) {
                continue;
            }

            if (trim((string) ($picture['alt'] ?? '')) === '') {
                $found['no_alt']['refs'][] = (string) $picture['ref'] . '/alt';
            }

            if ((int) ($picture['bytes'] ?? 0) > self::HEAVY) {
                $found['heavy_picture']['refs'][] = (string) $picture['ref'] . '/weight';
            }
        }

        foreach ($found as $name => $check) {
            $found[$name]['refs'] = array_values(array_unique($check['refs']));
        }

        return $found;
    }

    /**
     * The addresses inside the site that its words and menus link to and that none of its things
     * has: what is written must not send a reader to them. Empty when the site was not all listed.
     *
     * @param array<string, mixed> $things as for run()
     * @return list<string> paths, each once
     */
    public static function missing(array $things): array
    {
        if ((int) ($things['more'] ?? 0) > 0 || !is_array($things['others'] ?? null)) {
            return [];
        }

        $items = array_values(array_filter((array) ($things['items'] ?? []), 'is_array'));
        $known = self::addresses([...$items, ...array_map(static fn (mixed $url): array => ['url' => $url], $things['others'])], (array) ($things['pictures'] ?? []));
        $home = rtrim((string) parse_url((string) ($things['home'] ?? ''), PHP_URL_PATH), '/') . '/';
        $gone = [];

        foreach ($items as $item) {
            foreach ((array) ($item['links'] ?? []) as $link) {
                $link = trim((string) $link);

                if ($link !== '' && self::isGone($link, $known, $home)) {
                    $gone[(string) parse_url($link, PHP_URL_PATH)] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($gone));
    }

    private static function plain(string $words): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($words, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Every address the site is known to answer: its things and its pictures.
     *
     * @param list<array<string, mixed>> $items
     * @param array<int, mixed> $pictures
     * @return array{hosts: array<string, true>, paths: array<string, true>, folders: array<string, true>}
     */
    private static function addresses(array $items, array $pictures): array
    {
        $known = ['hosts' => [], 'paths' => [], 'folders' => ['' => true]];

        foreach ([...$items, ...$pictures] as $row) {
            $parts = parse_url((string) (is_array($row) ? ($row['url'] ?? '') : ''));

            if (is_array($parts) && isset($parts['host'])) {
                $known['hosts'][strtolower($parts['host'])] = true;
                $path = self::key($parts['path'] ?? '/');
                $known['paths'][$path] = true;
                $known['folders'][substr($path, 0, (int) strrpos($path, '/'))] = true;
            }
        }

        return $known;
    }

    private static function key(string $path): string
    {
        return rtrim(rawurldecode($path), '/');
    }

    /**
     * Whether a link points at a page of this site that is surely not there: an address from the
     * root, in a folder where the site keeps things, that none of them has. Anything that cannot
     * be told from here (lists, feeds, files, searches, short links) is taken to be there.
     *
     * @param array{hosts: array<string, true>, paths: array<string, true>} $known
     */
    private static function isGone(string $link, array $known, string $home): bool
    {
        $parts = parse_url($link);

        if (
            $parts === false || $link[0] === '#' || $link[0] === '?' || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))
            || (isset($parts['host']) && !isset($known['hosts'][strtolower($parts['host'])]))
        ) {
            return false;
        }

        $path = $parts['path'] ?? '/';

        if (
            $path === '' || !str_starts_with($path, $home) || str_contains($path, '..') || ($parts['query'] ?? '') !== '' || rtrim($path, '/') === ''
            || preg_match('#/(wp-[a-z]+|feed|category|tag|author|product-category|product-tag|search|cart|basket|checkout|my-account|shop|blog|user|admin)(/|\.php|$)#i', $path) === 1
            || preg_match('#\.(?!php$|html?$)[a-z0-9]{2,5}$#i', $path) === 1 || preg_match('#/\d{4}(/\d{2}){0,2}/?$#', $path) === 1
        ) {
            return false;
        }

        $path = self::key($path);

        return !isset($known['paths'][$path]) && isset($known['folders'][substr($path, 0, (int) strrpos($path, '/'))]);
    }
}
