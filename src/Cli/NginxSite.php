<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

/**
 * What ApacheSite does, for nginx: finds a website among the server blocks nginx itself says it
 * uses (`nginx -T`), and adds or takes out Webgentic's lines.
 *
 * The lines go right after `server {`. nginx takes the first location with a pattern that fits,
 * so the rules that keep private files private have to come before the website's own `.php` one.
 */
final class NginxSite
{
    /**
     * Every server block, once for each port it listens on.
     *
     * @return list<array{host: string, aliases: list<string>, address: string, port: int, file: string, line: int}>
     */
    public static function fromDump(string $dump): array
    {
        $sites = [];
        $parts = preg_split('/^# configuration file (\S+):\R/m', $dump, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            foreach (self::servers($parts[$i + 1]) as $server) {
                $names = $server['server_name'] === [] ? ['_'] : $server['server_name'];
                $ports = [];

                foreach ($server['listen'] === [] ? ['80'] : $server['listen'] as $listen) {
                    $at = (string) strtok($listen, " \t");

                    if (str_starts_with($at, 'unix:')) {
                        continue;
                    }

                    preg_match('/^(?:(\[[^\]]*\]|[^:\[]*[^:\[\d.][^:\[]*|\d+\.\d+\.\d+\.\d+|\*)(?::(\d+))?|(\d+))$/', $at, $m);
                    $port = (int) (($m[3] ?? '') !== '' ? $m[3] : (($m[2] ?? '') !== '' ? $m[2] : 80));
                    $address = in_array($m[1] ?? '', ['', '*', '0.0.0.0', '[::]'], true) ? '*' : $m[1];
                    // One entry for a port, whether it is written for IPv4, IPv6 or both.
                    $ports[$port] = $address === '*' || !isset($ports[$port]) ? $address : $ports[$port];
                }

                foreach ($ports as $port => $address) {
                    $sites[] = ['host' => $names[0], 'aliases' => array_slice($names, 1), 'address' => $address, 'port' => $port, 'file' => $parts[$i], 'line' => $server['line']];
                }
            }
        }

        return $sites;
    }

    /**
     * The server block that starts on this line, or null when the line does not start one alone.
     *
     * @return array{end: int, text: string}|null `end` is the line of the closing bracket.
     */
    public static function block(string $conf, int $line): ?array
    {
        $rows = explode("\n", $conf);

        if (preg_match('/^\s*server\s*\{\s*(?:#.*)?$/D', $rows[$line - 1] ?? '') !== 1) {
            return null;
        }

        foreach (self::servers($conf) as $server) {
            if ($server['line'] === $line) {
                return ['end' => $server['end'], 'text' => implode("\n", array_slice($rows, $line - 1, $server['end'] - $line + 1))];
            }
        }

        return null;
    }

    /** Does this server block answer to $host by name? A pattern (~) is not followed. */
    public static function answers(string $name, string $block, string $host): bool
    {
        $names = self::servers($block)[0]['server_name'] ?? [$name];

        foreach ($names as $one) {
            $one = strtolower($one);

            if ($one === strtolower($host) || (str_starts_with($one, '*.') && str_ends_with(strtolower($host), substr($one, 1)))) {
                return true;
            }
        }

        return false;
    }

    /** The one folder the server block serves, or null when that is not plain to see. */
    public static function documentRoot(string $block): ?string
    {
        $roots = self::servers($block)[0]['root'] ?? [];
        $root = count($roots) === 1 ? rtrim(trim($roots[0], '"\''), '/') : '';

        return str_starts_with($root, '/') && !str_contains($root, '$') ? $root : null;
    }

    /** Why these lines should not be added by a program, or null when they can be. */
    public static function problem(string $block): ?string
    {
        if (preg_match('/^\s*(?:# BEGIN Webgentic Local|include\s+\S*webgentic-local)/mi', $block) === 1) {
            return 'it already has Webgentic lines in it';
        }

        if (preg_match('#^\s*location\s[^{]*/webgentic\b#mi', $block) === 1) {
            return 'it already has a location for /webgentic';
        }

        return self::documentRoot($block) === null ? 'it does not name one root folder of its own' : null;
    }

    /**
     * @param list<string> $files Files to include.
     * @return list<string>
     */
    public static function lines(array $files, string $instance = ''): array
    {
        [$begin, $end] = ApacheSite::markers($instance);

        return array_merge([$begin], array_map(static fn (string $file): string => 'include ' . $file . ';', $files), [$end]);
    }

    /** @param list<string> $files */
    public static function with(string $conf, int $line, array $files, string $instance = ''): ?string
    {
        if (self::block($conf, $line) === null) {
            return null;
        }

        $rows = explode("\n", $conf);
        $opening = $rows[$line - 1];
        $indent = (string) preg_replace('/\S.*$/s', '', $opening) . '    ';
        $ending = str_ends_with($opening, "\r") ? "\r" : '';
        array_splice($rows, $line, 0, array_map(static fn (string $l): string => $indent . $l . $ending, self::lines($files, $instance)));

        return implode("\n", $rows);
    }

    /** @param list<string> $files The files that were included. See ApacheSite::without(). */
    public static function without(string $conf, array $files, string $instance = ''): ?string
    {
        return ApacheSite::without($conf, $files, $instance, self::lines($files, $instance));
    }

    /**
     * The server blocks of one file, with the directives that say which site each one is.
     *
     * @return list<array{line: int, end: int, listen: list<string>, server_name: list<string>, root: list<string>}>
     */
    private static function servers(string $conf): array
    {
        $servers = [];
        $stack = [];
        $words = '';
        $from = 0;
        $line = 1;

        // Quoted text and comments are read whole, so a bracket inside one does not count.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|#[^\n]*|\$\{[^}\n]*\}|\\\\.|[{};\n]|[^"\'#$\\\\{};\n]+|./s', $conf, $tokens);

        foreach ($tokens[0] as $token) {
            if ($token === "\n") {
                $words .= ' ';
            } elseif ($token[0] === '#' && (trim($words) === '' || preg_match('/\s$/', $words) === 1)) {
                // A comment.
            } elseif ($token === '{') {
                $in = trim($words) === 'server' && ($stack === [] || end($stack) === 'http');

                if ($in) {
                    $servers[] = ['line' => $from, 'end' => 0, 'listen' => [], 'server_name' => [], 'root' => []];
                }

                // A mail or stream server is another kind of thing.
                $stack[] = $in ? 'server' : (trim($words) === 'server' ? 'other' : (string) strtok(trim($words) . ' ', " \t"));
                $words = '';
            } elseif ($token === '}') {
                if (array_pop($stack) === 'server') {
                    $servers[count($servers) - 1]['end'] = $line;
                }

                $words = '';
            } elseif ($token === ';') {
                $said = preg_split('/\s+/', trim($words), 2) ?: [];

                if ($stack !== [] && end($stack) === 'server' && isset($said[1]) && in_array($said[0], ['listen', 'server_name', 'root'], true)) {
                    $at = &$servers[count($servers) - 1][$said[0]];
                    $at = array_merge($at, $said[0] === 'server_name' ? (preg_split('/\s+/', $said[1]) ?: []) : [$said[1]]);
                    unset($at);
                }

                $words = '';
            } else {
                if (trim($words) === '' && trim($token) !== '') {
                    $from = $line;
                }

                $words .= $token;
            }

            $line += substr_count($token, "\n");
        }

        return array_values(array_filter($servers, static fn (array $server): bool => $server['end'] > 0));
    }
}
