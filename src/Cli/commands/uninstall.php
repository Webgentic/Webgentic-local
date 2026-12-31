<?php

/**
 * `wgl uninstall`: take out what install and start put on the server, and say what is left.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Cli\ApacheSite;
use Webgentic\Local\Cli\NginxSite;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cli\WebFolder;

/**
 * Take Webgentic off the server and leave the website as it was, published changes included.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdUninstall(array $options, string $configPath, string $repoRoot): int
{
    if (DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        line('Run this as root on the website\'s server: sudo php bin/wgl uninstall');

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
    $record = InstallRecord::read($configDir);

    if ($record === null) {
        line(is_dir($configDir)
            ? 'This install was made before Webgentic kept a list of what it adds. Run this once, then try again: sudo php ' . $repoRoot . '/bin/wgl upgrade' . $which
            : 'Webgentic Local is not on this server' . ($which === '' ? '' : ' under that name') . '. Nothing was changed.');

        return 1;
    }

    $deleteData = isset($options['delete-data']);
    $archive = $deleteData ? null : '/var/backups/' . $names['runtime'] . '-' . date('Ymd-His');

    line('');
    line('Take Webgentic Local off ' . ($record['site_url'] ?? 'this website'));
    line('');
    line('This will');
    line('  - take its lines out of the web server\'s files, and stop its service');

    if (is_array($record['folder'] ?? null)) {
        line('  - take its folder ' . $record['folder']['path'] . ' out of the website');
    }

    if (($record['cms'] ?? '') === 'wordpress') {
        line('  - take its plugin and its one line in wp-config.php out of WordPress');
    }

    line('  - give the shared folders back to ' . ($record['site_user'] ?? 'the website\'s user') . ', and remove its users and groups');
    line($archive === null
        ? '  - DELETE its history, conversations and settings for good'
        : '  - keep its history, conversations and settings in ' . $archive . ', which only root can read');
    line('  - forget the Claude sign-in on this server');
    line('');
    line('Changes you published stay on the website. Drafts waiting for you are not published.');
    line('');

    if (isset($options['dry-run'])) {
        line('--dry-run: nothing was changed.');

        return 0;
    }

    if (!isset($options['yes']) && !in_array(strtolower(ask('Take it out? Type yes', 'no')), ['yes', 'y'], true)) {
        line('Nothing was changed.');

        return 1;
    }

    $byHand = linesByHand($record, $names, $configDir);

    if ($byHand !== []) {
        line('Nothing was changed yet, because the web server still needs files this would remove. First:');

        foreach ($byHand as $what) {
            line('  - ' . $what);
        }

        line('Then reload the web server, and run this again.');

        return 1;
    }

    $host = (string) parse_url((string) ($record['site_url'] ?? ''), PHP_URL_HOST);
    $address = is_string($record['address'] ?? null) ? $record['address'] : '*';
    $before = $host === '' ? 0 : ApacheSite::status($host, '/', 443, $address);
    $left = takeOut($record, $names, $configDir, $archive);
    $after = $host === '' ? 0 : settledStatus($host, '/', $address, $before);

    line('');

    $worse = $after !== $before && ($after === 0 || $after >= 400);

    if ($left !== []) {
        line('It stopped there. Put this right, then run it again; it carries on where it stopped:');

        foreach ($left as $item) {
            line('  - ' . $item);
        }

        return 1;
    }

    line('Webgentic Local is off this server' . ($after === 0 || $after !== $before ? '.' : ', and the website answers ' . $after . ' as before.'));

    if ($before === 0) {
        line('The website could not be reached from this server, before or after, so open it yourself to see that it is well.');
    }

    if ($worse) {
        line('But the website answered ' . $before . ' before and ' . ($after === 0 ? 'does not answer' : 'answers ' . $after) . ' now. Look in the web server\'s error log for the reason.');
    }

    line('The program itself is still in ' . $repoRoot . '. Delete that folder when you no longer want it.');

    return $worse ? 1 : 0;
}

/** @param array<string, mixed> $record @return class-string<ApacheSite>|class-string<NginxSite> the web server an install's lines are in */
function webServerOf(array $record): string
{
    return ($record['server'] ?? '') === 'nginx' ? NginxSite::class : ApacheSite::class;
}

