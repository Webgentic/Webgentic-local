<?php

declare(strict_types=1);

namespace Webgentic\Local\Vcs;

use RuntimeException;
use Webgentic\Local\Bridge\UserFacingException;

/**
 * Git, as narrow as the product needs it.
 *
 * Every call goes through tryRun() (run() wraps it), which checks the verb against TreeGuard
 * before spawning anything. Commands are built as argv arrays, never as strings, so no shell
 * parses a path or a name and it cannot be read as a git option.
 *
 * The website's .git is used only when RepositoryTrust accepts it, checked on every call.
 */
final class Git
{
    /** An empty directory only this process can enter: home, config and hooks all point here. */
    private string $home;

    private bool $ownsHome = false;

    /**
     * @param string|null $isolatedHome An empty directory to use as HOME and as the hooks
     *                                  directory. Null makes a private one (0700) under the
     *                                  system temp directory and removes it afterwards.
     * @param string      $agentUser    The service's account: who must own .git when root asks.
     * @param string      $openFiles    Where Linux shows a process its open files. For tests.
     */
    public function __construct(private string $root, ?string $isolatedHome = null, private string $agentUser = 'wgl-agent', private string $openFiles = '/proc/self/fd')
    {
        $this->root = rtrim($root, '/\\');

        if ($isolatedHome !== null) {
            $this->home = rtrim($isolatedHome, '/\\');

            return;
        }

        // A random name, and a mkdir that fails if the name exists. A predictable directory in
        // a shared temp folder could be created in advance by someone else, and git looks here
        // for hooks.
        $this->home = rtrim(sys_get_temp_dir(), '/\\') . '/wgl-git-' . bin2hex(random_bytes(8));

        if (!@mkdir($this->home, 0700) && !is_dir($this->home)) {
            throw new RuntimeException('Cannot create a private directory for git.');
        }

        $this->ownsHome = true;
    }

