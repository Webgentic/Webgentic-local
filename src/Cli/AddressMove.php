<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use RuntimeException;
use Webgentic\Local\Support\Config;

/**
 * Moving an install from an address of its own to /webgentic on the website, and back: the
 * settings files only. `bin/wgl address` does the folder, the services and the asking.
 *
 * Every file is copied to <config dir>/before-address/, root's own, before the first is changed,
 * and the way back puts those bytes back with the owner and mode each file had. When the settings
 * were changed since the move, only the address goes back: what was set meanwhile stays.
 */
final class AddressMove
{
    public const KEPT = 'before-address';

    /** What a move changes in config.php. */
    private const ADDRESS = ['base_path', 'base_url', 'old_base_url'];

    private const FILES = ['config.php', 'web.php', 'cms-secret.php', 'generated/apache-dock-tag.conf', 'generated/nginx-dock-tag.conf', 'generated/php-fpm-wgl-web.conf'];

    /**
     * The settings after a move.
     *
     * @param array<string, mixed> $values config.php as it is.
     * @return array<string, mixed>
     */
    public static function moved(array $values, string $path): array
    {
        $path = '/' . trim($path, '/');
        $site = rtrim((string) ($values['site_url'] ?? ''), '/');
        $from = rtrim((string) ($values['base_url'] ?? ''), '/');

        if (preg_match('#^/[A-Za-z0-9_-]{1,40}$#D', $path) !== 1) {
            throw new RuntimeException('The interface path must be one word, for example /webgentic.');
        }

        if ($site === '' || preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#D', $site) !== 1) {
            throw new RuntimeException('This install does not know the website\'s address (site_url in config.php), so it cannot move there.');
        }

        if ($from === '' || strcasecmp((string) parse_url($from, PHP_URL_HOST), (string) parse_url($site, PHP_URL_HOST)) === 0) {
            throw new RuntimeException('The interface is on the website\'s own address already, at ' . $from . '.');
        }

        return array_merge($values, ['base_path' => $path, 'base_url' => $site . $path, 'old_base_url' => $from]);
    }

    /** Is there a move to undo? */
    public static function canGoBack(string $configPath): bool
    {
        return is_file(dirname($configPath) . '/' . self::KEPT . '/files.json');
    }

    /**
     * Write the settings for the new place.
     *
     * @return array<string, mixed> The new values of config.php.
     */
    public static function apply(string $configPath, string $path, string $repoRoot): array
    {
        $was = Config::values($configPath);
        $new = self::moved($was, $path);
        self::keep($configPath);
        // Before the first file is changed: the way back needs it. Values, not the copy of the file:
        // that is PHP the agent's user could write, which root does not run.
        $moved = json_encode(['sha1' => sha1(Installer::render($new)), 'was' => array_intersect_key($was, array_flip(self::ADDRESS))], JSON_THROW_ON_ERROR);

        if (file_put_contents(dirname($configPath) . '/' . self::KEPT . '/moved.json', $moved) !== strlen($moved)) {
            throw new RuntimeException('Cannot keep what the way back needs, so nothing was changed.');
        }

        self::settle($configPath, $new, $repoRoot);

        return $new;
    }

    /**
     * Write config.php and every file that follows from it.
     *
     * @param array<string, mixed> $new
     */
    private static function settle(string $configPath, array $new, string $repoRoot): void
    {
        $dir = dirname($configPath);
        self::write($configPath, Installer::render($new));

        if (is_file($dir . '/web.php')) {
            self::write($dir . '/web.php', Installer::renderWeb($new));
        }

        if (is_file($dir . '/cms-secret.php')) {
            $secret = Config::values($dir . '/cms-secret.php');
            self::write($dir . '/cms-secret.php', Installer::renderCmsSecret(
                (string) ($secret['secret'] ?? ''),
                $new['base_url'] . '/auth/cms/callback',
                (string) ($secret['preview_root'] ?? ''),
                (string) ($secret['own_git'] ?? '')
            ));
        }

        foreach (['apache', 'nginx'] as $server) {
            $tag = $dir . '/generated/' . $server . '-dock-tag.conf';

            if (is_file($tag)) {
                self::write($tag, Installer::dockTag($repoRoot, $server, (string) $new['base_url'], (string) $new['site_url']));
            }
        }
    }

