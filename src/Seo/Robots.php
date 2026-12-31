<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * robots.txt, read the way the crawlers read it (RFC 9309 and Google's published rules): the
 * group that names a crawler replaces the * group, several groups for one crawler count as one,
 * the longest matching rule wins, and Allow wins a tie.
 */
final class Robots
{
    /** What Google reads of a file; anything after is ignored there too. */
    private const MAX_BYTES = 512_000;

    /** @return array{groups: list<array{agents: list<string>, rules: list<array{allow: bool, path: string}>}>, sitemaps: list<string>} */
    public static function parse(string $txt): array
    {
        $groups = [];
        $sitemaps = [];
        $now = -1;
        // User-agent lines in a row share the rules under them. Only a rule ends the row: other
        // lines (Crawl-delay, Host) are passed over by the crawlers.
        $naming = false;

        foreach (preg_split('/\r\n|\r|\n/', substr(self::plain($txt), 0, self::MAX_BYTES)) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            $parts = explode(':', $line, 2);

            if (count($parts) < 2) {
                continue;
            }

            $key = strtolower(trim($parts[0]));
            $value = trim($parts[1]);

            if ($key === 'sitemap') {
                $sitemaps[] = $value;
            } elseif ($key === 'user-agent') {
                if (!$naming) {
                    $groups[++$now] = ['agents' => [], 'rules' => []];
                    $naming = true;
                }

                // "Googlebot/2.1" names Googlebot: a version is no part of the name.
                $groups[$now]['agents'][] = $value === '*' ? '*' : strtolower(substr($value, 0, strspn(strtolower($value), 'abcdefghijklmnopqrstuvwxyz0123456789-_')));
            } elseif (($key === 'allow' || $key === 'disallow') && $now >= 0) {
                $naming = false;
                $groups[$now]['rules'][] = ['allow' => $key === 'allow', 'path' => $value];
            }
        }

        return ['groups' => array_values($groups), 'sitemaps' => $sitemaps];
    }

    /**
     * May this crawler fetch this path?
     *
     * @param array{groups: list<array{agents: list<string>, rules: list<array{allow: bool, path: string}>}>, sitemaps: list<string>} $parsed
     * @return array{allowed: bool, rule: ?string, group: string} the line that decided, and whose group it was in
     */
    public static function allows(array $parsed, string $token, string $path): array
    {
        $rules = self::rulesFor($parsed, $token);
        $best = null;

        foreach ($rules['rules'] as $rule) {
            if ($rule['path'] === '' || !self::matches($rule['path'], $path)) {
                continue;
            }

            $longer = $best === null ? 1 : strlen($rule['path']) <=> strlen($best['path']);

            if ($longer > 0 || ($longer === 0 && $rule['allow'])) {
                $best = $rule;
            }
        }

        return [
            'allowed' => $best === null || $best['allow'],
            'rule' => $best === null ? null : ($best['allow'] ? 'Allow: ' : 'Disallow: ') . $best['path'],
            'group' => $rules['group'],
        ];
    }

    /**
     * Every rule that holds for a crawler, and the group they come from ('none' when no group does).
     *
     * @param array{groups: list<array{agents: list<string>, rules: list<array{allow: bool, path: string}>}>, sitemaps: list<string>} $parsed
     * @return array{group: string, rules: list<array{allow: bool, path: string}>}
     */
    public static function rulesFor(array $parsed, string $token): array
    {
        foreach ([strtolower($token), '*'] as $agent) {
            $groups = array_filter($parsed['groups'], static fn (array $group): bool => in_array($agent, $group['agents'], true));

            if ($groups !== []) {
                return ['group' => $agent === '*' ? '*' : $token, 'rules' => array_merge(...array_column($groups, 'rules'))];
            }
        }

        return ['group' => 'none', 'rules' => []];
    }

    /** A rule against a path: * is any run of characters, a $ at the end is the end of the address. */
    private static function matches(string $rule, string $path): bool
    {
        $ends = str_ends_with($rule, '$');
        $pieces = explode('*', $ends ? substr($rule, 0, -1) : $rule);
        $first = (string) array_shift($pieces);

        if (!str_starts_with($path, $first)) {
            return false;
        }

        $at = strlen($first);

        if ($pieces === []) {
            return !$ends || $at === strlen($path);
        }

        // The last piece of a rule that ends in $ must be the end of the path; every other piece
        // is taken at the first place it fits, which leaves the most room for the ones after it.
        $last = $ends ? (string) array_pop($pieces) : '';

        foreach ($pieces as $piece) {
            $found = $piece === '' ? $at : strpos($path, $piece, $at);

            if ($found === false) {
                return false;
            }

            $at = $found + strlen($piece);
        }

        return !$ends || ($at + strlen($last) <= strlen($path) && str_ends_with($path, $last));
    }

    private static function plain(string $txt): string
    {
        $txt = str_starts_with($txt, "\u{FEFF}") ? substr($txt, 3) : $txt;

        // A rule is shown in the report as it stands, so nothing in it may act in a terminal.
        return (string) preg_replace('/[\x00-\x08\x0B-\x0C\x0E-\x1F\x7F]/', '', mb_scrub($txt, 'UTF-8'));
    }
}
