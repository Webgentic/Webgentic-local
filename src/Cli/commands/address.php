<?php

/**
 * `wgl address`: where the interface is served from, and the move to another address.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Cli\AddressMove;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Cli\WebFolder;
use Webgentic\Local\Support\Config;

/** Is the include that puts the interface at a path already in the web server's files? */
function pathConfIncluded(string $generated): bool
{
    $folders = array_values(array_filter(['/etc/apache2', '/etc/httpd', '/etc/nginx'], 'is_dir'));

    return $folders !== [] && trim(capture(array_merge(['grep', '-RlsF', '--', $generated . '/apache-path.conf'], $folders))[1]) !== '';
}

/** Does the interface itself answer at this address? Tried a few times: a reload takes a moment. */
function interfaceAnswers(string $url): bool
{
    $path = (string) parse_url($url, PHP_URL_PATH);

    for ($try = 0; $try < 6; $try++) {
        [$status, $body] = siteFetch()(rtrim($url, '/') . '/');

        if ($status === 200 && str_contains($body, 'data-base="' . rtrim($path, '/') . '"')) {
            return true;
        }

        sleep(1);
    }

    return false;
}

/** Can a visitor read the website's history? It holds the code of the website, and its past. */
function historyOpen(string $siteUrl): bool
{
    [$status, $body] = siteFetch()(rtrim($siteUrl, '/') . '/.git/config');

    return $status === 200 && str_contains($body, '[core]');
}

function historyWords(string $siteUrl, string $repoRoot, string $web): string
{
    return 'a visitor can read the history of your website\'s code at ' . rtrim($siteUrl, '/') . '/.git/. Add to the website\'s <VirtualHost>: IncludeOptional '
        . $repoRoot . '/server/apache.conf, then: apachectl configtest && systemctl reload ' . $web;
}

/**
 * Write the interface's folder, note it for uninstall, and keep it only if the interface answers.
 *
 * @param array<string, string> $files
 * @param array<string, string> $recorded
 * @return ?string Null when done, else what a person has to do instead.
 */
function makeFolder(WebFolder $folder, array $files, array $recorded, string $configDir, string $url): ?string
{
    $written = $folder->write($files, $recorded);
    InstallRecord::add($configDir, ['folder' => ['path' => $folder->dir(), 'files' => $written]]);

    if (interfaceAnswers($url)) {
        return null;
    }

    $folder->remove($written);
    InstallRecord::add($configDir, ['folder' => null]);

    return 'The interface did not answer at ' . $url . '/ through a folder, so the folder was taken out again. The web user may not be able to reach the website\'s folders. '
        . 'Add to the website\'s <VirtualHost> instead: IncludeOptional ' . $configDir . '/generated/apache-path.conf, then reload Apache.';
}

// --------------------------------------------------------------------------- address --

