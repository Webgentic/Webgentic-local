<?php

/**
 * `wgl install`: the folders, users, services and web server files of a new install.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\App;
use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Browser\Installation;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cli\WebFolder;
use Webgentic\Local\Cms\Registry;
use Webgentic\Local\Support\Config;

// --------------------------------------------------------------------------- install --

/** @param array<string, string|bool> $options */
function cmdInstall(array $options, string $configPath, string $repoRoot): int
{
    line('Webgentic Local installer');
    line('');

    $system = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;
    $yes = isset($options['yes']);
    $names = Installer::names((string) ($options['instance'] ?? ''));

    // Root runs this code from now on. A development checkout is installed without root.
    if ($system && ($why = Doctor::codeRefusal($repoRoot)) !== null) {
        line($why);

        return 1;
    }

    if (InstallRecord::clashes($names['instance']) && !file_exists($names['config_dir'])) {
        throw new RuntimeException('"' . $names['instance'] . '" cannot be a second install\'s name: the first one keeps a folder by that name.');
    }

    if ($yes) {
        putenv('WGL_ASSUME_DEFAULTS=1');
    }

    if (!isset($options['config']) && $names['instance'] !== '') {
        $configPath = $names['config_dir'] . '/config.php';
    }

    if (is_file($configPath) && !isset($options['force'])) {
        line('There is already a configuration at ' . $configPath . '.');
        line('Run with --force to replace it. That makes new secrets and signs everybody out.');

        return 1;
    }

    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('PHP\'s pdo_sqlite extension is missing. Install it (php-pdo on RHEL, php-sqlite3 on Debian) and run this again.');
    }

    // --- Questions ---------------------------------------------------------------------
    $docRoot = (string) ($options['doc-root'] ?? ask('Document root of the website (the folder the web server serves)'));
    $docRoot = rtrim(str_replace('\\', '/', trim($docRoot)), '/');

    if (!is_dir($docRoot)) {
        throw new RuntimeException($docRoot . ' is not a directory.');
    }

    $detected = (new Registry())->detect($docRoot);

    line('');
    line('Detected: ' . $detected->label());
    line('  application root: ' . $detected->appRoot($docRoot));
    line('  the agent may change files in: ' . implode(', ', $detected->contentPaths()));
    line('');

    $cms = (string) ($options['cms'] ?? ask('Press Enter to accept, or type an adapter id (wordpress, magento2, drupal, plainphp)', $detected->id()));
    $siteUrl = (string) ($options['site-url'] ?? ask('The website\'s address, for example https://www.example.com', ''));
    // Where the interface lives: on the website itself at /webgentic, unless an address of its own is asked for.
    if (isset($options['base-url'])) {
        $baseUrl = (string) $options['base-url'];
        $basePath = (string) ($options['base-path'] ?? (parse_url($baseUrl, PHP_URL_PATH) ?: ''));
    } else {
        $onSite = '/' . trim((string) ($options['base-path'] ?? '/webgentic'), '/');
        line('');
        line('Where should Webgentic be?');
        line('  1  On your website, at ' . ($siteUrl !== '' ? rtrim($siteUrl, '/') : 'its address') . $onSite . '. Nothing new to set up.');
        line('     It is as safe as your website\'s own admin: a harmful script in a page there could act in');
        line('     either one, as whoever is signed in.');
        line('  2  On an address of its own, for example https://agent.example.com. It needs a DNS name');
        line('     and a certificate, and a script in your website cannot reach it.');
        $where = (string) ($options['interface'] ?? ask('Type 1 or 2', '1'));

        if ($where === '2' || $where === 'own') {
            $baseUrl = ask('The interface\'s own address, for example https://agent.example.com', '');
            $basePath = (string) ($options['base-path'] ?? (parse_url($baseUrl, PHP_URL_PATH) ?: ''));
        } else {
            $baseUrl = $siteUrl === '' ? '' : rtrim($siteUrl, '/') . $onSite;
            $basePath = $onSite;
        }
    }

    $pathMode = $basePath !== '' && strcasecmp(
        (string) parse_url($baseUrl, PHP_URL_HOST),
        (string) parse_url($siteUrl, PHP_URL_HOST)
    ) === 0;
    $dataDir = (string) ($options['data-dir'] ?? ask(
        'Where the service keeps its data (outside the website)',
        DIRECTORY_SEPARATOR === '/' ? $names['data_dir'] : sys_get_temp_dir() . '/webgentic-local'
    ));

    $siteOwner = '';

    if ($system && function_exists('posix_getpwuid')) {
        $owner = @posix_getpwuid((int) @fileowner($docRoot));
        $siteOwner = is_array($owner) ? (string) $owner['name'] : '';
    }

    $siteUser = (string) ($options['site-user'] ?? ($system ? ask('The website\'s own Unix user (it owns the site\'s files)', $siteOwner) : ''));
    $httpUser = (string) ($options['http-user'] ?? ($system ? ask('The web server\'s user (apache on RHEL and AlmaLinux, www-data on Debian and Ubuntu)', detectHttpUser()) : ''));

    // --- Claude Code: refuse now rather than at the first turn ----------------------------
    $claude = Installer::resolveClaude((string) ($options['claude-binary'] ?? ''));

    if ($claude === null && !isset($options['skip-claude-check'])) {
        line('');
        line('Claude Code was not found. Install it first, then run this again:');
        line('  https://code.claude.com/docs/en/setup');
        line('Or point at it with --claude-binary /absolute/path/to/claude.');

        return 1;
    }

    // Root starts it only when nobody else can change it, and never as root itself: it is asked
    // for its version further down, as the agent user, once that user is there.
    $runClaude = $claude !== null;

    if ($claude !== null && $system && ($why = ClaudeCheck::notForRoot($claude)) !== null) {
        line('');
        line($why);

        if (!isset($options['skip-claude-check'])) {
            line('Install Claude Code for the whole server, not in one user\'s folder, then run this again.');

            return 1;
        }

        $runClaude = false;
    }

    $transport = (string) ($options['transport'] ?? (DIRECTORY_SEPARATOR === '/' ? 'unix' : 'tcp'));

    $built = Installer::buildConfig([
        'doc_root' => $docRoot,
        'cms' => $cms,
        'site_url' => $siteUrl,
        'data_dir' => rtrim(str_replace('\\', '/', $dataDir), '/'),
        'base_path' => $basePath,
        'base_url' => $baseUrl,
        'transport' => $transport,
        'allow_tcp' => $transport === 'tcp',
        'socket' => (string) ($options['socket'] ?? '/run/' . $names['runtime'] . '/agentd.sock'),
        'tcp_port' => (int) ($options['tcp-port'] ?? 8787),
        'claude_binary' => $claude ?? 'claude',
        'site_user' => isset($options['no-site-commands']) ? '' : $siteUser,
        'instance' => $names['instance'],
    ]);

    $config = $built['config'];
    $adapter = $built['adapter'];
    $configDir = dirname($configPath);
    $webConfigPath = $configDir . '/web.php';
    // What to add to later commands so they find this install.
    $which = $names['instance'] !== '' ? ' --instance ' . $names['instance'] : '';
    $generated = $configDir . '/generated';

    if ($system && !$yes) {
        line('');
        line('Next, this installer will:');
        line('  - create the users ' . $names['agent'] . ' and ' . $names['web'] . ' and the groups ' . $names['bridge'] . ' and ' . $names['content']);
        line('  - write ' . $configPath . ' (agent only), ' . $webConfigPath . ' (web user), and ' . $generated . '/');
        line('  - create ' . $config['data_dir'] . ', ' . $config['stage_root'] . ' and ' . $config['files_root']);
        line('  - let the agent write these folders of the site, through group ' . $names['content'] . ':');

        foreach ($adapter->contentPaths() as $path) {
            line('      ' . rtrim($config['site_app_root'], '/') . '/' . ltrim($path, './'));
        }

        line('  - start a git repository at ' . $config['site_app_root'] . ' if there is none');
        line('  - install and start the ' . $names['unit'] . ' service');
        line('It does not change your web server or PHP-FPM: it writes those files for you to review.');

        if (strtolower(ask('Continue? (yes/no)', 'yes')) !== 'yes') {
            return 1;
        }
    }

    // --- Users and groups ------------------------------------------------------------------
    if ($system) {
        // First of all, so that even an install that stops half way can be taken out.
        InstallRecord::add($configDir, InstallRecord::facts($config, $repoRoot, App::VERSION) + [
            'installed_at' => gmdate('c'),
            'plugin_folder_new' => $adapter->id() === 'wordpress' && !file_exists($config['site_app_root'] . '/wp-content/mu-plugins'),
        ]);

        foreach ([$names['bridge'], $names['content']] as $group) {
            if (!is_array(@posix_getgrnam($group))) {
                run(['groupadd', '--system', $group]);
            }
        }

        foreach ([$names['agent'], $names['web']] as $user) {
            if (!is_array(@posix_getpwnam($user))) {
                run(['useradd', '--system', '--user-group', '--no-create-home', '--home-dir', $config['data_dir'], '--shell', '/sbin/nologin', $user]);
            }
        }

        run(['usermod', '-aG', $names['bridge'], $names['web']]);
        run(['usermod', '-aG', $names['bridge'] . ',' . $names['content'], $names['agent']]);

        if ($siteUser !== '' && is_array(@posix_getpwnam($siteUser))) {
            run(['usermod', '-aG', $names['content'], $siteUser]);
        }

        line('Users and groups ready.');
    }

    if ($runClaude) {
        $as = ClaudeCheck::startAs($claude, $system ? ClaudeCheck::asAgent($names['agent'], (string) $config['agent']['claude_home']) : []);

        if (is_string($as)) {
            throw new RuntimeException($as);
        }

        $version = ClaudeCheck::version($claude, 20, $as);

        if (!$version['ok']) {
            throw new RuntimeException('Found ' . $claude . ' but "claude --version" ' . $version['detail'] . '.');
        }

        line('Claude Code ' . $version['version'] . ' at ' . $claude . '.');
    }

    // --- Configuration files ----------------------------------------------------------------
    if (!is_dir($configDir) && !@mkdir($configDir, 0755, true) && !is_dir($configDir)) {
        throw new RuntimeException('Cannot create ' . $configDir);
    }

    writePrivate($configPath, Installer::render($config), 0600, $system ? $names['agent'] : null, $system ? $names['agent'] : null);
    writePrivate($webConfigPath, Installer::renderWeb($config), 0640, $system ? 'root' : null, $system ? $names['web'] : null);
    line('Wrote ' . $configPath . ' (mode 0600) and ' . $webConfigPath . ' (mode 0640, group ' . $names['web'] . ').');

    if ($adapter->id() === 'wordpress') {
        $secretPath = $configDir . '/cms-secret.php';
        $siteGroup = $siteUser !== '' ? $siteUser : null;
        $returnUrl = rtrim($baseUrl, '/') . '/auth/cms/callback';
        // The repository started below must not stop WordPress updating itself. On a second
        // install the folder is there already.
        $gitPath = (string) $config['site_app_root'] . '/.git';
        $ownGit = $system && ((!file_exists($gitPath) && !is_link($gitPath)) || ownGit($gitPath, $names['agent'])) ? $gitPath : '';
        writePrivate($secretPath, Installer::renderCmsSecret((string) $config['auth']['cms_shared_secret'], $returnUrl, (string) ($config['preview_root'] ?? ''), $ownGit), 0640, $system ? 'root' : null, $system ? $siteGroup : null);
        line('Wrote ' . $secretPath . ' for the WordPress sign-in plugin (readable by the site\'s user).');
    }

    // --- Data directories -------------------------------------------------------------------
    $folders = [(string) $config['data_dir'], (string) $config['stage_root'], (string) $config['files_root']];
    Installer::createDataDirs(...$folders);

    if ($system) {
        run(array_merge(['chown', '-R', $names['agent'] . ':' . $names['agent']], $folders));
    }

    line('Created ' . $folders[0] . ', ' . $folders[1] . ' and ' . $folders[2] . ' (mode 0700).');
    ensurePreviewRoot((string) ($config['preview_root'] ?? ''), $system, $names['agent'], $names['content']);

    // --- Content folders: the agent writes them through the content group -------------------
    if ($system && !isset($options['skip-permissions'])) {
        foreach ($adapter->contentPaths() as $path) {
            $absolute = SiteFiles::contentFolder((string) $config['site_app_root'], $path, $siteUser);

            if ($absolute === null) {
                if (is_dir($config['site_app_root'] . '/' . $path)) {
                    line('Left alone: ' . $config['site_app_root'] . '/' . $path . ' is a link to a folder the website\'s user does not own.');
                }

                continue;
            }

            noteSharedFolder($configDir, $absolute, $names['content']);

            // Stand in the folder first, then check it is still the one above: a link swapped in
            // meanwhile leads nowhere. chgrp -R changes a link itself; chmod would follow it.
            run(['sh', '-c', 'cd -P -- "$1" && [ "$(pwd -P)" = "$1" ] && chgrp -R "$2" .', 'sh', $absolute, $names['content']]);

            // The interface's own folder in the website stays root's: the agent never writes there.
            $inSite = WebFolder::inSite(new Config($config));
            $left = SiteFiles::shareWithGroup($absolute, $inSite === '' ? [] : [(string) realpath($inSite)]);

            if ($left !== []) {
                throw new RuntimeException('Cannot let the group ' . $names['content'] . ' write ' . preg_replace('/[^\x20-\x7e]/', '?', $left[0]) . ' (' . count($left) . ' in all), so the install stopped.');
            }
        }

        line('The agent can now write the content folders through group ' . $names['content'] . '.');
    }

    // --- The repository: created by root, owned by the agent --------------------------------
    $appRoot = (string) $config['site_app_root'];

    // A .git file is a worktree or a submodule: the owner's, and not ours to take over.
    if ($system && !file_exists($appRoot . '/.git') && !is_link($appRoot . '/.git')) {
        // Root never runs git in a folder the website's user can change: the service starts the
        // history itself, in an empty folder of its own (repo:baseline below).
        makeHistoryFolder($appRoot, $names['agent']);
    }

    // --- Database, baseline commit and claim code, as the agent user --------------------------
    $asAgent = $system ? ['runuser', '-u', $names['agent'], '--'] : [];
    $cli = array_merge($asAgent, [PHP_BINARY, $repoRoot . '/bin/wgl']);

    run(array_merge($cli, ['migrate', '--config', $configPath]));
    run(array_merge($cli, ['repo:baseline', '--config', $configPath]));

    // --- Files for the owner to review and install -------------------------------------------
    if ($system) {
        if (!is_dir($generated)) {
            mkdir($generated, 0755, true);
        }

        $debian = isDebianFamily();
        $fpmSocket = Installer::fpmSocket($names['fpm_pool'], $debian);
        $uiHost = (string) (parse_url($baseUrl, PHP_URL_HOST) ?: 'agent.example.com');
        file_put_contents($generated . '/php-fpm-wgl-web.conf', Installer::fpmPool($repoRoot, $httpUser !== '' ? $httpUser : 'apache', $fpmSocket, dirname((string) $config['bridge']['socket']), $names['web'], $webConfigPath));
        if ($pathMode) {
            file_put_contents($generated . '/apache-path.conf', Installer::apachePath($repoRoot, $basePath, $fpmSocket));
            file_put_contents($generated . '/nginx-path.conf', Installer::nginxPath($repoRoot, $basePath, $fpmSocket));
        } else {
            file_put_contents($generated . '/apache-ui-vhost.conf', Installer::apacheUiVhost($repoRoot, $uiHost, $fpmSocket, Installer::apacheLogDir($debian)));
        }

        // The drawer on the site's pages. WordPress gets it from its plugin; any other site
        // gets one line in its web server config, which adds the tag without touching the site.
        if ($adapter->id() !== 'wordpress' && $baseUrl !== '') {
            file_put_contents($generated . '/apache-dock-tag.conf', Installer::dockTag($repoRoot, 'apache', $baseUrl, $siteUrl));
            file_put_contents($generated . '/nginx-dock-tag.conf', Installer::dockTag($repoRoot, 'nginx', $baseUrl, $siteUrl));
        }
        $sudoers = Installer::sudoers((string) $config['site_user'], Installer::siteCommands($adapter, $appRoot), $names['agent']);
        $browser = new Browser(new Config($config));
        // The configuration names Node, and the service's user can write that: only what is root's gets a rule.
        $look = $browser->installed() ? $browser->argv() : null;
        $look = $look !== null && $system && !(Installation::rootOnly($look[0]) && Installation::rootOnly($look[1])) ? null : $look;
        $rule = $look === null ? null : Installer::browserSudoLine((string) $config['site_user'], $look[0], $look[1], $names['agent']);
        $sudoers = $rule === null ? $sudoers : Installer::withSudoLine($sudoers, $rule);

        if ($sudoers !== '') {
            file_put_contents($generated . '/sudoers-webgentic-local', $sudoers);
        }

        $unitPath = '/etc/systemd/system/' . $names['unit'] . '.service';
        file_put_contents($unitPath, Installer::systemdUnit($config, $repoRoot, $configPath));
        chmod($unitPath, 0644);
        run(['systemctl', 'daemon-reload']);
        run(['systemctl', 'enable', '--now', $names['unit']]);
        line('Installed and started the ' . $names['unit'] . ' service.');
    }

    // `wgl start` makes the link itself, when everything else is in place.
    if (isset($options['no-claim'])) {
        return 0;
    }

    // --- The claim code ----------------------------------------------------------------------
    line('');
    line(str_repeat('=', 68));
    line('CLAIM CODE, shown once:');
    line('');
    run(array_merge($cli, ['claim:new', '--config', $configPath, '--quiet']));
    line('');
    line('Open ' . ($baseUrl !== '' ? $baseUrl : '(the interface address)') . ' and enter it to create the owner account. It works once, for a day.');
    line('Lost it? Run: sudo php bin/wgl claim:new' . $which);
    line(str_repeat('=', 68));
    line('');

    if ($system) {
        line('Next: sudo php bin/wgl setup' . $which);
        line('  It installs the files below for you, after showing what it will do. Or do it by hand:');
        line('');
        line('  1. The PHP-FPM pool for the interface:');
        line('       cp ' . $generated . '/php-fpm-wgl-web.conf ' . detectFpmPoolDir() . '/' . $names['fpm_pool'] . '.conf && systemctl reload ' . detectFpmService());
        if ($pathMode) {
            line('  2. The web server: "wgl setup" makes a folder for it in the website, and no virtual host is edited.');
            line('     Only if your server does not read .htaccess files: add to the website\'s own <VirtualHost>, then reload Apache:');
            line('       IncludeOptional ' . $generated . '/apache-path.conf');
        } else {
            line('  2. The web server: a certificate for ' . (parse_url($baseUrl, PHP_URL_HOST) ?: 'the interface hostname') . ', then');
            line('       cp ' . $generated . '/apache-ui-vhost.conf ' . (isDebianFamily() ? '/etc/apache2/sites-available/webgentic-local-ui.conf && a2ensite webgentic-local-ui' : '/etc/httpd/conf.d/') . '  (nginx: server/nginx.conf)');
            line('       apachectl configtest && systemctl reload ' . (isDebianFamily() ? 'apache2' : 'httpd'));
        }

        line('     Also add server/apache.conf (or nginx.conf) to the website\'s own server block, so');
        line('     .git, .md files and the like are never served.');

        if (is_file($generated . '/apache-dock-tag.conf')) {
            line('     For the Webgentic drawer on your pages, add to the same block:');
            line('       IncludeOptional ' . $generated . '/apache-dock-tag.conf   (nginx: include ' . $generated . '/nginx-dock-tag.conf;)');
            line('     then open your site with #webgentic at the end of the address.');
        }

        if (is_file($generated . '/sudoers-webgentic-local')) {
            line('  3. Optional: let approved changes clear the ' . $adapter->label() . ' cache as ' . $config['site_user'] . ':');
            line('       visudo -cf ' . $generated . '/sudoers-webgentic-local && install -m 0440 ' . $generated . '/sudoers-webgentic-local /etc/sudoers.d/' . $names['runtime']);
        }

        if ($adapter->id() === 'wordpress') {
            line('  4. WordPress sign-in: copy cms/wordpress-mu-plugin/webgentic-local-bridge.php to wp-content/mu-plugins/,');
            line('     add to wp-config.php: define(\'WEBGENTIC_LOCAL_SECRET_FILE\', \'' . $configDir . '/cms-secret.php\');');
            line('     then approve each WordPress administrator who may sign in: sudo php bin/wgl user:add' . $which . ' --cms <email>');
        }

        line('  5. Sign in to Claude, on this server:');
        line('       sudo php bin/wgl claude:login' . $which);
        line('  6. Check everything: sudo php bin/wgl doctor' . $which);
    } else {
        line('Development install (not root, or not Linux). Start the service with:');
        line('  php bin/wgl-agentd --config ' . $configPath);
    }

    line('');

    return 0;
}

/** Write down who a shared folder belonged to, and every mode in it, once: before the first change. */
function noteSharedFolder(string $configDir, string $folder, string $contentGroup): void
{
    $shared = InstallRecord::read($configDir)['shared'] ?? [];
    $shared = is_array($shared) ? $shared : [];

    if (in_array($folder, array_column($shared, 'path'), true)) {
        return;
    }

    $group = (int) filegroup($folder);
    $content = posix_getgrnam($contentGroup);
    $entry = ['path' => $folder, 'group' => $group];

    if (is_array($content) && $group === $content['gid']) {
        // Shared by an earlier version: the owner's own group is the best guess, and the old modes are gone.
        $owner = posix_getpwuid((int) fileowner($folder));
        $entry['group'] = is_array($owner) ? $owner['gid'] : 0;
    } else {
        $entry['was'] = 'shared-' . count($shared) . '.json';
        $list = json_encode(SiteFiles::survey($folder), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $entry['was_sha256'] = hash('sha256', $list);
        writePrivate($configDir . '/' . $entry['was'], $list, 0600, 'root', 'root');
    }

    InstallRecord::add($configDir, ['shared' => array_merge($shared, [$entry])]);
}
