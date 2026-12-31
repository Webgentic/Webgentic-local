<?php

declare(strict_types=1);

namespace Webgentic\Local\Browser;

use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\Json;
use Webgentic\Local\Support\Logger;

/**
 * The browser that comes with the product: browser/look.mjs, run by Node with Playwright.
 *
 * It opens web pages, which run whatever scripts they carry, so it never runs as the service's
 * own user (who holds the Claude sign-in) and never as root. On a server it runs as the
 * website's own user through sudo, with one rule that names node and the script and nothing
 * else; the job goes in on standard input. On Windows, for development, it runs as whoever is
 * at the machine.
 *
 * What comes back is another user's word about a stranger's page. Each line is checked against
 * what was asked for before anything is written.
 */
final class Browser
{
    public const VIEWS = ['desktop', 'phone'];

    private const ID = '/^[a-z0-9][a-z0-9-]{0,40}$/D';
    private const MAX_PAGES = 20;
    private const MAX_JOB = 10 * 1048576;
    private const MAX_PICTURE = 3 * 1048576;
    private const MAX_FACTS = 400 * 1024;
    /** A picture of 3 MB in base64, and room for the words round it. */
    private const MAX_LINE = 4 * 1048576 + 65536;
    private const MAX_OUTPUT = 250 * 1048576;

    /** @var array{windows: bool, uid: int, folder: string, nodes: list<string>, trusted: \Closure(string): bool} */
    private array $system;

    /** @var array{ready: bool, why: string, command: string, version: string}|null */
    private ?array $state = null;

    private ?bool $sandbox = null;

    /**
     * @param \Closure(list<string>, array<string, string>): array{0: resource, 1: array<int, resource>}|null $start
     *        For tests: how a process is started. Returns what proc_open would: the process, and
     *        [0 => its input, 1 => its output to read, 2 => its errors].
     * @param array{windows?: bool, uid?: int, folder?: string, trusted?: \Closure(string): bool} $system
     *        For tests: the machine to behave as.
     */
    public function __construct(private Config $config, private ?\Closure $start = null, array $system = [])
    {
        $windows = $system['windows'] ?? DIRECTORY_SEPARATOR === '\\';

        $this->system = $system + [
            'windows' => $windows,
            'uid' => function_exists('posix_geteuid') ? posix_geteuid() : -1,
            'folder' => str_replace('\\', '/', dirname(__DIR__, 2)) . '/browser',
            'nodes' => $windows ? ['node'] : ['/usr/bin/node', '/usr/local/bin/node'],
            'trusted' => Installation::rootOnly(...),
        ];
    }

    /** Whether Chrome had its own sandbox the last time it looked; null before it has. */
    public function sandboxed(): ?bool
    {
        return $this->sandbox;
    }

    /** The Node program: browser.node in the configuration, else where it is usually found. */
    public function node(): ?string
    {
        $set = trim((string) $this->config->get('browser.node', ''));

        foreach ($set !== '' ? [$set] : $this->system['nodes'] as $path) {
            // The configuration is the service's to write: nothing but Node is taken from it.
            if (preg_match('~(^|[/\\\\])node(js)?(-?\d+(\.\d+)*)?(\.exe)?$~iD', $path) !== 1) {
                continue;
            }

            // On Windows the name is enough: it is found on the PATH.
            if (($path === 'node' && $this->system['windows']) || (preg_match('~^(/|[A-Za-z]:[\\\\/])~', $path) === 1 && is_file($path))) {
                return $path;
            }
        }

        return null;
    }

    public function folder(): string
    {
        return $this->system['folder'];
    }

    /** @return list<string>|null Node and the script, as the sudo rule names them. */
    public function argv(): ?array
    {
        $node = $this->node();

        return $node === null ? null : [$node, $this->folder() . '/look.mjs'];
    }

    /** True when the library and Chrome are in the product's folder, whoever may run them. */
    public function installed(): bool
    {
        return is_file($this->folder() . '/look.mjs') && $this->installedVersion() === $this->pinned() && $this->downloaded();
    }

    /** The oldest Node that will do: 18, or more if the pinned library asks for more. */
    public function nodeNeeded(): int
    {
        $lock = $this->json('package-lock.json');
        $said = (string) ($lock['packages']['node_modules/playwright-core']['engines']['node'] ?? '');

        return preg_match('/(\d+)/', $said, $m) === 1 ? max(18, (int) $m[1]) : 18;
    }

