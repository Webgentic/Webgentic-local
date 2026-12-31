<?php

/**
 * `wgl setup`: the questions that write an install's configuration.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Browser\Installation;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cli\WebFolder;
use Webgentic\Local\Support\Config;

/**
 * After `install`: put the files it generated in place, the steps INSTALL.md section 3 lists.
 *
 * Each step says what it will do and why, the whole plan is shown before anything changes,
 * and nothing is overwritten without a copy in /etc/webgentic-local/backups/. It never edits the website's own
 * virtual host: where a line has to go there, it prints the line. Apache on AlmaLinux, RHEL,
 * Debian and Ubuntu is automated; on nginx it prints what to add.
 *
 * @param array<string, string|bool> $options
 */
function cmdSetup(array $options, string $configPath, string $repoRoot): int
{
    $system = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;
    $dry = isset($options['dry-run']);

    if (!$system && !$dry) {
        line('Run this as root on the server (sudo php bin/wgl setup), or add --dry-run to see the plan.');

        return 1;
    }

    $config = Config::fromFile($configPath);
    $configDir = dirname($configPath);

    if ($system) {
        $record = InstallRecord::read($configDir);

        if ($record === null) {
            line('This install has no record of what it is for, as one from an earlier version. Nothing was changed.');
            line('Run sudo php bin/wgl upgrade, which writes one, then try again.');

            return 1;
        }

        $config = new Config(RootFacts::apply($config->all(), $configDir, $record));
    }

    $generated = $configDir . '/generated';
    $instance = (string) $config->get('instance', '');
    $names = Installer::names($instance);
    $baseUrl = (string) $config->get('base_url', '');
    $siteUrl = (string) $config->get('site_url', '');
    $basePath = '/' . trim((string) $config->get('base_path', ''), '/');
    $uiHost = (string) parse_url($baseUrl, PHP_URL_HOST);
    $pathMode = $basePath !== '/' && strcasecmp($uiHost, (string) parse_url($siteUrl, PHP_URL_HOST)) === 0;
    $debian = isDebianFamily();
    $apache = findProgram(['apachectl', 'apache2ctl', 'httpd']);
    $nginx = findProgram(['nginx']);

    /** @var list<array{title: string, why: string, run: ?callable, manual: list<string>}> $steps */
    $steps = [];

    // Copies of what this command replaces. Root only, and outside the website.
    $backups = $configDir . '/backups';

    $repairs = $system ? repairs($generated) : [];

    if ($repairs !== []) {
        $steps[] = [
            'title' => 'Put right ' . implode(' and ', array_keys($repairs)) . ' in ' . $generated,
            'why' => 'An earlier version wrote them in a way PHP-FPM refuses, or for another kind of Linux.',
            'run' => static function () use ($generated, $repairs): void {
                applyRepairs($generated, $repairs);
            },
            'manual' => [],
        ];
    }

    // At /webgentic on Apache the interface is a folder in the website, when .htaccess is read there.
    $folder = null;
    $folderFiles = [];
    $recorded = (array) (InstallRecord::read($configDir)['folder']['files'] ?? []);
    $noFolder = '';

    if ($pathMode && $apache !== null && !pathConfIncluded($generated)) {
        $folder = new WebFolder((string) $config->get('site_doc_root', ''), $basePath);
        $folderFiles = WebFolder::files($repoRoot, $basePath, Installer::fpmSocket($names['fpm_pool'], $debian), $siteUrl);
        $state = $folder->state($folderFiles, $recorded);

        if ($state === 'other') {
            throw new RuntimeException($folder->taken());
        }

        if ($state === 'none' && !$dry) {
            $noFolder = (string) WebFolder::probe((string) $config->get('site_doc_root', ''), $siteUrl, siteFetch(), new SiteFiles((string) $config->get('site_user', '')));

            if ($noFolder !== '') {
                $folder = null;
            }
        }
    }

    // 1. The PHP-FPM pool the interface runs in, as its own user.
    $poolFile = $generated . '/php-fpm-wgl-web.conf';
    $poolTarget = detectFpmPoolDir() . '/' . $names['fpm_pool'] . '.conf';
    $fpmTest = findFpmBinary();
    $fpmService = detectFpmService();

    if (is_file($poolFile) && (isset($repairs[basename($poolFile)]) || !is_file($poolTarget) || sha1_file($poolFile) !== sha1_file($poolTarget))) {
        $steps[] = [
            'title' => 'Install the PHP-FPM pool ' . $poolTarget . ' and reload ' . $fpmService,
            'why' => 'The interface runs as ' . $names['web'] . ', a user with no secrets, in a pool of its own.',
            'run' => static function () use ($poolFile, $poolTarget, $fpmTest, $fpmService, $backups): void {
                Installer::backup($poolTarget, $backups);
                Installer::installChecked($poolFile, $poolTarget, static function () use ($fpmTest): void {
                    if ($fpmTest !== null) {
                        run([$fpmTest, '-t']);
                    }
                });

                run(['systemctl', 'reload', $fpmService]);
            },
            'manual' => [],
        ];
    }

    // 2. The interface's address.
    $vhostLines = $apache !== null
        ? ['Add to the website\'s <VirtualHost> (the HTTPS one): IncludeOptional ' . $generated . '/apache-path.conf', 'And on the next line: IncludeOptional ' . $repoRoot . '/server/apache.conf', 'Then: apachectl configtest && systemctl reload ' . ($debian ? 'apache2' : 'httpd')]
        : ['nginx: add to your website\'s server { }, right after its first line: include ' . $generated . '/nginx-path.conf;', 'Then: nginx -t && systemctl reload nginx'];

    if ($folder !== null) {
        if ($folder->state($folderFiles) !== 'ours') {
            $steps[] = [
                'title' => 'Make the folder ' . $folder->dir() . ', which puts Webgentic at ' . rtrim($siteUrl, '/') . $basePath,
                'why' => 'Two files, owned by root. No virtual host is edited and Apache is not reloaded.',
                'run' => static fn (): ?string => makeFolder($folder, $folderFiles, $recorded, $configDir, rtrim($siteUrl, '/') . $basePath),
                'manual' => [],
                // "wgl start" goes on without it, and puts the lines in the virtual host instead.
                'optional' => isset($options['folder-optional']),
            ];
        }

        // "wgl start" looks for itself, once the folder is in place.
        if (!$dry && !isset($options['folder-optional']) && historyOpen($siteUrl)) {
            $steps[] = [
                'title' => 'Keep the website\'s history private',
                'why' => 'Without it ' . historyWords($siteUrl, $repoRoot, $debian ? 'apache2' : 'httpd'),
                'run' => null,
                'manual' => ['Add to the website\'s <VirtualHost> (the HTTPS one): IncludeOptional ' . $repoRoot . '/server/apache.conf', 'Then: apachectl configtest && systemctl reload ' . ($debian ? 'apache2' : 'httpd')],
            ];
        }
    } elseif ($pathMode && !pathConfIncluded($generated)) {
        $steps[] = [
            'title' => 'Serve the interface at ' . rtrim($siteUrl, '/') . $basePath,
            'why' => ($noFolder !== '' ? 'A folder in the website would not work here: ' . $noFolder . ' ' : '')
                . 'So your website\'s own virtual host has to include two files: the interface, and rules that keep private files private. This command does not edit your vhost.',
            'run' => null,
            'manual' => $vhostLines,
        ];
    } elseif ($pathMode) {
        // Already in the virtual host: left as it is.
    } elseif ($apache !== null && $uiHost !== '') {
        $cert = '/etc/letsencrypt/live/' . $uiHost . '/fullchain.pem';
        $vhostTarget = $debian
            ? '/etc/apache2/sites-available/webgentic-local-ui' . ($instance === '' ? '' : '-' . $instance) . '.conf'
            : '/etc/httpd/conf.d/webgentic-local-ui' . ($instance === '' ? '' : '-' . $instance) . '.conf';

        // A vhost the owner already made for this hostname, under any file name, is theirs: a
        // second one for the same name would make Apache pick one of the two.
        $existing = apacheFileServing($uiHost, $vhostTarget);

        if ($existing !== null) {
            $steps[] = [
                'title' => $uiHost . ' is already served by ' . $existing,
                'why' => 'Left as it is. Compare it with ' . $generated . '/apache-ui-vhost.conf if you want the shipped settings.',
                'run' => null,
                'manual' => ['If it sets X-Frame-Options or a Content-Security-Policy, remove those two lines: the application sets them and allows the drawer on your site.', 'Your website\'s own <VirtualHost> needs IncludeOptional ' . $repoRoot . '/server/apache.conf too. It keeps private files in the website private.'],
            ];
        } elseif (!is_file($cert)) {
            $steps[] = [
                'title' => 'A certificate for ' . $uiHost,
                'why' => 'The interface\'s virtual host needs one before Apache will load it. Point the name at this server first.',
                'run' => null,
                'manual' => [
                    'certbot certonly --webroot -w ' . $repoRoot . '/public -d ' . $uiHost . '   (needs any vhost answering ' . $uiHost . ' on port 80)',
                    'or: certbot certonly --standalone -d ' . $uiHost . '   (stops Apache for a moment)',
                    'Then run this command again.',
                ],
            ];
        } elseif (is_file($generated . '/apache-ui-vhost.conf') && (isset($repairs['apache-ui-vhost.conf']) || !is_file($vhostTarget) || sha1_file($generated . '/apache-ui-vhost.conf') !== sha1_file($vhostTarget))) {
            $steps[] = [
                'title' => 'Install the interface\'s virtual host ' . $vhostTarget,
                'why' => 'It serves only the public/ folder, over HTTPS, through the pool above.',
                'run' => static function () use ($generated, $vhostTarget, $debian, $apache, $backups): void {
                    Installer::backup($vhostTarget, $backups);
                    $site = basename($vhostTarget, '.conf');
                    $wasOn = is_link('/etc/apache2/sites-enabled/' . $site . '.conf');

                    try {
                        Installer::installChecked($generated . '/apache-ui-vhost.conf', $vhostTarget, static function () use ($debian, $apache, $site): void {
                            if ($debian) {
                                run(['a2enmod', '-q', 'proxy_fcgi', 'headers', 'ssl', 'substitute']);
                                run(['a2ensite', '-q', $site]);
                            }

                            run([$apache, 'configtest']);
                        });
                    } catch (Throwable $e) {
                        // The link a2ensite made would point at a file that is gone again.
                        if ($debian && !$wasOn) {
                            @unlink('/etc/apache2/sites-enabled/' . $site . '.conf');
                        }

                        throw $e;
                    }

                    run(['systemctl', 'reload', $debian ? 'apache2' : 'httpd']);
                },
                'manual' => ['You do this: add IncludeOptional ' . $repoRoot . '/server/apache.conf to your website\'s own <VirtualHost> and reload Apache. It keeps private files in the website private.'],
            ];
        }
    } elseif ($nginx !== null) {
        $steps[] = [
            'title' => 'Serve the interface at ' . $baseUrl,
            'why' => 'nginx set-ups differ too much to edit safely.',
            'run' => null,
            'manual' => ['Start from ' . $repoRoot . '/server/nginx.conf: a server block for ' . $uiHost . ' whose root is ' . $repoRoot . '/public and whose PHP goes to the pool above.', 'And in your website\'s own server block: the "deny all" blocks from the same file. They keep private files in the website private.'],
        ];
    }

    // 3. The drawer on the website's pages.
    $cms = (string) $config->get('cms', '');
    $appRoot = rtrim((string) $config->get('site_app_root', ''), '/');

    if ($cms === 'wordpress') {
        $site = new SiteFiles((string) $config->get('site_user', ''));

        if (oldBackups($appRoot) !== []) {
            $steps[] = [
                'title' => 'Move old copies of wp-config.php out of the website, to ' . $backups,
                'why' => 'An earlier version left them where a visitor could download one by guessing its name.',
                'run' => static fn (): ?string => moveOldBackups($appRoot, $backups, $site) ? null : 'Move the files named above.',
                'manual' => [],
            ];
        }

        $plugin = $appRoot . '/wp-content/mu-plugins/webgentic-local-bridge.php';
        $wpConfig = is_file($appRoot . '/wp-config.php') ? $appRoot . '/wp-config.php' : dirname($appRoot) . '/wp-config.php';
        $secret = $configDir . '/cms-secret.php';
        $source = $repoRoot . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
        $installed = $site->read($plugin);

        if ($installed !== file_get_contents($source)) {
            $steps[] = [
                'title' => 'Copy the WordPress plugin to ' . $plugin,
                'why' => 'It gives WordPress administrators the Webgentic drawer and admin bar item, and sign-in with their WordPress session.',
                'run' => static function () use ($plugin, $source, $installed, $site, $backups): ?string {
                    if ($installed !== null) {
                        Installer::keep(basename($plugin) . '.bak-wgl-' . date('Ymd-His'), $installed, $backups);
                    }

                    return $site->write($plugin, (string) file_get_contents($source)) ? null : broken($plugin, $site) . byHand($plugin, $source);
                },
                'manual' => [],
            ];
        }

        $current = $site->read($wpConfig);
        $withDefine = $current === null ? null : Installer::wpConfigWithDefine($current, $secret);
        $addLine = 'Add this line to ' . $wpConfig . ', above require_once ABSPATH . \'wp-settings.php\': define(\'WEBGENTIC_LOCAL_SECRET_FILE\', \'' . $secret . '\');';

        if (is_file($wpConfig) && ($current === null || $withDefine !== $current)) {
            $steps[] = [
                'title' => 'Tell WordPress where the plugin\'s secret file is, in ' . $wpConfig,
                'why' => 'One define() above the "stop editing" line. A copy of wp-config.php is kept in ' . $backups . '/, which only root can read.',
                'run' => $withDefine === null ? null : static function () use ($wpConfig, $current, $withDefine, $site, $backups, $addLine): ?string {
                    Installer::keep('wp-config.php.bak-wgl-' . date('Ymd-His'), (string) $current, $backups);

                    return $site->write($wpConfig, $withDefine) ? null : broken($wpConfig, $site) . $addLine;
                },
                'manual' => $withDefine === null ? [$addLine] : [],
            ];
        }
    } elseif (is_file($generated . '/apache-dock-tag.conf')) {
        $steps[] = [
            'title' => 'The Webgentic drawer on your website\'s pages',
            'why' => 'One include in your website\'s own server config adds the script tag; the site\'s code is not changed.',
            'run' => null,
            'manual' => [
                $apache !== null
                    ? 'Add to the website\'s <VirtualHost>: IncludeOptional ' . $generated . '/apache-dock-tag.conf, then reload Apache.'
                    : 'Add to the website\'s server { }: include ' . $generated . '/nginx-dock-tag.conf; then reload nginx.',
                'Then open your site with #webgentic at the end of the address. Visitors never see it.',
            ],
        ];
    }

    // 4. The sudo rule for cache commands after a change is published.
    $sudoers = $generated . '/sudoers-webgentic-local';
    $sudoTarget = '/etc/sudoers.d/' . $names['runtime'];

    if (is_file($sudoers) && (!is_file($sudoTarget) || sha1_file($sudoers) !== sha1_file($sudoTarget))) {
        $steps[] = [
            'title' => 'Install the sudo rule ' . $sudoTarget,
            'why' => 'After a published change, the CMS cache is cleared as the website\'s own user, with exactly the listed commands.',
            'run' => static function () use ($sudoers, $sudoTarget): void {
                run(['visudo', '-cf', $sudoers]);
                run(['install', '-m', '0440', $sudoers, $sudoTarget]);
            },
            'manual' => [],
        ];
    }

    // 5. The browser for screenshots and measurements. Last, and optional: the rest works without it.
    if (!isset($options['no-browser']) && (string) $config->get('site_user', '') !== '' && !(new Browser($config))->state()['ready']) {
        $steps[] = [
            'title' => 'Install the browser that takes screenshots and measures your pages',
            'why' => 'Optional. It downloads ' . Installation::SIZE . '. Leave it out with --no-browser.',
            'run' => static function () use ($configPath, $repoRoot, $instance): ?string {
                try {
                    $done = cmdBrowserInstall($configPath, $repoRoot) === 0;
                } catch (Throwable $e) {
                    // Whatever goes wrong with the browser, the rest of the set-up stands.
                    line($e->getMessage());
                    $done = false;
                }

                return $done ? null : 'Everything else works without it. To try again: sudo php bin/wgl browser:install' . ($instance === '' ? '' : ' --instance ' . $instance);
            },
            'manual' => [],
            'optional' => true,
        ];
    }

    if ($steps === []) {
        line('Nothing to set up: everything this command handles is in place. Run: sudo php bin/wgl doctor' . ($instance === '' ? '' : ' --instance ' . $instance));

        return 0;
    }

    line('Webgentic Local set-up, ' . ($apache !== null ? 'Apache' : ($nginx !== null ? 'nginx' : 'no web server found')) . ' on ' . ($debian ? 'Debian or Ubuntu' : 'AlmaLinux, RHEL or Rocky') . '.');
    line('');

    foreach ($steps as $i => $step) {
        line(($i + 1) . '. ' . $step['title'] . ($step['run'] === null ? '  (you do this)' : ''));
        line('   ' . $step['why']);

        foreach ($step['manual'] as $manual) {
            line('   - ' . $manual);
        }
    }

    line('');

    if ($dry) {
        line('--dry-run: nothing was changed.');

        return 0;
    }

    if (!isset($options['yes']) && strtolower(ask('Make these changes? Type yes', 'no')) !== 'yes') {
        line('Nothing was changed.');

        return 1;
    }

    $left = false;

    foreach ($steps as $i => $step) {
        if ($step['run'] !== null) {
            $byHand = ($step['run'])();
            $optional = isset($step['optional']);
            line(($byHand === null ? 'done ' : ($optional ? 'left out ' : 'NOT DONE ')) . ($i + 1) . '. ' . $step['title']);

            if ($byHand !== null) {
                line('   - ' . $byHand);
                $left = $left || !$optional;
            }
        }
    }

    line('');
    line('Set up. Steps marked "you do this"' . ($left ? ' or NOT DONE' : '') . ' are still yours. Then: sudo php bin/wgl doctor' . ($instance === '' ? '' : ' --instance ' . $instance));

    return $left ? 1 : 0;
}
