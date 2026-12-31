<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

/**
 * Finds a website in Apache's own list of virtual hosts, and adds or takes out Webgentic's lines.
 *
 * Apache is asked where the site is (`apachectl -t -D DUMP_VHOSTS`), rather than guessing from
 * file names. The lines sit between two markers just before `</VirtualHost>`, so taking them out
 * touches nothing else, whatever the owner changed in the file since.
 */
final class ApacheSite
{
    /**
     * @return list<array{host: string, aliases: list<string>, address: string, port: int, file: string, line: int}>
     */
    public static function fromDump(string $dump): array
    {
        $sites = [];
        $address = '*';

        foreach (preg_split('/\R/', $dump) ?: [] as $row) {
            if (preg_match('#^(\S+):(?:\d+|\*)\s+is a NameVirtualHost#', $row, $m) === 1) {
                $address = $m[1];
            } elseif (preg_match('#^\s+port (\d+|\*) namevhost (\S+) \((.+):(\d+)\)\s*$#', $row, $m) === 1) {
                $sites[] = ['host' => $m[2], 'aliases' => [], 'address' => $address, 'port' => (int) $m[1], 'file' => $m[3], 'line' => (int) $m[4]];
            } elseif (preg_match('#^\s+(?:wild )?alias (\S+)#', $row, $m) === 1 && $sites !== []) {
                $sites[count($sites) - 1]['aliases'][] = $m[1];
            } elseif (preg_match('#^(\S+):(\d+|\*)\s+(\S+) \((.+):(\d+)\)\s*$#', $row, $m) === 1) {
                $sites[] = ['host' => $m[3], 'aliases' => [], 'address' => $m[1], 'port' => (int) $m[2], 'file' => $m[4], 'line' => (int) $m[5]];
            }
        }

        return $sites;
    }

    /**
     * The virtual host that starts on this line, or null when the line does not start one.
     *
     * @return array{end: int, text: string}|null `end` is the line number of `</VirtualHost>`.
     */
    public static function block(string $conf, int $line): ?array
    {
        $rows = explode("\n", $conf);

        if (preg_match('/^\s*<VirtualHost\s/i', $rows[$line - 1] ?? '') !== 1) {
            return null;
        }

        for ($i = $line; $i < count($rows); $i++) {
            if (preg_match('/^\s*<VirtualHost\s/i', $rows[$i]) === 1) {
                return null;
            }

            if (preg_match('#^\s*</VirtualHost>#i', $rows[$i]) === 1) {
                return ['end' => $i + 1, 'text' => implode("\n", array_slice($rows, $line - 1, $i - $line + 2))];
            }
        }

        return null;
    }

    /** Does this virtual host answer to $host by its own name or an alias in its text? */
    public static function answers(string $name, string $block, string $host): bool
    {
        if (strcasecmp($name, $host) === 0) {
            return true;
        }

        preg_match_all('/^\s*ServerAlias\s+(.+)$/mi', $block, $m);

        return in_array(strtolower($host), preg_split('/\s+/', strtolower(implode(' ', $m[1] ?? []))) ?: [], true);
    }

    /** The one folder the virtual host serves, or null when that is not plain to see. */
    public static function documentRoot(string $block): ?string
    {
        if (preg_match_all('/^\s*DocumentRoot\s+(?:"([^"]+)"|(\S+))\s*$/mi', $block, $m, PREG_SET_ORDER) !== 1) {
            return null;
        }

        $root = rtrim($m[0][1] !== '' ? $m[0][1] : (string) ($m[0][2] ?? ''), '/');

        return str_starts_with($root, '/') && !str_contains($root, '$') ? $root : null;
    }

    /** Why these lines should not be added by a program, or null when they can be. */
    public static function problem(string $block): ?string
    {
        // Our own lines, not the word: the website may well be called that.
        if (preg_match('/^\s*(?:# BEGIN Webgentic Local|Include(?:Optional)?\s+\S*webgentic-local)/mi', $block) === 1) {
            return 'it already has Webgentic lines in it';
        }

        if (preg_match('/^\s*Use\s+\S/mi', $block) === 1) {
            return 'it is built from an Apache macro';
        }

        return self::documentRoot($block) === null ? 'it does not name one DocumentRoot folder' : null;
    }

    /** @return array{0: string, 1: string} */
    public static function markers(string $instance): array
    {
        $name = 'Webgentic Local' . ($instance === '' ? '' : ' (' . $instance . ')');

        return ['# BEGIN ' . $name . '. "wgl uninstall" takes these lines out.', '# END ' . $name];
    }

    /**
     * @param list<string> $files Files to include.
     * @return list<string>
     */
    public static function lines(array $files, string $instance = ''): array
    {
        [$begin, $end] = self::markers($instance);

        return array_merge([$begin], array_map(static fn (string $file): string => 'IncludeOptional ' . $file, $files), [$end]);
    }

    /** @param list<string> $files */
    public static function with(string $conf, int $line, array $files, string $instance = ''): ?string
    {
        $block = self::block($conf, $line);

        if ($block === null) {
            return null;
        }

        $rows = explode("\n", $conf);
        $closing = $rows[$block['end'] - 1];
        $indent = (string) preg_replace('/\S.*$/s', '', $closing) . '    ';
        $ending = str_ends_with($closing, "\r") ? "\r" : '';
        array_splice($rows, $block['end'] - 1, 0, array_map(static fn (string $l): string => $indent . $l . $ending, self::lines($files, $instance)));

        return implode("\n", $rows);
    }

    /**
     * The file without Webgentic's lines. Unchanged when they are not there; null when what is
     * between the markers is not exactly what was put there, so a person has to look.
     *
     * @param list<string>  $files  The files that were included.
     * @param ?list<string> $wanted The lines that were added, when they are not Apache's.
     */
    public static function without(string $conf, array $files, string $instance = '', ?array $wanted = null): ?string
    {
        $wanted ??= self::lines($files, $instance);
        [$begin, $end] = self::markers($instance);
        $rows = explode("\n", $conf);
        $trimmed = array_map('trim', $rows);
        $starts = array_keys($trimmed, $begin, true);
        $ends = array_keys($trimmed, $end, true);

        if ($starts === [] && $ends === []) {
            return $conf;
        }

        if (count($starts) !== 1 || count($ends) !== 1 || array_slice($trimmed, $starts[0], $ends[0] - $starts[0] + 1) !== $wanted) {
            return null;
        }

        array_splice($rows, $starts[0], $ends[0] - $starts[0] + 1);

        return implode("\n", $rows);
    }

    /** The status a site on this server answers with, or 0. Certificates are not checked: it is this server. */
    public static function status(string $host, string $path = '/', int $port = 443, string $address = '*'): int
    {
        $ip = in_array($address, ['*', '_default_', '0.0.0.0', '[::]'], true) ? '127.0.0.1' : $address;
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client(($port === 443 ? 'ssl' : 'tcp') . '://' . $ip . ':' . $port, $code, $error, 10, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return 0;
        }

        stream_set_timeout($socket, 30);
        fwrite($socket, "GET $path HTTP/1.1\r\nHost: $host\r\nUser-Agent: webgentic-local-install\r\nConnection: close\r\n\r\n");
        $first = (string) fgets($socket, 200);
        fclose($socket);

        return preg_match('#^HTTP/\S+ (\d{3})#', $first, $m) === 1 ? (int) $m[1] : 0;
    }
}