    /**
     * Can it run? `why` and `command` are for a person: what is wrong, and what to run.
     *
     * @return array{ready: bool, why: string, command: string, version: string}
     */
    public function state(): array
    {
        return $this->state ??= $this->findState();
    }

    /**
     * Look at pages of the website. Writes <id>-<view>.jpg (what a visitor sees first),
     * <id>-<view>-full.jpg (the whole page) and <id>-<view>.json (facts) into $folder.
     *
     * @param array<string, mixed> $job
     * @param ?\Closure(array<string, mixed>): void $onEvent open, shot and page, as they happen.
     * @return array{pages: list<array{id: string, view: string, url: string, ok: bool, error: string, pictures: list<string>, facts: array<string, mixed>}>, error: string}
     */
    public function look(array $job, string $folder, ?\Closure $onEvent = null, int $seconds = 150): array
    {
        $clean = $this->cleanJob($job, $seconds);

        if (is_string($clean)) {
            return ['pages' => [], 'error' => $clean];
        }

        $rows = [];
        $full = [];

        foreach ($clean['pages'] as $page) {
            $full[$page['id']] = $page['full'];

            foreach ($page['views'] as $view) {
                $rows[$page['id'] . ' ' . $view] = ['id' => $page['id'], 'view' => $view, 'url' => $page['url'], 'ok' => false, 'error' => '', 'pictures' => [], 'facts' => []];
            }
        }

        $state = $this->state();

        if (!$state['ready']) {
            $error = trim($state['why'] . ' ' . ($state['command'] === '' ? '' : 'Run: ' . $state['command']));

            return ['pages' => array_values(array_map(static fn (array $row): array => ['error' => $error] + $row, $rows)), 'error' => $error];
        }

        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            return ['pages' => [], 'error' => 'The folder for the pictures could not be made.'];
        }

        // What an earlier look left under these names must not pass for this one's.
        foreach ($rows as $row) {
            foreach (['.jpg', '-full.jpg', '.json'] as $end) {
                @unlink($folder . '/' . $row['id'] . '-' . $row['view'] . $end);
            }
        }

        $done = [];
        $problem = '';
        $buffer = '';
        $skipping = false;

        $take = function (string $line) use (&$rows, &$done, &$problem, $full, $folder, $onEvent): void {
            $said = json_decode($line, true, 64, JSON_INVALID_UTF8_SUBSTITUTE);
            $kind = is_array($said) ? ($said['kind'] ?? null) : null;

            if ($kind === 'error') {
                $problem = self::words($said['error'] ?? '', 3000);

                return;
            }

            if ($kind === 'browser') {
                $this->sandbox = ($said['sandbox'] ?? null) === true;

                return;
            }

            $page = $said['page'] ?? null;
            $view = $said['view'] ?? null;

            // Only a page and view that were asked for: these two make the file names.
            if (!is_string($page) || !is_string($view) || !isset($rows[$page . ' ' . $view])) {
                return;
            }

            $key = $page . ' ' . $view;
            $name = $page . '-' . $view;

            if ($kind === 'open') {
                $this->tell($onEvent, ['kind' => 'open', 'page' => $page, 'view' => $view]);
            } elseif ($kind === 'shot') {
                $whole = ($said['full'] ?? false) === true;
                $data = is_string($said['data'] ?? null) ? base64_decode($said['data'], true) : false;

                if (($whole && !$full[$page]) || !is_string($data) || !self::isJpeg($data)) {
                    return;
                }

                $file = $name . ($whole ? '-full' : '') . '.jpg';

                if (file_put_contents($folder . '/' . $file, $data) === strlen($data)) {
                    $rows[$key]['pictures'][] = $file;
                    $this->tell($onEvent, ['kind' => 'shot', 'page' => $page, 'view' => $view, 'name' => $file]);
                }
            } elseif ($kind === 'facts') {
                $facts = $this->capped($said['facts'] ?? null);

                if ($facts !== null && file_put_contents($folder . '/' . $name . '.json', Json::encode($facts)) !== false) {
                    $rows[$key]['facts'] = $facts;
                }
            } elseif ($kind === 'page') {
                $done[$key] = true;
                $rows[$key]['ok'] = ($said['ok'] ?? null) === true;
                $rows[$key]['error'] = self::words($said['error'] ?? '', 300);
                $this->tell($onEvent, ['kind' => 'page', 'page' => $page, 'view' => $view, 'ok' => $rows[$key]['ok'], 'error' => $rows[$key]['error']]);
            }
        };

