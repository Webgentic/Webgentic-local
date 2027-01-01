<?php

/**
 * `wgl start`: one command from a fresh clone to a running interface, checking the site
 * still answers.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Cli\ApacheSite;
use Webgentic\Local\Cli\NginxSite;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Support\Config;

/**
 * `wgl start https://www.example.com`: the whole install from one address and one yes.
 *
 * It looks before it asks, and does the work only on a server it knows: Debian or Ubuntu, Apache
 * and PHP-FPM, one plain virtual host for the address. On anything else it says why and changes
 * nothing. Every site on the server is asked for its front page before and after, and if a step
 * fails, or a site answers worse, everything is taken out again.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdStart(array $options, string $configPath, string $repoRoot): int
{
    $url = rtrim((string) ($options[0] ?? ''), '/');
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));

    if (preg_match('#^https://[a-z0-9.-]+$#iD', $url) !== 1 || $host === '') {
        line('Say which website, by its https address:');
        line('  sudo php bin/wgl start https://www.example.com');

        return 1;
    }

    if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        line('Run this as root on the website\'s server: sudo php bin/wgl start ' . $url);

        return 1;
    }

    $alone = isset($options['dry-run']) ? true : Installer::oneAtATime();

    if ($alone === null) {
        line('Another install or uninstall of Webgentic Local is running on this server. Nothing was changed. Try again when it has finished.');

        return 1;
    }

    $names = Installer::names(is_string($options['instance'] ?? null) ? $options['instance'] : '');
    $configDir = $names['config_dir'];
    $which = $names['instance'] === '' ? '' : ' --instance ' . $names['instance'];
    $remove = 'sudo php ' . $repoRoot . '/bin/wgl uninstall' . $which;

    if (file_exists($configDir)) {
        line('Webgentic Local is already on this server, in ' . $configDir . '. Nothing was changed.');
        line('  To check it:             sudo php ' . $repoRoot . '/bin/wgl doctor' . $which);
        line('  For a new claim link:    sudo php ' . $repoRoot . '/bin/wgl claim:new' . $which);
        line('  To take it out:          ' . $remove);
        line('  For a second website:    add --instance and a short name, for example --instance shop');

        return 1;
    }

    // --- Look ---------------------------------------------------------------------------------
    $path = '/webgentic';
    $found = lookBeforeStart($host, $path, $options);

    line('');
    line('Webgentic Local for ' . $url);
    line('');

    if ($found['problems'] !== []) {
        line('This cannot be installed with one command here. Nothing was changed.');

        foreach ($found['problems'] as $problem) {
            line('  - ' . $problem);
        }

        line('');
        line('Put that right and run this again, or follow the longer way in INSTALL.md.');

        return 1;
    }

    $adapter = $found['adapter'];
    $appRoot = $adapter->appRoot($found['doc_root']);
    $generated = $configDir . '/generated';
    $nginx = $found['server'] === 'nginx';
    $driver = $nginx ? NginxSite::class : ApacheSite::class;
    $service = $nginx ? 'nginx' : 'apache2';
    $includes = $nginx ? [$generated . '/nginx-path.conf'] : [$repoRoot . '/server/apache.conf', $generated . '/apache-path.conf'];

    if ($adapter->id() !== 'wordpress') {
        $includes[] = $generated . ($nginx ? '/nginx-dock-tag.conf' : '/apache-dock-tag.conf');
    }

    $folders = array_values(array_filter(
        $adapter->contentPaths(),
        static fn (string $p): bool => SiteFiles::contentFolder($appRoot, $p, $found['site_user']) !== null
    ));

    line('Found');
    line('  Website       ' . $found['doc_root'] . ' (' . $adapter->label() . '), owned by ' . $found['site_user']);
    line('  Web server    ' . ($nginx ? 'nginx' : 'Apache') . ', ' . $found['file']);
    line('  Claude Code   ' . $found['claude_version'] . ', ' . $found['claude']);
    line('');
    line('This will');
    line('  1. Add a background service, with two locked-down users of its own: ' . $names['agent'] . ' and ' . $names['web'] . '.');
    line('  2. Let the service write these folders of the website: ' . implode(', ', array_map(static fn (string $p): string => trim($p, './') === '' ? 'the whole website' : trim($p, './'), $folders)) . '.');
    line('  3. Put the interface at ' . $url . $path . ', in a PHP-FPM pool of its own.');

    if ($adapter->id() === 'wordpress') {
        line('  4. Copy one plugin into WordPress, and add one line to wp-config.php.');
    } else {
        line('  4. Add the Edit with AI button to your pages, for you only: visitors never see it.');
    }

    if ($nginx) {
        line('  5. Add these lines to ' . $found['file'] . ', after the "server {" on line ' . $found['line'] . ':');
    } else {
        // Only trying it shows whether these are needed, and nothing is tried before the yes.
        line('  5. Make a folder named webgentic in the website.');
        line('     This cannot tell yet whether your virtual host needs lines of its own: they go in, and Apache is reloaded, only if it does not read .htaccess files in the website or lets a visitor read the website\'s history' . ($adapter->id() === 'wordpress' ? '.' : ' (the button\'s line goes in either way).'));
        line('     For ' . $found['file'] . ', before the </VirtualHost> on line ' . $found['end'] . ':');
    }

    foreach ($driver::lines($includes, $names['instance']) as $added) {
        line('       + ' . $added);
    }

    if ($found['modules'] !== []) {
        line('  6. Switch on the Apache modules ' . implode(' and ', $found['modules']) . '.');
    }

    if (!isset($options['no-browser']) && ClaudeCheck::resolve('node', (string) getenv('PATH')) !== null) {
        line('  ' . ($found['modules'] === [] ? 6 : 7) . '. Download a browser for screenshots and measurements, about 300 MB, if Node.js here is new enough (--no-browser leaves it out).');
    }

    line('');
    line('Nothing goes live until you press Publish. If a step fails, all of it is taken out again.');
    line('To take it out later: ' . $remove);
    line('Good to know: the interface is on your website\'s own address, so it is only as safe as the website:');
    line('a harmful script in one of its pages could use it while you are signed in.');
    line('For an address of its own instead, say no and follow the longer way in INSTALL.md.');
    line('');
    $other = count(array_filter($found['sites'], static fn (array $site): bool => !in_array($site['port'], [80, 443], true)));

    if ($other > 0) {
        line('Not checked before and after: ' . $other . ' on ports other than 80 and 443.');
        line('');
    }

    if (isset($options['dry-run'])) {
        line('--dry-run: nothing was changed.');

        return 0;
    }

    if (!isset($options['yes']) && !in_array(strtolower(ask('Go ahead? Type yes', 'no')), ['yes', 'y'], true)) {
        line('Nothing was changed.');

        return 1;
    }

    // --- Do -----------------------------------------------------------------------------------
    $log = '/var/log/' . $names['runtime'] . '-install.log';
    @unlink($log);
    $before = siteAnswers($found['sites']);
    $self = [PHP_BINARY, $repoRoot . '/bin/wgl'];
    $instance = $names['instance'] === '' ? [] : ['--instance', $names['instance']];

    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function (): void {
                throw new RuntimeException('It was stopped.');
            });
        }
    }

    try {
        logged('The service, its users and the shared folders', array_merge($self, [
            'install', '--yes', '--no-claim', '--doc-root', $found['doc_root'], '--cms', $adapter->id(), '--site-url', $url,
            '--interface', 'path', '--base-path', $path, '--data-dir', $names['data_dir'], '--site-user', $found['site_user'],
            '--http-user', detectHttpUser(), '--claude-binary', $found['claude'],
        ], $instance), $log);

        if ($found['modules'] !== []) {
            logged('Apache modules', array_merge(['a2enmod', '-q'], $found['modules']), $log);
        }

        logged('The interface' . ($adapter->id() === 'wordpress' ? ' and the WordPress plugin' : ''), array_merge($self, ['setup', '--yes', '--folder-optional'], isset($options['no-browser']) ? ['--no-browser'] : [], $instance), $log);

        InstallRecord::add($configDir, ['server' => $found['server'], 'address' => $found['address']]);

        // With the folder in place the virtual host needs only the button's line, on a site with no
        // plugin for it, and the deny rules where the website's history could be read without them.
        if (is_array(InstallRecord::read($configDir)['folder'] ?? null)) {
            $includes = $adapter->id() === 'wordpress' ? [] : [$generated . '/apache-dock-tag.conf'];

            if (settledStatus($host, '/.git/config', $found['address'], 403) === 200) {
                array_unshift($includes, $repoRoot . '/server/apache.conf');
            }
        }

        if ($includes !== []) {
            $conf = (string) file_get_contents($found['file']);
            $new = $driver::with($conf, $found['line'], $includes, $names['instance']);

            if ($new === null || sha1($conf) !== $found['sha1']) {
                throw new RuntimeException($found['file'] . ' changed while this ran.');
            }

            InstallRecord::add($configDir, ['vhost' => $found['file'], 'includes' => $includes]);
            Installer::keep(basename($found['file']) . '.bak-wgl-' . date('Ymd-His'), $conf, $configDir . '/backups');
            replaceServerFile($found['file'], $new);
            logged('The web server accepts its new lines', [$found['program'], $nginx ? '-t' : 'configtest'], $log);
        }

        if ($includes !== [] || $found['modules'] !== []) {
            logged('The web server uses them', ['systemctl', 'reload', $service], $log);
        }

        $worse = answersWorse($before, $found['sites']);

        if ($worse !== []) {
            throw new RuntimeException('Not answering as before: ' . implode(', ', $worse) . '.');
        }

        $answer = settledStatus($host, $path . '/', $found['address'], 200);

        if ($answer !== 200) {
            throw new RuntimeException('The interface at ' . $url . $path . '/ answered ' . $answer . ', not 200.');
        }

        if (settledStatus($host, '/.git/config', $found['address'], $nginx ? 404 : 403) === 200) {
            throw new RuntimeException('A visitor could read the website\'s history at ' . $url . '/.git/config.');
        }

        $same = count($before) === 1 ? '1 web address on this server answers' : count($before) . ' web addresses on this server (http and https counted apart) answer';
        line('  done  ' . $same . ' as before, and the interface answers');
        $link = claimLink($self, $names, $configPath, $url . $path);
    } catch (Throwable $e) {
        if (function_exists('pcntl_signal')) {
            foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                pcntl_signal($signal, SIG_IGN);
            }
        }

        line('');
        line('That did not work, so it is being taken out again. ' . $e->getMessage());
        $record = InstallRecord::read($configDir);
        $left = $record === null
            ? array_map(static fn (string $thing): string => 'there is no list of what was added, and this is still here: ' . $thing, ownThings($names))
            : takeOut($record, $names, $configDir, null);

        // Modules this run switched on a minute ago; nothing else can have come to need them.
        if (
            $found['modules'] !== [] && ($left !== []
            || capture(array_merge(['a2dismod', '-q'], $found['modules']))[0] !== 0
            || capture(['systemctl', 'reload', 'apache2'])[0] !== 0)
        ) {
            $left[] = 'these Apache modules may still be on: ' . implode(', ', $found['modules']);
        }

        $worse = answersWorse($before, $found['sites']);
        line($left === [] && $worse === []
            ? 'Everything was taken out, and every site on this server answers as it did before.'
            : 'Look at this now: ' . implode('; ', array_merge($left, array_map(static fn (string $w): string => $w . ' does not answer as before', $worse))));
        line('What happened, step by step: ' . $log);

        return 1;
    }

    if (function_exists('pcntl_signal')) {
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
    }

    $failures = array_values(array_filter(Doctor::run($configDir . '/config.php'), static fn (array $f): bool => $f['severity'] === Doctor::FAIL));

    line('');

    if ($failures !== []) {
        line('It is in, but the check found something to put right:');

        foreach ($failures as $failure) {
            line('  - ' . $failure['check'] . ': ' . $failure['detail'] . ($failure['remedy'] === '' ? '' : ' ' . $failure['remedy']));
        }

        line('');
    }

    $browser = isset($options['no-browser']) ? null : (new Browser(Config::fromFile($configDir . '/config.php')))->state();

    if ($browser !== null && !$browser['ready']) {
        line('Screenshots and measurements are off for now. ' . $browser['why']);
        line('  To switch them on: ' . $browser['command']);
        line('');
    }

    line('Ready. Open this link to make your account. It works once, for a day:');
    line('');
    line('  ' . $link);
    line('');
    line($adapter->id() === 'wordpress'
        ? 'After that, open your website while signed in to WordPress, and press Webgentic in the bar at the top.'
        : 'After that, open ' . $url . '/#webgentic once in your browser, and press Edit with AI on the page.');
    line('');
    line('The AI needs your Claude sign-in. On this server: sudo php ' . $repoRoot . '/bin/wgl claude:login' . $which);

    return $failures === [] ? 0 : 1;
}

/**
 * What is on this server under an install's names: users, groups, folders and server files.
 *
 * @param array<string, string> $names
 * @return list<string>
 */
