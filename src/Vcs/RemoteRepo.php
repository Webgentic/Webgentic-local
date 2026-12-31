<?php

declare(strict_types=1);

namespace Webgentic\Local\Vcs;

use RuntimeException;

/**
 * The project's own repository on its host, for "Open a pull request".
 *
 * All of it happens in an empty repository of its own, in a private temporary directory that is
 * deleted afterwards. The website's folder and its repository are never a git working directory
 * here, so TreeGuard's rule (nothing git does can overwrite the live site) still holds: this
 * class has no working tree at all. It fetches one commit, reads files from it, adds one commit
 * with fast-import, and pushes one branch whose name starts with webgentic/. It never pushes
 * anything else and never forces a push.
 *
 * The access token goes to git in its environment, never on the command line, where any account
 * on the server could read it. Redirects are not followed, so it reaches the one host only.
 */
final class RemoteRepo
{
    public const BRANCHES = 'webgentic/';

    private const ALLOWED = ['init', 'fetch', 'rev-parse', 'ls-tree', 'cat-file', 'merge-file', 'fast-import', 'push'];

    private string $dir;

    public function __construct(private readonly string $url, private readonly string $token = '', private readonly int $timeout = 120)
    {
        $this->dir = rtrim(sys_get_temp_dir(), '/\\') . '/wgl-pull-' . bin2hex(random_bytes(8));

        // The name is random and mkdir fails if it exists, so nobody can have prepared it.
        if (!@mkdir($this->dir, 0700)) {
            throw new RuntimeException('Cannot create a private directory for git.');
        }

        $this->git(['init', '--quiet', '--bare', '.']);
    }

    public function __destruct()
    {
        self::remove($this->dir);
    }

    /** Fetch one branch, without its history. The commit it is at, or null when there is no such branch. */
    public function fetch(string $branch): ?string
    {
        $run = $this->run(['fetch', '--quiet', '--no-tags', '--depth=1', '--', $this->url, 'refs/heads/' . self::branchName($branch)]);

        if ($run['code'] !== 0) {
            if (preg_match("/couldn't find remote ref/i", $run['stderr']) === 1) {
                return null;
            }

            throw new RuntimeException(self::explain($run['stderr']));
        }

        return trim($this->git(['rev-parse', '--verify', 'FETCH_HEAD']));
    }

    /** @return list<string> Every file of a commit. */
    public function files(string $commit): array
    {
        return array_values(array_filter(explode("\0", $this->git(['ls-tree', '-r', '-z', '--name-only', self::commit($commit)])), 'strlen'));
    }

    /** @return array{mode: string, bytes: string}|null One file of a commit; null when it is not there or is not a file. */
    public function file(string $commit, string $path): ?array
    {
        $line = $this->git(['ls-tree', '-z', self::commit($commit), '--', $path]);

        if (preg_match('/^(100644|100755) blob ([0-9a-f]{40,64})\t/', $line, $m) !== 1) {
            return null;
        }

        return ['mode' => $m[1], 'bytes' => $this->git(['cat-file', 'blob', $m[2]])];
    }

    /**
     * Put a change made from $before into $theirs, which has moved on. Null when both changed
     * the same lines: a person has to decide that.
     */
    public function combine(string $theirs, string $before, string $after): ?string
    {
        if (str_contains($theirs . $before . $after, "\0")) {
            return null;
        }

        foreach (['theirs' => $theirs, 'before' => $before, 'after' => $after] as $name => $bytes) {
            file_put_contents($this->dir . '/' . $name, $bytes);
        }

        $run = $this->run(['merge-file', '-p', '-q', 'theirs', 'before', 'after']);

        return $run['code'] === 0 ? $run['stdout'] : null;
    }

    /**
     * One commit on top of $parent, as a branch. Null bytes take a file out.
     *
     * @param array<string, array{mode: string, bytes: string}|null> $files path => what it becomes
     * @return string the commit
     */
    public function commitOn(string $parent, string $branch, array $files, string $message, string $name, string $email): string
    {
        $who = str_replace(['<', '>', "\n", "\0"], '', $name) . ' <' . str_replace(['<', '>', "\n", "\0", ' '], '', $email) . '> ' . time() . ' +0000';
        $in = 'commit refs/heads/' . self::branchName($branch) . "\n"
            . 'author ' . $who . "\ncommitter " . $who . "\n"
            . 'data ' . strlen($message) . "\n" . $message . "\n"
            . 'from ' . self::commit($parent) . "\n";

        foreach ($files as $path => $file) {
            $quoted = '"' . addcslashes((string) $path, "\"\\\n") . '"';
            $in .= $file === null
                ? 'D ' . $quoted . "\n"
                : 'M ' . $file['mode'] . ' inline ' . $quoted . "\ndata " . strlen($file['bytes']) . "\n" . $file['bytes'] . "\n";
        }

        $this->git(['fast-import', '--quiet', '--force', '--done'], $in . "\ndone\n");

        return trim($this->git(['rev-parse', '--verify', 'refs/heads/' . self::branchName($branch)]));
    }