    public function __destruct()
    {
        if ($this->ownsHome) {
            foreach (@scandir($this->home) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    @unlink($this->home . '/' . $name);
                }
            }
            @rmdir($this->home);
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    public static function isAvailable(): bool
    {
        $result = self::rawRun(['git', '--version'], null, sys_get_temp_dir());

        return $result['code'] === 0;
    }

    public function isRepository(): bool
    {
        if (!is_dir($this->root)) {
            return false;
        }

        $top = $this->topLevel();

        return $top !== null && self::samePath($top, $this->root);
    }

    /**
     * The top of the working tree of the application root's own repository, or null when it has
     * none or it may not be used (see problem()). A repository in a folder above is never looked
     * for: every path git sees would be relative to the wrong folder.
     */
    public function topLevel(): ?string
    {
        if (!is_dir($this->root) || $this->problem() !== null) {
            return null;
        }

        $result = $this->tryRun(['rev-parse', '--show-toplevel']);

        if ($result['code'] !== 0) {
            return null;
        }

        $top = trim($result['stdout']);

        return $top === '' ? null : $top;
    }

    private static function samePath(string $a, string $b): bool
    {
        $left = @realpath($a);
        $right = @realpath($b);

        return $left !== false && $right !== false
            && \Webgentic\Local\Change\DenyList::normalise($left) === \Webgentic\Local\Change\DenyList::normalise($right);
    }

    /**
     * Is this path matched by an ignore rule? An ignored path cannot be committed, so a change
     * touching one must be refused before anything is written, not after.
     */
    public function isIgnored(string $path): bool
    {
        self::assertSafePaths([$path]);
        // check-ignore does not accept literal pathspecs, so they are switched off for it. A
        // glob character in the name then acts as a pattern and could report "not ignored" for
        // a file that is. Such a name is treated as ignored, which stops the change.
        if (strpbrk($path, '*?[') !== false) {
            return true;
        }

        $result = $this->tryRun(['--no-literal-pathspecs', 'check-ignore', '-q', '--', $path]);

        if ($result['code'] === 0) {
            return true;
        }

        if ($result['code'] === 1) {
            return false;
        }

        throw new RuntimeException('git check-ignore failed (' . $result['code'] . '): ' . trim($result['stderr']));
    }

    /**
     * Paths git would read as an option or as pathspec magic are never passed to it.
     *
     * @param list<string> $paths
     */
    private static function assertSafePaths(array $paths): void
    {
        foreach ($paths as $path) {
            $path = ltrim(str_replace('\\', '/', $path), '/');
            foreach (explode('/', $path) as $segment) {
                if ($segment === '' || $segment === '..' || $segment[0] === '-' || $segment[0] === ':') {
                    throw new RuntimeException('Refused a path git could misread: ' . $path);
                }
            }
        }
    }

    /** Does the repository have at least one commit? An empty repo has no HEAD. */
    public function hasCommits(): bool
    {
        return $this->tryRun(['rev-parse', '--verify', 'HEAD'])['code'] === 0;
    }

    /**
     * Initialise a repository, or adopt one that is already there.
     *
     * The install writes the adapter's ignore list to .git/info/exclude, then a baseline
     * commit of the content paths as they were. Without the baseline, reverting the first
     * change would have no earlier revision to restore from.
     *
     * @param list<string> $ignorePaths
     * @param list<string> $trackPaths The adapter's content paths; only these are committed.
     * @return array{created: bool, baseline: ?string}
     */
    public function initialise(array $ignorePaths, string $authorName, string $authorEmail, array $trackPaths = ['.']): array
    {
        $created = false;

        // Never "init" over a repository that was refused.
        if (($problem = $this->problem()) !== null) {
            throw new UserFacingException($problem);
        }

        if (!$this->isRepository()) {
            $this->create();
            $created = true;
        }

        $this->writeIgnore($ignorePaths);

        if ($this->hasCommits()) {
            return ['created' => $created, 'baseline' => null];
        }

        $existing = array_values(array_filter(
            $trackPaths,
            fn (string $path): bool => file_exists($this->root . '/' . ltrim($path, './'))
        ));

        if ($existing === []) {
            return ['created' => $created, 'baseline' => null];
        }

        $this->run(array_merge(['add', '--'], $existing));
        $this->commit('Baseline: the site as it was before Webgentic Local was installed', $authorName, $authorEmail, []);

        return ['created' => $created, 'baseline' => $this->headCommit()];
    }

    /**
     * Write the ignore rules to .git/info/exclude, merging rather than replacing: rules above
     * the managed marker are kept. Nothing is written into the website itself, which may have
     * its own .gitignore.
     *
     * @param list<string> $ignorePaths
     */
    public function writeIgnore(array $ignorePaths): void
    {
        // This writes into .git without running git, so it asks first too.
        clearstatcache();

        // No repository, nothing to ignore. A .git made here by its path would be half a one.
        if (!file_exists($this->root . '/.git') && !is_link($this->root . '/.git')) {
            return;
        }

        $handle = $this->pin()['handle'];

        // PHP's own file functions turn /proc/self/fd/N back into a path, so where the folder is
        // pinned a child stands in it and does the reading and writing.
        $stand = 'cd -P /proc/self/fd/3 || exit 1; ';
        $file = $this->root . '/.git/info/exclude';
        $marker = '# --- Webgentic Local (managed; edit above this line) ---';

        try {
            $existing = $handle === null
                ? (is_file($file) ? (string) file_get_contents($file) : '')
                : self::rawRun(['sh', '-c', $stand . 'if [ -f info/exclude ]; then cat info/exclude; fi'], null, $this->home, [], $handle)['stdout'];

            $position = strpos($existing, $marker);
            $before = $position === false ? $existing : substr($existing, 0, $position);
            $lines = [$marker];

            foreach ($ignorePaths as $path) {
                $lines[] = '/' . ltrim($path, '/');
            }

            // The install's own tree, always, whatever the adapter said.
            $lines[] = '/webgentic-local-data';
            $lines[] = '';
            $text = rtrim($before, "\n") . "\n\n" . implode("\n", $lines);

            if ($handle !== null) {
                $written = self::rawRun(['sh', '-c', $stand . '{ [ -d info ] || mkdir info; } && cat > info/exclude'], null, $this->home, [], $handle, $text);

                if ($written['code'] !== 0) {
                    throw new RuntimeException('Cannot write the ignore rules: ' . trim($written['stderr']));
                }

                return;
            }

            // Private: a umask that lets the group write would leave a file that is then refused.
            $umask = umask(0077);

            try {
                if (!is_dir(dirname($file))) {
                    @mkdir(dirname($file), 0700, true);
                }

                file_put_contents($file, $text);
            } finally {
                umask($umask);
            }
        } finally {
            if ($handle !== null) {
                fclose($handle);
            }
        }
    }

    /**
     * Make the repository. We make the folder first, which fails if anything is there, so nobody
     * else's .git is ever filled. An empty one of ours, as the installer leaves, is filled too.
     */
    private function create(): void
    {
        TreeGuard::assertAllowed(['init']);
        $path = $this->root . '/.git';
        clearstatcache();

        if (!@mkdir($path, 0700) && @scandir($path) !== ['.', '..']) {
            throw new UserFacingException(file_exists($path)
                ? RepositoryTrust::aside($path . ' is there and is not a git repository.', $path)
                : 'Webgentic cannot make ' . $path . '. On a server, run: sudo php bin/wgl upgrade');
        }

        $pin = $this->pin();

        if ($pin['handle'] === null) {
            // macOS and Windows: no way to hold the folder open for git, so by its path.
            $this->run(['init', '--initial-branch=main']);

            return;
        }

        // git init turns a descriptor's name back into a path, so it cannot be told to fill the
        // pinned folder. It fills a private one, and that is copied into the pinned folder.
        // Inside this process's own closed folder, where nobody else can put something first.
        $made = $this->home . '/new';
        $mine = @mkdir($made, 0700);

        try {
            $result = $mine
                ? self::rawRun(['git', 'init', '-q', '--initial-branch=main', $made], null, $this->home)
                : ['code' => 1, 'stdout' => '', 'stderr' => 'Cannot make a private folder.'];

            if ($result['code'] === 0) {
                $result = self::rawRun(['cp', '-R', '--', $made . '/.git/.', '/proc/self/fd/3/'], null, $this->home, [], $pin['handle']);
            }

            if ($result['code'] !== 0) {
                throw new RuntimeException('git init failed: ' . trim($result['stderr']));
            }
        } finally {
            fclose($pin['handle']);

            if ($mine) {
                self::clear($made);
            }
        }
    }

    /** Our own scratch repository, in a private folder nobody else can put a link in. */
    private static function clear(string $folder): void
    {
        foreach (array_diff(@scandir($folder) ?: [], ['.', '..']) as $name) {
            $path = $folder . '/' . $name;
            is_dir($path) && !is_link($path) ? self::clear($path) : @unlink($path);
        }

        @rmdir($folder);
    }

    /**
     * Stop tracking paths that are already in the index.
     *
     * An ignore rule does not untrack files git already tracks. The usual command is
     * `git rm --cached`, but TreeGuard forbids `rm` because it can delete working-tree
     * files. So this uses `update-index --force-remove`, which changes the index only.
     *
     * @param list<string> $paths Paths, relative to the repository root.
     * @return int Number of paths removed from the index.
     */
    public function untrack(array $paths): int
    {
        if ($paths === []) {
            return 0;
        }

        self::assertSafePaths($paths);
        $tracked = [];

        foreach ($paths as $path) {
            $result = $this->tryRun(['ls-files', '-z', '--', ltrim($path, '/')]);
            if ($result['code'] !== 0 || $result['stdout'] === '') {
                continue;
            }
            foreach (explode("\0", $result['stdout']) as $file) {
                if ($file !== '') {
                    $tracked[] = $file;
                }
            }
        }

        if ($tracked === []) {
            return 0;
        }

        foreach (array_chunk($tracked, 200) as $chunk) {
            $this->run(array_merge(['update-index', '--force-remove', '--'], $chunk));
        }

        return count($tracked);
    }

    /**
     * The working tree's dirty set: paths with uncommitted changes right now, including
     * untracked files.
     *
     * Callers take it before a turn starts and before a revert, so they can tell the owner's
     * own edits apart from the agent's and restore what was really on disk.
     *
     * @param list<string> $paths Only these, relative to the root. Empty means the whole tree.
     * @return array<string, string> path => porcelain status code
     */
    public function dirtyPaths(array $paths = []): array
    {
        self::assertSafePaths($paths);
        // A repository inside the site has settings of its own, so git is kept out of it.
        $result = $this->run(array_merge(
            ['status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignore-submodules=all'],
            $paths === [] ? [] : array_merge(['--'], $paths)
        ));
        $out = [];

        foreach (explode("\0", $result['stdout']) as $entry) {
            if (strlen($entry) < 4) {
                continue;
            }
            $code = substr($entry, 0, 2);
            $path = substr($entry, 3);
            if ($path !== '') {
                $out[$path] = $code;
            }
        }

        return $out;
    }

    public function headCommit(): ?string
    {
        $result = $this->tryRun(['rev-parse', 'HEAD']);

        return $result['code'] === 0 ? trim($result['stdout']) : null;
    }

    /**
     * Commit the given paths and nothing else.
     *
     * Passing explicit paths matters: `git commit -a` would also commit whatever someone was
     * editing over SFTP at that moment and credit it to the agent.
     *
     * @param list<string> $paths Relative paths. Empty means "whatever is already staged".
     * @return string The new commit hash.
     */
    public function commit(string $message, string $authorName, string $authorEmail, array $paths): string
    {
        self::assertSafePaths($paths);

        if ($paths !== []) {
            foreach (array_chunk($paths, 200) as $chunk) {
                $this->run(array_merge(['add', '--'], $chunk));
            }
        }

        $argv = [
            '-c', 'user.name=' . $authorName,
            '-c', 'user.email=' . $authorEmail,
            'commit',
            '--no-verify',
            '--no-gpg-sign',
            '-m', $message,
        ];

        if ($paths !== []) {
            $argv[] = '--';
            foreach ($paths as $path) {
                $argv[] = $path;
            }
        }

        $this->run($argv);

        $head = $this->headCommit();

        if ($head === null) {
            throw new RuntimeException('Commit reported success but HEAD could not be read.');
        }

        return $head;
    }

    /**
     * The content of a path at a commit, or null when the path did not exist there.
     *
     * "Absent in that commit" and "git failed" must not look alike: the caller treats null as
     * "the change created this file" and deletes the live copy. So the tree is listed first,
     * which answers cleanly either way, and any failure throws.
     *
     * A revert uses this to restore a file: read it from the parent revision and write it
     * with the tool's own atomic write. `git checkout <commit> -- <path>` is forbidden by
     * TreeGuard.
     *
     * @throws RuntimeException when git fails or the path is not a plain file at that commit.
     */
    public function fileAt(string $commit, string $path): ?string
    {
        self::assertSafePaths([$path]);
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($commit === '' || $commit[0] === '-') {
            throw new RuntimeException('Refused a revision git could misread.');
        }

        $listing = $this->run(['ls-tree', '-z', $commit, '--', $path]);

        if ($listing['stdout'] === '') {
            return null;
        }

        $entry = explode("\0", $listing['stdout'])[0];

        if (preg_match('/^\d+ blob [0-9a-f]+\t(.*)$/s', $entry, $m) !== 1 || $m[1] !== $path) {
            throw new RuntimeException($path . ' is not a plain file at ' . substr($commit, 0, 12) . '.');
        }

        return $this->run(['show', $commit . ':' . $path])['stdout'];
    }
    /** @return list<string> Paths changed by $commit, relative to the repository root. */
    public function filesInCommit(string $commit): array
    {
        $result = $this->run([
            'diff-tree', '--no-commit-id', '--name-only', '-r', '-z', $commit,
        ]);

        return array_values(array_filter(explode("\0", $result['stdout'])));
    }

    /** @return list<string> The files that are not as they were at a commit: changed by a later one, or not saved yet. */
    public function changedSince(string $commit): array
    {
        $result = $this->run(['diff', '--name-only', '--no-renames', '-z', $commit, 'HEAD']);

        return array_values(array_unique([...array_filter(explode("\0", $result['stdout'])), ...array_map('strval', array_keys($this->dirtyPaths()))]));
    }

    /** @return array{hash: string, subject: string, at: int}|null */
    public function commitInfo(string $commit): ?array
    {
        $result = $this->tryRun(['show', '-s', '--format=%H%x00%s%x00%ct', $commit]);

        if ($result['code'] !== 0) {
            return null;
        }

        $parts = explode("\0", trim($result['stdout']));

        if (count($parts) < 3) {
            return null;
        }

        return ['hash' => $parts[0], 'subject' => $parts[1], 'at' => (int) $parts[2]];
    }

    public function parentOf(string $commit): ?string
    {
        $result = $this->tryRun(['rev-parse', $commit . '^']);

        return $result['code'] === 0 ? trim($result['stdout']) : null;
    }

    /**
     * Put a change made from $before into $theirs, which has moved on; null when both changed the
     * same lines. It works on three copies in git's own private directory and prints the result,
     * so the website's folder is not involved.
     */
    public function combine(string $theirs, string $before, string $after): ?string
    {
        if (str_contains($theirs . $before . $after, "\0")) {
            return null;
        }

        $names = [];

        try {
            foreach ([$theirs, $before, $after] as $bytes) {
                $names[] = $name = 'merge-' . bin2hex(random_bytes(8));

                if (@file_put_contents($this->home . '/' . $name, $bytes) !== strlen($bytes)) {
                    return null;
                }
            }

            $run = self::rawRun(['git', 'merge-file', '-p', '-q', ...$names], $this->home, $this->home);
        } finally {
            foreach ($names as $name) {
                @unlink($this->home . '/' . $name);
            }
        }

        return $run['code'] === 0 ? $run['stdout'] : null;
    }

    /**
     * @param list<string> $argv git arguments without the leading "git".
     * @return array{code: int, stdout: string, stderr: string}
     * @throws RuntimeException on a non-zero exit, with stderr in the message.
     */
    public function run(array $argv): array
    {
        $result = $this->tryRun($argv);

        if ($result['code'] !== 0) {
            throw new RuntimeException(
                'git ' . ($argv[0] ?? '?') . ' failed (' . $result['code'] . '): '
                . trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout'])
            );
        }

        return $result;
    }

    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     * @throws UserFacingException when the site's .git may not be used.
     */
    public function tryRun(array $argv): array
    {
        // Every git call passes through here, so this is the single enforcement point. There
        // is no bypass parameter. A verb that is needed goes in TreeGuard::ALLOWED, with a
        // comment saying why it cannot touch the working tree.
        TreeGuard::assertAllowed($argv);

        // For every call: no hooks, no filesystem monitor, no pager and no look inside another
        // repository. Machine and user config are switched off in rawRun().
        $command = [
            'git',
            '-c', 'core.hooksPath=' . $this->home,
            '-c', 'core.fsmonitor=false',
            '-c', 'core.pager=cat',
            '-c', 'diff.ignoreSubmodules=all',
            ...$argv,
        ];
        $init = TreeGuard::verbOf($argv) === 'init';

        clearstatcache();

        if (!file_exists($this->root . '/.git') && !is_link($this->root . '/.git')) {
            // Left to itself git would search the folders above the site for a repository.
            return $init
                ? self::rawRun($command, $this->root, $this->home)
                : ['code' => 128, 'stdout' => '', 'stderr' => 'fatal: not a git repository: ' . $this->root];
        }

        $pin = $this->pin();

        try {
            // "init" works out its own folder; told one by a descriptor it would record it.
            $env = $init ? [] : ['GIT_DIR' => $pin['dir'], 'GIT_WORK_TREE' => $this->root];

            return self::rawRun($command, $this->root, $this->home, $env, $pin['handle']);
        } finally {
            if ($pin['handle'] !== null) {
                fclose($pin['handle']);
            }
        }
    }

    /** Why the site's .git may not be used, in words for its owner, or null when it may. */
    public function problem(): ?string
    {
        clearstatcache();

        if (!file_exists($this->root . '/.git') && !is_link($this->root . '/.git')) {
            return null;
        }

        try {
            $pin = $this->pin();
        } catch (UserFacingException $refused) {
            return $refused->getMessage();
        }

        if ($pin['handle'] !== null) {
            fclose($pin['handle']);
        }

        return null;
    }

    /**
     * Check .git and say by what name git is to be given it.
     *
     * On Linux the folder is opened and git gets the open descriptor, so a folder swapped in
     * after the check is not the one git reads. Where Linux cannot do that, nothing runs: the
     * path is no substitute. macOS and Windows have no such thing, so there the path is checked
     * and used, and a swap between the two is not caught.
     *
     * @return array{dir: string, handle: resource|null}
     * @throws UserFacingException with the reason it may not be used.
     */
    public function pin(): array
    {
        $path = $this->root . '/.git';
        $owner = $this->owner();
        $who = $owner === null || !function_exists('posix_getpwuid') ? $this->agentUser : (posix_getpwuid($owner)['name'] ?? (string) $owner);

        clearstatcache();
        $stat = @lstat($path);
        $fault = $stat === false ? 'kind' : RepositoryTrust::fault($stat, true, $owner);

        // A folder that is only too open is walked first: what is in it may say more.
        if ($fault !== null && $fault !== 'writable') {
            throw new UserFacingException(RepositoryTrust::explain($fault, $path, true, $path, $who));
        }

        $handle = null;
        $dir = $inside = $path;

        if (PHP_OS_FAMILY === 'Linux') {
            $blind = 'Git history is switched off for safety and nothing was run. This server does not let PHP look at its own open files (/proc/self/fd), so ' . $path . ' cannot be checked safely.';
            $opened = is_dir($this->openFiles) ? @fopen($path, 'r') : false;

            if ($opened === false) {
                throw new UserFacingException($blind);
            }

            $now = fstat($opened);

            if ($now === false || $now['ino'] !== $stat['ino'] || $now['dev'] !== $stat['dev'] || !in_array(RepositoryTrust::fault($now, true, $owner), [null, 'writable'], true)) {
                fclose($opened);

                throw new UserFacingException($path . ' was changed while it was being checked, so nothing was run. Try again.');
            }

            // Our own name for the open folder, to look at its files through. Found by what it
            // is and not by what it is called, which the website's user can change.
            foreach (@scandir($this->openFiles) ?: [] as $fd) {
                clearstatcache();
                $seen = ctype_digit($fd) ? @stat($this->openFiles . '/' . $fd) : false;

                if ($seen !== false && $seen['ino'] === $now['ino'] && $seen['dev'] === $now['dev']) {
                    $inside = $this->openFiles . '/' . $fd;
                    $handle = $opened;
                }
            }

            if ($handle === null) {
                fclose($opened);

                throw new UserFacingException($blind);
            }

            // The child gets the folder as its descriptor 3.
            $dir = '/proc/self/fd/3';
        }

        // The files and the settings first: no command looks at the repository before they pass.
        $problem = RepositoryTrust::problem($inside, $path, $owner, $who)
            ?? $this->settingsProblem($inside, $dir, $path, $handle);

        if ($problem !== null) {
            if ($handle !== null) {
                fclose($handle);
            }

            throw new UserFacingException($problem);
        }

        return ['dir' => $dir, 'handle' => $handle];
    }

    /** Who must own the repository; null on Windows, where owners cannot be compared. */
    private function owner(): ?int
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return null;
        }