function ownThings(array $names): array
{
    $unit = '/etc/systemd/system/' . $names['unit'] . '.service';

    return array_values(array_merge(
        array_filter([$names['agent'], $names['web']], static fn (string $n): bool => is_array(@posix_getpwnam($n))),
        array_filter([$names['bridge'], $names['content']], static fn (string $n): bool => is_array(@posix_getgrnam($n))),
        array_filter(
            array_merge(InstallRecord::folders($names['data_dir']), [$unit, $unit . '.d', '/etc/sudoers.d/' . $names['runtime']], uiSiteFiles($names)),
            static fn (string $p): bool => file_exists($p) || is_link($p)
        ),
        poolFiles($names)
    ));
}

/** @param array<string, string> $names @return list<string> where the interface's own site file can be */
function uiSiteFiles(array $names): array
{
    $file = 'webgentic-local-ui' . ($names['instance'] === '' ? '' : '-' . $names['instance']) . '.conf';

    return array_map(static fn (string $folder): string => $folder . $file, WEB_SERVER_FOLDERS);
}

/** @param array<string, string> $names @return list<string> the interface's pool, under whichever PHP it was put */
function poolFiles(array $names): array
{
    $file = $names['fpm_pool'] . '.conf';

    return array_values(array_filter(
        array_merge(glob('/etc/php/*/fpm/pool.d/' . $file) ?: [], ['/etc/php-fpm.d/' . $file, '/etc/opt/remi/php84/php-fpm.d/' . $file]),
        static fn (string $p): bool => file_exists($p) || is_link($p)
    ));
}

