<?php

/**
 * `wgl upgrade` and `migrate`: repair what an older version set up and bring the database up
 * to date.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;
use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Config;

/** What to say first when the last write left the file cut short; '' when it did not. */
function broken(string $path, SiteFiles $site): string
{
    return $site->putBack === '' ? '' : 'PUT THIS RIGHT NOW: ' . $path . ' may be cut short, which can stop the website. Before the server restarts, run: ' . $site->putBack . "\n     Then: ";
}

/** @return list<string> */
function oldBackups(string $appRoot): array
{
    return array_merge(glob($appRoot . '/wp-config.php.bak-wgl-*') ?: [], glob(dirname($appRoot) . '/wp-config.php.bak-wgl-*') ?: []);
}

/**
 * The server files an earlier version generated wrongly, by name, with what they should say.
 *
 * @return array<string, string>
 */
function repairs(string $generated): array
{
    $debian = isDebianFamily() && !is_dir('/run/php-fpm');
    $repairs = [];

    foreach (['php-fpm-wgl-web.conf', 'apache-path.conf', 'apache-ui-vhost.conf'] as $name) {
        $path = $generated . '/' . $name;
        $before = is_file($path) ? (string) file_get_contents($path) : '';
        $after = $name === 'php-fpm-wgl-web.conf'
            ? Installer::repairPool($before, $debian)
            : Installer::repairApache($before, $debian, isDebianFamily() && !is_dir(Installer::apacheLogDir(false)));

        if ($after !== $before) {
            $repairs[$name] = $after;
        }
    }

    return $repairs;
}

/** @param array<string, string> $repairs */
function applyRepairs(string $generated, array $repairs): void
{
    foreach ($repairs as $name => $content) {
        file_put_contents($generated . '/' . $name, $content);
        line('Put right ' . $generated . '/' . $name . ', written by an earlier version.');
    }
}

/** An empty .git in the website, the service's own, for it to start the history in. For root. */
function makeHistoryFolder(string $appRoot, string $agentUser): void
{
    $agent = posix_getpwnam($agentUser);
    $root = realpath($appRoot);

    if (!is_array($agent) || $root === false || !SiteFiles::emptyFolderFor($root . '/.git', $agent['uid'], $agent['gid'])) {
        throw new RuntimeException('Cannot make ' . $appRoot . '/.git for the history of published changes.');
    }
}

/**
 * The website's .git, at upgrade. A second install of an earlier version let the content group
 * write it, so that is taken away when all of it is the service's. When there is none, for example
 * after it was moved aside, a new history is started, as at install.
 */
function mendHistory(string $appRoot, bool $system, string $agentUser, string $configPath, string $repoRoot): void
{
    $root = $appRoot === '' ? false : realpath($appRoot);

    if ($root === false) {
        return;
    }

    $git = $root . '/.git';
    $account = $system && function_exists('posix_getpwnam') ? posix_getpwnam($agentUser) : false;
    $asAgent = is_array($account);

    // Root never runs git in a folder the website's own user can change.
    if ($system && !$asAgent) {
        line('History: NOT looked at, there is no user "' . $agentUser . '". Run: sudo php ' . $repoRoot . '/bin/wgl doctor');

        return;
    }

    clearstatcache();
    // Left empty by an earlier try that went no further: that is only half made.
    $begun = is_dir($git) && !is_link($git) && @scandir($git) === ['.', '..']
        && (!$asAgent || (fileowner($git) === $account['uid'] && (fileperms($git) & 0022) === 0));

    if (!$begun && (file_exists($git) || is_link($git))) {
        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid')) {
            return;
        }

        $closed = SiteFiles::closeHistory($git, $asAgent ? $account['uid'] : posix_geteuid());

        if ($closed === null) {
            line('History: ' . $git . ' was left as it is, not all of it is the service\'s. "wgl doctor" says what to do.');
        } elseif ($closed > 0) {
            line('History: other users can no longer write ' . $git . '.');
        }

        return;
    }

    try {
        if (!$asAgent) {
            cmdRepoBaseline($configPath);

            return;
        }

        if (!$begun) {
            makeHistoryFolder($root, $agentUser);
        }

        $process = proc_open(
            ['runuser', '-u', $agentUser, '--', 'env', 'WGL_AS_AGENT=1', 'WGL_CONFIG=' . $configPath, PHP_BINARY, $repoRoot . '/bin/wgl', 'repo:baseline', '--config', $configPath],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes
        );

        if (!is_resource($process) || proc_close($process) !== 0) {
            line('History: NOT started. Run: sudo php ' . $repoRoot . '/bin/wgl doctor');
        }
    } catch (RuntimeException $e) {
        line('History: NOT started. ' . $e->getMessage());
    }
}

