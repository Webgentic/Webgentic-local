<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use RuntimeException;

/**
 * What an install made, so `wgl uninstall` can take exactly that away again.
 *
 * Kept in a file of its own that only root can write. config.php belongs to the agent user, and
 * a command that deletes folders as root must not be told which ones by anybody else.
 */
final class InstallRecord
{
    public const FILE = 'install.json';

    /**
     * @param array<string, mixed> $config The values of config.php.
     * @return array<string, mixed>
     */
    public static function facts(array $config, string $repoRoot, string $version): array
    {
        return [
            'version' => $version,
            'instance' => (string) ($config['instance'] ?? ''),
            'repo_root' => $repoRoot,
            'site_url' => (string) ($config['site_url'] ?? ''),
            'base_url' => (string) ($config['base_url'] ?? ''),
            'app_root' => rtrim((string) ($config['site_app_root'] ?? ''), '/'),
            'cms' => (string) ($config['cms'] ?? ''),
            'doc_root' => rtrim((string) ($config['site_doc_root'] ?? ''), '/'),
            'site_user' => (string) ($config['site_user'] ?? ''),
            'data' => (string) ($config['data_dir'] ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>|null Null when there is none, or when somebody but root could have written it.
     * @phpstan-impure the file may be written between two reads
     */
    public static function read(string $configDir): ?array
    {
        $path = $configDir . '/' . self::FILE;

        if (!is_file($path) || is_link($path)) {
            return null;
        }

        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            if (!SiteFiles::rootOnly($configDir) || fileowner($path) !== 0 || (fileperms($path) & 0022) !== 0) {
                return null;
            }
        }

        $record = json_decode((string) @file_get_contents($path), true);

        return is_array($record) ? $record : null;
    }

    /** @param array<string, mixed> $facts Added to what is there; a name used before is replaced. */
    public static function add(string $configDir, array $facts): void
    {
        if (!is_dir($configDir) && !@mkdir($configDir, 0755, true) && !is_dir($configDir)) {
            throw new RuntimeException('Cannot create ' . $configDir);
        }

        $record = array_merge(self::read($configDir) ?? [], $facts);
        $path = $configDir . '/' . self::FILE;
        $temp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $old = umask(0077);
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        try {
            if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot write ' . $path);
            }
        } finally {
            umask($old);
            @unlink($temp);
        }
    }

    /**
     * The permissions a shared folder had, from the list made before it was shared; [] when there
     * never was a list. A name the list does not have is taken for a newer file, so one that lost
     * entries would give files the wrong permissions: it is used only as it was written.
     *
     * @param array<string, mixed> $shared One entry of 'shared' in the record.
     * @return array<string, array{0: int, 1: int}>
     */
    public static function permissions(string $configDir, array $shared): array
    {
        if (!isset($shared['was'])) {
            return [];
        }

        $path = $configDir . '/' . basename((string) $shared['was']);
        $list = (string) @file_get_contents($path);
        $was = json_decode($list, true);

        if (!isset($was['']) || hash('sha256', $list) !== ($shared['was_sha256'] ?? '')) {
            throw new RuntimeException('the list of the permissions it had, ' . $path . ', is missing or damaged. Put it back from a backup of this server');
        }

        return $was;
    }

    /** Whether a second install by this name would share a folder with the first one. */
    public static function clashes(string $instance): bool
    {
        return $instance !== '' && in_array('-' . $instance, self::folders(''), true);
    }

    /**
     * The folders one install keeps its data in, from the data folder's own name. Nothing else is
     * ever deleted or moved, whatever a file says.
     *
     * @return list<string>
     */
    public static function folders(string $data): array
    {
        return [$data, $data . '-files', $data . '-stage', $data . '-preview'];
    }

    /**
     * May root move or delete this folder? Only when it is one of folders($data) written plainly,
     * and neither the website nor anything the website is in.
     */
    public static function mayDelete(string $folder, string $data, string $appRoot): bool
    {
        $plain = static fn (string $path): bool => preg_match('#^(/[^/]+){2,}$#D', $path) === 1
            && array_intersect(['.', '..'], explode('/', $path)) === [];
        $app = '/' . trim((string) preg_replace('#/+#', '/', $appRoot), '/') . '/';

        return $plain($folder) && $plain($data) && in_array($folder, self::folders($data), true)
            && !str_starts_with($app, $folder . '/') && !str_starts_with($folder . '/', $app);
    }
}