/**
 * Everything `wgl start` needs to know, or the reasons it should not go ahead.
 *
 * @param array<string|int, string|bool> $options
 * @return array<string, mixed>
 */
function lookBeforeStart(string $host, string $path, array $options): array
{
    $problems = [];
    $found = ['problems' => &$problems, 'modules' => [], 'sites' => []];

    foreach (hostingPanels() as $folder => $panel) {
        if (is_dir($folder)) {
            $problems[] = $panel . ' looks after the web server here and would write over the change. Use INSTALL.md with its own "additional directives" box.';
        }
    }

    $names = Installer::names(is_string($options['instance'] ?? null) ? $options['instance'] : '');
    $repoRoot = dirname(__DIR__, 3);

    if (($why = Doctor::codeRefusal($repoRoot)) !== null) {
        $problems[] = $why;
    }

    if (InstallRecord::clashes($names['instance'])) {
        $problems[] = '"' . $names['instance'] . '" cannot be a second install\'s name: the first one keeps a folder by that name.';
    }

    // Taking an install out goes by these names, so none may belong to anybody else beforehand.
    $there = ownThings($names);

    if ($there !== []) {
        $problems[] = 'Something with Webgentic\'s names is here already: ' . implode(', ', $there) . '. Look at it, and remove it if an earlier install left it.';
    }

    if (!isDebianFamily()) {
        $problems[] = 'One-command install is tested on Ubuntu and Debian only. On AlmaLinux, RHEL and Rocky, use "wgl install" and "wgl setup".';
    }

    foreach (['pdo_sqlite', 'mbstring', 'posix', 'dom'] as $extension) {
        if (!extension_loaded($extension)) {
            $problems[] = 'PHP\'s ' . $extension . ' is missing (install.sh adds it).';
        }
    }

    foreach (['git', 'runuser', 'visudo', 'setsid'] as $program) {
        if (findProgram([$program]) === null) {
            $problems[] = $program . ' is missing.';
        }
    }

    if (findFpmBinary() === null || !is_dir(detectFpmPoolDir())) {
        $problems[] = 'PHP-FPM is missing. The interface runs in a pool of its own (install.sh adds it).';
    }

    $claude = Installer::resolveClaude(is_string($options['claude-binary'] ?? null) ? $options['claude-binary'] : '');
    // There is no service user yet, so it is asked for its version as nobody.
    $trusted = $claude !== null && ClaudeCheck::notForRoot($claude) === null;
    $as = $trusted ? ClaudeCheck::startAs($claude) : [];

    if (is_string($as)) {
        $problems[] = $as;
    }

    $version = $trusted && is_array($as) ? ClaudeCheck::version((string) $claude, 20, $as) : null;

    if ($claude !== null && !$trusted) {
        $problems[] = $claude . ' can be changed by a user other than root. Install Claude Code for the whole server, not in one user\'s folder.';
    } elseif ($claude === null) {
        $problems[] = 'Claude Code is not installed for the whole server. Its usual installer puts it in one person\'s folder, '
            . 'where the service cannot use it. Install it with apt or dnf: https://code.claude.com/docs/en/setup#install-with-linux-package-managers';
    } elseif ($version !== null && !$version['ok']) {
        $problems[] = 'Found ' . $claude . ' but "claude --version" ' . $version['detail'] . '.';
    }

    $found['claude'] = $claude;
    $found['claude_version'] = $version['version'] ?? '';
    $apache = findProgram(['apache2ctl', 'apachectl']);
    $nginx = $apache === null;
    $program = $apache ?? findProgram(['nginx']);

    if ($program === null) {
        $problems[] = 'Neither Apache nor nginx is on this server.';

        return $found;
    }

    $server = $nginx ? 'nginx' : 'Apache';
    $driver = $nginx ? NginxSite::class : ApacheSite::class;
    $found['server'] = strtolower($server);
    $found['program'] = $program;
    [$code, $said] = capture($nginx ? [$program, '-T'] : [$program, '-t', '-D', 'DUMP_VHOSTS', '-D', 'DUMP_MODULES']);

    if ($code !== 0) {
        $problems[] = $server . ' does not accept its own configuration as it is now. Run "' . $program . ($nginx ? ' -t' : ' configtest') . '" and put that right first.';

        return $found;
    }

    // proxy comes with proxy_fcgi, and is named so that it is switched off again too, after it.
    foreach ($nginx ? [] : ['proxy_fcgi', 'proxy', 'headers', 'alias', 'dir', 'rewrite'] as $module) {
        if (!str_contains($said, ' ' . $module . '_module')) {
            $found['modules'][] = $module;
        }
    }

    $found['sites'] = $driver::fromDump($said);
    $matches = [];

    foreach ($found['sites'] as $site) {
        $block = $site['port'] === 443 && is_file($site['file']) ? $driver::block((string) file_get_contents($site['file']), $site['line']) : null;

        if ($site['port'] === 443 && ($driver::answers($site['host'], $block['text'] ?? '', $host))) {
            $matches[] = $site + ['block' => $block];
        }
    }

    if (count($matches) !== 1) {
        $problems[] = $matches === []
            ? $server . ' has no https site for ' . $host . '. Give the address exactly as visitors see it, and set up its certificate first.'
            : $server . ' has ' . count($matches) . ' https sites for ' . $host . ', so it is not clear which one answers.';

        return $found;
    }

    $site = $matches[0];
    $file = (string) realpath($site['file']);
    $found['address'] = $site['address'];
    $found['line'] = $site['line'];
    $found['file'] = $file;

    if ($site['block'] === null) {
        $problems[] = 'The website\'s part of ' . $site['file'] . ' is not written in the usual way, so a program should not edit it.';

        return $found;
    }

    $found['end'] = $site['block']['end'];
    $found['sha1'] = sha1((string) file_get_contents($file));

    if (!str_starts_with($file, '/etc/') || !SiteFiles::rootOnly(dirname($file)) || fileowner($file) !== 0 || (fileperms($file) & 0022) !== 0) {
        $problems[] = $file . ' can be changed by somebody other than root, so root should not build on it.';
    }

    $why = $driver::problem($site['block']['text']);

    if ($why !== null) {
        $problems[] = 'The website\'s part of ' . $file . ' cannot be edited by a program: ' . $why . '.';

        return $found;
    }

    $root = (string) $driver::documentRoot($site['block']['text']);

    if (!is_dir($root)) {
        $problems[] = 'The website\'s folder, ' . $root . ', is not there.';

        return $found;
    }

    $found['doc_root'] = $root;
    $found['adapter'] = (new Registry())->detect($root);
    $owner = @posix_getpwuid((int) fileowner($root));
    $found['site_user'] = is_string($options['site-user'] ?? null) ? $options['site-user'] : (is_array($owner) ? (string) $owner['name'] : '');

    if ($found['site_user'] === '' || $found['site_user'] === 'root' || !is_array(@posix_getpwnam($found['site_user']))) {
        $problems[] = $root . ' belongs to root. Say which user the website runs as: --site-user <name>.';
    }

    if (file_exists($root . $path) || is_link($root . $path)) {
        $problems[] = 'The website already has something called ' . trim($path, '/') . ' in ' . $root . ': move or rename it, or use "wgl install" and give the interface an address of its own.';
    }

    if (file_exists($found['adapter']->appRoot($root) . '/wp-content/mu-plugins/webgentic-local-bridge.php')) {
        $problems[] = 'The website already has Webgentic\'s plugin in wp-content/mu-plugins. Remove it if an earlier install left it.';
    }

    $status = ApacheSite::status($host, '/', 443, $site['address']);

    if ($status < 200 || $status >= 400) {
        $problems[] = 'The website answers ' . ($status === 0 ? 'nothing' : $status) . ' on this server, so there would be no telling whether the install broke it. Put that right first.';
    }

    return $found;
}

