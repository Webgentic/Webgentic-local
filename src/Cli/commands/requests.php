<?php

/**
 * The commands that open a connection: the update check, the demo and the fetch of the
 * site's own address.
 * The architecture test lets this command file, and no other, do so.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Config;

/**
 * Ask this server for an address of the website, as a visitor would: on the loopback first, then by
 * name when that answers nothing or another site does. Certificates are not checked: it is this server.
 *
 * @return Closure(string): array{0: int, 1: string}
 */
function siteFetch(string $address = '*'): Closure
{
    $first = in_array($address, ['*', '_default_', '0.0.0.0', '[::]', ''], true) ? '127.0.0.1' : $address;

    return static function (string $url) use ($first): array {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $answer = [0, ''];

        foreach (array_unique([$first, $host]) as $to) {
            $context = stream_context_create([
                'http' => ['header' => 'Host: ' . $host . "\r\nUser-Agent: webgentic-local-install\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20],
                'ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $body = @file_get_contents($scheme . '://' . $to . ':' . $port . ($parts['path'] ?? '/'), false, $context, 0, 262144);
            $head = $http_response_header[0] ?? '';

            if ($body !== false && preg_match('#^HTTP/\S+ (\d{3})#', $head, $m) === 1) {
                $answer = [(int) $m[1], $body];

                if ($answer[0] !== 404) {
                    break;
                }
            }
        }

        return $answer;
    };
}

/**
 * `wgl demo [folder]`: a small sample website and Webgentic on it, on this computer only, to try
 * before installing anything. No root, no web server, no change outside the one folder. It runs
 * until Ctrl+C; the same command carries on where it was.
 *
 * `--recorded` is the only way recorded answers are switched on, for a new demo: see RecordedAnswers.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdDemo(array $options, string $repoRoot): int
{
    $home = (string) (getenv('HOME') ?: getenv('USERPROFILE'));
    $folder = is_string($options[0] ?? null) ? $options[0] : ($home === '' ? '' : $home . '/webgentic-demo');
    $unknown = array_filter(array_keys($options), static fn (string|int $name): bool => !in_array($name, ['config', 'instance', 'port', 'recorded', 0], true));
    $port = (int) (is_string($options['port'] ?? null) ? $options['port'] : 8700);
    $recorded = isset($options['recorded']);

    // "--recorded <folder>" would read the folder as its value: it takes none, so say the order.
    if ($unknown !== [] || ($recorded && $options['recorded'] !== true) || $folder === '' || $port < 1024 || $port > 65000) {
        fwrite(STDERR, "Usage: wgl demo [folder] [--port 8700] [--recorded]\n");

        return 2;
    }

    if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
        fwrite(STDERR, "Run the demo as yourself, not as root. It needs no rights of its own.\n");

        return 1;
    }

    foreach (['pdo_sqlite', 'mbstring'] as $extension) {
        if (!extension_loaded($extension)) {
            fwrite(STDERR, 'PHP\'s ' . $extension . " is missing. Add it and run this again.\n");

            return 1;
        }
    }

    if (!Webgentic\Local\Vcs\Git::isAvailable()) {
        fwrite(STDERR, "git is missing. Add it and run this again.\n");

        return 1;
    }

    $folder = rtrim(str_replace('\\', '/', $folder), '/');
    $folder = preg_match('#^(?:/|[A-Za-z]:/)#', $folder) === 1 ? $folder : str_replace('\\', '/', (string) getcwd()) . '/' . $folder;
    $configPath = $folder . '/conf/config.php';

    if (!is_file($configPath)) {
        if (is_dir($folder) && count(scandir($folder) ?: []) > 2) {
            fwrite(STDERR, $folder . " has something else in it. Name an empty folder: wgl demo <folder>\n");

            return 1;
        }

        demoFiles($folder, $configPath, $repoRoot, $port, $home, $recorded);
    }

    $config = Config::fromFile($configPath);
    $ui = (string) $config->get('base_url', '') . (string) $config->get('base_path', '');
    $site = (string) $config->get('site_url', '');

    if (isset($options['port']) && $port !== (int) parse_url($ui, PHP_URL_PORT)) {
        fwrite(STDERR, 'The demo in ' . $folder . ' uses port ' . parse_url($ui, PHP_URL_PORT) . ". For another port, name another folder: wgl demo <folder> --port {$port}\n");

        return 1;
    }

    if ($recorded && $config->get('agent.recorded', false) !== true) {
        fwrite(STDERR, 'The demo in ' . $folder . " was made without recorded answers. For one with them, name another folder: wgl demo <folder> --recorded\n");

        return 1;
    }

    // Every time: the code may be newer than the demo, or a first start may have been cut short.
    $app = App::fromConfigFile($configPath);
    Migrations::run($app->database());

    if (!is_dir($folder . '/site/.git')) {
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Webgentic Local', 'webgentic-local@localhost');
    }

    $php = array_merge([PHP_BINARY], php_ini_loaded_file() === false ? [] : ['-c', (string) php_ini_loaded_file()]);
    // The service signs in to Claude as this person does. The two websites get only what PHP needs to
    // start: nothing else this person has in their environment, and not the service's own config.
    $env = array_merge(getenv(), ['WGL_CONFIG' => $configPath]);
    $webEnv = array_filter(getenv(), static fn (string $name): bool => in_array(strtoupper($name), ['PATH', 'SYSTEMROOT', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'LANG', 'TZ', 'PHP_INI_SCAN_DIR'], true), ARRAY_FILTER_USE_KEY)
        + ['PHP_CLI_SERVER_WORKERS' => '4'];
    $at = static fn (string $url): string => '127.0.0.1:' . parse_url($url, PHP_URL_PORT);

    foreach ([$site, $ui] as $url) {
        if (@fsockopen('127.0.0.1', (int) parse_url($url, PHP_URL_PORT), $code, $error, 1) !== false) {
            fwrite(STDERR, $at($url) . " is in use on this computer. Is the demo running already? If not: wgl demo <another folder> --port 8800\n");

            return 1;
        }
    }

    $log = static fn (string $name): array => [['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], ['file', $folder . '/' . $name . '.log', 'w'], ['file', $folder . '/' . $name . '.log', 'a']];
    $running = [];
    $stop = static function () use (&$running): void {
        foreach ($running as $process) {
            if (is_resource($process) && proc_get_status($process)['running']) {
                proc_terminate($process);
            }
        }

        $running = [];
    };
    register_shutdown_function($stop);

    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function (): void {
                line('');
                line('Stopped. The same command carries on where you were.');

                exit(0);
            });
        }
    }

    $running['the service'] = proc_open(array_merge($php, [$repoRoot . '/bin/wgl-agentd', '--config', $configPath]), $log('service'), $pipes, $repoRoot, $env, ['bypass_shell' => true]);
    $running['the interface'] = proc_open(array_merge($php, ['-S', $at($ui), 'index.php']), $log('interface'), $pipes, $repoRoot . '/public', $webEnv + ['WGL_WEB_CONFIG' => $folder . '/conf/web.php'], ['bypass_shell' => true]);
    $running['the website'] = proc_open(array_merge($php, ['-S', $at($site), '-t', $folder . '/site']), $log('website'), $pipes, $folder . '/site', $webEnv, ['bypass_shell' => true]);

    for ($try = 0; $try < 50; $try++) {
        usleep(200000);

        if (@file_get_contents($ui . '/') !== false && @file_get_contents($site . '/') !== false) {
            break;
        }
    }

    $handler = App::fromConfigFile($configPath);

    if ($try === 50) {
        fwrite(STDERR, 'It did not start. What happened is in the .log files in ' . $folder . "\n");

        return 1;
    }

    line('A sample website, and Webgentic on it. Only this computer can open them.');
    line('');

    if (!$handler->claim()->isClaimed()) {
        line('1. Make your account:   ' . claimAddress($ui, $handler->claim()->issue()));
        line('2. Open the website:    ' . $site . '/   and press Edit with AI.');
    } else {
        line('Open the website:       ' . $site . '/   and press Edit with AI.');
    }

    line('');

    if ($config->get('agent.recorded', false) === true) {
        line('With no AI signed in, the few requests with a recorded answer play it, and each one says so. Everything after the answer is real.');
    }

    line(Installer::resolveClaude('') === null
        ? 'Claude Code is not on this computer, so the AI cannot answer. Words, pictures, links and colours can still be changed by hand.'
        : 'Requests to the AI use the Claude Code on this computer, with your own account.');
    line('Everything is in ' . $folder . '. Delete that folder to be rid of it.');
    line('Press Ctrl+C to stop.');

    while (true) {
        sleep(1);

        foreach ($running as $name => $process) {
            if (!is_resource($process) || !proc_get_status($process)['running']) {
                fwrite(STDERR, 'It stopped: ' . $name . ' ended. What happened is in the .log files in ' . $folder . "\n");

                return 1;
            }
        }
    }
}

/** The demo's folder: the sample website under git, its own configuration, and an empty history. */
function demoFiles(string $folder, string $configPath, string $repoRoot, int $port, string $home, bool $recorded = false): void
{
    $old = umask(0077);

    foreach (['/site/includes', '/conf', '/data', '/run'] as $dir) {
        if (!is_dir($folder . $dir) && !@mkdir($folder . $dir, 0700, true)) {
            throw new RuntimeException('Cannot create ' . $folder . $dir . '.');
        }
    }

    $ui = 'http://127.0.0.1:' . $port;

    foreach (array_merge(glob($repoRoot . '/demo/site/*.*') ?: [], glob($repoRoot . '/demo/site/includes/*.php') ?: []) as $file) {
        file_put_contents(
            $folder . '/site' . substr($file, strlen($repoRoot . '/demo/site')),
            str_replace('{{base_url}}', $ui . '/webgentic', (string) file_get_contents($file))
        );
    }

    $windows = DIRECTORY_SEPARATOR === '\\';
    $config = Installer::buildConfig([
        'doc_root' => $folder . '/site', 'cms' => 'plainphp', 'data_dir' => $folder . '/data',
        'base_path' => '/webgentic', 'base_url' => $ui, 'site_url' => 'http://127.0.0.1:' . ($port + 1),
        // A socket only this user can open; PHP on Windows has none, so there a local port with a secret.
        'transport' => $windows ? 'tcp' : 'unix', 'allow_tcp' => $windows, 'tcp_port' => $port + 2, 'socket' => $folder . '/run/agentd.sock',
        'claude_binary' => Installer::resolveClaude('') ?? 'claude',
    ])['config'];
    $config['bridge']['socket_group'] = '';
    // The person's own Claude Code and its sign-in: this is their computer.
    $config['agent']['claude_home'] = $home;
    $config['agent']['claude_config_dir'] = rtrim(str_replace('\\', '/', $home), '/') . '/.claude';

    // The one place that turns recorded answers on. Never in web.php: see Config::WEB_KEYS.
    if ($recorded) {
        $config['agent']['recorded'] = true;
    }

    Installer::createDataDirs($folder . '/data');
    file_put_contents($folder . '/conf/web.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export((new Config($config))->webSubset(), true) . ";\n");
    file_put_contents($configPath, Installer::render($config));
    umask($old);
}

// --------------------------------------------------------------------------- updates --

function cmdCheckUpdates(string $configPath, string $repoRoot): int
{
    $config = Config::fromFile($configPath);

    if (!$config->getBool('updates.check_enabled', false)) {
        line('Update checking is off, which is the default.');
        line('');
        line('To update by hand:');
        line('  cd ' . $repoRoot . ' && git fetch --tags && git checkout <tag>');
        line('  composer install --no-dev && php bin/wgl migrate && php bin/wgl doctor');
        line('');
        line('Security releases are marked [SECURITY] on the heading line in CHANGELOG.md.');
        line('To have this command check for you, set updates.check_enabled and updates.feed_url.');

        return 0;
    }

    $feed = (string) $config->get('updates.feed_url', '');

    if ($feed === '') {
        throw new RuntimeException('updates.check_enabled is on but updates.feed_url is empty.');
    }

    line('Checking ' . $feed . '. It sends this version number and nothing about your website.');

    // The update check's one request. tests/Arch/ArchitectureTest.php lists every file that may
    // open an outbound connection.
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 10,
            'header' => "User-Agent: webgentic-local/" . App::VERSION . "\r\n",
            // No identifier of any kind: no install id, no hostname, no site URL.
        ],
    ]);

    $body = @file_get_contents($feed, false, $context);

    if ($body === false) {
        line('Could not reach the feed. Nothing has changed on this install.');

        return 1;
    }

    if (preg_match_all('/<title>([^<]+)<\/title>/', $body, $matches) >= 1) {
        $titles = array_slice($matches[1], 0, 10);
        line('Latest releases: ' . implode(', ', $titles));

        foreach ($titles as $title) {
            if (stripos($title, 'SECURITY') !== false) {
                line('');
                line('A release marked SECURITY is available: ' . $title);
                line('Update it today.');

                return 2;
            }
        }
    }

    line('Nothing marked SECURITY in the latest releases.');

    return 0;
}