        $ran = $this->run(
            $this->asSiteUser($this->argv() ?? []),
            Json::encode($clean + ($this->config->get('browser.without_sandbox', false) === true ? ['sandbox' => false] : [])),
            max(1, $seconds),
            static function (string $more) use (&$buffer, &$skipping, $take): void {
                $buffer .= $more;

                while (($end = strpos($buffer, "\n")) !== false) {
                    if (!$skipping && $end <= self::MAX_LINE) {
                        $take(substr($buffer, 0, $end));
                    }

                    $skipping = false;
                    $buffer = substr($buffer, $end + 1);
                }

                // A line longer than any picture is thrown away as it comes.
                if (strlen($buffer) > self::MAX_LINE) {
                    $buffer = '';
                    $skipping = true;
                }
            }
        );

        if ($ran['late']) {
            $problem = 'The browser did not finish in time.';
        } elseif ($ran['exit'] !== 0 && $problem === '') {
            $said = trim(strtok($ran['errors'], "\n") ?: '');
            $problem = 'The browser could not be run' . ($said === '' ? '.' : ': ' . self::words(Logger::scrub($said), 300));
        }

        foreach ($rows as $key => $row) {
            if (!isset($done[$key])) {
                $rows[$key]['error'] = $problem !== '' ? $problem : 'The browser stopped before it finished this page.';
            }
        }

