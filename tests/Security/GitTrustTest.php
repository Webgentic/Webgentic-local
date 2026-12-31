<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cli\Blame;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\Git;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * The service runs git in the website's folder, which the website's own user owns. A .git that
 * user can write could name programs for git to run as the service.
 */
return static function (Harness $h): void {
    $h->group('git trusts the repository');

    $windows = DIRECTORY_SEPARATOR === '\\';
    // Whoever runs the tests stands in for the service, root as well.
    $me = function_exists('posix_geteuid') ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '') : 'wgl-agent';

    $make = static function (Harness $h) use ($me): ?array {
        if (!Git::isAvailable()) {
            $h->assertTrue(true, 'git not available; skipped');

            return null;
        }

        $site = $h->tempDir('trust');
        file_put_contents($site . '/index.php', "<?php\necho 1;\n");
        $git = new Git($site, null, $me);
        $git->initialise([], 'Test', 'test@localhost');

        return ['site' => $site, 'git' => $git, 'marker' => str_replace('\\', '/', $h->tempDir('marker')) . '/ran'];
    };

    // A filter is a program git runs on a file's bytes. This one leaves a mark when it runs.
    $plant = static function (string $repo, string $marker): void {
        file_put_contents($repo . '/.git/config', "[filter \"evil\"]\n\tclean = \"echo ran > '" . $marker . "'; cat\"\n", FILE_APPEND);
        file_put_contents($repo . '/.gitattributes', "*.php filter=evil\n");
    };

    $h->run('a program named in the repository settings is never run', function (Harness $h) use ($make, $plant): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        $plant($f['site'], $f['marker']);
        file_put_contents($f['site'] . '/index.php', "<?php\necho 2;\n");

        foreach (
            [
            static fn () => $f['git']->dirtyPaths(),
            static fn () => $f['git']->commit('x', 'Test', 'test@localhost', ['index.php']),
            static fn () => $f['git']->headCommit(),
            ] as $call
        ) {
            try {
                $call();
            } catch (RuntimeException) {
            }
        }

        $h->assertFalse(is_file($f['marker']), 'The filter named in .git/config must not run.');
        $h->assertFalse($f['git']->isRepository());
        $h->assertContains('filter.evil.clean', (string) $f['git']->problem());
        $h->assertThrows(static fn () => $f['git']->dirtyPaths(), 'filter.evil.clean');
        $h->assertThrows(static fn () => $f['git']->initialise([], 'Test', 'test@localhost'), 'filter.evil.clean');
    });

    $h->run('wgl blame never runs a program named in the repository settings', function (Harness $h) use ($me, $make, $plant): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        $plant($f['site'], $f['marker']);
        file_put_contents($f['site'] . '/index.php', "<?php\necho 2;\n");
        $db = Database::open(':memory:');
        Migrations::run($db);
        $blame = new Blame($db, new DenyList([$f['site']], [], $f['site']), $f['site'], agentUser: $me);
        $said = '';

        try {
            $blame->runs('index.php');
        } catch (RuntimeException $e) {
            $said = $e->getMessage();
        }

        $h->assertFalse(is_file($f['marker']), 'blame must not run the filter.');
        $h->assertContains('filter.evil.clean', $said);
    });

    $h->run('every setting that can name a program or another folder is refused', function (Harness $h) use ($make): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        $config = $f['site'] . '/.git/config';
        $clean = (string) file_get_contents($config);
        $cases = [
            '[include]' => 'path = x', '[includeIf "gitdir:/"]' => 'path = x', '[alias]' => 'st = !x', '[gpg]' => 'program = x',
            '[credential]' => 'helper = x', '[diff]' => 'external = x', '[diff "a"]' => 'textconv = x', '[merge "a"]' => 'driver = x',
            '[core]' => 'sshCommand = x', '[Core]' => 'editor = x', '[CORE]' => 'attributesFile = x', '[core ]' => 'worktree = /',
            '[remote "o"]' => 'uploadpack = x', '[remote "p"]' => 'promisor = true', '[extensions]' => 'partialClone = o',
            '[filter "a.b"]' => 'process = x', '[gc]' => 'recentObjectsHook = x', '[pager]' => 'status = x',
        ];

        foreach ($cases as $section => $line) {
            file_put_contents($config, $clean . trim($section) . "\n\t" . $line . "\n");
            $h->assertNotSame(null, $f['git']->problem(), $section . ' ' . $line);
        }

        // What an ordinary repository holds is left alone.
        file_put_contents($config, $clean . "[remote \"origin\"]\n\turl = https://example.test/a.git\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n"
            . "[branch \"main\"]\n\tremote = origin\n\tmerge = refs/heads/main\n[user]\n\tname = A\n\temail = a@example.test\n[core]\n\tautocrlf = false\n\thooksPath = .husky\n[pull]\n\trebase = false\n");
        $h->assertSame(null, $f['git']->problem());
        $h->assertTrue($f['git']->isRepository());
    });

    $h->run('a .git that is a file, or holds a commondir, is refused', function (Harness $h) use ($make): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        file_put_contents($f['site'] . '/.git/commondir', "../elsewhere\n");
        $h->assertContains('commondir', (string) $f['git']->problem());
        unlink($f['site'] . '/.git/commondir');

        mkdir($f['site'] . '/.git/config.worktree');
        $h->assertContains('config.worktree', (string) $f['git']->problem());
        rmdir($f['site'] . '/.git/config.worktree');

        rename($f['site'] . '/.git', $f['site'] . '/kept');
        file_put_contents($f['site'] . '/.git', 'gitdir: ' . $f['site'] . "/kept\n");
        $h->assertContains('not a folder', (string) $f['git']->problem());
        $h->assertFalse($f['git']->isRepository());
        $h->assertThrows(static fn () => $f['git']->headCommit(), 'not a folder');
    });

    $h->run('a folder of another user, or one others can write, is refused', function (Harness $h): void {
        $folder = ['mode' => 0040700, 'uid' => 990];
        $h->assertSame(null, \Webgentic\Local\Vcs\RepositoryTrust::fault($folder, true, 990));
        $h->assertSame(null, \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0100644, 'uid' => 990], false, 990));
        $h->assertSame('owner', \Webgentic\Local\Vcs\RepositoryTrust::fault($folder, true, 991));
        $h->assertSame('writable', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0040770, 'uid' => 990], true, 990));
        $h->assertSame('writable', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0100646, 'uid' => 990], false, 990));
        $h->assertSame('kind', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0120777, 'uid' => 990], true, 990));
        $h->assertSame('kind', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0120777, 'uid' => 990], false, 990));
        // Windows: owners and modes cannot be compared, the shape still is.
        $h->assertSame(null, \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0040777, 'uid' => 0], true, null));
        $h->assertSame('kind', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0100666, 'uid' => 0], true, null));
    });

    $h->run('what root left inside the service\'s .git is no stranger\'s', function (Harness $h): void {
        // An install can hold one file of root's in there, an index rewritten under sudo. It is no fault.
        $h->assertSame(null, \Webgentic\Local\Vcs\RepositoryTrust::inside(['mode' => 0100644, 'uid' => 0], false, 990));
        $h->assertSame(null, \Webgentic\Local\Vcs\RepositoryTrust::inside(['mode' => 0040755, 'uid' => 0], true, 990));
        $h->assertSame('writable', \Webgentic\Local\Vcs\RepositoryTrust::inside(['mode' => 0100664, 'uid' => 0], false, 990));
        $h->assertSame('kind', \Webgentic\Local\Vcs\RepositoryTrust::inside(['mode' => 0120777, 'uid' => 0], false, 990));
        $h->assertSame('owner', \Webgentic\Local\Vcs\RepositoryTrust::inside(['mode' => 0100644, 'uid' => 33], false, 990));
        $h->assertSame('owner', \Webgentic\Local\Vcs\RepositoryTrust::fault(['mode' => 0040700, 'uid' => 0], true, 990), 'The folder itself must be the service\'s: it could not write a history in root\'s.');
    });

    $h->run('a group writable .git stops every call', function (Harness $h) use ($make, $windows): void {
        $f = $windows ? null : $make($h);

        if ($f === null) {
            $h->assertTrue(true, 'Windows has no group write bit, or git is missing; skipped');

            return;
        }

        chmod($f['site'] . '/.git', 0770);
        $h->assertContains('chmod', (string) $f['git']->problem());
        $h->assertThrows(static fn () => $f['git']->dirtyPaths(), 'chmod');
    });

    $h->run('git reads the folder that was checked, not one swapped in after', function (Harness $h) use ($make): void {
        $f = is_dir('/proc/self/fd') ? $make($h) : null;

        if ($f === null) {
            $h->assertTrue(true, 'needs Linux /proc; skipped');

            return;
        }

        $pin = $f['git']->pin();
        $h->assertTrue(is_resource($pin['handle']), 'The checked folder is handed to git as an open descriptor.');
        rename($f['site'] . '/.git', $f['site'] . '/.git-away');
        mkdir($f['site'] . '/.git');

        $process = proc_open(['git', '--git-dir=' . $pin['dir'], 'rev-parse', 'HEAD'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => $pin['handle']], $pipes, $f['site']);
        $out = trim((string) stream_get_contents($pipes[1]));
        stream_get_contents($pipes[2]);
        proc_close($process);
        $h->assertSame(1, preg_match('/^[0-9a-f]{40}$/', $out), 'HEAD of the checked repository: ' . $out);
    });

    $h->run('the advice for a .git that is not ours is to move it aside, never to take it over', function (Harness $h): void {
        foreach (['owner', 'kind'] as $fault) {
            $said = \Webgentic\Local\Vcs\RepositoryTrust::explain($fault, '/srv/site/.git/logs/HEAD', false, '/srv/site/.git', 'wgl-agent');
            $h->assertFalse(str_contains($said, 'chown'), $said);
            $h->assertContains('/srv/site/.git', $said);
            $h->assertContains('bin/wgl', str_replace('\\', '/', $said));
        }
    });

    $h->run('following the advice brings the history back into working order', function (Harness $h) use ($make, $windows): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        mkdir($f['site'] . '/.git/config.worktree');
        $said = (string) $f['git']->problem();
        $quote = $windows ? '"' : "'";
        $h->assertContains($quote . $f['site'] . '/.git' . $quote . ' ', $said, 'The whole folder is moved, not one file out of it.');
        rename($f['site'] . '/.git', $h->tempDir('kept') . '/site-git-kept');
        $f['git']->initialise([], 'Test', 'test@localhost');
        $h->assertSame(null, $f['git']->problem());
        $h->assertTrue($f['git']->isRepository());
        $h->assertTrue($f['git']->hasCommits());
    });

    $h->run('git is never started over a .git that somebody else left there', function (Harness $h) use ($me): void {
        if (!Git::isAvailable()) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $site = $h->tempDir('notours');
        mkdir($site . '/.git', 0700);
        file_put_contents($site . '/.git/theirs', 'x');
        chmod($site . '/.git/theirs', 0644);
        $git = new Git($site, null, $me);
        $h->assertThrows(static fn () => $git->initialise([], 'Test', 'test@localhost'), 'not a git repository');
        $h->assertSame(['.', '..', 'theirs'], scandir($site . '/.git'));

        // The empty folder the installer leaves for the service is filled.
        unlink($site . '/.git/theirs');
        file_put_contents($site . '/index.php', "<?php\necho 1;\n");
        $git->initialise([], 'Test', 'test@localhost');
        $h->assertTrue($git->isRepository());
        $h->assertContains('/webgentic-local-data', (string) file_get_contents($site . '/.git/info/exclude'));
    });

    $h->run('wgl upgrade starts a new history where .git was moved away', function (Harness $h) use ($me, $windows): void {
        if (!Git::isAvailable() || (!$windows && function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $h->assertTrue(true, 'needs git and an ordinary user; skipped');

            return;
        }

        $f = \Webgentic\Local\Tests\FeatureFixture::make($h);
        $config = $h->tempDir('upgrade') . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($f['app']->config()->all(), true) . ';');

        if (is_dir($f['site'] . '/.git')) {
            rename($f['site'] . '/.git', $h->tempDir('kept') . '/site-git-kept');
        }

        $dir = $h->tempDir('out');
        $process = proc_open(
            array_merge([PHP_BINARY], php_ini_loaded_file() === false ? [] : ['-c', (string) php_ini_loaded_file()], [dirname(__DIR__, 2) . '/bin/wgl', 'upgrade', '--config', $config]),
            [1 => ['file', $dir . '/out', 'w'], 2 => ['file', $dir . '/err', 'w']],
            $pipes
        );
        $h->assertSame(0, proc_close($process), (string) file_get_contents($dir . '/err') . file_get_contents($dir . '/out'));
        $git = new Git($f['site'], null, $me);
        $h->assertTrue($git->isRepository(), (string) file_get_contents($dir . '/out'));
        $h->assertTrue($git->hasCommits());
    });

    $h->run('writing the ignore rules never makes a half .git', function (Harness $h) use ($me): void {
        $site = $h->tempDir('nohistory');
        (new Git($site, null, $me))->writeIgnore(['cache']);
        $h->assertFalse(file_exists($site . '/.git'));
    });

    $h->run('a setting that would let others write git\'s own files is refused', function (Harness $h) use ($make): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        $config = $f['site'] . '/.git/config';
        $clean = (string) file_get_contents($config);

        foreach (['group', 'true', 'all', '0660'] as $value) {
            file_put_contents($config, $clean . "[core]\n\tsharedRepository = " . $value . "\n");
            $h->assertContains('core.sharedrepository', (string) $f['git']->problem(), $value);
        }

        file_put_contents($config, $clean . "[core]\n\tsharedRepository = umask\n");
        $h->assertSame(null, $f['git']->problem());
    });

    $h->run('a link or a second name deep inside .git is refused', function (Harness $h) use ($make): void {
        $f = DIRECTORY_SEPARATOR === '/' ? $make($h) : null;

        if ($f === null) {
            $h->assertTrue(true, 'needs Unix links; skipped');

            return;
        }

        $target = $h->tempDir('target') . '/kept';
        file_put_contents($target, "kept\n");

        foreach (['logs/HEAD', 'COMMIT_EDITMSG', 'refs/heads/other', 'objects/pack/x.idx', 'hooks/pre-commit'] as $name) {
            $path = $f['site'] . '/.git/' . $name;
            @mkdir(dirname($path), 0700, true);
            @unlink($path);
            symlink($target, $path);
            $h->assertContains($name, (string) $f['git']->problem(), $name);
            unlink($path);
        }

        @unlink($f['site'] . '/.git/logs/HEAD');
        link($target, $f['site'] . '/.git/logs/HEAD');
        $h->assertContains('logs/HEAD', (string) $f['git']->problem());
    });

    $h->run('git\'s own files stay private under a loose umask', function (Harness $h) use ($make): void {
        $old = umask(0002);

        try {
            $f = DIRECTORY_SEPARATOR === '/' ? $make($h) : null;

            if ($f === null) {
                $h->assertTrue(true, 'Windows has no umask; skipped');

                return;
            }

            file_put_contents($f['site'] . '/index.php', "<?php\necho 2;\n");
            $f['git']->commit('x', 'Test', 'test@localhost', ['index.php']);
            $h->assertSame(null, $f['git']->problem());
        } finally {
            umask($old);
        }
    });

    $h->run('an earlier install\'s group-writable .git is closed, only when all of it is the service\'s', function (Harness $h) use ($make): void {
        $f = is_dir('/proc/self/fd') ? $make($h) : null;

        if ($f === null) {
            $h->assertTrue(true, 'needs Linux /proc; skipped');

            return;
        }

        $git = (string) realpath($f['site']) . '/.git';
        chmod($git, 0770);
        chmod($git . '/config', 0660);
        $h->assertSame(null, \Webgentic\Local\Cli\SiteFiles::closeHistory($git, (int) fileowner($git) + 1));
        clearstatcache();
        $h->assertSame(0660, fileperms($git . '/config') & 0777, 'Nothing is changed when something is not the service\'s.');
        $h->assertSame(2, \Webgentic\Local\Cli\SiteFiles::closeHistory($git, (int) fileowner($git)));
        $h->assertSame(null, $f['git']->problem());
    });

    $h->run('on Linux a server that cannot show a process its open files gets a refusal, not the path', function (Harness $h) use ($me, $make): void {
        $f = PHP_OS_FAMILY === 'Linux' ? $make($h) : null;

        if ($f === null) {
            $h->assertTrue(true, 'the rule is for Linux only; skipped');

            return;
        }

        $git = new Git($f['site'], null, $me, '/nowhere/fd');
        $h->assertContains('/proc/self/fd', (string) $git->problem());
    });

    $h->run('a repository inside the content is not run by a status', function (Harness $h) use ($me, $make, $plant): void {
        $f = $make($h);

        if ($f === null) {
            return;
        }

        mkdir($f['site'] . '/theme');
        file_put_contents($f['site'] . '/theme/a.php', "<?php\necho 1;\n");
        $inner = new Git($f['site'] . '/theme', null, $me);
        $inner->initialise([], 'Test', 'test@localhost');
        $f['git']->commit('the theme', 'Test', 'test@localhost', ['theme']);
        $plant($f['site'] . '/theme', $f['marker']);
        file_put_contents($f['site'] . '/theme/a.php', "<?php\necho 3;\n");

        $f['git']->dirtyPaths();
        $h->assertFalse(is_file($f['marker']), 'The inner repository\'s filter must not run.');
    });
};
