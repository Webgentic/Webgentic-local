<?php

/**
 * What install, start and upgrade share: running programs, writing private files, finding
 * what the server has.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

/** What a program prints, or nothing when it cannot be started. @param list<string> $argv */
function outputOf(array $argv): string
{
    // What it complains of is not read, so it must not fill a pipe nobody empties.
    $quiet = DIRECTORY_SEPARATOR === '/';
    $process = @proc_open(
        $quiet ? array_merge(['timeout', '-k', '5', '60'], $argv) : $argv,
        [1 => ['pipe', 'w'], 2 => ['file', $quiet ? '/dev/null' : 'NUL', 'w']],
        $pipes
    );

    if (!is_resource($process)) {
        return '';
    }

    $said = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    return $said;
}

/** @param list<string> $names */
function findProgram(array $names): ?string
{
    foreach ($names as $name) {
        foreach (['/usr/sbin', '/usr/bin', '/sbin', '/bin', '/usr/local/sbin', '/usr/local/bin'] as $dir) {
            if (is_executable($dir . '/' . $name)) {
                return $dir . '/' . $name;
            }
        }
    }

    return null;
}

function findFpmBinary(): ?string
{
    $found = findProgram(['php-fpm']);

    if ($found !== null) {
        return $found;
    }

    $debian = glob('/usr/sbin/php-fpm8.*') ?: [];

    return $debian !== [] ? end($debian) : null;
}

function isDebianFamily(): bool
{
    // Not /etc/apache2: cPanel on AlmaLinux has that folder too.
    return is_file('/etc/debian_version');
}

function detectFpmService(): string
{
    $debian = glob('/etc/php/*/fpm/pool.d') ?: [];

    if ($debian !== [] && !is_dir('/etc/php-fpm.d')) {
        $version = basename(dirname(dirname(end($debian))));

        return 'php' . $version . '-fpm';
    }

    return 'php-fpm';
}

/** Run a command from an argv array, show it, and stop the install if it fails. */
function run(array $argv): void
{
    $process = proc_open($argv, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('This command failed, so the install stopped: ' . implode(' ', $argv));
    }
}

/** Write a file with its mode set before any content lands, then hand it to its owner. */
function writePrivate(string $path, string $content, int $mode, string|int|null $owner, string|int|null $group): void
{
    $old = umask(0077);
    $temp = $path . '.tmp-' . bin2hex(random_bytes(4));

    try {
        // The mode last: a change of owner clears some bits of it.
        if (
            file_put_contents($temp, $content) !== strlen($content)
            || ($owner !== null && !chown($temp, $owner))
            || ($group !== null && !chgrp($temp, $group))
            || !chmod($temp, $mode)
            || !rename($temp, $path)
        ) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    } finally {
        umask($old);
        @unlink($temp);
    }
}

function detectHttpUser(): string
{
    foreach (['apache', 'www-data', 'nginx', 'http'] as $user) {
        if (function_exists('posix_getpwnam') && is_array(@posix_getpwnam($user))) {
            return $user;
        }
    }

    return 'apache';
}

function detectFpmPoolDir(): string
{
    foreach (['/etc/php-fpm.d', '/etc/opt/remi/php84/php-fpm.d'] as $dir) {
        if (is_dir($dir)) {
            return $dir;
        }
    }

    $debian = glob('/etc/php/*/fpm/pool.d') ?: [];

    return $debian !== [] ? end($debian) : '/etc/php-fpm.d';
}