    /** Send one webgentic/ branch. The host refuses it when somebody else added to that branch. */
    public function push(string $branch): void
    {
        if (!str_starts_with($branch, self::BRANCHES)) {
            throw new RuntimeException('Only a ' . self::BRANCHES . ' branch is ever pushed.');
        }

        $ref = 'refs/heads/' . self::branchName($branch);
        $run = $this->run(['push', '--quiet', '--', $this->url, $ref . ':' . $ref]);

        if ($run['code'] !== 0) {
            throw new RuntimeException(self::explain($run['stderr']));
        }
    }

    private static function branchName(string $branch): string
    {
        if (preg_match('#^[A-Za-z0-9](?:[A-Za-z0-9._/-]{0,198}[A-Za-z0-9])?$#D', $branch) !== 1 || str_contains($branch, '..') || str_contains($branch, '//')) {
            throw new RuntimeException('That is not a branch name this can use.');
        }

        return $branch;
    }

    private static function commit(string $sha): string
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $sha) !== 1) {
            throw new RuntimeException('That is not a commit.');
        }

        return $sha;
    }

    /** Git's own words, short and without an address in them. */
    private static function explain(string $stderr): string
    {
        $said = trim((string) preg_replace('#https?://\S+#', 'the repository', $stderr));

        return match (true) {
            preg_match('/authentication failed|could not read username|invalid credentials|HTTP 401|HTTP 403|error: 40[13]|permission.*denied|not allowed to push/i', $stderr) === 1
                => 'The repository did not accept the access token. It needs the right to read and write code and pull requests.',
            preg_match('/not found|does not exist|error: 404/i', $stderr) === 1
                => 'The repository was not found with this access token.',
            preg_match('/rejected|fetch first|non-fast-forward/i', $stderr) === 1
                => 'Somebody else added to this change\'s branch, so it was left as it is.',
            preg_match('/could not resolve host|failed to connect|timed out|connection refused/i', $stderr) === 1
                => 'The repository could not be reached from this server.',
            default => 'Git could not do it: ' . mb_substr($said, 0, 300),
        };
    }

    /** @param list<string> $argv */
    private function git(array $argv, string $input = ''): string
    {
        $run = $this->run($argv, $input);

        if ($run['code'] !== 0) {
            throw new RuntimeException(self::explain($run['stderr']));
        }

        return $run['stdout'];
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function run(array $argv, string $input = ''): array
    {
        if (!in_array($argv[0] ?? '', self::ALLOWED, true)) {
            throw new RuntimeException('That git command is not one this uses.');
        }

        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $scheme = preg_match('#^(https?)://#', $this->url, $m) === 1 ? $m[1] : 'file';
        $settings = [
            'core.hooksPath' => $this->dir . '/no-hooks',
            'gc.auto' => '0',
            'http.followRedirects' => 'false',
            'http.lowSpeedLimit' => '1000',
            'http.lowSpeedTime' => '30',
            'protocol.allow' => 'never',
            'protocol.' . $scheme . '.allow' => 'always',
        ];

        $token = $this->token;
        $basic = base64_encode('x-access-token:' . $token);

        if ($token !== '') {
            $settings['http.extraHeader'] = 'Authorization: Basic ' . $basic;
        }

        $env = [
            'GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'true', 'GIT_CONFIG_GLOBAL' => $null, 'GIT_CONFIG_SYSTEM' => $null,
            'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_LITERAL_PATHSPECS' => '1', 'GIT_CONFIG_COUNT' => (string) count($settings),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $this->dir, 'XDG_CONFIG_HOME' => $this->dir, 'LC_ALL' => 'C',
        ];

        foreach (array_keys($settings) as $i => $key) {
            $env['GIT_CONFIG_KEY_' . $i] = $key;
            $env['GIT_CONFIG_VALUE_' . $i] = $settings[$key];
        }

        // Windows programs do not start without these; a proxy is the server's own setting.
        foreach (['SYSTEMROOT', 'SystemRoot', 'COMSPEC', 'TEMP', 'TMP', 'https_proxy', 'HTTPS_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $value = getenv($name);

            if (is_string($value) && $value !== '') {
                $env[$name] = $value;
            }
        }

        // Files, not pipes: a large answer on two pipes at once can block both sides.
        $in = $this->dir . '/in';
        $out = $this->dir . '/out';
        $err = $this->dir . '/err';
        file_put_contents($in, $input);
        $process = @proc_open(array_merge(['git'], $argv), [['file', $in, 'rb'], ['file', $out, 'wb'], ['file', $err, 'wb']], $pipes, $this->dir, $env);

        if (!is_resource($process)) {
            throw new RuntimeException('Git could not be started.');
        }

        $until = microtime(true) + $this->timeout;
        $code = null;

        while ($code === null) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                $code = $status['exitcode'];
            } elseif (microtime(true) > $until) {
                proc_terminate($process, 9);
                proc_close($process);

                throw new RuntimeException('The repository took too long to answer.');
            } else {
                usleep(20000);
            }
        }

        proc_close($process);

        // A host that repeats what it was sent does not get the token into a message or a log.
        return ['code' => $code, 'stdout' => (string) file_get_contents($out), 'stderr' => str_replace($token === '' ? [] : [$token, $basic], '***', (string) file_get_contents($err))];
    }

    private static function remove(string $dir): void
    {
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $dir . '/' . $name;

            if (is_dir($path) && !is_link($path)) {
                self::remove($path);
            } else {
                // Git marks its objects read only, which stops Windows from deleting them.
                @chmod($path, 0600);
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