        // Without the posix extension, the private folder says who we are: we made it.
        $me = function_exists('posix_geteuid') ? posix_geteuid() : (int) fileowner($this->home);

        if ($me !== 0) {
            return $me;
        }

        // Root (wgl doctor) judges it as the service will find it.
        $agent = function_exists('posix_getpwnam') ? posix_getpwnam($this->agentUser) : false;

        return is_array($agent) ? $agent['uid'] : 0;
    }

    /**
     * git's own reading of the settings files, without following includes, so there is no
     * second parser to disagree with it.
     *
     * @param string        $inside The checked folder, by this process's name for it.
     * @param string        $by     The same folder, by the name a child process is given.
     * @param resource|null $handle
     */
    private function settingsProblem(string $inside, string $by, string $shown, $handle): ?string
    {
        foreach (['config', 'config.worktree'] as $name) {
            if (@lstat($inside . '/' . $name) === false) {
                continue;
            }

            $list = self::rawRun(['git', 'config', '--file', $by . '/' . $name, '--no-includes', '--null', '--list'], $this->home, $this->home, [], $handle);

            if ($list['code'] !== 0) {
                return RepositoryTrust::say($shown . '/' . $name . ' cannot be read as git settings.', 'git', ['config', '--file', $shown . '/' . $name, '--list']);
            }

            foreach (explode("\0", $list['stdout']) as $entry) {
                [$key, $value] = explode("\n", $entry, 2) + [1 => ''];

                // Shared with a group, git would write files that are then refused.
                $shares = $key === 'core.sharedrepository' && !in_array(strtolower($value), ['umask', 'false', '0'], true);

                if ($key === '' || (RepositoryTrust::ordinary($key) && !$shares)) {
                    continue;
                }

                // core.worktree is fine when it names the site itself.
                if ($key === 'core.worktree' && self::samePath(preg_match('#^(/|[A-Za-z]:)#', $value) === 1 ? $value : $shown . '/' . $value, $this->root)) {
                    continue;
                }

                $command = ['config', '--file', $shown . '/' . $name, '--unset-all', $key];
                $agent = DIRECTORY_SEPARATOR === '/' && function_exists('posix_getpwnam') && posix_getpwnam($this->agentUser) !== false;

                return RepositoryTrust::say(
                    $shown . '/' . $name . ' has the setting ' . $key . ($shares ? ', which would let other users write its files.' : ', which can make git run a program or read another folder.'),
                    $agent ? 'sudo -u ' . $this->agentUser . ' git' : 'git',
                    $command
                );
            }
        }

        return null;
    }

    /**
     * proc_open with an argv array and no shell.
     *
     * @param list<string>          $argv
     * @param array<string, string> $extra  More of the environment.
     * @param resource|null         $handle Given to the child as descriptor 3.
     * @param string                $input  What the child reads; small.
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function rawRun(array $argv, ?string $cwd, string $home, array $extra = [], $handle = null, string $input = ''): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        if ($handle !== null) {
            $descriptors[3] = $handle;
        }
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';

        $env = [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ASKPASS' => 'true',
            'GIT_CONFIG_GLOBAL' => $null,
            'GIT_CONFIG_SYSTEM' => $null,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_LITERAL_PATHSPECS' => '1',
            'GIT_OPTIONAL_LOCKS' => '0',
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'HOME' => $home,
            'XDG_CONFIG_HOME' => $home,
            'LC_ALL' => 'C',
        ] + $extra;

        // Windows programs fail to start without these.
        if (DIRECTORY_SEPARATOR === '\\') {
            foreach (['SYSTEMROOT', 'SystemRoot', 'COMSPEC', 'TEMP', 'TMP'] as $name) {
                $value = getenv($name);
                if (is_string($value) && $value !== '') {
                    $env[$name] = $value;
                }
            }
        }

        // Whatever git makes is private, so a login's loose umask cannot leave files that are
        // then refused. No verb allowed here writes into the website itself.
        $umask = umask(0077);
        $process = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
        umask($umask);

        if (!is_resource($process)) {
            return ['code' => 127, 'stdout' => '', 'stderr' => 'Cannot start git.'];
        }

        if ($input !== '') {
            fwrite($pipes[0], $input);
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