    /** Undo the move. The copies stay until forget(), so this can run again. */
    public static function back(string $configPath, string $repoRoot): void
    {
        if (!self::canGoBack($configPath)) {
            throw new RuntimeException('This install was not moved by "wgl address", so there is nothing to undo.');
        }

        $dir = dirname($configPath);
        $kept = $dir . '/' . self::KEPT;
        $list = json_decode((string) file_get_contents($kept . '/files.json'), true);
        $moved = json_decode((string) @file_get_contents($kept . '/moved.json'), true);
        $now = (string) sha1_file($configPath);

        if (is_array($moved) && $now !== $moved['sha1'] && $now !== sha1_file($kept . '/' . basename($configPath))) {
            $values = Config::values($configPath);

            foreach (self::ADDRESS as $name) {
                if (array_key_exists($name, $moved['was'])) {
                    $values[$name] = $moved['was'][$name];
                } else {
                    unset($values[$name]);
                }
            }

            self::settle($configPath, $values, $repoRoot);

            return;
        }

        foreach (is_array($list) ? $list : [] as $name => $copy) {
            if (!in_array($name, self::FILES, true) && $name !== basename($configPath)) {
                continue;
            }

            $content = file_get_contents($kept . '/' . basename((string) $copy));

            if ($content === false) {
                throw new RuntimeException('The copy of ' . $name . ' in ' . $kept . ' cannot be read, so nothing more was changed.');
            }

            self::write($dir . '/' . $name, $content);
        }
    }

    /** Drop the copies, once everything runs on the files put back. */
    public static function forget(string $configPath): void
    {
        $kept = dirname($configPath) . '/' . self::KEPT;

        foreach (glob($kept . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($kept);
    }

    private static function keep(string $configPath): void
    {
        $dir = dirname($configPath);
        $kept = $dir . '/' . self::KEPT;

        if (!is_dir($kept) && !@mkdir($kept, 0700) && !is_dir($kept)) {
            throw new RuntimeException('Cannot create ' . $kept);
        }

        @chmod($kept, 0700);
        $list = [];

        foreach (array_unique(array_merge([basename($configPath)], self::FILES)) as $name) {
            if (!is_file($dir . '/' . $name)) {
                continue;
            }

            $copy = basename($name);
            $content = Installer::serverFile($dir . '/' . $name)['content'];
            $old = umask(0077);
            $written = file_put_contents($kept . '/' . $copy, $content);
            umask($old);

            if ($written !== strlen($content)) {
                throw new RuntimeException('Cannot keep a copy in ' . $kept . ', so nothing was changed.');
            }

            $list[$name] = $copy;
        }

        file_put_contents($kept . '/files.json', json_encode($list, JSON_THROW_ON_ERROR));
    }

    /** Replace a file's content, keeping its owner, group and mode: config.php is the agent's, mode 0600. */
    private static function write(string $path, string $content): void
    {
        $was = Installer::serverFile($path);
        $temp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $old = umask(0077);

        try {
            $owned = DIRECTORY_SEPARATOR !== '/' || !function_exists('posix_geteuid') || posix_geteuid() !== 0
                || (file_put_contents($temp, '') === 0 && chown($temp, $was['uid']) && chgrp($temp, $was['gid']));

            if (!$owned || file_put_contents($temp, $content) !== strlen($content) || !chmod($temp, $was['mode']) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot write ' . $path);
            }
        } finally {
            umask($old);
            @unlink($temp);
        }
    }
}
