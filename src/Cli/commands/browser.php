<?php

/**
 * `wgl browser:install` and `browser:check`: the browser that takes the pictures.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Browser\Installation;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Support\Config;

// --------------------------------------------------------------------------- browser --

/**
 * `browser:install`: the Playwright library and Chrome's headless shell into <install
 * folder>/browser, the sudo rule, and then a real look. Root on a server: what is put there is
 * run as the website's user, so nobody but root may be able to change it.
 */
function cmdBrowserInstall(string $configPath, string $repoRoot): int
{
    $linux = DIRECTORY_SEPARATOR === '/';

    if ($linux && (!function_exists('posix_geteuid') || posix_geteuid() !== 0)) {
        line('Run this as root on the server: sudo php bin/wgl browser:install');

        return 1;
    }

    $configured = is_file($configPath);
    $config = $configured ? Config::fromFile($configPath) : new Config(Config::defaults());
    $browser = new Browser($config);
    $folder = $browser->folder();
    $names = Installer::names($linux ? RootFacts::instance(dirname($configPath), InstallRecord::read(dirname($configPath))) : (string) $config->get('instance', ''));
    $again = ($linux ? 'sudo ' : '') . 'php ' . $repoRoot . '/bin/wgl browser:install' . ($names['instance'] === '' ? '' : ' --instance ' . $names['instance']);
    $node = $browser->node();
    $node = $node === 'node' ? ClaudeCheck::resolve('node', (string) getenv('PATH')) : $node;
    // Both paths come from files the service's user can write. Root runs and writes nothing that
    // anybody but root could change or swap, itself or through a link.
    $used = [$node, $folder, $folder . '/look.mjs', $folder . '/package.json', $folder . '/package-lock.json'];

    foreach ($linux ? array_filter($used) : [] as $path) {
        if (!Installation::rootOnly($path)) {
            line('Stopped: ' . $path . ' can be changed by someone other than root, and this command runs as root.');
            line('Make it and the folders above it root\'s (chown root:root, chmod go-w), then run: ' . $again);

            return 1;
        }
    }

    $version = $node === null ? '' : trim(outputOf([$node, '--version']));

    if (preg_match('/^v(\d+)\./', $version, $m) !== 1 || (int) $m[1] < $browser->nodeNeeded()) {
        line('Node.js ' . $browser->nodeNeeded() . ' or newer is needed' . ($version === '' ? ', and is not on this server.' : ', and this server has ' . $version . '.'));
        line('  AlmaLinux, RHEL, Rocky:  sudo dnf module reset nodejs && sudo dnf module enable nodejs:22 && sudo dnf install nodejs npm');
        line('  Debian, Ubuntu:          Node.js 22 with npm, from nodesource.com (the distribution\'s own may be older)');
        line('Then run: ' . $again . '. Everything else works without it.');

        return 1;
    }

    $cli = dirname((string) $node) . '/node_modules/npm/bin/npm-cli.js';
    $found = ClaudeCheck::resolve('npm', dirname((string) $node) . PATH_SEPARATOR . getenv('PATH'));
    // On Windows npm is a batch file, which is not run without a shell: its script is.
    $npm = !$linux ? (is_file($cli) ? [(string) $node, $cli] : []) : ($found === null || !Installation::rootOnly($found) ? [] : [$found]);

    if ($npm === []) {
        line('npm is not on this server, or somebody other than root can change it. Install it (dnf or apt install npm), then run: ' . $again);

        return 1;
    }

    line('This puts ' . Installation::SIZE . ' into ' . $folder . '.');
    line('It is used for screenshots and page measurements. Everything else works without it.');
    $old = umask(0022);

    foreach (Installation::steps((string) $node, $npm, $folder) as $step) {
        line('');
        line($step['title'] . ':');
        $env = array_merge(getenv(), $step['env']);
        // npm is a script that looks for node on the PATH.
        $env['PATH'] = dirname((string) $node) . PATH_SEPARATOR . ($env['PATH'] ?? $env['Path'] ?? '');
        $process = proc_open($step['argv'], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $folder, $env);

        if (!is_resource($process) || proc_close($process) !== 0) {
            umask($old);
            line('That did not work, so the browser is not installed. Run it again when it is put right: ' . $again);

            return 1;
        }
    }

    umask($old);

    if ($linux) {
        // Read by the website's user, written by root. chmod -R leaves links alone.
        run(['chmod', '-R', 'a+rX,go-w', $folder]);
    }

    if ($linux && $configured) {
        browserSudoRule($config, $node, $folder, $names, dirname($configPath));
        line('');

        // As the service's user, so that the check takes the way the service will take.
        $process = proc_open(
            ['runuser', '-u', $names['agent'], '--', 'env', 'WGL_AS_AGENT=1', 'WGL_CONFIG=' . $configPath, PHP_BINARY, $repoRoot . '/bin/wgl', 'browser:check'],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes
        );

        return is_resource($process) ? proc_close($process) : 1;
    }

    line('');

    if ($linux) {
        line('Installed. Set this website up next, then try it: sudo php ' . $repoRoot . '/bin/wgl browser:check');

        return 0;
    }

    return cmdBrowserCheck($configPath);
}

