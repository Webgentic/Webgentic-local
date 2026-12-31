<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use Closure;
use RuntimeException;
use Throwable;
use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Config;

/**
 * `wgl doctor --bundle`: one plain text file a developer can attach to a bug report.
 *
 * It is built to be read through before it is sent. Configuration values are shown only for an
 * allow-list of harmless keys; every other key says "set" or "not set". The database contributes
 * a schema version and row counts, never a row. The log's last lines pass through the secret
 * masking ErrorLog uses and the secret scanner. Then one last pass over the WHOLE text replaces
 * the site's and the app's paths, host names, email addresses and IP addresses, so a doctor
 * message that names one is covered too.
 */
final class Bundle
{
    private const LOG_LINES = 100;
    private const LOG_TAIL_BYTES = 262144;
    private const LOG_LINE_MAX = 500;

    /** Keys whose value is safe to print. Everything else prints "set" or "not set". */
    private const SAFE_KEYS = [
        'cms',
        'preview.enabled',
        'dock.enabled',
        'updates.check_enabled',
        'bridge.transport',
        'bridge.allow_tcp',
        'bridge.tcp_port',
        'bridge.timeout_seconds',
        'attachments.keep_days',
        'agent.turn_timeout_seconds',
        'auth.session_idle_seconds',
        'auth.session_absolute_seconds',
        'auth.ticket_ttl_seconds',
        'auth.lockout_threshold',
        'auth.lockout_window_seconds',
        'auth.lockout_max_seconds',
        'auth.cms_auto_create_users',
    ];

    private const EXTENSIONS = ['pdo_sqlite', 'sqlite3', 'json', 'mbstring', 'zip', 'sodium', 'openssl', 'curl', 'posix', 'fileinfo', 'intl'];

    /** Config keys holding a folder or file path. Their values are replaced by [path]. */
    private const PATH_KEYS = [
        'site_doc_root', 'site_app_root', 'data_dir', 'stage_root', 'files_root', 'preview_root',
        'agent.claude_home', 'agent.claude_config_dir', 'agent.token_file', 'bridge.socket', 'log.path', 'database_path',
    ];

    public static function defaultName(int $now): string
    {
        return 'wgl-doctor-' . date('Ymd-His', $now) . '.txt';
    }

    /**
     * Build the bundle text.
     *
     * @param list<array{severity: string, check: string, detail: string, remedy: string}>|null $findings
     *        The doctor's results; null runs the doctor.
     */
    public static function build(string $configPath, string $repoRoot, string $version, ?array $findings = null, ?int $now = null, ?Closure $kept = null): string
    {
        $now ??= time();

        try {
            $config = Config::fromFile($configPath);
        } catch (Throwable) {
            $config = new Config([]);
        }

        $out = [];
        $out[] = 'Read this through before you send it. Webgentic has taken out the secrets, paths, host names, email addresses and IP addresses it could find; it may have missed one.';
        $out[] = 'Made by: php bin/wgl doctor --bundle, ' . gmdate('Y-m-d H:i:s', $now) . ' UTC';
        $out[] = '';

        $out[] = '== Webgentic ==';
        $out[] = 'Version: ' . $version;
        $out[] = 'Git commit: ' . self::gitCommit($repoRoot);
        $out[] = '';

        $out[] = '== PHP and system ==';
        $out[] = 'PHP: ' . PHP_VERSION . ', SAPI ' . PHP_SAPI;
        $out[] = 'OS: ' . PHP_OS_FAMILY . ' (' . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m') . ')';
        $present = [];
        $missing = [];

        foreach (self::EXTENSIONS as $extension) {
            if (extension_loaded($extension)) {
                $present[] = $extension;
            } else {
                $missing[] = $extension;
            }
        }

        $out[] = 'Extensions loaded: ' . implode(', ', $present);
        $out[] = 'Extensions not loaded: ' . ($missing === [] ? 'none' : implode(', ', $missing));
        $out[] = '';

        $out[] = '== Doctor checks ==';

        try {
            $findings ??= Doctor::run($configPath);
        } catch (Throwable $e) {
            $findings = [];
            $out[] = 'The doctor could not run: ' . $e->getMessage();
        }

        foreach ($findings as $finding) {
            $out[] = '[' . $finding['severity'] . '] ' . $finding['check'] . ': ' . $finding['detail'];

            if ($finding['remedy'] !== '') {
                $out[] = '    -> ' . $finding['remedy'];
            }
        }

