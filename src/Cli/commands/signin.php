<?php

/**
 * The connection to Claude from the server: `claude:login` and `claude:status`.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\ServerSignIn;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Support\Config;

/**
 * `wgl claude:login`: the server's own claude program signs in as the agent user, on this terminal.
 * With --console it signs in with an Anthropic Console account, which is billed by API key.
 *
 * @param array<string|int, string|bool> $options
 */
function cmdClaudeLogin(array $options, string $configPath): int
{
    if (array_diff(array_keys($options), ['config', 'instance', 'console']) !== []) {
        fwrite(STDERR, "Usage: wgl claude:login [--console] [--instance <name>]\n");

        return 2;
    }

    $config = signInConfig($configPath);
    $home = $config->requireString('agent.claude_home');
    $root = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && posix_geteuid() === 0;

    // Signing in as somebody else would leave the service signed out, or leave files it cannot read.
    if (!$root && DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && is_dir($home) && fileowner($home) !== posix_geteuid()) {
        fwrite(STDERR, "Run this as root (with sudo) or as the user the service runs as.\n");

        return 1;
    }

    $path = $root ? '/usr/local/bin:/usr/bin:/bin' : (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
    $binary = ClaudeCheck::resolve($config->requireString('agent.claude_binary'), $path);

    if ($binary === null) {
        fwrite(STDERR, ClaudeCheck::MESSAGE_MISSING . "\n");

        return 1;
    }

    $env = ServerSignIn::environment($home, $path);
    $command = [$binary, 'auth', 'login', ...(isset($options['console']) ? ['--console'] : [])];
    $as = [];

    if ($root) {
        $instance = is_string($options['instance'] ?? null) ? $options['instance'] : null;
        $as = ServerSignIn::asUser(ServerSignIn::agentUser(InstallRecord::read(dirname($configPath)), $instance), $env);
    }

    // The terminal's own descriptors: nothing claude prints or is given passes through here.
    $process = proc_open(
        [...$as, ...$command],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes,
        $root ? '/' : (is_dir($home) ? $home : null),
        $root ? null : $env
    );
    $ended = is_resource($process) ? proc_close($process) : 1;
    $tokenFile = signInTokenFile($config);

    line('');
    line(ClaudeCheck::signedIn($home, $tokenFile) ? 'Claude is signed in.' : 'Claude is not signed in.');

    if (is_file($tokenFile)) {
        line('A token from the sign-in in the browser is still here and is used first. To use this one,');
        line('press "Sign out of Claude" in Settings.');
    }

    return $ended === 0 && ClaudeCheck::signedIn($home, $tokenFile) ? 0 : 1;
}

/** `wgl claude:status`: exits 0 when Claude is signed in for the service, 1 when not. */
function cmdClaudeStatus(string $configPath): int
{
    $config = signInConfig($configPath);

    if (ClaudeCheck::signedIn($config->requireString('agent.claude_home'), signInTokenFile($config))) {
        line('Claude is signed in.');

        return 0;
    }

    line('Claude is not signed in. Sign in with: wgl claude:login');

    return 1;
}

/** The configuration, with a plain reason when this user may not read it. */
function signInConfig(string $configPath): Config
{
    if (is_file($configPath) && !is_readable($configPath)) {
        throw new RuntimeException('Run this as root (with sudo) or as the user the service runs as.');
    }

    return Config::fromFile($configPath);
}

/** Where a sign-in from the browser keeps its token. */
function signInTokenFile(Config $config): string
{
    $file = (string) $config->get('agent.token_file', '');

    return $file !== '' ? $file : rtrim($config->requireString('data_dir'), '/\\') . '/claude-token/token.json';
}
