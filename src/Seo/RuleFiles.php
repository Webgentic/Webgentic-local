<?php

declare(strict_types=1);

namespace Webgentic\Local\Seo;

/**
 * The files a server or a host takes its rules from: .htaccess, web.config, _redirects, _headers,
 * netlify.toml, vercel.json and the like. Each rule in them that leads an address somewhere, or tells
 * a search engine something, with what it stands under. Their order counts: the first that fits wins.
 *
 * A rule about anything else (a cache time, a security header) is not one of these.
 */
final class RuleFiles
{
    /** A list of addresses and where each leads, whatever it is written in. */
    private const LEADS = '/^(?:_redirects|redirects\.[a-z]+)$/';
    private const HOSTS = ['vercel.json', 'now.json', 'firebase.json', 'staticwebapp.config.json', 'serve.json'];

    /** What a rule is about, by its words. */
    private const ABOUT = [
        'noindex' => '/x-robots-tag|noindex|nosnippet/i',
        'canonical' => '/\brel\s*=\s*\\\\*["\']?canonical/i',
        'language' => '/hreflang/i',
        'robots' => '/\brobots\\\\*\.txt/i',
    ];

    /** The lines of Apache that lead somewhere. */
    private const APACHE = '/^(?:Rewrite|Redirect|FallbackResource\b|DirectoryIndex\b|Alias|ScriptAlias|ErrorDocument\s+\d+\s+"?https?:|Header\b.*\b(?:Location|Refresh)\b)/i';

    /** No settings anybody wrote are deeper than this. */
    private const DEEPEST = 100;

    /** A table of redirects, by its name. */
    private const TABLE = '/(?:^|\.)(?:redirects|rewrites)(?:\.|$)/';

    /** What leads somewhere in the settings of a host. */
    private const KEYS = ['redirects', 'rewrites', 'routes', 'cleanUrls', 'trailingSlash', 'navigationFallback'];

    public static function isOne(string $path): bool
    {
        $name = strtolower(basename($path));

        return in_array($name, ['.htaccess', '_headers', 'web.config', ...self::HOSTS], true) || self::isList($path) || str_ends_with($name, '.toml');
    }

    /** Whether every line of it leads somewhere. One in code can do more than that. */
    public static function isList(string $path): bool
    {
        return preg_match(self::LEADS, strtolower(basename($path))) === 1;
    }

    /** @return ?array<string, list<string>> what it is about => its rules; null when it could not be read */
    public static function read(string $path, string $text): ?array
    {
        $name = strtolower(basename($path));

        return match (true) {
            trim($text) === '' => [],
            $name === '.htaccess' => self::apache($text),
            $name === '_headers' => self::headers($text),
            $name === 'web.config' => self::iis($text),
            str_ends_with($name, '.toml') => self::toml($text),
            in_array($name, self::HOSTS, true) => self::host($text),
            default => ['redirect' => self::lines($text, $name === '_redirects' ? '/(?:^|\s)#.*$/' : '~^\s*(?:#|//).*$~')],
        };
    }

