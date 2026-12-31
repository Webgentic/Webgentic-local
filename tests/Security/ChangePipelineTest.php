<?php

declare(strict_types=1);

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Reverter;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\Git;

/**
 * The change pipeline against a hostile stage: the agent writes into the stage directory and
 * everything between that and the live site has to treat what it finds as untrusted.
 */

return static function (Harness $h): void {
    /** @return array{stage: Stage, site: string, dir: string, deny: DenyList} */
    $makeStage = static function (Harness $h): array {
        $site = $h->tempDir('site');
        $dir = $h->tempDir('stage');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);
        $stage = new Stage($dir, $site, $deny);
        $stage->create();

        return ['stage' => $stage, 'site' => $site, 'dir' => $dir, 'deny' => $deny];
    };

    /** @return array{stage: Stage, site: string, dir: string, deny: DenyList, git: Git}|null */
    $makeSite = static function (Harness $h) use ($makeStage): ?array {
        if (!Git::isAvailable()) {
            return null;
        }

        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/index.php', "<?php\necho 'home';\n");
        $git = new Git($f['site']);
        $git->initialise((new PlainPhp())->ignorePaths(), 'Test', 'test@localhost');
        $f['git'] = $git;

        return $f;
    };

    // ------------------------------------------------------------------ deletions --

    $h->run('deletion lines that climb out or point elsewhere are dropped and reported', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $outside = dirname($f['site']) . '/outside-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($outside, 'keep me');
        $h->writeFile($f['site'] . '/old.php', "<?php\n");
        $h->writeFile($f['site'] . '/wp-config.php', "<?php\n");
        $h->writeFile($f['dir'] . '/.wgl/deletions', implode("\n", [
            '../' . basename($outside),
            '/etc/passwd',
            'C:/Windows/win.ini',
            'a//b.php',
            'sub/../../x.php',
            'wp-config.php',
            'old.php',
        ]) . "\n");

        $h->assertSame(['old.php'], $f['stage']->deletions());
        $h->assertCount(6, $f['stage']->rejectedDeletions());

        $diffs = (new Differ())->compare($f['stage']);
        $h->assertCount(1, $diffs);
        $h->assertSame('old.php', $diffs[0]->path);
        $h->assertSame(FileDiff::DELETE, $diffs[0]->operation);
        $h->assertTrue(is_file($outside), 'A file outside the site must never be a candidate.');
        @unlink($outside);
    });

    // ----------------------------------------------------------- links and specials --

    $h->run('a symbolic link in the stage stops the change', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $secret = $h->tempDir('secret') . '/token.txt';
        file_put_contents($secret, 'private');

        if (!@symlink($secret, $f['dir'] . '/page.php')) {
            $h->assertTrue(true, 'cannot create symlinks here; skipped');

            return;
        }

        $e = $h->assertThrows(static fn () => $f['stage']->files(), 'symbolic link');
        $h->assertTrue($e instanceof UnsafeStageException);
        $h->assertThrows(static fn () => (new Differ())->compare($f['stage']), 'symbolic link');
    });

    $h->run('a symbolic link to a directory is refused too', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $other = $h->tempDir('elsewhere');
        file_put_contents($other . '/a.php', 'x');

        if (!@symlink($other, $f['dir'] . '/linked')) {
            $h->assertTrue(true, 'cannot create symlinks here; skipped');

            return;
        }

        $h->assertThrows(static fn () => $f['stage']->files(), 'symbolic link');
    });

    $h->run('a hard link in the stage stops the change', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $target = $h->tempDir('secret') . '/token.txt';
        file_put_contents($target, 'private');

        if (!@link($target, $f['dir'] . '/page.php')) {
            $h->assertTrue(true, 'cannot create hard links here; skipped');

            return;
        }

        $e = $h->assertThrows(static fn () => $f['stage']->files(), 'hard link');
        $h->assertTrue($e instanceof UnsafeStageException);
    });

    // ------------------------------------------------------------------------ add --

    $h->run('staging refuses dot-dot and empty segments and stays inside the stage', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/ok.php', "<?php\n");

        foreach (['../escape.php', 'a/../../escape.php', 'a//b.php', 'dir/', ':x.php', '-x.php', "a\0b.php"] as $bad) {
            $h->assertFalse($f['stage']->add($bad)->allowed, 'Must refuse: ' . json_encode($bad));
        }

        $h->assertFalse(is_file(dirname($f['dir']) . '/escape.php'));
        $h->assertTrue($f['stage']->add('ok.php')->allowed);
        $h->assertTrue(is_file($f['dir'] . '/ok.php'));
    });

    // --------------------------------------------------------------- binary handling --

    $h->run('binary is decided by extension, not by a NUL byte', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['dir'] . '/logo.png', "\x89PNG\0\0data");
        $h->writeFile($f['dir'] . '/page.php', "<?php\n\0echo 'hi';\n");

        $diffs = (new Differ())->compare($f['stage']);
        $byPath = [];
        foreach ($diffs as $diff) {
            $byPath[$diff->path] = $diff;
        }

        $h->assertTrue($byPath['logo.png']->isBinary);
        $h->assertFalse($byPath['page.php']->isBinary, 'A NUL byte must not hide a PHP file from review.');
        $h->assertTrue($byPath['page.php']->containsNul);
        $h->assertContains("\xE2\x90\x80", $byPath['page.php']->unified, 'The NUL must be shown.');
        $h->assertContains("echo 'hi'", $byPath['page.php']->unified);
    });

    $h->run('the secret scan sees a token in a file with a NUL byte and in a binary file', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $token = 'sk-ant-oat01-' . str_repeat('q', 40);
        $h->writeFile($f['dir'] . '/page.php', "<?php\n\0// " . $token . "\n");
        $h->writeFile($f['dir'] . '/image.png', "\x89PNG\0\0" . $token);

        $findings = (new SecretScanner())->scanDiffs((new Differ())->compare($f['stage']));
        $paths = array_column($findings, 'path');

        $h->assertTrue(in_array('page.php', $paths, true), 'NUL-bearing PHP file must be scanned.');
        $h->assertTrue(in_array('image.png', $paths, true), 'Binary file must be scanned too.');
    });

    $h->run('the removed side of a diff is scanned', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $token = 'sk-ant-oat01-' . str_repeat('q', 40);
        $h->writeFile($f['site'] . '/a.php', "<?php\n// " . $token . "\n\$x = 1;\n");
        $f['stage']->add('a.php');
        file_put_contents($f['dir'] . '/a.php', "<?php\n\$x = 2;\n");

        $findings = (new SecretScanner())->scanDiffs((new Differ())->compare($f['stage']));

        $h->assertCount(1, $findings);
        $h->assertSame('removed', $findings[0]['side']);
    });

    $h->run('code with NUL bytes is refused at apply time, a text file is not', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $h->writeFile($f['dir'] . '/notes.txt', "a\0b\n");
        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $applied = $applier->apply((new Differ())->compare($f['stage']), 'Notes', 'Test', 'test@localhost');
        $h->assertSame(['notes.txt'], $applied['written']);

        foreach (['x.php', 'x.xml', 'x.html', 'x.svg', 'x.sh', 'x.js'] as $name) {
            $h->writeFile($f['dir'] . '/' . $name, "x\0y\n");
        }
        @unlink($f['dir'] . '/notes.txt');

        foreach ((new Differ())->compare($f['stage']) as $diff) {
            $h->assertThrows(
                static fn () => $applier->apply([$diff], 'Code', 'Test', 'test@localhost'),
                'NUL bytes',
                $diff->path
            );
        }
    });

    // ------------------------------------------------------------------ truncation --

    $h->run('a diff cut at 256 KB is scanned whole and refused at apply time', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $old = '';
        $new = '';
        for ($i = 0; $i < 12000; $i++) {
            $old .= 'old line number ' . $i . " with padding text\n";
            $new .= 'new line number ' . $i . " with padding text\n";
        }
        $new .= '// sk-ant-oat01-' . str_repeat('z', 40) . "\n";

        $h->writeFile($f['site'] . '/big.php', $old);
        $f['git']->commit('big', 'Test', 'test@localhost', ['big.php']);
        $f['stage']->add('big.php');
        file_put_contents($f['dir'] . '/big.php', $new);

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertTrue($diffs[0]->truncated);
        $h->assertNotContains('sk-ant', $diffs[0]->unified, 'The secret is past the cut, so the person cannot see it.');
        $h->assertCount(1, (new SecretScanner())->scanDiffs($diffs), 'The scan runs before the cut.');

        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $h->assertThrows(
            static fn () => $applier->apply($diffs, 'Big', 'Test', 'test@localhost'),
            'too long to show in full'
        );
        $h->assertSame($old, (string) file_get_contents($f['site'] . '/big.php'));
    });

    // ----------------------------------------------------------------- fingerprint --

    $h->run('the fingerprint changes when the reviewed content changes and not with order', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['dir'] . '/a.php', "<?php\n// a\n");
        $h->writeFile($f['dir'] . '/b.php', "<?php\n// b\n");

        $diffs = (new Differ())->compare($f['stage']);
        $first = Differ::fingerprint($diffs);

        $h->assertSame($first, Differ::fingerprint(array_reverse($diffs)), 'Order must not matter.');
        $h->assertSame($first, Differ::fingerprint((new Differ())->compare($f['stage'])));

        file_put_contents($f['dir'] . '/b.php', "<?php\n// b changed after review\n");

        $h->assertNotSame($first, Differ::fingerprint((new Differ())->compare($f['stage'])));
    });

    // ---------------------------------------------------------------------- applier --

    $h->run('apply names the path when the live file changed since review', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'proposed';\n");
        $f['stage']->add('fresh.php');
        file_put_contents($f['dir'] . '/fresh.php', "<?php\n");
        $diffs = (new Differ())->compare($f['stage']);
        $reviewed = [
            'index.php' => hash('sha256', "<?php\necho 'home';\n"),
            'fresh.php' => null,
        ];

        file_put_contents($f['site'] . '/index.php', "<?php\necho 'edited by hand';\n");
        file_put_contents($f['site'] . '/fresh.php', "somebody created this\n");

        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $e = $h->assertThrows(
            static fn () => $applier->apply($diffs, 'x', 'Test', 'test@localhost', $reviewed),
            'index.php'
        );

        $h->assertTrue($e instanceof ConflictException);
        $h->assertSame(['fresh.php', 'index.php'], (function () use ($e): array {
            $paths = $e->paths;
            sort($paths);

            return $paths;
        })());
        $h->assertSame("<?php\necho 'edited by hand';\n", (string) file_get_contents($f['site'] . '/index.php'));
    });

    $h->run('the dry run refuses a directory in the way, an ignored path and a file in place of a folder', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $h->writeFile($f['dir'] . '/index.php', "<?php\necho 'first';\n");
        $first = (new Differ())->compare($f['stage']);
        $original = (string) file_get_contents($f['site'] . '/index.php');

        // A directory where the change expects a file.
        @mkdir($f['site'] . '/page.php', 0755, true);
        $h->writeFile($f['dir'] . '/page.php', "<?php\n");
        $h->assertThrows(
            static fn () => $applier->apply(array_merge($first, (new Differ())->compare($f['stage'])), 'x', 'Test', 'test@localhost'),
            'page.php'
        );
        $h->assertSame($original, (string) file_get_contents($f['site'] . '/index.php'), 'Nothing written before the refusal.');
        @rmdir($f['site'] . '/page.php');
        @unlink($f['dir'] . '/page.php');

        // A file where the change expects a folder.
        $h->writeFile($f['site'] . '/inc', 'i am a file');
        $h->writeFile($f['dir'] . '/inc/deep.php', "<?php\n");
        $h->assertThrows(
            static fn () => $applier->apply((new Differ())->compare($f['stage']), 'x', 'Test', 'test@localhost'),
            'in the way'
        );
        $h->assertSame($original, (string) file_get_contents($f['site'] . '/index.php'));
        @unlink($f['site'] . '/inc');
        @unlink($f['dir'] . '/inc/deep.php');
        @rmdir($f['dir'] . '/inc');

        // An ignore rule.
        file_put_contents($f['site'] . '/.gitignore', "\n/skipped.php\n", FILE_APPEND);
        $h->writeFile($f['dir'] . '/skipped.php', "<?php\n");
        $h->assertThrows(
            static fn () => $applier->apply((new Differ())->compare($f['stage']), 'x', 'Test', 'test@localhost'),
            'ignore rule'
        );
        $h->assertSame($original, (string) file_get_contents($f['site'] . '/index.php'));
    });

    $h->run('a failed commit puts every written file back', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'changed';\n");
        $h->writeFile($f['dir'] . '/new/created.php', "<?php\n");
        $h->writeFile($f['dir'] . '/.wgl/deletions', "gone.php\n");
        $h->writeFile($f['site'] . '/gone.php', "<?php\necho 'bye';\n");
        // PHP turns the array key '404' into a number, which must not stop the rollback half way.
        $h->writeFile($f['site'] . '/404', "Not here\n");
        $h->writeFile($f['dir'] . '/404', "Not found\n");
        $f['git']->commit('add gone', 'Test', 'test@localhost', ['gone.php', '404']);
        $before = (string) file_get_contents($f['site'] . '/index.php');

        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());

        // An empty author name makes `git commit` fail, after every file has been written.
        $h->assertThrows(
            static fn () => $applier->apply((new Differ())->compare($f['stage']), 'x', '', ''),
            'git'
        );

        $h->assertSame($before, (string) file_get_contents($f['site'] . '/index.php'));
        $h->assertTrue(is_file($f['site'] . '/gone.php'), 'A deleted file must come back.');
        $h->assertSame("Not here\n", (string) file_get_contents($f['site'] . '/404'));
        $h->assertFalse(is_file($f['site'] . '/new/created.php'));
        $h->assertFalse(is_dir($f['site'] . '/new'), 'A folder the apply made must go too.');
        $h->assertSame([], $f['git']->dirtyPaths(), 'The index must match the tree again.');
    });

    $h->run('a file that changes between the check and the write is not written over', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'changed';\n");
        $before = (string) file_get_contents($f['site'] . '/index.php');
        $diff = (new Differ())->compare($f['stage'])[0];

        // The same file twice stands for the edit over SFTP: by its second turn it is not as checked.
        $h->assertThrows(
            static fn () => (new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp()))->apply([$diff, $diff], 'x', 'Test', 'test@localhost'),
            'was changed on the site while this was being published'
        );
        $h->assertSame($before, (string) file_get_contents($f['site'] . '/index.php'));
        $h->assertSame([], $f['git']->dirtyPaths());
    });

    $h->run('the applier hands back platform commands and does not run them', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'x';\n");
        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $result = $applier->apply((new Differ())->compare($f['stage']), 'x', 'Test', 'test@localhost');

        $h->assertSame([], $result['after']);

        foreach (['Applier', 'Reverter'] as $class) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Change/' . $class . '.php');
            $h->assertNotContains('proc_open', $source, $class . ' must not start processes.');
        }
    });

    // ---------------------------------------------------------------------- reverter --

    $h->run('an undo is refused when the file is no longer what the change left', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'change';\n");
        $applier = new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp());
        $applied = $applier->apply((new Differ())->compare($f['stage']), 'x', 'Test', 'test@localhost');

        // A later change to the same file, committed.
        file_put_contents($f['site'] . '/index.php', "<?php\necho 'later work';\n");
        $f['git']->commit('later', 'Test', 'test@localhost', ['index.php']);

        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());
        $e = $h->assertThrows(
            static fn () => $reverter->revert($applied['commit'], $applied['parent'], ['index.php'], 'x', 'Test', 'test@localhost'),
            'index.php'
        );

        $h->assertTrue($e instanceof ConflictException);
        $h->assertContains('later work', (string) file_get_contents($f['site'] . '/index.php'));

        // The recorded hash is honoured when the caller passes one.
        $h->assertThrows(
            static fn () => $reverter->revert(
                $applied['commit'],
                $applied['parent'],
                ['index.php'],
                'x',
                'Test',
                'test@localhost',
                ['index.php' => hash('sha256', 'something else')]
            ),
            'index.php'
        );
    });

    $h->run('an undo that stops half way puts every file back', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f['stage']->add('index.php');
        file_put_contents($f['dir'] . '/index.php', "<?php\necho 'change';\n");
        $h->writeFile($f['dir'] . '/new.php', "<?php\necho 'new';\n");
        $applied = (new Applier($f['stage'], $f['deny'], $f['git'], new PlainPhp()))
            ->apply((new Differ())->compare($f['stage']), 'x', 'Test', 'test@localhost');

        // An empty author name makes `git commit` fail, after every file has been written.
        $h->assertThrows(
            static fn () => (new Reverter($f['git'], $f['deny'], new PlainPhp()))
                ->revert($applied['commit'], $applied['parent'], ['index.php', 'new.php'], 'x', '', ''),
            'git'
        );
        $h->assertSame("<?php\necho 'change';\n", (string) file_get_contents($f['site'] . '/index.php'));
        $h->assertSame("<?php\necho 'new';\n", (string) file_get_contents($f['site'] . '/new.php'));
        $h->assertSame([], $f['git']->dirtyPaths(), 'The index must match the tree again.');
        $h->assertSame($applied['commit'], $f['git']->headCommit());
    });

    $h->run('what could not be put back is said to have stopped part of the way', function (Harness $h): void {
        $left = Webgentic\Local\Change\LeftChangedException::after(new RuntimeException('The disk is full.'), ['a.php', 'b.css']);
        $said = Webgentic\Local\Bridge\UserFacingException::from($left, []);
        $h->assertSame('The disk is full. These files could not be put back, so check them on the website: a.php, b.css.', $said->getMessage());
        $h->assertSame(Webgentic\Local\Bridge\UserFacingException::PART_WAY, $said->getCode());
        $h->assertSame(0, Webgentic\Local\Bridge\UserFacingException::from(new RuntimeException('x'), [])->getCode());
    });

    $h->run('a git failure never reads as the file being new', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $head = (string) $f['git']->headCommit();

        $h->assertNull($f['git']->fileAt($head, 'does-not-exist.php'), 'Absent is a clean null.');
        $h->assertContains('home', (string) $f['git']->fileAt($head, 'index.php'));
        $h->assertThrows(static fn () => $f['git']->fileAt(str_repeat('0', 40), 'index.php'), 'git');
        $h->assertThrows(static fn () => $f['git']->fileAt('not-a-revision', 'index.php'), 'git');

        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());
        $h->assertThrows(
            static fn () => $reverter->revert($head, str_repeat('0', 40), ['index.php'], 'x', 'Test', 'test@localhost', ['index.php' => hash('sha256', "<?php\necho 'home';\n")]),
            'git'
        );
        $h->assertTrue(is_file($f['site'] . '/index.php'), 'The live file must survive a git failure.');
    });

    // -------------------------------------------------------------------------- git --

    $h->run('a repository above the application root is not adopted', function (Harness $h): void {
        if (!Git::isAvailable()) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $outer = $h->tempDir('outer');
        $inner = $outer . '/site';
        mkdir($inner, 0700);
        file_put_contents($inner . '/index.php', "<?php\n");

        $outerGit = new Git($outer);
        $outerGit->initialise([], 'Test', 'test@localhost');

        $innerGit = new Git($inner);
        $h->assertFalse($innerGit->isRepository(), 'The top level is the parent, not the application root.');
        $h->assertTrue($outerGit->isRepository());

        $innerGit->initialise([], 'Test', 'test@localhost');

        $h->assertTrue($innerGit->isRepository(), 'After its own init the root is its own top level.');
    });

    $h->run('git runs with no hooks, literal pathspecs and a private home', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $empty = $h->tempDir('githome');
        $git = new Git($f['site'], $empty);

        $hooks = trim($git->run(['rev-parse', '--git-path', 'hooks'])['stdout']);
        $h->assertSame(
            DenyList::normalise($empty),
            DenyList::normalise($hooks),
            'core.hooksPath must point at the empty private directory.'
        );

        $h->assertSame('', $git->run(['ls-files', '-z', '--', '*.php'])['stdout'], 'A glob must not expand.');
        $h->assertContains('index.php', $git->run(['ls-files', '-z', '--', 'index.php'])['stdout']);

        // The default private directory is created and removed with the object.
        $own = new Git($f['site']);
        $path = trim($own->run(['rev-parse', '--git-path', 'hooks'])['stdout']);
        $h->assertTrue(is_dir($path));
        $h->assertContains('wgl-git-', $path);
        unset($own);
        $h->assertFalse(is_dir($path), 'The private directory must not be left behind.');
    });

    $h->run('git refuses file names that start with a dash or a colon', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        foreach (['-rf', ':(top)index.php', 'sub/:magic', '../up.php'] as $bad) {
            $h->assertThrows(
                static fn () => $f['git']->commit('x', 'Test', 'test@localhost', [$bad]),
                'misread',
                $bad
            );
        }

        $h->assertThrows(static fn () => $f['git']->untrack(['-x']), 'misread');
    });

    // --------------------------------------------------------------- secret scanner --

    $h->run('a token split across lines is caught', function (Harness $h): void {
        $token = 'sk-ant-oat01-' . str_repeat('a', 40);
        $split = substr($token, 0, 20) . "\n" . substr($token, 20);

        $h->assertCount(0, (new SecretScanner())->scanText(substr($token, 0, 20) . ' and ' . substr($token, 20)));
        $h->assertTrue(in_array('anthropic-oauth-token', (new SecretScanner())->scanText($split), true));
        $h->assertTrue(in_array('anthropic-oauth-token', (new SecretScanner())->scanText(str_replace("\n", "\r\n", $split)), true));
    });

    $h->run('base64 and hex encoded tokens are caught', function (Harness $h): void {
        $token = 'sk-ant-oat01-' . str_repeat('b', 40);
        $scanner = new SecretScanner();

        $h->assertTrue(
            in_array('anthropic-oauth-token', $scanner->scanText('$x = "' . base64_encode($token) . '";'), true),
            'base64'
        );
        $h->assertTrue(
            in_array('anthropic-oauth-token', $scanner->scanText("'" . bin2hex($token) . "'"), true),
            'hex'
        );
        $h->assertTrue(
            in_array('anthropic-oauth-token', $scanner->scanText(chunk_split(base64_encode($token), 20)), true),
            'base64 broken over several lines'
        );
        $h->assertCount(0, $scanner->scanText('wp-content/themes/twentytwentyfive/assets/images/hero-banner-large.jpg'));
    });

    $h->run('the scanner says plainly that it is a tripwire', function (Harness $h): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Change/SecretScanner.php');
        // The class documentation must not oversell it: the scanner catches accidents, it
        // does not stop a determined leak.
        $h->assertTrue(stripos($source, 'only catches accidents') !== false, 'The SecretScanner docblock must say it only catches accidents.');
    });
};
