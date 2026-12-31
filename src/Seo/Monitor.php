<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * This month held against the report before it, page by page and field by field.
 */
final class Monitor
{
    /** Changes that can take a page out of search: alarming until somebody says they were meant. */
    private const FIELDS = [
        'status' => 'what the page answers', 'final' => 'where the address leads', 'steps' => 'redirects on the way', 'noindex' => 'asks not to be listed',
        'canonical' => 'canonical link', 'title' => 'title', 'description' => 'description', 'h1' => 'main heading', 'types' => 'structured data',
        'shut' => 'crawlers robots.txt keeps out', 'words' => 'words in the main part',
    ];

    /** The ones a draft is not published with unless the person says yes, and what AskFirst calls them. */
    public const ASKED = ['asks not to be listed' => 'noindex', 'canonical link' => 'canonical', 'where the address leads' => 'redirect', 'redirects on the way' => 'redirect'];

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $now a report of Audit
     * @return array<string, mixed> the same report with `since`, `changes`, `gone`, and each finding's state
     */
    public static function compare(array $before, array $now): array
    {
        $was = [];

        foreach ((array) ($before['pages'] ?? []) as $page) {
            if (is_array($page) && isset($page['url'])) {
                $was[$page['url']] = $page;
            }
        }

        $now['since'] = (int) ($before['at'] ?? 0);

        foreach ($now['pages'] as $page) {
            if (isset($was[$page['url']])) {
                array_push($now['changes'], ...self::page($was[$page['url']], $page));
            }
        }

        usort($now['changes'], static fn (array $a, array $b): int => $b['alarm'] <=> $a['alarm']);
        $old = [];
        $urls = [];

        foreach ((array) ($before['findings'] ?? []) as $one) {
            // From a file, or straight from the run before.
            $found = $one instanceof Finding ? $one : (is_array($one) ? self::read($one) : null);

            if ($found !== null) {
                $old[$found->check] ??= $found;
                $urls[$found->check] = array_merge($urls[$found->check] ?? [], $found->urls);
            }
        }

        $now['findings'] = array_map(static fn (Finding $f): Finding => $f->with(status: match ($old[$f->check]->status ?? '') {
            'fixed' => 'regressed',
            'regressed', 'waiting', 'accepted' => $old[$f->check]->status,
            default => 'open',
        }), $now['findings']);

        // Gone is only said of a check that ran again this time and passed everywhere.
        $still = array_fill_keys(array_map(static fn (Finding $f): string => $f->check, $now['findings']), true);
        $passed = [];

        foreach ($now['results'] as $one) {
            $one['status'] === Checks::PASS && $passed[$one['check'] . ' ' . $one['url']] = true;
        }

        foreach ($old as $check => $found) {
            if (isset($still[$check])) {
                continue;
            }

            if ($found->status === 'fixed') {
                // Told before. Kept, so that it is known when it comes back.
                $now['past'][] = $found;

                continue;
            }

            // Two checks speak of one thing when it fails (one canonical, several, another's): the
            // plain one passing says the other is over. On every page it was seen on, or it is not.
            $open = array_filter($urls[$check], static fn (string $url): bool => !isset($passed[$check . ' ' . $url]) && !isset($passed[(self::PAIR[$check] ?? '') . ' ' . $url]));

            if ($open === []) {
                $now['gone'][] = $found->with(status: 'fixed');
            } else {
                // Kept as it was, or next month would take it for a new one.
                $now['past'][] = $found;
                $now['unknowns'][] = 'Whether this was put right: ' . lcfirst($found->issue) . ' (' . Checks::some(array_map(Audit::path(...), array_values($open)), 3) . '). The page could not be asked for it this time.';
            }
        }

        return $now;
    }

    /** A check that only speaks when it fails, and the one that passes in its place. */
    private const PAIR = [
        'left' => 'answers', 'temporary' => 'chain', 'canonicals' => 'canonical', 'canonical-away' => 'canonical', 'shell' => 'content', 'titles' => 'title', 'h1-many' => 'h1',
    ];

    /**
     * @param array<string, mixed> $was
     * @param array<string, mixed> $is
     * @return list<array{url: string, field: string, before: string, after: string, alarm: bool}>
     */
    public static function page(array $was, array $is): array
    {
        $changes = [];
        $say = static fn (mixed $value): string => match (true) {
            is_array($value) => $value === [] ? 'none' : Checks::cut(implode(', ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value)), 300),
            default => trim((string) $value) === '' ? 'none' : Checks::cut((string) $value, 300),
        };

        foreach (self::FIELDS as $field => $name) {
            $a = $was[$field] ?? null;
            $b = $is[$field] ?? null;

            // A page that did not open says nothing about its title.
            // Null is what was not known, then or now.
            if ($a === null || $b === null || $a === $b || (!in_array($field, ['status', 'final', 'steps'], true) && (($was['status'] ?? 0) !== 200 || $is['status'] !== 200))) {
                continue;
            }

            if ($field === 'words') {
                if (abs($a - $b) < max(30, 0.2 * $a)) {
                    continue;
                }
            }

            $changes[] = ['url' => $is['url'], 'field' => $name, 'before' => $say($a), 'after' => $say($b), 'alarm' => match ($field) {
                'status' => $b !== 200,
                'noindex' => $b !== [],
                'canonical' => true,
                'title', 'h1' => $b === '' || $b === [],
                'words' => $b < $a / 2,
                // Keeping a training crawler out changes nothing about search.
                'shut' => array_diff($b, $a, Crawlers::training()) !== [],
                default => false,
            }];
        }

        return $changes;
    }

    /** @param array<string, mixed> $one */
    private static function read(array $one): ?Finding
    {
        try {
            return Finding::fromArray($one);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