/**
 * The front page of every site the web server serves here, so a change can be compared with before.
 *
 * @param list<array{host: string, address: string, port: int}> $sites
 * @return array<string, int>
 */
function siteAnswers(array $sites): array
{
    $answers = [];

    foreach ($sites as $site) {
        if (in_array($site['port'], [80, 443], true)) {
            $at = in_array($site['address'], ['*', '_default_'], true) ? '' : ' on ' . $site['address'];
            $answers[($site['port'] === 443 ? 'https://' : 'http://') . $site['host'] . $at] = ApacheSite::status($site['host'], '/', $site['port'], $site['address']);
        }
    }

    return $answers;
}

/**
 * Sites that answered well before and do not now. A reload takes a moment, so each gets a few tries.
 *
 * @param array<string, int> $before
 * @param list<array{host: string, address: string, port: int}> $sites
 * @return list<string>
 */
function answersWorse(array $before, array $sites): array
{
    for ($try = 1;; $try++) {
        $worse = [];

        foreach (siteAnswers($sites) as $site => $status) {
            if ($status !== ($before[$site] ?? 0) && ($status === 0 || $status >= 400)) {
                $worse[] = $site . ' (' . $status . ', was ' . ($before[$site] ?? 0) . ')';
            }
        }

        if ($worse === [] || $try === 4) {
            return $worse;
        }

        sleep(2);
    }
}