/**
 * Lines in the web server's files that name this install and that no program should take out:
 * added by hand, as the longer way in INSTALL.md asks, or changed between the markers since.
 *
 * @param array<string, mixed> $record
 * @param array<string, string> $names
 * @return list<string>
 */
function linesByHand(array $record, array $names, string $configDir): array
{
    $found = [];
    $vhost = (string) ($record['vhost'] ?? '');
    // The files takeOut() deletes itself.
    $own = uiSiteFiles($names);

    foreach (['/etc/apache2', '/etc/httpd', '/etc/nginx'] as $folder) {
        if (!is_dir($folder)) {
            continue;
        }

        [, $said] = capture(['grep', '-RlsI', '--', $configDir . '/', $folder]);

        foreach (array_filter(explode("\n", $said)) as $file) {
            $conf = (string) @file_get_contents($file);

            if ($vhost !== '' && realpath($file) === realpath($vhost)) {
                $conf = webServerOf($record)::without($conf, is_array($record['includes'] ?? null) ? $record['includes'] : [], $names['instance']) ?? $conf;
            }

            if (!in_array($file, $own, true) && str_contains($conf, $configDir . '/')) {
                $found[(string) realpath($file)] = 'Take the lines that name ' . $configDir . ' out of ' . realpath($file) . '.';
            }
        }
    }

    return array_values($found);
}

/**
 * Take out everything an install made. The web server comes first, so the website is itself again
 * as soon as possible. A step that fails stops the ones after it, which would take away what it
 * still needs; what is done already is skipped when it runs again.
 *
 * @param array<string, mixed> $record
 * @param array<string, string> $names
 * @param ?string $archive Where history and settings are kept; null deletes them.
 * @return list<string> What a person still has to do.
 */