/** The website's .git folder when the installer started it: it belongs to the agent user. */
function ownGit(string $gitPath, string $agentUser): bool
{
    $info = posix_getpwnam($agentUser);
    $stat = @lstat($gitPath);

    return is_array($info) && $stat !== false && ($stat['mode'] & 0170000) === 0040000 && $stat['uid'] === $info['uid'];
}

/** Versions before this one left a copy of wp-config.php in the website, where anyone could read it. */
function moveOldBackups(string $appRoot, string $backups, SiteFiles $site): bool
{
    $done = true;

    foreach ([$appRoot, dirname($appRoot)] as $folder) {
        $copies = $site->moveCopiesOut($folder, $backups);

        foreach ($copies['moved'] as $path) {
            line('Moved ' . preg_replace('/[^\x20-\x7e]/', '?', $path) . ' to ' . $backups . '/. It was a copy of wp-config.php that a visitor could');
            line('  download if they guessed its name. To be safe, change the database password and the secret keys in it.');
        }

        foreach ($copies['left'] as $path) {
            line('MOVE THIS FILE OUT OF THE WEBSITE BY HAND, it may hold the database password: ' . preg_replace('/[^\x20-\x7e]/', '?', $path));
            $done = false;
        }
    }

    return $done;
}

function cmdMigrate(string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $applied = Migrations::run($app->database());

    line($applied === []
        ? 'Schema is already current (version ' . Migrations::version($app->database()) . ').'
        : 'Applied: ' . implode(', ', $applied) . '.');

    return 0;
}

/**
 * After `git checkout <tag>`: bring an existing install up to the code. Run as root.
 *
 *   1. Writes web.php again from config.php, so keys the web tier gained since the install
 *      (site_url and the drawer's settings in 0.2) reach it. web.php never holds the pepper
 *      or the CMS secret; Config::WEB_KEYS is the list.
 *   2. Applies new database migrations, as the agent user.
 *   3. On WordPress, replaces the sign-in plugin in wp-content/mu-plugins/ if a copy is there
 *      and differs, keeping the copy's owner and mode. A site without the plugin is left alone.
 *   4. Restarts the agent service, so the daemon runs the new code.
 *
 * Every step prints what it did. Nothing in the website changes except step 3.
 */