function settledStatus(string $host, string $path, string $address, int $wanted): int
{
    for ($try = 1;; $try++) {
        $status = ApacheSite::status($host, $path, 443, $address);

        if ($status === $wanted || $try === 5) {
            return $status;
        }

        sleep(2);
    }
}

/** @param list<string> $argv @return array{0: int, 1: string} */
function capture(array $argv): array
{
    $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

    if (!is_resource($process)) {
        return [127, ''];
    }

    $said = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $said];
}

/** Run one step with its details in the log, and one line here. @param list<string> $argv */
function logged(string $title, array $argv, string $log): void
{
    [$code, $said] = capture($argv);
    $old = umask(0077);
    file_put_contents($log, '== ' . $title . "\n" . $said . "\n", FILE_APPEND);
    umask($old);

    if ($code !== 0) {
        $rows = array_values(array_filter(array_map('trim', explode("\n", $said)), static fn (string $r): bool => $r !== ''));

        // `setup` marks what it could not do; anything else says it at the end.
        $marked = preg_match('/^NOT DONE \d+\. (.+)\R\s*- (.+)$/m', $said, $m) === 1 ? [$m[1] . ': ' . $m[2]] : [];

        throw new RuntimeException('"' . $title . '" stopped: ' . implode(' ', $marked !== [] ? $marked : array_slice($rows, -3)));
    }

    line('  done  ' . $title);
}

