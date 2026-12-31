<?php

declare(strict_types=1);

use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    /** @return array{stage: Stage, site: string, dir: string} */
    $makeStage = static function (Harness $h): array {
        $site = $h->tempDir('site');
        $dir = $h->tempDir('stage');
        $stage = new Stage($dir, $site, DenyList::forInstall(new PlainPhp(), $site, []));
        $stage->create();

        return ['stage' => $stage, 'site' => $site, 'dir' => $dir];
    };

    $h->run('an unchanged file produces no diff at all', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/page.php', "<?php\necho 'hello';\n");
        $f['stage']->add('page.php');

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(0, $diffs, 'Staging a file and changing nothing must be a no-op.');
    });

    $h->run('CRLF content round-trips as a no-op', function (Harness $h) use ($makeStage): void {
        // Splitting content on newlines and rejoining it would turn CRLF into LF and report
        // an untouched file as changed. Magento's own seeded cms_page rows use CRLF, so this
        // is common on a real shop.
        $f = $makeStage($h);
        $crlf = "<?php\r\n// a comment\r\necho 'hello';\r\n";
        $h->writeFile($f['site'] . '/page.php', $crlf);
        $f['stage']->add('page.php');

        $h->assertSame(
            $crlf,
            (string) file_get_contents($f['dir'] . '/page.php'),
            'Staging must copy bytes, not lines.'
        );
        $h->assertCount(0, (new Differ())->compare($f['stage']), 'No change means no diff.');
    });

    $h->run('changing a CRLF file to LF shows as a change', function (Harness $h) use ($makeStage): void {
        // The reverse case: changing line endings changes the bytes on disk, so the diff must
        // show it.
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/page.php', "a\r\nb\r\n");
        $f['stage']->add('page.php');
        file_put_contents($f['dir'] . '/page.php', "a\nb\n");

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertSame(FileDiff::MODIFY, $diffs[0]->operation);
    });

    $h->run('a one-line edit is a one-line diff', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile(
            $f['site'] . '/header.php',
            "<header>\n  <h1>Old headline</h1>\n  <p>Tagline</p>\n</header>\n"
        );
        $f['stage']->add('header.php');
        file_put_contents(
            $f['dir'] . '/header.php',
            "<header>\n  <h1>New headline</h1>\n  <p>Tagline</p>\n</header>\n"
        );

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertSame(1, $diffs[0]->linesAdded, 'One line added.');
        $h->assertSame(1, $diffs[0]->linesRemoved, 'One line removed.');
        $h->assertContains('-  <h1>Old headline</h1>', $diffs[0]->unified);
        $h->assertContains('+  <h1>New headline</h1>', $diffs[0]->unified);
        // The unchanged lines are context, not changes.
        $h->assertContains(' <header>', $diffs[0]->unified);
    });

    $h->run('a new file is an addition', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $f['stage']->add('new-page.php');
        file_put_contents($f['dir'] . '/new-page.php', "<?php\necho 'new';\n");

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertSame(FileDiff::ADD, $diffs[0]->operation);
        $h->assertNull($diffs[0]->beforeSha, 'There is no before for a new file.');
        $h->assertSame(2, $diffs[0]->linesAdded);
    });

    $h->run('a marked deletion is a deletion', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/old.php', "<?php\n// going\n");
        $f['stage']->markDeleted('old.php');

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertSame(FileDiff::DELETE, $diffs[0]->operation);
        $h->assertNull($diffs[0]->afterSha);
    });

    $h->run('an empty staged file is a new empty file, not a deletion', function (Harness $h) use ($makeStage): void {
        // A deletion is never inferred from an empty file. Otherwise "empty this file" could
        // not be expressed, so deletions are explicit.
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/x.php', "content\n");
        $f['stage']->add('x.php');
        file_put_contents($f['dir'] . '/x.php', '');

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertSame(FileDiff::MODIFY, $diffs[0]->operation, 'Truncating is a modification.');
    });

    $h->run('a binary file is reported rather than diffed', function (Harness $h) use ($makeStage): void {
        $f = $makeStage($h);
        $h->writeFile($f['site'] . '/logo.png', "\x89PNG\r\n\x1a\n" . str_repeat("\0\x01", 100));
        $f['stage']->add('logo.png');
        file_put_contents($f['dir'] . '/logo.png', "\x89PNG\r\n\x1a\n" . str_repeat("\0\x02", 100));

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertCount(1, $diffs);
        $h->assertTrue($diffs[0]->isBinary);
        $h->assertContains('Binary file', $diffs[0]->unified);
    });

    $h->run('the shas identify the exact bytes', function (Harness $h) use ($makeStage): void {
        // The applier compares beforeSha with the live file at approval time, so these must
        // be hashes of the exact bytes, not of a normalised copy.
        $f = $makeStage($h);
        $before = "line one\r\n";
        $after = "line two\r\n";
        $h->writeFile($f['site'] . '/a.txt', $before);
        $f['stage']->add('a.txt');
        file_put_contents($f['dir'] . '/a.txt', $after);

        $diffs = (new Differ())->compare($f['stage']);

        $h->assertSame(hash('sha256', $before), $diffs[0]->beforeSha);
        $h->assertSame(hash('sha256', $after), $diffs[0]->afterSha);
    });

    $h->run('splitKeepingEndings reassembles the original bytes', function (Harness $h): void {
        foreach (
            [
                "a\nb\n",
                "a\r\nb\r\n",
                "a\rb\r",
                "no trailing newline",
                "mixed\r\nendings\nhere\r",
                '',
            ] as $text
        ) {
            $h->assertSame(
                $text,
                implode('', Differ::splitKeepingEndings($text)),
                'Splitting and rejoining must be lossless.'
            );
        }
    });
};