/**
 * Add the one line that lets the service start the browser as the website's user.
 *
 * @param array<string, string> $names
 */
function browserSudoRule(Config $config, string $node, string $folder, array $names, string $configDir): void
{
    $user = (string) $config->get('site_user', '');
    $target = '/etc/sudoers.d/' . $names['runtime'];
    $now = is_file($target) ? (string) file_get_contents($target) : '';
    $line = Installer::browserSudoLine($user, $node, $folder . '/look.mjs', $names['agent']);

    // config.php belongs to the service's user, so root does not take its word for who to run as:
    // its own record of the install says, or, without one, the rule that is there already.
    $recorded = (string) (InstallRecord::read($configDir)['site_user'] ?? '');
    $known = $recorded !== ''
        ? $recorded === $user
        : str_contains($now, 'ALL=(' . $user . ') ');

    if ($line === null || !$known) {
        line($user === ''
            ? 'No sudo rule: this install names no website user (site_user), and the browser runs only as that user.'
            : 'No sudo rule was written: root cannot tell that ' . $user . ' is the website\'s user. If it is, add the rule with visudo (see INSTALL.md).');

        return;
    }

    $with = Installer::withSudoLine($now, $line);

    if (!is_dir($configDir . '/generated')) {
        mkdir($configDir . '/generated', 0755, true);
    }

    if ($with !== $now) {
        $draft = $configDir . '/generated/sudoers-browser';
        writePrivate($draft, $with, 0440, 'root', 'root');
        run(['visudo', '-cf', $draft]);
        run(['install', '-m', '0440', $draft, $target]);
        unlink($draft);
        line('Added to ' . $target . ': ' . $line);
    }

    // `setup` installs the generated file over this one, so it has to hold the line too.
    $generated = $configDir . '/generated/sudoers-webgentic-local';

    if (is_file($generated)) {
        file_put_contents($generated, Installer::withSudoLine((string) file_get_contents($generated), $line));
    }
}

/** `browser:check`: is it ready, and does a real look work. */
function cmdBrowserCheck(string $configPath): int
{
    $config = is_file($configPath) ? Config::fromFile($configPath) : new Config(Config::defaults());
    // A look made by root runs as whoever config.php names, and the service's user writes that
    // file: it has to be the user that root's own record of the install names.
    $root = RootFacts::isRoot();
    $recorded = $root ? (string) (InstallRecord::read(dirname($configPath))['site_user'] ?? '') : '';

    if ($root && ($recorded === '' || $recorded !== (string) $config->get('site_user', ''))) {
        line($recorded === ''
            ? 'Stopped: this install has no record of the website\'s user. Run sudo php bin/wgl upgrade, which writes one, then try again.'
            : 'Stopped: site_user in the configuration is not ' . $recorded . ', which this server was installed with.');

        return 1;
    }

    $browser = new Browser($config);
    $state = $browser->state();

    if (!$state['ready']) {
        line('The browser is not ready. ' . $state['why']);
        line(Doctor::todo($state['command']));

        return 1;
    }

    line('Installed: ' . $state['version'] . '.');
    $site = rtrim((string) $config->get('site_url', ''), '/');
    $page = ['id' => 'check', 'views' => ['desktop']];

    if ($site === '') {
        // No website to ask: a page of our own, served from memory to an address that is nowhere.
        $site = 'http://webgentic.invalid';
        $page['serve'] = [$site . '/' => ['type' => 'text/html', 'base64' => base64_encode('<!doctype html><title>Check</title><h1>Check</h1>')]];
    }

    $page['url'] = $site . '/';
    $folder = sys_get_temp_dir() . '/wgl-browser-check-' . bin2hex(random_bytes(6));
    $from = microtime(true);
    $result = $browser->look(['site' => $site, 'pages' => [$page]], $folder, null, 60);

    foreach (glob($folder . '/*') ?: [] as $file) {
        @unlink($file);
    }

    @rmdir($folder);
    $row = $result['pages'][0] ?? null;

    if (($row['ok'] ?? false) === true && $row['pictures'] !== []) {
        line(sprintf('It works: %s answered %d, and a picture of it was taken in %.0f seconds.', $page['url'], (int) ($row['facts']['status'] ?? 0), microtime(true) - $from));

        if ($browser->sandboxed() === false) {
            line('Chrome runs without its own sandbox, because browser.without_sandbox is on in the settings. See docs/threat-model.md, T17.');
        }

        return 0;
    }

    $error = $result['error'] !== '' ? $result['error'] : (string) ($row['error'] ?? 'It took no picture.');
    line('It could not look at ' . $page['url'] . ': ' . strtok($error, "\n"));

    foreach (Installation::librariesHelp($error) as $help) {
        line($help);
    }

    return 1;
}