    /**
     * @param string $remark what is not read of a line
     * @return list<string>
     */
    private static function lines(string $text, string $remark): array
    {
        $lines = array_map(static fn (string $line): string => self::squash((string) preg_replace($remark, '', $line)), preg_split('/\r\n|\r|\n/', $text) ?: []);

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /** @return ?array<string, list<string>> */
    private static function apache(string $text): ?array
    {
        $out = [];
        $open = [];
        // Only a line that begins with # is a remark here. One that ends with \ goes on in the next, with nothing in between.
        $lines = self::lines((string) preg_replace('/\\\\\r?\n/', '', $text), '/^\s*#.*$/');
        $marks = [];

        // What marks a visit, by each word it says: a header may be sent only for what another line marked.
        foreach (preg_grep('/^(?:SetEnv|BrowserMatch)/i', $lines) ?: [] as $line) {
            foreach (array_unique(preg_split('/\W+/', $line) ?: []) as $word) {
                $marks[$word] = sha1(($marks[$word] ?? '') . $line);
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/^<(\/?)(\w+)/', $line, $m) === 1) {
                $m[1] === '' ? $open[] = sha1(($open === [] ? '' : $open[count($open) - 1]) . $line) : array_pop($open);

                if (count($open) > self::DEEPEST) {
                    return null;
                }

                continue;
            }

            $under = $open === [] ? '' : $open[count($open) - 1];
            $under .= preg_match('/\benv=!?(\w+)/i', $line, $m) === 1 ? ' ' . ($marks[$m[1]] ?? '') : '';
            self::add($out, $line, $under, preg_match(self::APACHE, $line) === 1);
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private static function headers(string $text): array
    {
        $out = [];
        $for = '';

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $says = self::squash((string) preg_replace('/^\s*#.*$/', '', $line));

            // A line for an address begins with / or https://, set in or not. Any other is a header.
            if (preg_match('~^(?:/|https?://)~i', $says) === 1) {
                $for = $says;
            } elseif ($says !== '') {
                self::add($out, $says, $for, preg_match('/^(?:location|refresh)\s*:/i', $says) === 1);
            }
        }

        return $out;
    }

    /** @return ?array<string, list<string>> */
    private static function iis(string $text): ?array
    {
        $text = (string) preg_replace('/<!--(?:[^-]++|-(?!->))*+(?:-->|\z)/', ' ', $text);
        $out = [];
        $open = [];

        if (preg_match_all('/<(\/?)([\w.:-]+)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/', $text, $tags, PREG_SET_ORDER) === false) {
            return null;
        }

        foreach ($tags as [$tag, $ends, $name, $more]) {
            $name = strtolower($name);

            if ($ends !== '') {
                // One that does not go together cannot be told, and no server takes it.
                if (($open === [] ? '' : array_pop($open)[0]) !== $name) {
                    return null;
                }

                continue;
            }

            $tag = html_entity_decode($tag, ENT_QUOTES | ENT_XML1, 'UTF-8');

            $in = array_column($open, 0);
            $where = array_filter($open, static fn (array $one): bool => in_array($one[0], ['location', 'rule', 'rewritemap'], true));
            self::add($out, self::squash($tag), implode(' ', array_column($where, 1)), $name === 'httpredirect' || in_array('rewrite', $in, true) || in_array('httpredirect', $in, true));

            if (!str_ends_with(rtrim($more), '/')) {
                $open[] = [$name, self::squash($tag)];
            }

            if (count($open) > self::DEEPEST) {
                return null;
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    private static function toml(string $text): array
    {
        $tables = [];
        $root = '';

        foreach (self::lines($text, '/^\s*#.*$/') as $line) {
            $name = preg_match('/^\[\[?\s*([^\]]+?)\s*\]/', $line, $m) === 1 ? strtolower(str_replace(['"', "'", ' '], '', $m[1])) : '';

            // A table of a table belongs to it, but for one that says where addresses lead.
            if ($name !== '' && ($root === '' || !str_starts_with($name, $root . '.') || preg_match('/\.(?:redirects|rewrites)$/', $name) === 1)) {
                $root = $name;
                $tables[] = [$name, $line];
            } elseif ($tables === []) {
                $tables[] = ['', $line];
            } else {
                $tables[count($tables) - 1][1] .= ' ' . $line;
            }
        }

        $out = [];

        foreach ($tables as [$name, $says]) {
            $leads = preg_match(self::TABLE, $name) === 1;
            self::add($out, $says, '', $leads);

            // The same as a list: redirects = [{ from = "/a", to = "/b" }].
            if (!$leads && preg_match('/(?:^|[\s.])["\']?(?:redirects|rewrites)["\']?\s*=.*/i', $says, $m) === 1) {
                $out['redirect'][] = trim($m[0]);
            }
        }

        return $out;
    }

    /** @return ?array<string, list<string>> */
    private static function host(string $text): ?array
    {
        $data = json_decode($text, true, 60);

        if (!is_array($data)) {
            return null;
        }

        $out = [];
        $walk = static function (array $some) use (&$walk, &$out): void {
            foreach ($some as $key => $one) {
                $leads = in_array($key, self::KEYS, true);

                if ($leads || $key === 'headers' || $key === 'globalHeaders') {
                    foreach (is_array($one) && array_is_list($one) ? $one : [$one] as $rule) {
                        self::add($out, $key . ': ' . json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), '', $leads);
                    }
                } elseif (is_array($one)) {
                    $walk($one);
                }
            }
        };
        $walk($data);

        return $out;
    }

    /** @param array<string, list<string>> $out */
    private static function add(array &$out, string $line, string $under, bool $leads): void
    {
        $says = $line . ($under === '' ? '' : "\0" . $under);
        $leads && $out['redirect'][] = $says;

        foreach (self::ABOUT as $about => $words) {
            preg_match($words, $line) === 1 && $out[$about][] = $says;
        }
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
