<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use Closure;
use RuntimeException;

/**
 * What a command running as root may act on.
 *
 * config.php belongs to the service's user, so that the service can read it. Whoever got into the
 * service could write any user, group or folder there and wait for the owner to type sudo. Root
 * takes those from install.json, which only root can write, and from the names the install uses.
 */
final class RootFacts
{
    /** Where Unix will not say who we are through PHP, the owner of this process says it. */
    public static function isRoot(): bool
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return false;
        }

        return (function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self')) === 0;
    }

    /**
     * The install's name: from the record, else from the folder root found the settings in.
     *
     * @param array<string, mixed>|null $record
     */
    public static function instance(string $configDir, ?array $record): string
    {
        if (is_string($record['instance'] ?? null)) {
            return $record['instance'];
        }

        return preg_match('#^/etc/webgentic-local-([a-z][a-z0-9]{0,15})$#D', $configDir, $m) === 1 ? $m[1] : '';
    }

    /**
     * The user root becomes before it opens the database or runs anything for the service.
     *
     * @param array<string, mixed>|null $record
     * @param ?Closure(string): (array{uid: int}|false) $account For tests.
     * @throws RuntimeException when there is no such user, or it is root under any name.
     */
    public static function agent(string $configDir, ?array $record, ?Closure $account = null): string
    {
        $account ??= static fn (string $name): array|false => function_exists('posix_getpwnam') ? posix_getpwnam($name) : false;
        $user = Installer::names(self::instance($configDir, $record))['agent'];
        $found = $account($user);

        if (!is_array($found) || (int) $found['uid'] === 0) {
            throw new RuntimeException('The user ' . $user . (is_array($found) ? ' is root' : ' was not found') . ', so nothing was done as root.');
        }

        return $user;
    }

    /**
     * The settings with every user, group and folder replaced by root's own. With no record there
     * is no website: a step that needs one then finds nothing to do.
     *
     * @param array<string, mixed> $values config.php's values.
     * @param array<string, mixed>|null $record
     * @return array<string, mixed>
     */
    public static function apply(array $values, string $configDir, ?array $record): array
    {
        $names = Installer::names(self::instance($configDir, $record));
        $data = (string) ($record['data'] ?? $names['data_dir']);
        $app = (string) ($record['app_root'] ?? '');
        $doc = (string) ($record['doc_root'] ?? '');
        $said = rtrim((string) ($values['site_doc_root'] ?? ''), '/');

        // A record made by an earlier version does not say where the site is served from. The
        // settings are believed only for the usual places next to the folder it does name.
        if ($doc === '' && $app !== '') {
            $near = in_array($said, [$app, $app . '/pub', $app . '/web', $app . '/public'], true) || ($said !== '' && $said === dirname($app));
            $doc = $near ? $said : $app;
        }

        return array_replace_recursive($values, [
            'instance' => $names['instance'],
            'agent_user' => $names['agent'],
            'web_user' => $names['web'],
            'content_group' => $names['content'],
            'data_dir' => $data,
            'stage_root' => $data . '-stage',
            'files_root' => $data . '-files',
            'preview_root' => $data . '-preview',
            'database_path' => '',
            'site_app_root' => $app,
            'site_doc_root' => $doc,
            'site_user' => (string) ($record['site_user'] ?? ''),
            'cms' => (string) ($record['cms'] ?? ''),
            'log' => ['path' => $data . '/logs/webgentic.log'],
            'bridge' => ['socket_group' => $names['bridge']],
        ]);
    }

    /**
     * Why root must not hand this folder to the service, or null when it may. A folder that is
     * already there and is somebody else's was not made for previews.
     *
     * @param ?Closure(string): (array{uid: int}|false) $account For tests.
     * @param ?Closure(string): (int|false) $owner For tests.
     */
    public static function previewRefusal(string $folder, string $agentUser, ?Closure $account = null, ?Closure $owner = null): ?string
    {
        if (!is_dir($folder) && !is_link($folder)) {
            return null;
        }

        $account ??= static fn (string $name): array|false => function_exists('posix_getpwnam') ? posix_getpwnam($name) : false;
        $owner ??= static fn (string $path): int|false => fileowner($path);
        $found = $account($agentUser);

        if (!is_link($folder) && is_array($found) && $owner($folder) === (int) $found['uid']) {
            return null;
        }

        return $folder . ' is there already and does not belong to ' . $agentUser . ', so it was left as it is. Move it away, then run this again.';
    }
}