        $out[] = '';

        $out[] = '== Configuration (values only for harmless keys) ==';

        foreach (self::flatten($config->all()) as $key => $value) {
            $out[] = $key . ': ' . (in_array($key, self::SAFE_KEYS, true) ? self::safeValue($value) : (self::isEmpty($value) ? 'not set' : 'set'));
        }

        $out[] = '';

        // Root opens neither: the settings name them, and the service's user can write the settings.
        $read = $kept === null ? self::kept($config) : $kept();

        $out[] = '== Database ==';
        array_push($out, ...$read['database']);
        $out[] = '';

        $out[] = '== Agent log, last ' . self::LOG_LINES . ' lines (masked) ==';
        array_push($out, ...$read['log']);
        $out[] = '';

        return self::scrub(implode("\n", $out), self::paths($config, $configPath, $repoRoot), self::hosts($config));
    }

    /**
     * Write the bundle. "-" prints it to stdout. Never overwrites a file.
     *
     * @param list<array{severity: string, check: string, detail: string, remedy: string}>|null $findings
     * @return string The path written, or "-".
     */
    public static function write(string $configPath, string $repoRoot, string $version, ?string $target, ?array $findings = null, ?int $now = null, ?Closure $kept = null): string
    {
        $now ??= time();
        $text = self::build($configPath, $repoRoot, $version, $findings, $now, $kept) . "\n";

        if ($target === '-') {
            echo $text;

            return '-';
        }

        if ($target === null || $target === '') {
            $target = rtrim((string) getcwd(), '/\\') . '/' . self::defaultName($now);
        }

        if (file_exists($target)) {
            throw new RuntimeException($target . ' already exists. Give another name, or move it away.');
        }

        // Anything in the site's own folder can be read by anyone with its address.
        $folder = realpath(dirname($target));

        try {
            $site = (string) Config::fromFile($configPath)->get('site_doc_root', '');
        } catch (Throwable) {
            $site = '';
        }

        foreach ([$site, $repoRoot . '/public'] as $public) {
            $public = $public === '' ? false : realpath($public);

            if ($folder !== false && $public !== false && str_starts_with($folder . DIRECTORY_SEPARATOR, rtrim($public, '/\\') . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('That is inside a public folder, where anyone could read it. Give a name outside it: --bundle /tmp/report.txt');
            }
        }

        $old = umask(0077);

        try {
            $handle = @fopen($target, 'xb');
        } finally {
            umask($old);
        }

        if ($handle === false) {
            throw new RuntimeException('Cannot create ' . $target . ' (it may already exist, or the folder is not writable).');
        }

        $all = fwrite($handle, $text) === strlen($text);
        $all = fclose($handle) && $all;

        if (!$all) {
            @unlink($target);

            throw new RuntimeException('Could not write all of ' . $target . '. Is the disk full?');
        }

        @chmod($target, 0600);

        return $target;
    }

    /** @return array{database: list<string>, log: list<string>} What only the service's own files can say. */
    public static function kept(Config $config): array
    {
        return ['database' => self::database($config), 'log' => self::logTail($config)];
    }

    /**
     * @param ?Closure(string): (array{uid: int}|false) $account For tests.
     * @return list<string> How root has the service's user read its database and log.
     */
    public static function keptCommand(string $agentUser, string $repoRoot, string $configPath, ?Closure $account = null): array
    {
        return array_merge(
            ClaudeCheck::asAgent($agentUser, '/nonexistent', $account),
            ['WGL_AS_AGENT=1', PHP_BINARY, $repoRoot . '/bin/wgl', 'doctor:kept', '--config', $configPath]
        );
    }

    /** @return array{database: list<string>, log: list<string>} */
    public static function keptBy(string $agentUser, string $repoRoot, string $configPath): array
    {
        $said = json_decode((string) Config::said(self::keptCommand($agentUser, $repoRoot, $configPath)), true);
        $none = ['The user ' . $agentUser . ' could not read it.'];
        $lines = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, is_string(...))) : $none;

        return ['database' => $lines($said['database'] ?? null), 'log' => $lines($said['log'] ?? null)];
    }

    // ------------------------------------------------------------------------ pieces --

    private static function gitCommit(string $repoRoot): string
    {
        if (!is_dir($repoRoot . '/.git')) {
            return 'unknown (not a git checkout)';
        }

        $process = @proc_open(['git', '-C', $repoRoot, 'rev-parse', '--short', 'HEAD'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return 'unknown';
        }

        $stdout = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && preg_match('/^[0-9a-f]{4,40}$/D', $stdout) === 1 ? $stdout : 'unknown';
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed> Dotted key => value; a list or empty array is one entry.
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $name = $prefix . $key;

            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                $flat += self::flatten($value, $name . '.');
            } else {
                $flat[$name] = $value;
            }
        }

        return $flat;
    }

    private static function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function safeValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value) && preg_match('/^[A-Za-z0-9_.-]{1,40}$/D', $value) === 1) {
            return $value;
        }

        return self::isEmpty($value) ? 'not set' : 'set';
    }

    /** @return list<string> */
    private static function database(Config $config): array
    {
        $override = (string) $config->get('database_path', '');
        $file = $override !== '' ? $override : rtrim((string) $config->get('data_dir', ''), '/\\') . '/webgentic.sqlite';

        if ($file === '/webgentic.sqlite' || !is_file($file)) {
            return ['No database file found. Run: php bin/wgl migrate'];
        }

        try {
            $db = Database::open($file);
            $lines = ['Schema version: ' . Migrations::version($db)];
            $tables = $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");

            foreach ($tables as $table) {
                $name = (string) $table['name'];
                $count = $db->selectOne('SELECT COUNT(*) AS n FROM "' . str_replace('"', '""', $name) . '"');
                $lines[] = $name . ': ' . (int) ($count['n'] ?? 0);
            }

            return $lines;
        } catch (Throwable $e) {
            return ['The database could not be read: ' . $e->getMessage()];
        }
    }

    /** @return list<string> */
    private static function logTail(Config $config): array
    {
        $path = (string) $config->get('log.path', '');

        if ($path === '') {
            return ['No log file is named in the configuration.'];
        }

        if (!is_file($path) || !is_readable($path)) {
            return ['The log file is not there or not readable by this user.'];
        }

        $size = (int) filesize($path);
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return ['The log file could not be opened.'];
        }

        if ($size > self::LOG_TAIL_BYTES) {
            fseek($handle, $size - self::LOG_TAIL_BYTES);
        }

        $text = (string) stream_get_contents($handle);
        fclose($handle);

        $lines = preg_split('/\r\n|\n|\r/', rtrim($text, "\r\n")) ?: [];

        if ($size > self::LOG_TAIL_BYTES) {
            array_shift($lines);
        }

        $lines = array_slice($lines, -self::LOG_LINES);

        if ($lines === [] || $lines === ['']) {
            return ['The log is empty.'];
        }

        $scanner = new SecretScanner();
        $out = [];

        foreach ($lines as $line) {
            $rules = $scanner->scanText($line);

            if ($rules !== []) {
                $out[] = '[line withheld: matched ' . implode(', ', $rules) . ']';
                continue;
            }

            $line = self::mask($line);
            $line = preg_replace('/\$(?:argon2id?|argon2i|2[abxy])\$\S+/', '[hash]', $line) ?? $line;
            // A URL's path and query can carry a token (a webhook, a signed link): keep only the host.
            $line = preg_replace('#\b([a-z][a-z0-9+.-]*)://[^/\s"\'<>]+[^\s"\'<>]*#i', '$1://[host]/[url]', $line) ?? $line;
            $line = preg_replace('/[A-Za-z0-9_+\/=-]{32,}/', '[redacted]', $line) ?? $line;
            $out[] = mb_substr($line, 0, self::LOG_LINE_MAX);
        }

        return $out;
    }

    /** @return list<string> */
    private static function paths(Config $config, string $configPath, string $repoRoot): array
    {
        $paths = [$repoRoot, dirname($configPath)];

        foreach (self::PATH_KEYS as $key) {
            $value = (string) $config->get($key, '');

            if ($value !== '') {
                $paths[] = $value;
                $paths[] = dirname($value);
            }
        }

        $paths[] = (string) getcwd();
        $out = [];

        foreach ($paths as $path) {
            foreach ([$path, (string) realpath($path)] as $candidate) {
                $slash = rtrim(str_replace('\\', '/', $candidate), '/');

                // A path like "/" or "/var" would blank the whole file; only specific ones count.
                if (strlen($slash) >= 5 && substr_count($slash, '/') >= 2) {
                    $out[$slash] = true;
                    $out[str_replace('/', '\\', $slash)] = true;
                }
            }
        }

        $list = array_map('strval', array_keys($out));
        usort($list, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $list;
    }

    /** @return list<string> Host names to hide, each with its parent domains down to two labels. */
    private static function hosts(Config $config): array
    {
        $raw = [gethostname() ?: '', php_uname('n')];
        $values = $config->all();

        // Any address in the configuration, wherever it is: a webhook, another site of theirs.
        array_walk_recursive($values, static function (mixed $value) use (&$raw): void {
            if (is_string($value) && str_contains($value, '://')) {
                $raw[] = (string) (parse_url($value, PHP_URL_HOST) ?: '');
            }
        });

        $hosts = [];

        foreach ($raw as $host) {
            $host = strtolower(trim($host));

            if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                continue;
            }

            $labels = explode('.', $host);

            while (count($labels) >= 2) {
                $hosts[implode('.', $labels)] = true;
                array_shift($labels);
            }

            // A bare machine name (no dots) is still a host name.
            $hosts[$host] = true;
        }

        $list = array_map('strval', array_keys($hosts));
        usort($list, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $list;
    }

    /**
     * The last pass, over the whole text.
     *
     * @param list<string> $paths
     * @param list<string> $hosts
     */
    private static function scrub(string $text, array $paths, array $hosts): string
    {
        foreach ($paths as $path) {
            $text = str_ireplace($path, '[path]', $text);
        }

        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;

        foreach ($hosts as $host) {
            $text = preg_replace('/(?<![A-Za-z0-9-])' . preg_quote($host, '/') . '(?![A-Za-z0-9-])/i', '[host]', $text) ?? $text;
        }

        $octet = '(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)';
        // IPv4 first, with the "::ffff:" an IPv6 socket writes before one.
        $text = preg_replace('/(?:::ffff:)?(?<![\d.])' . $octet . '(?:\.' . $octet . '){3}(?!\d|\.\d)/i', '[ip]', $text) ?? $text;
        $hex = '[0-9a-f]{1,4}';
        $text = preg_replace(
            '/(?<![\w:])(?:(?:' . $hex . ':){7}' . $hex . '|(?:' . $hex . ':){1,7}:(?:' . $hex . '(?::' . $hex . '){0,6})?|:(?::' . $hex . '){1,7})(?:%\w+)?(?![\w:])/i',
            '[ip]',
            $text
        ) ?? $text;

        // Someone's home folder names them, and a password may be written with a colon.
        $text = preg_replace('#(?<![\w.-])(/(?:home|Users)/|[A-Za-z]:\\\\Users\\\\)[^\s/\\\\"\':]+(?:[/\\\\][^\s"\':]*)?#', '[path]', $text) ?? $text;
        $text = preg_replace(
            '/((?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key)\\\\?["\']?\]?\s*(?:=>|[:=])\s*|--password\s+)(?!(?:not )?set\b)(\\\\?"[^"\n]*"|\'[^\'\n]*\'|[^\s,;"\']+)/i',
            '$1[redacted]',
            $text
        ) ?? $text;
        $text = preg_replace('/((?:authorization|cookie)\\\\?["\']?\]?\s*(?:=>|:)\s*)[^\n]+/i', '$1[redacted]', $text) ?? $text;

        // The tail of a private key whose first line is not in the part of the log read here.
        return preg_replace('/(?:^(?:\[redacted\]|[A-Za-z0-9+\/=]{2,})\s*\n)*^.*-----END [A-Z ]*KEY-----.*$/m', '[redacted]', $text) ?? $text;
    }

    /** Passwords in an address, bearer and basic credentials, and the value after a name such as token or key. */
    private static function mask(string $text): string
    {
        $text = preg_replace('/(\b[a-z][a-z0-9+.-]*:\/\/[^:\/\s@]+:)[^@\s]+(@)/i', '$1***$2', $text) ?? $text;
        $text = preg_replace('/(Bearer\s+)[^\s"\']+/i', '$1***', $text) ?? $text;
        $text = preg_replace('/(Authorization:\s*Basic\s+)[^\s"\']+/i', '$1***', $text) ?? $text;

        $names = 'password|passwd|pass|pwd|secret|token|api[_-]?key|key';
        $text = preg_replace(
            '/((?<![A-Za-z])(?:' . $names . ')\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s&,;"\')]+)/i',
            '$1***',
            $text
        ) ?? $text;

        return preg_replace('/("(?:' . $names . ')"\s*:\s*)"[^"]*"/i', '$1"***"', $text) ?? $text;
    }
}