function takeOut(array $record, array $names, string $configDir, ?string $archive): array
{
    $left = [];
    $instance = $names['instance'];
    $appRoot = (string) realpath((string) ($record['app_root'] ?? ''));
    $siteUser = (string) ($record['site_user'] ?? '');
    $data = (string) ($record['data'] ?? '');
    $debian = isDebianFamily();
    $nginx = webServerOf($record) === NginxSite::class;
    $program = findProgram($nginx ? ['nginx'] : ['apache2ctl', 'apachectl', 'httpd']);
    $web = $nginx ? 'nginx' : ($debian ? 'apache2' : 'httpd');

    $step = static function (string $title, callable $do) use (&$left): void {
        if ($left !== []) {
            return;
        }

        try {
            if ($do() !== false) {
                line('  done  ' . $title);
            }
        } catch (Throwable $e) {
            $left[] = $title . ': ' . $e->getMessage();
            line('  LEFT  ' . $title);
        }
    };
    $must = static function (array $argv): void {
        [$code, $said] = capture($argv);

        if ($code !== 0) {
            throw new RuntimeException(trim($said) === '' ? implode(' ', $argv) . ' failed' : trim((string) preg_replace('/\s+/', ' ', $said)));
        }
    };
    // Take server files away, make the server check itself, and put them back when it refuses.
    $without = static function (array $files, callable $check) use ($archive): bool {
        $was = [];

        try {
            foreach ($files as $path => $new) {
                if (is_link($path)) {
                    $to = readlink($path);

                    if ($to === false) {
                        throw new RuntimeException('could not read the link ' . $path . ', so it was left as it is');
                    }

                    $was[$path] = $to;
                    deleteFile($path);
                } elseif (is_file($path)) {
                    $was[$path] = Installer::serverFile($path);

                    if ($new === null) {
                        if ($archive !== null) {
                            Installer::keep(basename($path), $was[$path]['content'], $archive . '/server');
                        }

                        deleteFile($path);
                    } else {
                        replaceServerFile($path, $new);
                    }
                }
            }

            if ($was !== []) {
                $check();
            }
        } catch (Throwable $e) {
            foreach (array_reverse($was, true) as $path => $old) {
                if (is_string($old)) {
                    is_link($path) || symlink($old, $path);
                } elseif (@file_get_contents($path) !== $old['content']) {
                    writePrivate($path, $old['content'], $old['mode'], $old['uid'], $old['gid']);
                }
            }

            throw $e;
        }

        return $was !== [];
    };

    if ($archive !== null) {
        $old = umask(0077);
        @mkdir($archive, 0700, true);
        umask($old);
    }

    // The interface's folder in the website, only while its two files are the ones written.
    if (is_array($record['folder'] ?? null)) {
        $made = $record['folder'];
        $step('The folder ' . $made['path'], static function () use ($made): bool {
            $dir = (string) $made['path'];

            if (!(new WebFolder(dirname($dir), basename($dir)))->remove((array) $made['files'])) {
                line('  kept  ' . $dir . ' was changed since it was made: look inside and delete it by hand.');

                return false;
            }

            return true;
        });
    }

    // 1. The web server.
    $step('The web server\'s files', static function () use ($record, $names, $instance, $nginx, $program, $web, $must, $without): bool {
        $files = [];
        $vhost = (string) ($record['vhost'] ?? '');

        if ($vhost !== '' && is_file($vhost)) {
            $conf = Installer::serverFile($vhost)['content'];
            $new = webServerOf($record)::without($conf, is_array($record['includes'] ?? null) ? $record['includes'] : [], $instance);

            if ($new === null) {
                throw new RuntimeException('the Webgentic lines in ' . $vhost . ' were changed by hand. Take out the lines from "# BEGIN Webgentic Local" to "# END Webgentic Local", then reload ' . $web);
            }

            if ($new !== $conf) {
                $files[$vhost] = $new;
            }
        }

        foreach (uiSiteFiles($names) as $file) {
            $files[$file] = null;
        }

        return $without($files, static function () use ($nginx, $program, $web, $must): void {
            if ($program !== null) {
                $must([$program, $nginx ? '-t' : 'configtest']);
                $must(['systemctl', 'reload', $web]);
            }
        });
    });

    // 2. The service, and the Claude sign-in, which is never kept.
    $step('The background service and the Claude sign-in', static function () use ($names, $must, $data, $appRoot, $archive): bool {
        $unit = '/etc/systemd/system/' . $names['unit'] . '.service';

        if (is_file($unit)) {
            $must(['systemctl', 'disable', '--now', $names['unit']]);
            deleteFile($unit);
        }

        // Not only when the unit was still there: a run that stopped here is finished by the next.
        foreach (glob($unit . '.d/*.conf') ?: [] as $extra) {
            if ($archive !== null && is_file($extra)) {
                Installer::keep(basename($extra), Installer::serverFile($extra)['content'], $archive . '/server');
            }

            deleteFile($extra);
        }

        @rmdir($unit . '.d');
        $must(['systemctl', 'daemon-reload']);

        foreach ([$data . '/claude-home', $data . '/claude-token', $data . '/image-key'] as $secret) {
            if (InstallRecord::mayDelete($data, $data, $appRoot) && (file_exists($secret) || is_link($secret))) {
                deleteFolder($secret);
            }
        }

        return true;
    });

    // 3. The interface's PHP pool. It must go before its user does, or PHP-FPM would not start again.
    $step('The interface\'s PHP-FPM pool', static function () use ($names, $must, $without): bool {
        $did = false;

        // Where it is, not where a new one would go: PHP may have been upgraded since.
        foreach (poolFiles($names) as $pool) {
            $version = preg_match('#^/etc/php/([0-9.]+)/#', $pool, $m) === 1 ? $m[1] : '';
            $did = $without([$pool => null], static function () use ($must, $version): void {
                $fpm = $version === '' ? findFpmBinary() : '/usr/sbin/php-fpm' . $version;
                $service = $version === '' ? detectFpmService() : 'php' . $version . '-fpm';

                if ($fpm !== null && is_file($fpm)) {
                    $must([$fpm, '-t']);
                }

                // A PHP nobody runs any more has nothing to reload.
                if (capture(['systemctl', 'is-active', '--quiet', $service])[0] === 0) {
                    $must(['systemctl', 'reload', $service]);
                }
            }) || $did;
        }

        return $did;
    });

    $step('The sudo rule', static function () use ($names): bool {
        $rule = '/etc/sudoers.d/' . $names['runtime'];

        if (!is_file($rule)) {
            return false;
        }

        deleteFile($rule);

        return true;
    });

    // 4. WordPress. Its line in wp-config.php goes last: the plugin reads what it points at.
    if (($record['cms'] ?? '') === 'wordpress' && $appRoot !== '') {
        $step('The WordPress plugin and its line in wp-config.php', static function () use ($appRoot, $siteUser, $record): bool {
            $site = new SiteFiles($siteUser);
            $plugin = $appRoot . '/wp-content/mu-plugins/webgentic-local-bridge.php';
            $wpConfig = is_file($appRoot . '/wp-config.php') ? $appRoot . '/wp-config.php' : dirname($appRoot) . '/wp-config.php';
            $did = false;

            if (file_exists($plugin)) {
                if (!$site->remove($plugin)) {
                    throw new RuntimeException('delete ' . $plugin);
                }

                $did = true;

                // Only when this install made the folder, and only while nothing else is in it.
                if (($record['plugin_folder_new'] ?? false) === true) {
                    $site->removeEmptyFolder(dirname($plugin));
                }
            }

            $now = $site->read($wpConfig);
            $new = $now === null ? '' : Installer::wpConfigWithoutDefine($now);

            if ($now === null || str_contains($new, 'WEBGENTIC_LOCAL_SECRET_FILE') || ($new !== $now && !$site->write($wpConfig, $new))) {
                throw new RuntimeException(broken($wpConfig, $site) . 'take the line with WEBGENTIC_LOCAL_SECRET_FILE out of ' . $wpConfig);
            }

            return $did || $new !== $now;
        });
    }

    // 5. The website's folders, back to their owner, with the groups and permissions they had.
    foreach (is_array($record['shared'] ?? null) ? $record['shared'] : [] as $shared) {
        $folder = (string) ($shared['path'] ?? '');
        $content = @posix_getgrnam($names['content']);
        $agent = @posix_getpwnam($names['agent']);
        $owner = @posix_getpwnam($siteUser);

        // Deleted since, or given back by a run that got as far as our own users.
        if ($folder === '' || (!file_exists($folder) && !is_link($folder)) || !is_array($content) || !is_array($agent)) {
            continue;
        }

        $step('The folder ' . $folder, static function () use ($folder, $shared, $configDir, $content, $agent, $owner, $siteUser): bool {
            if (realpath($folder) !== $folder || !is_dir($folder)) {
                throw new RuntimeException('it was moved, and something else is in its place. Give the files that belong to the group ' . $content['name'] . ' back to their own group, then delete ' . $folder . ' or put the folder back');
            }

            if (!is_array($owner)) {
                throw new RuntimeException('its owner, the user ' . $siteUser . ', is no longer on this server');
            }

            $was = InstallRecord::permissions($configDir, $shared);
            $wrong = SiteFiles::giveBack($folder, $was, (int) ($shared['group'] ?? $owner['gid']), $content['gid'], $agent['uid'], $owner['uid']);

            if ($wrong !== []) {
                throw new RuntimeException(count($wrong) . ' could not be given back, the first being ' . preg_replace('/[^\x20-\x7e]/', '?', $wrong[0]));
            }

            return true;
        });
    }

    // 6. The history of published changes, when the install started it.
    if ($appRoot !== '' && is_array(@posix_getpwnam($names['agent'])) && ownGit($appRoot . '/.git', $names['agent'])) {
        $step('The history kept in ' . $appRoot . '/.git', static function () use ($appRoot, $names, $archive, $must): bool {
            // Standing in the website's folder, so a folder swapped for a link meanwhile leads nowhere.
            $must(['sh', '-c', 'cd -P -- "$1" && [ "$(pwd -P)" = "$1" ] && [ ! -L ./.git ] && [ "$(stat -c %U ./.git)" = "$2" ] || exit 1; '
                . 'if [ -n "$3" ]; then mv -T -- ./.git "$3"; else rm -rf --one-file-system -- ./.git; fi', 'sh', $appRoot, $names['agent'], $archive === null ? '' : $archive . '/site-history.git']);

            return true;
        });
    }

    // 7. Data and settings.
    $step('Its data and settings', static function () use ($data, $archive, $must, $appRoot): bool {
        foreach (InstallRecord::folders($data) as $folder) {
            if (!file_exists($folder) && !is_link($folder)) {
                continue;
            }

            if (!InstallRecord::mayDelete($folder, $data, $appRoot) || realpath($folder) !== $folder || !SiteFiles::rootOnly(dirname($folder))) {
                throw new RuntimeException('look inside ' . $folder . ' and delete it by hand');
            }

            if ($archive !== null && in_array($folder, [$data, $data . '-files'], true)) {
                $must(['sh', '-c', 'mv -T -- "$1" "$2"', 'sh', $folder, $archive . '/' . basename($folder)]);
            } else {
                deleteFolder($folder);
            }
        }

        return true;
    });

    // 8. Users and groups, once nothing is theirs any more. The record goes last of all.
    $step('Its users, groups and settings', static function () use ($names, $siteUser, $must, $archive, $configDir): bool {
        if ($siteUser !== '' && is_array($group = @posix_getgrnam($names['content'])) && in_array($siteUser, $group['members'], true)) {
            $must(['gpasswd', '-d', $siteUser, $names['content']]);
        }

        foreach ([$names['agent'], $names['web']] as $user) {
            if (is_array(@posix_getpwnam($user))) {
                capture(['pkill', '-KILL', '-u', $user]);
                $must(['userdel', $user]);
            }
        }

        foreach ([$names['bridge'], $names['content']] as $group) {
            if (is_array(@posix_getgrnam($group))) {
                $must(['groupdel', $group]);
            }
        }

        if ($archive === null) {
            deleteFolder($configDir);
        } else {
            $must(['sh', '-c', 'chown -R -h root:root -- "$3" "$1" && chmod 0700 -- "$3" && mv -T -- "$1" "$2"', 'sh', $configDir, $archive . '/settings', $archive]);
        }

        return true;
    });

    return $left;
}

/**
 * The Apache config file, other than $ignore, that already has ServerName or ServerAlias
 * $host, or null. Reads the usual config folders only.
 */
function apacheFileServing(string $host, string $ignore): ?string
{
    $files = array_merge(
        glob('/etc/httpd/conf.d/*.conf') ?: [],
        glob('/etc/apache2/sites-enabled/*') ?: [],
        glob('/etc/apache2/sites-available/*.conf') ?: []
    );
    $pattern = '/^\s*Server(Name|Alias)\s+(.*\s)?' . preg_quote($host, '/') . '(:\d+)?(\s|$)/mi';

    foreach ($files as $file) {
        if ($file !== $ignore && is_file($file) && preg_match($pattern, (string) @file_get_contents($file)) === 1) {
            return $file;
        }
    }

    return null;
}

/** What to do by hand when a file in the website could not be written. */
function byHand(string $target, string $source): string
{
    return 'Webgentic could not write ' . $target . ' as the website\'s own user. Copy ' . $source . ' there, as that user.';
}
