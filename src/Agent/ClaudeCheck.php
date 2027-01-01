<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Cli\RootFacts;
use RuntimeException;
use Webgentic\Local\Browser\Installation;

/**
 * Is the Claude CLI installed for the agent user, and is it signed in?
 *
 * One answer shared by the installer, `bin/wgl doctor` and the daemon, so the three cannot
 * disagree. Nothing here talks to the network: "signed in" means a credential is present,
 * either the CLI's own login file or a token from a browser sign-in.
 */
final class ClaudeCheck
{
    public const MESSAGE_MISSING = 'The claude command was not found for the agent user. '
        . 'Install Claude Code for that user, then run php bin/wgl doctor.';

    public const MESSAGE_SIGNED_OUT = 'Claude Code is installed but not signed in. On the server, run '
        . 'php bin/wgl claude:login (with sudo, and --instance for a named install). Settings shows the command.';

    /**
     * Find the binary. An absolute path is used as it is; a bare name is looked up on PATH.
     *
     * @param string $binary The configured value, absolute or a bare command name.
     * @param string $path   The PATH to search, separated by the platform's separator.
     * @return string|null The absolute path, or null when nothing executable was found.
     */
    public static function resolve(string $binary, string $path): ?string
    {
        if ($binary === '') {
            return null;
        }

        $isAbsolute = str_starts_with($binary, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $binary) === 1;

        if ($isAbsolute || str_contains($binary, '/') || str_contains($binary, '\\')) {
            return self::executable($binary) ? $binary : null;
        }

        $extensions = DIRECTORY_SEPARATOR === '\\' ? ['', '.exe', '.cmd', '.bat'] : [''];

        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            if ($dir === '') {
                continue;
            }

            foreach ($extensions as $extension) {
                $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $binary . $extension;

                if (self::executable($candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Why root must not start this program, or null when it may: nobody but root can change the
     * file or a folder on the way to it. Whoever could change it would choose what root runs.
     *
     * @param ?\Closure(string): bool $trusted For tests.
     */
    public static function notForRoot(string $binary, ?\Closure $trusted = null): ?string
    {
        $trusted ??= Installation::rootOnly(...);

        return $trusted($binary) ? null : $binary . ' can be changed by someone other than root, so root does not run it.';
    }

    /**
     * The start of a command root runs as the agent user: in a session of its own, with a time
     * limit, and with nothing of root's environment.
     *
     * @param string $user The agent user.
     * @param string $home The agent's HOME for the CLI.
     * @param ?\Closure(string): (array{uid: int}|false) $account For tests.
     * @return list<string>
     * @throws RuntimeException when there is no such user, or it is root under any name.
     */
    public static function asAgent(string $user, string $home, ?\Closure $account = null): array
    {
        $account ??= static fn (string $name): array|false => function_exists('posix_getpwnam') ? posix_getpwnam($name) : false;
        $found = $account($user);

        if (!is_array($found) || (int) $found['uid'] === 0) {
            throw new RuntimeException('The user ' . $user . (is_array($found) ? ' is root' : ' was not found') . ', so claude is not run as it.');
        }

        return ['setsid', '-w', 'timeout', '-k', '5', '30', 'runuser', '-u', $user, '--', 'env', '-i', 'HOME=' . $home, 'PATH=/usr/local/bin:/usr/bin:/bin'];
    }

    /**
     * How a command of root's starts the program: never as root itself. With no user named it is
     * run as nobody, and only when nobody but root can change it.
     *
     * @param list<string> $as The start of the command for the user it should run as, if there is one.
     * @param ?\Closure(string): bool $trusted For tests.
     * @param ?\Closure(string): (array{uid: int}|false) $account For tests.
     * @return list<string>|string The start of the command, or why it must not be started.
     */
    public static function startAs(string $binary, array $as = [], ?bool $root = null, ?\Closure $trusted = null, ?\Closure $account = null): array|string
    {
        // Where Unix will not say who we are, we are taken to be root.
        if (!($root ?? (DIRECTORY_SEPARATOR === '/' && (!function_exists('posix_geteuid') || posix_geteuid() === 0)))) {
            return $as;
        }

        $why = self::notForRoot($binary, $trusted);

        if ($why !== null) {
            return $why;
        }

        try {
            return $as !== [] ? $as : self::asAgent('nobody', '/nonexistent', $account);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Run `<binary> --version` with a short timeout.
     *
     * @param list<string> $as The start of the command, to run it as another user.
     * @return array{ok: bool, version: string, detail: string}
     */
    public static function version(string $binary, int $timeoutSeconds = 20, array $as = [], ?bool $root = null): array
    {
        if ($as === [] && ($root ?? RootFacts::isRoot())) {
            return ['ok' => false, 'version' => '', 'detail' => 'was not started: root does not run it'];
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // Another user may not be able to stand where root stands.
        $process = @proc_open(array_merge($as, [$binary, '--version']), $descriptors, $pipes, $as === [] ? null : '/');

        if (!is_resource($process)) {
            return ['ok' => false, 'version' => '', 'detail' => 'could not be started'];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = time() + $timeoutSeconds;
        $ended = null;

        while (time() <= $deadline) {
            $out .= (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($process);

            if (!is_array($status) || !$status['running']) {
                // Before PHP 8.3, Linux gives the exit code once only, to whoever asks first: keep it now.
                $ended = is_array($status) ? (int) $status['exitcode'] : null;

                break;
            }

            usleep(100000);
        }

        $out .= (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_get_status($process);

        if (is_array($status) && $status['running']) {
            proc_terminate($process, 9);
            proc_close($process);

            return ['ok' => false, 'version' => '', 'detail' => 'did not answer within ' . $timeoutSeconds . ' seconds'];
        }

        $code = proc_close($process);

        if ($ended !== null && $ended >= 0) {
            $code = $ended;
        } elseif (is_array($status) && $status['exitcode'] >= 0) {
            $code = $status['exitcode'];
        }

        $version = preg_match('/(\d+\.\d+\.\d+)/', $out, $m) === 1 ? $m[1] : '';

        if ($code !== 0 || $version === '') {
            return ['ok' => false, 'version' => '', 'detail' => 'exited with code ' . $code . ' ' . trim(substr($err, 0, 200))];
        }

        return ['ok' => true, 'version' => $version, 'detail' => trim($out)];
    }

    /**
     * Whether a credential is present for the agent: the CLI's own sign-in in its home, or a
     * token saved by a browser sign-in.
     *
     * @param string $claudeHome The agent's HOME for the CLI.
     * @param string $tokenFile  Where a browser sign-in keeps its token.
     */
    public static function signedIn(string $claudeHome, string $tokenFile): bool
    {
        if (is_file($tokenFile) && filesize($tokenFile) > 0) {
            return true;
        }

        return self::signedInOnServer($claudeHome);
    }

    /**
     * Whether the CLI itself holds a sign-in: a subscription's file, or the key that a sign-in
     * with an Anthropic Console account leaves in the CLI's settings.
     */
    public static function signedInOnServer(string $claudeHome): bool
    {
        $home = rtrim($claudeHome, '/\\');

        if (is_file($home . '/.claude/.credentials.json')) {
            return true;
        }

        $settings = $home . '/.claude.json';

        return is_file($settings)
            && preg_match('/"primaryApiKey"\s*:\s*"[^"]/', (string) @file_get_contents($settings, false, null, 0, 8388608)) === 1;
    }

    /**
     * All the checks in order: binary found, answers --version, has --restricted, has a
     * credential. Used by the installer, `bin/wgl doctor`, the daemon at start and each turn.
     *
     * @return array{ok: bool, binary: ?string, version: string, signed_in: bool, message: string}
     */
    public static function run(string $binary, string $path, string $claudeHome, string $tokenFile): array
    {
        $resolved = self::resolve($binary, $path);

        if ($resolved === null) {
            return ['ok' => false, 'binary' => null, 'version' => '', 'signed_in' => false, 'message' => self::MESSAGE_MISSING];
        }

        $version = self::version($resolved);

        if (!$version['ok']) {
            return [
                'ok' => false,
                'binary' => $resolved,
                'version' => '',
                'signed_in' => false,
                'message' => 'The claude command at ' . $resolved . ' ' . $version['detail'] . '. Run php bin/wgl doctor.',
            ];
        }

        if (!self::supportsRestricted($resolved)) {
            return [
                'ok' => false,
                'binary' => $resolved,
                'version' => $version['version'],
                'signed_in' => false,
                'message' => 'Claude Code ' . $version['version'] . ' is too old: it has no --restricted mode, which every turn needs. Update Claude Code for the agent user.',
            ];
        }

        $signedIn = self::signedIn($claudeHome, $tokenFile);

        return [
            'ok' => $signedIn,
            'binary' => $resolved,
            'version' => $version['version'],
            'signed_in' => $signedIn,
            'message' => $signedIn ? '' : self::MESSAGE_SIGNED_OUT,
        ];
    }

    /**
     * Whether this CLI has --restricted, which every turn depends on.
     *
     * @param list<string> $as The start of the command, to run it as another user.
     */
    public static function supportsRestricted(string $binary, array $as = [], ?bool $root = null): bool
    {
        if ($as === [] && ($root ?? RootFacts::isRoot())) {
            return false;
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open(array_merge($as, [$binary, '--help']), $descriptors, $pipes, $as === [] ? null : '/');

        if (!is_resource($process)) {
            return false;
        }

        fclose($pipes[0]);
        $help = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return str_contains($help, '--restricted');
    }

    private static function executable(string $path): bool
    {
        return is_file($path) && (DIRECTORY_SEPARATOR === '\\' || is_executable($path));
    }
}