function cmdUpgrade(string $configPath, string $repoRoot): int
{
    $system = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;
    $config = Config::fromFile($configPath);
    $values = $config->all();
    $webPath = dirname($configPath) . '/web.php';
    $names = Installer::names(RootFacts::instance(dirname($configPath), $system ? InstallRecord::read(dirname($configPath)) : null));
    $webUser = $system ? $names['web'] : (string) $config->get('web_user', Installer::WEB_USER);
    $agentUser = $system ? RootFacts::agent(dirname($configPath), InstallRecord::read(dirname($configPath))) : (string) $config->get('agent_user', Installer::AGENT_USER);

    if ($system && ($why = Doctor::codeRefusal($repoRoot)) !== null) {
        line($why);

        return 1;
    }

    $alone = $system ? Installer::oneAtATime() : true;

    if ($alone === null) {
        line('Another install or uninstall of Webgentic Local is running on this server. Nothing was changed. Try again when it has finished.');

        return 1;
    }

    // 1. web.php
    $before = is_file($webPath) ? (string) @file_get_contents($webPath) : '';
    $after = Installer::renderWeb($values);

    if ($before === $after) {
        line('web.php: already current.');
    } else {
        writePrivate($webPath, $after, 0640, $system ? 'root' : null, $system ? $webUser : null);
        line('web.php: written again from config.php (new keys for the web interface).');
    }

    // Installs made before `wgl uninstall` have no list of what they added.
    if ($system && InstallRecord::read(dirname($configPath)) === null) {
        $root = rtrim((string) $config->get('site_app_root', ''), '/');
        $owner = @posix_getpwuid((int) @fileowner($root));
        $service = (string) @file_get_contents('/etc/systemd/system/' . $names['unit'] . '.service');

        // config.php belongs to the service's user, and this list says what root takes away. So a
        // folder counts only when it is the usual one of the install root is looking at, never another
        // install's, the website's user only when it owns the site, and the website only when the
        // service file root wrote at install lets the service write it.
        if (
            !is_array($owner) || $owner['uid'] === 0 || $owner['name'] !== $config->get('site_user', '') || $config->get('data_dir', '') !== $names['data_dir']
            || $names['config_dir'] !== dirname($configPath) || $config->get('instance', '') !== $names['instance']
            || preg_match('/^ReadWritePaths=(.* )?' . preg_quote($root, '/') . '\/?( |$)/m', $service) !== 1
        ) {
            line('install.json: NOT written. This install keeps its data in a folder of its own choosing, or the website belongs to another user than config.php says. Take it out by hand if you ever need to.');
        } else {
            InstallRecord::add(dirname($configPath), ['doc_root' => ''] + InstallRecord::facts($values, $repoRoot, App::VERSION));
        }

        foreach (InstallRecord::read(dirname($configPath)) === null ? [] : (new Registry())->byId((string) $config->get('cms', 'plainphp'))->contentPaths() as $path) {
            $folder = SiteFiles::contentFolder($root, $path, (string) $config->get('site_user', ''));

            if ($folder !== null) {
                noteSharedFolder(dirname($configPath), $folder, (string) $config->get('content_group', Installer::CONTENT_GROUP));
            }
        }

        if (InstallRecord::read(dirname($configPath)) !== null) {
            line('install.json: written, so "wgl uninstall" knows what to take out.');
        }
    }

    // From here on, no user, group or folder that root acts on comes from config.php.
    if ($system) {
        $record = InstallRecord::read(dirname($configPath));
        $said = rtrim((string) $config->get('site_app_root', ''), '/');
        $config = new Config(RootFacts::apply($values, dirname($configPath), $record));

        if ($record === null) {
            line('No install.json, so the website\'s own files were left as they are: the plugin and the history.');
        } elseif ($said !== $config->get('site_app_root', '')) {
            line('config.php says the website is in another folder than install.json does. install.json is followed: ' . $config->get('site_app_root', ''));
            line('  If you moved the website, change app_root in ' . dirname($configPath) . '/install.json and run this again.');
        }
    }

    // 2. Migrations, as the agent user, so root never owns the database.
    if ($system) {
        $process = proc_open(
            ['runuser', '-u', $agentUser, '--', 'env', 'WGL_AS_AGENT=1', 'WGL_CONFIG=' . $configPath, PHP_BINARY, $repoRoot . '/bin/wgl', 'migrate'],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes
        );
        $code = is_resource($process) ? proc_close($process) : 1;

        if ($code !== 0) {
            line('Migrations failed. Nothing else was changed after web.php.');

            return 1;
        }
    } else {
        cmdMigrate($configPath);
    }

    mendHistory(rtrim((string) $config->get('site_app_root', ''), '/'), $system, $agentUser, $configPath, $repoRoot);

    $broken = '';

    // 3. The WordPress plugin, if the site has a copy of it.
    if ((string) $config->get('cms', '') === 'wordpress') {
        $site = new SiteFiles((string) $config->get('site_user', ''));

        if ($system) {
            moveOldBackups(rtrim((string) $config->get('site_app_root', ''), '/'), dirname($configPath) . '/backups', $site);
        }

        $source = $repoRoot . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
        $target = rtrim((string) $config->get('site_app_root', ''), '/') . '/wp-content/mu-plugins/webgentic-local-bridge.php';

        if (!is_file($target)) {
            line('WordPress plugin: not installed on this site, left alone (see INSTALL.md to add it).');
        } elseif (file_get_contents($source) === ($system ? $site->read($target) : file_get_contents($target))) {
            line('WordPress plugin: already current.');
        } else {
            $written = $site->write($target, (string) file_get_contents($source));
            $broken = broken($target, $site);
            line($written ? 'WordPress plugin: updated in ' . $target . '.' : 'WordPress plugin: NOT UPDATED. ' . $broken . byHand($target, $source));
        }
    }

    if (is_dir($repoRoot . '/browser/node_modules') && !(new Browser($config))->installed()) {
        line('The browser for screenshots is from the earlier version. Run: sudo php bin/wgl browser:install');
    }

    // 4. The preview folder (0.3): made if missing, given to the plugin, writable by the service.
    $instance = (string) $config->get('instance', '');
    $service = $instance === '' ? 'wgl-agentd' : 'wgl-agentd-' . $instance;
    $previewRoot = rtrim((string) $config->get('preview_root', ''), '/');

    if ($previewRoot === '') {
        $previewRoot = rtrim((string) $config->get('data_dir', ''), '/') . '-preview';
    }

    ensurePreviewRoot($previewRoot, $system, $agentUser, (string) $config->get('content_group', Installer::CONTENT_GROUP));

    if ((string) $config->get('cms', '') === 'wordpress') {
        $secretPath = dirname($configPath) . '/cms-secret.php';

        if (is_file($secretPath)) {
            $secretValues = Config::values($secretPath);

            $gitPath = rtrim((string) $config->get('site_app_root', ''), '/') . '/.git';
            $ownGit = $system && ownGit($gitPath, $agentUser) ? $gitPath : '';

            if ((($secretValues['preview_root'] ?? '') !== $previewRoot || ($secretValues['own_git'] ?? '') !== $ownGit)) {
                // Keep the file's group (the site's user, which reads it) by name.
                $groupInfo = function_exists('posix_getgrgid') ? @posix_getgrgid((int) filegroup($secretPath)) : false;
                $secretGroup = is_array($groupInfo) ? (string) $groupInfo['name'] : null;
                writePrivate(
                    $secretPath,
                    Installer::renderCmsSecret((string) ($secretValues['secret'] ?? ''), (string) ($secretValues['return_url'] ?? ''), $previewRoot, $ownGit),
                    0640,
                    $system ? 'root' : null,
                    $system ? $secretGroup : null
                );
                line('cms-secret.php: brought up to date for the WordPress plugin.' . ($ownGit !== '' && ($secretValues['own_git'] ?? '') === '' ? ' WordPress updates itself again.' : ''));
            }
        }
    }

    if ($system) {
        $unit = '/etc/systemd/system/' . $service . '.service';
        $dropIn = '/etc/systemd/system/' . $service . '.service.d/preview.conf';
        $unitText = is_file($unit) ? (string) @file_get_contents($unit) : '';

        if ($unitText !== '' && !str_contains($unitText, $previewRoot) && !is_file($dropIn)) {
            @mkdir(dirname($dropIn), 0755, true);
            file_put_contents($dropIn, Installer::previewDropIn($previewRoot));
            run(['systemctl', 'daemon-reload']);
            line('Service: may now write the preview folder (' . $dropIn . ').');
        }
    }

    // The drawer's line on a site with no plugin, written again: an address of its own now needs
    // one more, so the pages let the drawer use the microphone.
    foreach ($system && (string) $config->get('base_url', '') !== '' ? ['apache', 'nginx'] : [] as $server) {
        $tag = dirname($configPath) . '/generated/' . $server . '-dock-tag.conf';
        $text = is_file($tag) ? Installer::dockTag($repoRoot, $server, (string) $config->get('base_url', ''), (string) $config->get('site_url', '')) : '';

        if ($text !== '' && $text !== file_get_contents($tag)) {
            file_put_contents($tag, $text);
            line($tag . ': written again. If your web server includes it, reload the web server.');
        }
    }

    // A pool file with # comments stops PHP-FPM, and the website, at its next restart.
    if ($system) {
        applyRepairs(dirname($configPath) . '/generated', repairs(dirname($configPath) . '/generated'));
        $pool = detectFpmPoolDir() . '/' . Installer::names($instance)['fpm_pool'] . '.conf';

        if (is_file($pool) && preg_match('/^#/m', (string) file_get_contents($pool)) === 1) {
            line('The PHP-FPM pool ' . $pool . ' would stop PHP-FPM at its next restart. Run now: sudo php bin/wgl setup' . ($instance === '' ? '' : ' --instance ' . $instance));
        }
    }

    // 5. The service.
    if ($system) {
        $process = proc_open(['systemctl', 'restart', $service], [1 => STDOUT, 2 => STDERR], $pipes);
        $code = is_resource($process) ? proc_close($process) : 1;
        line($code === 0 ? 'Restarted ' . $service . '.' : 'Could not restart ' . $service . ': restart it by hand.');
    }

    line('');
    line('Upgraded. If your interface virtual host sets X-Frame-Options or a Content-Security-Policy,');
    line('remove those two lines: the application sets them, and allows the drawer on your site.');
    line('Then run: php bin/wgl doctor');

    return $broken === '' ? 0 : 1;
}

/**
 * The folder for preview copies: owned by the agent user, readable by the content group (which
 * the site's own user is in), set-group-id so everything made inside keeps that group. Mode 2750.
 */
function ensurePreviewRoot(string $root, bool $system, string $agent, string $contentGroup): void
{
    if ($root === '') {
        return;
    }

    if (is_link($root)) {
        line('Preview folder: ' . $root . ' is a link. Remove it; the folder must be a plain one.');

        return;
    }

    $why = $system && is_dir($root) ? RootFacts::previewRefusal($root, $agent) : null;

    if ($why !== null) {
        line('Preview folder: ' . $why);

        return;
    }

    if (!is_dir($root) && !@mkdir($root, 0750, true) && !is_dir($root)) {
        line('Preview folder: could not create ' . $root . '.');

        return;
    }

    if ($system) {
        run(['chown', $agent . ':' . $contentGroup, $root]);
        run(['chmod', '2750', $root]);
    }

    line('Preview folder: ' . $root . ' (mode 2750, group ' . $contentGroup . '). If the website\'s PHP sets');
    line('  open_basedir, add this folder to it, or "Preview on the page" shows stylesheets and wording only.');
}
