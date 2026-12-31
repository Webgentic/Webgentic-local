<?php

declare(strict_types=1);

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\Reverter;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\Git;

/**
 * The full change cycle with no Claude subscription and no network: stage, diff, approve,
 * commit, undo.
 *
 * The out-of-band edit cases matter most. Someone may edit a live file over SSH or SFTP and
 * not commit it, and neither an approval nor an undo of another change may discard that edit.
 */

return static function (Harness $h): void {
    /**
     * A site with a git repository and a baseline commit.
     *
     * @return array{site: string, git: Git, deny: DenyList}|null Null when git is absent.
     */
    $makeSite = static function (Harness $h): ?array {
        if (!Git::isAvailable()) {
            return null;
        }

        $site = $h->tempDir('site');
        $h->writeFile($site . '/index.php', "<?php\n\$title = 'Welcome';\necho \$title;\n");
        $h->writeFile($site . '/about.php', "<?php\necho 'About us';\n");

        $git = new Git($site);
        $git->initialise((new PlainPhp())->ignorePaths(), 'Test', 'test@localhost');

        return [
            'site' => $site,
            'git' => $git,
            'deny' => DenyList::forInstall(new PlainPhp(), $site, []),
        ];
    };

    $h->run('a proposal does not touch the live site', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $before = (string) file_get_contents($f['site'] . '/index.php');

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents(
            $stage->stagedPath('index.php'),
            "<?php\n\$title = 'Welcome to our shop';\necho \$title;\n"
        );

        $diffs = (new Differ())->compare($stage);

        $h->assertCount(1, $diffs, 'The diff exists.');
        $h->assertSame(
            $before,
            (string) file_get_contents($f['site'] . '/index.php'),
            'THE live file must be byte-identical: a proposal is not a change.'
        );
        $h->assertCount(0, $f['git']->dirtyPaths(), 'The working tree must be clean.');
    });

    $h->run('rejecting a proposal leaves nothing behind', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $dir = $h->tempDir('stage');
        $stage = new Stage($dir, $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n// rejected\n");

        $stage->destroy();

        $h->assertFalse(is_dir($dir), 'The stage is gone.');
        $h->assertContains(
            "\$title = 'Welcome';",
            (string) file_get_contents($f['site'] . '/index.php'),
            'The live file was never touched, so there is nothing to undo.'
        );
    });

    $h->run('approving writes the file and commits exactly those paths', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents(
            $stage->stagedPath('index.php'),
            "<?php\n\$title = 'Welcome to our shop';\necho \$title;\n"
        );

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $result = $applier->apply(
            (new Differ())->compare($stage),
            'Changed the homepage headline',
            'Test',
            'test@localhost'
        );

        $h->assertContains(
            'Welcome to our shop',
            (string) file_get_contents($f['site'] . '/index.php'),
            'The change is live.'
        );
        $h->assertSame(['index.php'], $result['written']);
        $h->assertSame(['index.php'], $f['git']->filesInCommit($result['commit']));
        $h->assertCount(0, $f['git']->dirtyPaths(), 'Nothing is left uncommitted.');
    });

    $h->run('AN OUT-OF-BAND EDIT SURVIVES AN APPROVAL OF ANOTHER FILE', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        // Someone edits about.php over SFTP while a proposal for index.php is waiting.
        $sftpEdit = "<?php\necho 'About us -- edited over SFTP, never committed';\n";
        file_put_contents($f['site'] . '/about.php', $sftpEdit);

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'New';\necho \$title;\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $result = $applier->apply((new Differ())->compare($stage), 'Headline', 'Test', 'test@localhost');

        $h->assertSame(
            $sftpEdit,
            (string) file_get_contents($f['site'] . '/about.php'),
            'The uncommitted SFTP edit must be byte-identical after the approval.'
        );
        $h->assertSame(
            ['index.php'],
            $f['git']->filesInCommit($result['commit']),
            'The commit must not sweep in the other file. `git commit -a` would have.'
        );
        $h->assertTrue(
            array_key_exists('about.php', $f['git']->dirtyPaths()),
            'The SFTP edit is still uncommitted, which is where its author left it.'
        );
    });

    $h->run('AN OUT-OF-BAND EDIT SURVIVES AN UNDO OF ANOTHER FILE', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        // Apply a change to index.php.
        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'Changed';\necho \$title;\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $applied = $applier->apply((new Differ())->compare($stage), 'Headline', 'Test', 'test@localhost');

        // Now someone edits a different file over SFTP and does not commit it.
        $sftpEdit = "<?php\necho 'About us -- edited after the change went live';\n";
        file_put_contents($f['site'] . '/about.php', $sftpEdit);

        // Undo the index.php change. A plain `git revert` would overwrite about.php.
        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());
        $reverter->revert(
            $applied['commit'],
            $applied['parent'],
            ['index.php'],
            'Headline',
            'Test',
            'test@localhost'
        );

        $h->assertContains(
            "\$title = 'Welcome';",
            (string) file_get_contents($f['site'] . '/index.php'),
            'The undone file is back to its previous content.'
        );
        $h->assertSame(
            $sftpEdit,
            (string) file_get_contents($f['site'] . '/about.php'),
            'THE 2026-06-12 DEFECT: the uncommitted edit must still be there.'
        );
    });

    $h->run('an undo that would overwrite an uncommitted edit is REFUSED and names the file', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'Changed';\necho \$title;\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $applied = $applier->apply((new Differ())->compare($stage), 'Headline', 'Test', 'test@localhost');

        // Someone edits the same file over SFTP after the change went live, so the undo and
        // their edit conflict. The undo must stop and name the file. Overwriting the edit
        // would lose it, and keeping the edit would leave the undo half done.
        $theirEdit = "<?php\n\$title = 'Their own wording';\necho \$title;\n";
        file_put_contents($f['site'] . '/index.php', $theirEdit);

        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());

        $thrown = $h->assertThrows(
            static fn () => $reverter->revert(
                $applied['commit'],
                $applied['parent'],
                ['index.php'],
                'Headline',
                'Test',
                'test@localhost'
            ),
            'edited outside Webgentic'
        );

        $h->assertTrue($thrown instanceof ConflictException);
        $h->assertContains('index.php', $thrown->getMessage(), 'The message must name the file.');
        $h->assertSame(
            $theirEdit,
            (string) file_get_contents($f['site'] . '/index.php'),
            'Nothing may be altered by a refused undo.'
        );
    });

    $h->run('applying is refused when the live file moved after the proposal', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'Proposed';\necho \$title;\n");
        $diffs = (new Differ())->compare($stage);

        // The same conflict before approval: someone edits the file while the proposal is
        // waiting. Applying would overwrite their edit.
        $theirEdit = "<?php\n\$title = 'Edited while you were reading the diff';\necho \$title;\n";
        file_put_contents($f['site'] . '/index.php', $theirEdit);

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());

        $h->assertThrows(
            static fn () => $applier->apply($diffs, 'Headline', 'Test', 'test@localhost'),
            'changed on the site after this was proposed'
        );
        $h->assertSame(
            $theirEdit,
            (string) file_get_contents($f['site'] . '/index.php'),
            'A refused apply must change nothing.'
        );
    });

    $h->run('nothing is written when any path in the proposal fails its check', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        // A partial apply would leave the site half changed, so every path is checked before
        // anything is written.
        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'First';\n");

        // Add a second file to the diff by hand, bypassing Stage::add, so that the applier
        // finds a missing staged file part way down the list.
        $diffs = (new Differ())->compare($stage);
        $diffs[] = new \Webgentic\Local\Change\FileDiff(
            'second.php',
            \Webgentic\Local\Change\FileDiff::ADD,
            null,
            'deadbeef',
            1,
            0,
            "+<?php\n"
        );

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());

        $h->assertThrows(
            static fn () => $applier->apply($diffs, 'Two files', 'Test', 'test@localhost'),
            'Staged file is missing'
        );
        $h->assertContains(
            "\$title = 'Welcome';",
            (string) file_get_contents($f['site'] . '/index.php'),
            'The first file must be untouched: the check runs before any write.'
        );
    });

    $h->run('undoing a change that created a file deletes it', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('contact.php');
        file_put_contents($stage->stagedPath('contact.php'), "<?php\necho 'Contact';\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $applied = $applier->apply((new Differ())->compare($stage), 'Add contact page', 'Test', 'test@localhost');

        $h->assertTrue(is_file($f['site'] . '/contact.php'));

        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());
        $result = $reverter->revert(
            $applied['commit'],
            $applied['parent'],
            ['contact.php'],
            'Add contact page',
            'Test',
            'test@localhost'
        );

        $h->assertFalse(is_file($f['site'] . '/contact.php'), 'Undoing an addition removes the file.');
        $h->assertSame(['contact.php'], $result['deleted']);
    });

    $h->run('an undo restores from the recorded parent, not from the current HEAD', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        // Three successive changes, then an undo of the first. The undo must restore what was
        // there before the first change, not the content of the second, so the parent commit
        // is recorded when a change is applied.
        $applied = [];

        foreach (['One', 'Two', 'Three'] as $version) {
            $stage = new Stage($h->tempDir('stage-' . $version), $f['site'], $f['deny']);
            $stage->create();
            $stage->add('index.php');
            file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = '" . $version . "';\n");

            $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
            $applied[$version] = $applier->apply(
                (new Differ())->compare($stage),
                'Set to ' . $version,
                'Test',
                'test@localhost'
            );
        }

        $reverter = new Reverter($f['git'], $f['deny'], new PlainPhp());

        // Undoing the first change while two later ones touch the same file would discard
        // them, so the undo is refused and the file is left alone.
        $h->assertThrows(
            static fn () => $reverter->revert(
                $applied['One']['commit'],
                $applied['One']['parent'],
                ['index.php'],
                'Set to One',
                'Test',
                'test@localhost'
            ),
            'edited outside Webgentic'
        );

        // Undone newest first, each change restores what was there before it was applied.
        foreach (['Three', 'Two', 'One'] as $version) {
            $reverter->revert(
                $applied[$version]['commit'],
                $applied[$version]['parent'],
                ['index.php'],
                'Set to ' . $version,
                'Test',
                'test@localhost'
            );
        }

        $h->assertContains(
            "\$title = 'Welcome';",
            (string) file_get_contents($f['site'] . '/index.php'),
            'Undoing the first change restores the original, not the second change.'
        );
    });
    $h->run('an approval preserves the file mode', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null || DIRECTORY_SEPARATOR === '\\') {
            $h->assertTrue(true, 'POSIX modes only; skipped');

            return;
        }

        // An atomic write creates a new file, which gets default permissions unless the code
        // copies the original mode across. This checks that the mode is kept.
        chmod($f['site'] . '/index.php', 0640);

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'Mode';\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $applier->apply((new Differ())->compare($stage), 'Mode test', 'Test', 'test@localhost');

        $h->assertSame(
            '0640',
            substr(sprintf('%o', fileperms($f['site'] . '/index.php') | 0), -4),
            'The mode must survive the write.'
        );
    });

    $h->run('no temp file is left behind by an atomic write', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $stage = new Stage($h->tempDir('stage'), $f['site'], $f['deny']);
        $stage->create();
        $stage->add('index.php');
        file_put_contents($stage->stagedPath('index.php'), "<?php\n\$title = 'Clean';\n");

        $applier = new Applier($stage, $f['deny'], $f['git'], new PlainPhp());
        $applier->apply((new Differ())->compare($stage), 'Clean', 'Test', 'test@localhost');

        $leftovers = glob($f['site'] . '/.wgl-tmp-*') ?: [];

        $h->assertCount(0, $leftovers, 'A temp file in a document root is a served file.');
    });

    $h->run('the baseline commit means the oldest revision describes the site', function (Harness $h) use ($makeSite): void {
        $f = $makeSite($h);

        if ($f === null) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        // Without a baseline commit, the oldest revision would not describe the site, and an
        // undo of the first change would restore nothing yet report success.
        $h->assertTrue($f['git']->hasCommits());

        $head = $f['git']->headCommit();
        $h->assertNotNull($head);
        $h->assertContains(
            "\$title = 'Welcome';",
            (string) $f['git']->fileAt((string) $head, 'index.php'),
            'The baseline must contain the real content of the site.'
        );
    });
};