        return ['pages' => array_values($rows), 'error' => $problem];
    }

    /** @return array{ready: bool, why: string, command: string, version: string} */
    private function findState(): array
    {
        $windows = $this->system['windows'];
        $instance = (string) $this->config->get('instance', '');
        $command = ($windows ? '' : 'sudo ') . 'php ' . dirname($this->folder()) . '/bin/wgl browser:install' . ($instance === '' ? '' : ' --instance ' . $instance);
        $installed = $this->installedVersion();
        $chromium = $this->chromium();
        $version = $installed === '' ? '' : ($chromium['browserVersion'] === '' ? '' : 'Chromium ' . $chromium['browserVersion'] . ', ') . 'Playwright ' . $installed;
        $not = static fn (string $why, string $what = ''): array => ['ready' => false, 'why' => $why, 'command' => $what !== '' ? $what : $command, 'version' => $version];
        $user = (string) $this->config->get('site_user', '');

        if (!$windows && $user === '') {
            return $not('The browser runs only as the website\'s own user, and this install names none (site_user).', 'set \'site_user\' in the configuration, then ' . $command);
        }

        if (!$windows && !$this->ordinary($user)) {
            return $not('site_user is "' . $user . '", which is not an ordinary user for this. The browser never runs as root or as one of Webgentic Local\'s own users.', 'set \'site_user\' to the website\'s own user, then ' . $command);
        }

        $node = $this->node();
        $needed = $this->nodeNeeded();
        $getNode = 'install Node.js ' . $needed . ' or newer (with npm), then ' . $command;

        if ($node === null) {
            return $not('Node.js is not on this server.', $getNode);
        }

        if ($installed === '' || !is_file($this->folder() . '/look.mjs')) {
            return $not('The browser is not installed.');
        }

        if ($installed !== $this->pinned()) {
            return $not('The installed browser is from another version of Webgentic Local.');
        }

        if (!$this->downloaded()) {
            return $not('Chrome is not downloaded.');
        }

        // Root takes these paths from a file the service's user can write, so it runs nothing
        // that somebody else could have put there or could change.
        if (!$windows && $this->system['uid'] === 0) {
            foreach ((array) $this->argv() as $path) {
                if (!($this->system['trusted'])($path)) {
                    return $not($path . ' can be changed by someone other than root, so root does not run it.', 'make it and the folders above it root\'s (chown root:root, chmod go-w), then ' . $command);
                }
            }
        }

        // Never as root itself, whatever the program.
        $asked = $this->ask($this->system['uid'] === 0 ? $this->asSiteUser([$node, '--version']) : [$node, '--version']);

        if ($asked['exit'] !== 0 || preg_match('/^v(\d+)\./', trim($asked['said']), $m) !== 1) {
            return $not('Node.js at ' . $node . ' did not answer.', $getNode);
        }

        if ((int) $m[1] < $needed) {
            return $not('Node.js ' . self::words(trim($asked['said']), 20) . ' is too old: ' . $needed . ' or newer is needed.', $getNode);
        }

        if (!$windows) {
            $whose = $this->system['uid'] === 0 ? ['-U', (string) $this->config->get('agent_user', 'wgl-agent')] : [];

            if ($this->ask(['sudo', '-n', '-l', ...$whose, '-u', $user, ...(array) $this->argv()])['exit'] !== 0) {
                return $not('The sudo rule that lets the service run it as ' . $user . ' is not there.');
            }
        }

        return ['ready' => true, 'why' => '', 'command' => '', 'version' => $version];
    }

    /**
     * From root, away from the terminal it was started in: a program that shares root's terminal
     * could type into it.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    private function asSiteUser(array $argv): array
    {
        return $this->system['windows'] ? $argv : [
            ...($this->system['uid'] === 0 ? ['setsid', '-w'] : []),
            'sudo', '-n', '-u', (string) $this->config->get('site_user', ''), '--', ...$argv,
        ];
    }

    /** @param list<string> $argv @return array{exit: int, said: string} */
    private function ask(array $argv): array
    {
        $said = '';
        $ran = $this->run($argv, '', 15, static function (string $more) use (&$said): void {
            $said = substr($said . $more, 0, 4000);
        });

        return ['exit' => $ran['late'] ? -1 : $ran['exit'], 'said' => $said];
    }

    /**
     * Run a program to its end or to its time limit. Its output goes to a file, not a pipe: on
     * Windows PHP cannot read a pipe without waiting on it, and Chrome can inherit one and hold
     * it open (see TurnRunner).
     *
     * @param list<string> $argv
     * @param \Closure(string): void $read Given the output as it grows.
     * @return array{exit: int, late: bool, errors: string}
     */
    private function run(array $argv, string $input, int $seconds, \Closure $read): array
    {
        $work = str_replace('\\', '/', sys_get_temp_dir()) . '/wgl-look-' . bin2hex(random_bytes(8));

        if (!@mkdir($work, 0700) || !@mkdir($work . '/home', 0700)) {
            return ['exit' => -1, 'late' => false, 'errors' => 'No temporary folder could be made.'];
        }

        // A closed list. sudo drops most of it again, so look.mjs sets its own home and browsers.
        $env = [
            'PATH' => $this->system['windows'] ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'C.UTF-8',
            'HOME' => $work . '/home',
            'PLAYWRIGHT_BROWSERS_PATH' => $this->folder() . '/browsers',
        ];

        // Development only: Node does not start on Windows without these two.
        if ($this->system['windows'] && DIRECTORY_SEPARATOR === '\\') {
            $env += ['SystemRoot' => (string) getenv('SystemRoot'), 'TEMP' => $work . '/home'];
        }

        $late = false;
        $exit = -1;
        $errors = '';
        $process = null;
        $pipes = [];

        try {
            [$process, $pipes] = $this->start === null ? $this->open($argv, $env, $work) : ($this->start)($argv, $env);

            if (!is_resource($process)) {
                return ['exit' => -1, 'late' => false, 'errors' => 'It could not be started.'];
            }

            // One that was refused is gone before it reads, and writing to it is not an error here.
            // The job is one line. The pipe then stays open for as long as somebody waits here: when it
            // closes, whatever the reason, look.mjs closes Chrome and ends.
            if ($input === '') {
                fclose($pipes[0]);
            } else {
                @fwrite($pipes[0], $input . "\n");
            }

            $until = microtime(true) + $seconds;
            $total = 0;
            $drain = static function () use ($pipes, $read, &$total): void {
                // A seek to where it is lets PHP read what a file has grown by.
                @fseek($pipes[1], (int) ftell($pipes[1]));

                while ($total < self::MAX_OUTPUT && is_string($more = fread($pipes[1], 1048576)) && $more !== '') {
                    $total += strlen($more);
                    $read($more);
                }
            };

            while (true) {
                $status = proc_get_status($process);
                $drain();

                if (!$status['running']) {
                    $exit = (int) $status['exitcode'];
                    break;
                }

                if (microtime(true) >= $until) {
                    $late = true;
                    break;
                }

                usleep(50000);
            }

            if ($late) {
                self::end($process, $pipes);
                $drain();
            }

            if (isset($pipes[2])) {
                @fseek($pipes[2], 0);
                $errors = (string) fread($pipes[2], 4000);
                fclose($pipes[2]);
            }

            fclose($pipes[1]);
        } finally {
            // Also when the reader threw, because the run it was for was stopped.
            is_resource($process) && self::end($process, $pipes);
            self::remove($work);
        }

        return ['exit' => $exit, 'late' => $late, 'errors' => $errors];
    }

    /**
     * Stop it if it still runs, and let go of it.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function end($process, array $pipes): void
    {
        is_resource($pipes[0] ?? null) && fclose($pipes[0]);

        if (proc_get_status($process)['running']) {
            // Asked first: sudo passes this on, which it cannot do with a kill.
            @proc_terminate($process);

            for ($i = 0; $i < 60 && proc_get_status($process)['running']; $i++) {
                usleep(50000);
            }

            if (proc_get_status($process)['running']) {
                @proc_terminate($process, 9);
                usleep(200000);
            }
        }

        // One that would not stop is left to its own time limit: closing it would wait for it.
        if (!proc_get_status($process)['running']) {
            proc_close($process);
        }
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     * @return array{0: resource|false, 1: array<int, resource>}
     */
    private function open(array $argv, array $env, string $work): array
    {
        $old = umask(0077);
        $process = @proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['file', $work . '/out', 'w'], 2 => ['file', $work . '/errors', 'w']],
            $pipes,
            is_dir($this->folder()) ? $this->folder() : null,
            $env
        );
        umask($old);

        if (!is_resource($process)) {
            return [false, []];
        }

        return [$process, [0 => $pipes[0], 1 => fopen($work . '/out', 'rb'), 2 => fopen($work . '/errors', 'rb')]];
    }

    /**
     * The job with only what the browser takes, or why it is refused.
     *
     * @param array<string, mixed> $job
     * @return array{site: string, seconds: int, pages: list<array<string, mixed>>}|string
     */
    private function cleanJob(array $job, int $seconds): array|string
    {
        $no = static fn (string $why): string => 'The browser does not take this job: ' . $why . '.';
        $site = self::address($job['site'] ?? null);
        $pages = $job['pages'] ?? null;

        if ($site === null) {
            return $no('the website\'s address must be http or https');
        }

        if (!is_array($pages) || !array_is_list($pages) || $pages === [] || count($pages) > self::MAX_PAGES) {
            return $no('it must name 1 to ' . self::MAX_PAGES . ' pages');
        }

        $clean = [];

        foreach ($pages as $page) {
            $id = is_array($page) ? ($page['id'] ?? null) : null;

            if (!is_string($id) || preg_match(self::ID, $id) !== 1 || isset($clean[$id])) {
                return $no('each page needs a name of its own, in small letters, digits and hyphens');
            }

            $url = $page['url'] ?? null;
            $views = $page['views'] ?? null;

            if (self::address($url) !== $site) {
                return $no('the page "' . $id . '" is not on this website');
            }

            if (!is_array($views) || $views === [] || array_diff($views, self::VIEWS) !== [] || count(array_unique($views)) !== count($views)) {
                return $no('the views are desktop and phone');
            }

            $cookies = [];

            foreach ((array) ($page['cookies'] ?? []) as $cookie) {
                $name = $cookie['name'] ?? null;
                $value = $cookie['value'] ?? null;

                if (
                    !is_string($name) || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,200}$/D', $name) !== 1
                    || !is_string($value) || strlen($value) > 4096 || preg_match('/[\x00-\x1F;]/', $value) === 1
                ) {
                    return $no('a cookie is not one a browser would send');
                }

                $cookies[] = ['name' => $name, 'value' => $value];
            }

            $serve = [];

            foreach ((array) ($page['serve'] ?? []) as $address => $one) {
                $type = $one['type'] ?? null;
                $body = $one['base64'] ?? null;

                if (
                    self::address($address) !== $site || !is_string($type) || preg_match('~^[\w.+-]+/[\w.+-]+(; ?charset=[\w-]+)?$~D', $type) !== 1
                    || !is_string($body) || base64_decode($body, true) === false
                ) {
                    return $no('a file to serve must be at this website\'s own address, with its type');
                }

                $serve[(string) $address] = ['type' => $type, 'base64' => $body];
            }

            $clean[$id] = [
                'id' => $id,
                'url' => (string) $url,
                'views' => array_values($views),
                'measure' => ($page['measure'] ?? false) === true,
                'full' => ($page['full'] ?? false) === true,
                'cookies' => $cookies,
                // An empty map stays a map in JSON.
                'serve' => $serve === [] ? new \stdClass() : $serve,
            ];
        }

        // It is told to stop itself a little before it would be stopped.
        $clean = ['site' => (string) $job['site'], 'seconds' => max(1, $seconds - 5), 'pages' => array_values($clean)];

        try {
            return strlen(Json::encode($clean)) <= self::MAX_JOB ? $clean : $no('it is too big');
        } catch (\JsonException) {
            return $no('it holds text that is not UTF-8');
        }
    }

    /** The website an http(s) address belongs to: host without www, and a port that is not the usual one. */
    private static function address(mixed $url): ?string
    {
        if (!is_string($url) || preg_match('/^https?:\/\/[^\s\x00-\x1F\\\\]+$/iD', $url) !== 1) {
            return null;
        }

        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = $parts['port'] ?? 0;

        return preg_replace('/^www\./', '', $host) . ':' . ($port === (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80) ? 0 : $port);
    }

    /** Facts as they will be kept, or null when they are too big to keep. */
    private function capped(mixed $facts): ?array
    {
        if (!is_array($facts)) {
            return null;
        }

        try {
            if (strlen(Json::encode($facts)) > self::MAX_FACTS) {
                return null;
            }

            $kept = json_decode(Json::encodeCapped($facts), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($kept) && !isset($kept['_dropped']) ? $kept : null;
    }

    private static function isJpeg(string $data): bool
    {
        return strlen($data) < self::MAX_PICTURE
            && str_starts_with($data, "\xFF\xD8\xFF")
            && str_ends_with($data, "\xFF\xD9")
            && (@getimagesizefromstring($data)[2] ?? null) === IMAGETYPE_JPEG;
    }

    private static function words(mixed $said, int $most): string
    {
        return is_string($said) ? mb_strcut($said, 0, $most, 'UTF-8') : '';
    }

    private function tell(?\Closure $onEvent, array $event): void
    {
        if ($onEvent !== null) {
            $onEvent($event);
        }
    }

    /** Not root, and not a user that holds the Claude sign-in or serves the editor. */
    private function ordinary(string $user): bool
    {
        if (
            preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) !== 1 || $user === 'root'
            || Installer::serviceUser($user) || $user === (string) $this->config->get('agent_user', 'wgl-agent')
        ) {
            return false;
        }

        $info = function_exists('posix_getpwnam') ? @posix_getpwnam($user) : false;

        // The same user as this process under another name is no separation either.
        return !is_array($info) || ((int) $info['uid'] !== 0 && (int) $info['uid'] !== $this->system['uid']);
    }

    private function installedVersion(): string
    {
        return (string) ($this->json('node_modules/playwright-core/package.json')['version'] ?? '');
    }

    /** The version this release of Webgentic Local was made with. */
    private function pinned(): string
    {
        return (string) ($this->json('package.json')['dependencies']['playwright-core'] ?? '');
    }

    /** @return array{revision: string, browserVersion: string} */
    private function chromium(): array
    {
        foreach ((array) ($this->json('node_modules/playwright-core/browsers.json')['browsers'] ?? []) as $browser) {
            if (($browser['name'] ?? '') === 'chromium-headless-shell') {
                return ['revision' => (string) ($browser['revision'] ?? ''), 'browserVersion' => (string) ($browser['browserVersion'] ?? '')];
            }
        }

        return ['revision' => '', 'browserVersion' => ''];
    }

    private function downloaded(): bool
    {
        $revision = $this->chromium()['revision'];

        return $revision !== '' && is_file($this->folder() . '/browsers/chromium_headless_shell-' . $revision . '/INSTALLATION_COMPLETE');
    }

    /** @return array<string, mixed> A JSON file of the browser folder, or nothing. */
    private function json(string $file): array
    {
        $read = @file_get_contents($this->folder() . '/' . $file);
        $value = is_string($read) ? json_decode($read, true) : null;

        return is_array($value) ? $value : [];
    }

    /** Our own temporary folder. A link in it is removed, never followed. */
    private static function remove(string $folder): void
    {
        foreach (@scandir($folder) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $folder . '/' . $name;

            if (is_dir($path) && !is_link($path)) {
                self::remove($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($folder);
    }
}