/** Delete a folder of Webgentic's own, or a file or link in its place, without leaving its disk. */
function deleteFolder(string $path): void
{
    [$code, $said] = capture(['sh', '-c', 'rm -rf --one-file-system -- "$1"', 'sh', $path]);
    clearstatcache();

    if ($code !== 0 || file_exists($path) || is_link($path)) {
        throw new RuntimeException('could not delete ' . $path . ' ' . trim($said));
    }
}

/** Delete one file, or say that it is still there: what comes after counts on it being gone. */
function deleteFile(string $path): void
{
    @unlink($path);
    clearstatcache();

    if (file_exists($path) || is_link($path)) {
        throw new RuntimeException('could not delete ' . $path);
    }
}

/** Swap a web server file for a new version in one move, keeping its owner, group and mode. */
function replaceServerFile(string $path, string $content): void
{
    $was = Installer::serverFile($path);
    writePrivate($path, $content, $was['mode'], $was['uid'], $was['gid']);
    clearstatcache();
}

/** @param list<string> $self @param array<string, string> $names */
function claimLink(array $self, array $names, string $configPath, string $baseUrl): string
{
    [$code, $said] = capture(array_merge(['runuser', '-u', $names['agent'], '--'], $self, ['claim:new', '--quiet', '--config', $names['config_dir'] . '/config.php']));

    if ($code !== 0) {
        throw new RuntimeException('It is in, but there is no claim link yet: ' . trim($said));
    }

    return claimAddress($baseUrl, trim($said));
}

/** The code goes after a #, which a browser never sends: it reaches no server log and no other site. */
function claimAddress(string $baseUrl, string $code): string
{
    return rtrim($baseUrl, '/') . '/#claim=' . $code;
}
