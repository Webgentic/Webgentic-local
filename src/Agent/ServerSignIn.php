<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Cli\Installer;

/**
 * Signing in to Claude on the server, with the server's own unmodified `claude` program.
 *
 * Anthropic's terms keep Claude sign-in and its credentials inside Anthropic's own program, so
 * nothing here reads or keeps what it prints: it is joined to the person's terminal.
 */
final class ServerSignIn
{
    /**
     * The command the owner is shown, or null when this install cannot be named in one.
     *
     * @param array{instance?: string, config?: string, sudo?: bool} $install How a command finds this
     *        install, as Handler::installNamed() gives it.
     * @param string $repoRoot Where this copy of the code is.
     */
    public static function command(array $install, string $repoRoot, bool $windows = DIRECTORY_SEPARATOR === '\\'): ?string
    {
        if ($install === []) {
            return null;
        }

        $word = static function (string $path) use ($windows): string {
            // A backslash is an ordinary letter anywhere but Windows, whose prompt reads no single quotes.
            $path = $windows ? str_replace('\\', '/', $path) : $path;

            if (preg_match('#^[A-Za-z0-9_./:@%+=-]+$#D', $path) === 1) {
                return $path;
            }

            return $windows ? '"' . $path . '"' : "'" . str_replace("'", "'\\''", $path) . "'";
        };

        $config = (string) ($install['config'] ?? '');
        $instance = (string) ($install['instance'] ?? '');
        $which = $config !== '' ? ' --config ' . $word($config) : ($instance === '' ? '' : ' --instance ' . $instance);
        // A demo names its own file and runs as the person: no sudo.
        $sudo = $config === '' || ($install['sudo'] ?? true);
        $command = ($sudo ? 'sudo ' : '') . 'php ' . $word($repoRoot . '/bin/wgl') . ' claude:login' . $which;

        // A line with a hidden character in it is not what the person reads.
        return preg_match('/^[^\p{C}]+$/Du', $command) === 1 ? $command : null;
    }

    /**
     * Which user root runs claude as: from root's own record of the install or the name given on
     * the command line, never from config.php, which the service's user writes.
     *
     * @param array<string, mixed>|null $record What InstallRecord::read() returned.
     */
    public static function agentUser(?array $record, ?string $instance): string
    {
        return Installer::names($instance ?? (string) ($record['instance'] ?? ''))['agent'];
    }

    /**
     * The start of the command when root runs it. --pty gives the program a terminal of its own:
     * on root's terminal, a program running as another user could type commands into it.
     *
     * @param array<string, string> $env The whole environment of the program.
     * @param ?\Closure(string): (array{uid: int}|false) $account For tests.
     * @return list<string>
     * @throws \RuntimeException when there is no such user, or it is root under any name.
     */
    public static function asUser(string $user, array $env, ?\Closure $account = null): array
    {
        // Called for its refusals: a missing user, and root under any name.
        ClaudeCheck::asAgent($user, '', $account);
        $argv = ['runuser', '--pty', '-u', $user, '--', 'env', '-i'];

        foreach ($env as $name => $value) {
            $argv[] = $name . '=' . $value;
        }

        return $argv;
    }

    /**
     * A closed list, with HOME as a turn has it (ClaudeInvocation), so that a key or token in the
     * caller's shell cannot decide which account is signed in.
     *
     * @return array<string, string>
     */
    public static function environment(string $claudeHome, string $path): array
    {
        $env = [
            'HOME' => $claudeHome,
            'USERPROFILE' => $claudeHome,
            'PATH' => $path,
            'TERM' => getenv('TERM') ?: 'xterm',
            'LANG' => getenv('LANG') ?: 'C.UTF-8',
            'DISABLE_AUTOUPDATER' => '1',
        ];

        foreach (ClaudeInvocation::PLATFORM_ENV as $name) {
            $value = getenv($name);

            if (is_string($value) && $value !== '') {
                $env[$name] = $value;
            }
        }

        return $env;
    }
}