/**
 * `wgl address /webgentic`: move an install that has an address of its own to the website's own
 * address. `wgl address --back` undoes it from the copies the move kept.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdAddress(array $options, string $configPath, string $repoRoot): int
{
    $back = isset($options['back']);
    $path = '/' . trim((string) ($options[0] ?? ''), '/');
    $dry = isset($options['dry-run']);

    if (!$back && $path === '/') {
        line('Say where on the website Webgentic should be: sudo php bin/wgl address /webgentic');
        line('To undo a move:                             sudo php bin/wgl address --back');

        return 1;
    }

    $system = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;

    if (!$system && !$dry) {
        line('Run this as root on the server (sudo php bin/wgl address ...), or add --dry-run to see the plan.');

        return 1;
    }

    $alone = $dry ? true : Installer::oneAtATime();

    if ($alone === null) {
        line('Another install or uninstall of Webgentic Local is running on this server. Nothing was changed. Try again when it has finished.');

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
    $names = Installer::names((string) $config->get('instance', ''));
    $apache = findProgram(['apachectl', 'apache2ctl', 'httpd']);
    $debian = isDebianFamily();
    $web = $apache !== null ? ($debian ? 'apache2' : 'httpd') : 'nginx';
    $self = [PHP_BINARY, $repoRoot . '/bin/wgl'];
    $poolTarget = detectFpmPoolDir() . '/' . $names['fpm_pool'] . '.conf';

    // What other websites on the server would notice, for the plan.
    $reloads = static function () use ($generated, $poolTarget, $web): array {
        $pool = $generated . '/php-fpm-wgl-web.conf';

        return (is_file($pool) && (!is_file($poolTarget) || sha1_file($pool) !== sha1_file($poolTarget)) ? [detectFpmService() => 'the interface\'s own pool is not as it should be'] : [])
            + (is_file($generated . ($web === 'nginx' ? '/nginx-dock-tag.conf' : '/apache-dock-tag.conf')) ? [$web => 'the line that puts the drawer on your pages names the new address'] : []);
    };

    // The service, the pool, the history's ignore list and the web server take the new settings.
    $apply = static function () use ($self, $configPath, $configDir, $generated, $names, $poolTarget, $apache, $web): void {
        $pool = $generated . '/php-fpm-wgl-web.conf';

        if (is_file($pool) && (!is_file($poolTarget) || sha1_file($pool) !== sha1_file($poolTarget))) {
            Installer::backup($poolTarget, $configDir . '/backups');
            Installer::installChecked($pool, $poolTarget, static function (): void {
                if (($fpm = findFpmBinary()) !== null) {
                    run([$fpm, '-t']);
                }
            });
            run(['systemctl', 'reload', detectFpmService()]);
        }

        run(array_merge($self, ['repo:baseline', '--config', $configPath]));
        run(['systemctl', 'restart', $names['unit']]);
        run(array_merge($self, ['user:signout-all', '--sessions-only', '--config', $configPath]));

        // Only for the drawer's script line, on a site with no plugin for it.
        $tag = $generated . ($web === 'nginx' ? '/nginx-dock-tag.conf' : '/apache-dock-tag.conf');

        if (is_file($tag)) {
            run([$apache ?? (string) findProgram(['nginx']), $apache !== null ? 'configtest' : '-t']);
            run(['systemctl', 'reload', $web]);
        }
    };
    $takeFolderOut = static function () use ($configDir): void {
        $made = InstallRecord::read($configDir)['folder'] ?? null;

        if (!is_array($made)) {
            return;
        }

        $dir = (string) $made['path'];

        // It stays written down until it is gone: "wgl uninstall" and a second try have to know of it.
        if (!(new WebFolder(dirname($dir), basename($dir)))->remove((array) $made['files'])) {
            line('Left alone, because it was changed since it was made: ' . $dir . '. Look inside and delete it by hand.');

            return;
        }

        InstallRecord::add($configDir, ['folder' => null]);
    };
    $sure = static function () use ($options, $dry): bool {
        if ($dry) {
            line('');
            line('--dry-run: nothing was changed.');

            return false;
        }

        if (!isset($options['yes']) && strtolower(ask('Make these changes? Type yes', 'no')) !== 'yes') {
            line('Nothing was changed.');

            return false;
        }

        return true;
    };

    if ($back) {
        if (!AddressMove::canGoBack($configPath)) {
            line('This install was not moved by "wgl address", so there is nothing to undo.');

            return 1;
        }

        line('This puts Webgentic back on ' . (string) $config->get('old_base_url', 'its earlier address') . ':');
        line('  - takes the folder for ' . (string) $config->get('base_url', '') . ' out of the website');
        line('  - puts the settings and the sign-in return address back as they were');
        line('  - restarts the service. Everyone signs in again, once.');

        if (!$sure()) {
            return $dry ? 0 : 1;
        }

        $takeFolderOut();
        AddressMove::back($configPath, $repoRoot);
        $apply();
        AddressMove::forget($configPath);
        InstallRecord::add($configDir, ['base_url' => (string) Config::fromFile($configPath)->get('base_url', '')]);
        line('');
        line('Back. Webgentic is at ' . (string) Config::fromFile($configPath)->get('base_url', '') . ' again.');

        return 0;
    }

    $new = AddressMove::moved(Config::values($configPath), $path);
    $docRoot = (string) $config->get('site_doc_root', '');
    $folder = null;
    $files = [];
    $noFolder = '';

    if ($apache !== null) {
        $folder = new WebFolder($docRoot, $path);
        $files = WebFolder::files($repoRoot, $path, Installer::fpmSocket($names['fpm_pool'], $debian), (string) $new['site_url']);

        if ($folder->state($files) === 'other') {
            throw new RuntimeException($folder->taken());
        }

        if (!$dry) {
            $noFolder = (string) WebFolder::probe($docRoot, (string) $new['site_url'], siteFetch(), new SiteFiles((string) $config->get('site_user', '')));

            if ($noFolder !== '') {
                $folder = null;
            }
        }
    } elseif (file_exists($docRoot . $path)) {
        throw new RuntimeException((new WebFolder($docRoot, $path))->taken());
    }

    line('This moves Webgentic from ' . $new['old_base_url'] . ' to ' . $new['base_url'] . ':');
    line($folder !== null
        ? '  - makes the folder ' . $folder->dir() . ' (two files, owned by root). No virtual host is edited.'
        : '  - you add one line to your website\'s web server settings afterwards' . ($noFolder !== '' ? ', because ' . $noFolder : '.')
            . "\n    IMPORTANT: from your yes until that line is in and " . $web . ' is reloaded, nobody can open Webgentic.');
    line('  - changes the settings' . (is_file($configDir . '/cms-secret.php') ? ' and the address WordPress sends a signed-in administrator to' : ''));
    line('  - restarts the service. Everyone signs in again, once.');

    foreach ($reloads() as $service => $why) {
        line('  - reloads ' . $service . ', for every website on this server: ' . $why);
    }

    line('  - ' . $new['old_base_url'] . ' keeps answering: its page sends people on, and an AI app\'s address goes on working.');
    line('To undo it: sudo php bin/wgl address --back');

    if (!$sure()) {
        return $dry ? 0 : 1;
    }

    try {
        AddressMove::apply($configPath, $path, $repoRoot);
        file_put_contents($generated . '/apache-path.conf', Installer::apachePath($repoRoot, $path, Installer::fpmSocket($names['fpm_pool'], $debian)));
        file_put_contents($generated . '/nginx-path.conf', Installer::nginxPath($repoRoot, $path, Installer::fpmSocket($names['fpm_pool'], $debian)));
        $apply();

        if ($folder !== null) {
            $failed = makeFolder($folder, $files, [], $configDir, (string) $new['base_url']);

            if ($failed !== null) {
                throw new RuntimeException($failed);
            }
        }
    } catch (Throwable $e) {
        line('That did not work, so it is being put back. ' . $e->getMessage());
        $takeFolderOut();

        // Nothing was copied, so nothing was changed, when it stopped before its first write.
        if (AddressMove::canGoBack($configPath)) {
            AddressMove::back($configPath, $repoRoot);
            $apply();
            AddressMove::forget($configPath);
        }

        line('Webgentic is at ' . $new['old_base_url'] . ', as before.');

        return 1;
    }

    InstallRecord::add($configDir, ['base_url' => (string) $new['base_url']]);
    line('');

    if ($folder !== null) {
        line('Done. Webgentic is at ' . $new['base_url'] . '. Everyone signs in again, once.');

        if (historyOpen((string) $new['site_url'])) {
            line('One thing is left for you: ' . historyWords((string) $new['site_url'], $repoRoot, $web));
        }
    } else {
        line('The settings are changed. Now add this to your website\'s ' . ($apache !== null ? '<VirtualHost>: IncludeOptional ' . $generated . '/apache-path.conf' : 'server { }: include ' . $generated . '/nginx-path.conf;') . ' and reload ' . $web . '.');
    }

    return 0;
}

// ----------------------------------------------------------------- start and uninstall --

/**
 * Folders that mean a hosting panel writes the web server's files, and would write over ours.
 *
 * @return array<string, string>
 */
function hostingPanels(): array
{
    return [
        '/usr/local/cpanel' => 'cPanel', '/usr/local/psa' => 'Plesk', '/usr/local/directadmin' => 'DirectAdmin',
        '/usr/local/CyberCP' => 'CyberPanel', '/usr/local/hestia' => 'HestiaCP', '/usr/local/vesta' => 'VestaCP',
        '/usr/local/ispconfig' => 'ISPConfig', '/etc/webmin/virtual-server' => 'Virtualmin', '/home/clp' => 'CloudPanel',
    ];
}
