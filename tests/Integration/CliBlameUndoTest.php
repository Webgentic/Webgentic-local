<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Blame;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/*
 * `wgl undo`: the emergency Undo from the server's shell, through the same verb as the button.
 * `wgl blame`: which change wrote each line of a file.
 */
return static function (Harness $h): void {
    $css = F::CSS;

    /** @return array{0: array<string, mixed>, 1: callable} the fixture and a runner for wgl */
    $setup = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-cli-undo');
        $f = F::make($h, ['database_path' => $dir . '/wgl.sqlite']);
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($f['app']->config()->all(), true) . ';');

        $run = static function (string $command, array $args, string $stdin = '') use ($config, $dir): array {
            file_put_contents($dir . '/stdin', $stdin);
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', $command, '--config', $config], $args),
                [0 => ['file', $dir . '/stdin', 'r'], 1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                $pipes
            );

            return [proc_close($process), (string) file_get_contents($dir . '/stdout'), (string) file_get_contents($dir . '/stderr')];
        };

        return [$f, $run];
    };

    $publish = static function (array $f, array $files, string $summary) {
        $id = F::waiting($f, $f['owner'], $files, 'Do it.', $summary);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);

        return $id;
    };

    $h->run('UNDO: a published change is put back, as the person who asked, with the command line in the audit', function (Harness $h) use ($setup, $publish, $css): void {
        [$f, $run] = $setup($h);
        $id = $publish($f, [$css => "h1 { color: red; }\n"], 'Make headings red');
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        [$code, $out] = $run('undo', [(string) $id], "n\n");
        $h->assertSame(1, $code, 'Answering no changes nothing.');
        $h->assertContains('Undo it? [y/N]', $out);
        $h->assertContains($css, $out);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        [$code, $out, $err] = $run('undo', [(string) $id], "y\n");
        $h->assertSame(0, $code, $err);
        $h->assertContains('is undone', $out);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame('reverted', (string) $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status']);
        $audit = $f['db']->selectOne("SELECT actor, ip FROM audit WHERE action = 'change.reverted' ORDER BY id DESC LIMIT 1");
        $h->assertSame('owner@example.test', $audit['actor'] ?? null);
        $h->assertSame('command line', $audit['ip'] ?? null);
        $h->assertSame(3, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM sessions')['n'], 'The one-call session is gone.');
    });

    $h->run('UNDO: --last takes the latest published change that is not an Undo, and --yes skips the question', function (Harness $h) use ($setup, $publish, $css): void {
        [$f, $run] = $setup($h);
        $first = $publish($f, [$css => "h1 { color: red; }\n"], 'First');
        $second = $publish($f, ['wp-content/themes/demo/other.css' => "p { margin: 1px; }\n"], 'Second');

        [$code, $out, $err] = $run('undo', ['--last', '--yes']);
        $h->assertSame(0, $code, $err);
        $h->assertContains('Change ' . $second . ':', $out);
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/wp-content/themes/demo/other.css'));

        // The Undo is not itself chosen; the one before it is.
        [$code, $out, $err] = $run('undo', ['--last', '--yes']);
        $h->assertSame(0, $code, $err);
        $h->assertContains('Change ' . $first . ':', $out);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        [$code, , $err] = $run('undo', ['--last', '--yes']);
        $h->assertSame(1, $code);
        $h->assertContains('no published change', $err);
    });

    $h->run('UNDO: --last is the last to go live, and "Publish again" is one', function (Harness $h) use ($setup, $css): void {
        [$f, $run] = $setup($h);
        $other = 'wp-content/themes/demo/other.css';
        $asked = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Do it.', 'Asked first');
        $live = F::waiting($f, $f['owner'], [$other => "p { margin: 1px; }\n"], 'Do it.', 'Live first');

        foreach ([$live, $asked] as $id) {
            $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
            $f['clock']->advance(60);
        }

        $h->assertContains('Change ' . $asked . ':', $run('undo', ['--last'], "n\n")[1], 'Published after the other, though asked for before it.');
        // Undone and published again: that row is an Undo of an Undo.
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $live]);
        $f['clock']->advance(60);
        $undo = (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$live])['reverted_by'];
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $undo]);
        $again = (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$undo])['reverted_by'];
        $h->assertSame("p { margin: 1px; }\n", (string) file_get_contents($f['site'] . '/' . $other));

        [$code, $out, $err] = $run('undo', ['--last', '--yes']);
        $h->assertSame(0, $code, $err);
        $h->assertContains('Change ' . $again . ':', $out);
        $h->assertSame("p { margin: 0; }\n", (string) file_get_contents($f['site'] . '/' . $other));
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('UNDO: an unpublished, undone, Undo or unknown change is a one-line error and nothing changes', function (Harness $h) use ($setup, $publish, $css): void {
        [$f, $run] = $setup($h);
        $waiting = F::waiting($f, $f['owner'], [$css => "h1 { color: green; }\n"]);
        $done = $publish($f, ['wp-content/themes/demo/other.css' => "p { margin: 2px; }\n"], 'Margins');
        $run('undo', [(string) $done, '--yes']);
        $undoRow = (int) $f['db']->selectOne('SELECT reverted_by FROM changes WHERE id = ?', [$done])['reverted_by'];

        foreach ([[(string) $waiting, 'never published'], [(string) $done, 'already been undone'], [(string) $undoRow, 'itself an Undo'], ['9999', 'There is no change 9999']] as [$id, $words]) {
            [$code, $out, $err] = $run('undo', [$id, '--yes']);
            $h->assertSame(1, $code, $id);
            $h->assertContains($words, $err);
            $h->assertSame(1, count(array_filter(explode("\n", trim($err)))), 'One line.');
            $h->assertNotContains('Undo it?', $out);
        }

        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));

        foreach ([[], ['--last', '3'], ['abc'], ['1', '--publish']] as $wrong) {
            [$code, , $err] = $run('undo', $wrong);
            $h->assertSame(2, $code, json_encode($wrong));
            $h->assertContains('Usage: wgl undo', $err);
        }
    });

    $h->run('UNDO: a file edited since is named and nothing is changed', function (Harness $h) use ($setup, $publish, $css): void {
        [$f, $run] = $setup($h);
        $id = $publish($f, [$css => "h1 { color: red; }\n"], 'Make headings red');
        file_put_contents($f['site'] . '/' . $css, "h1 { color: hotpink; }\n");

        [$code, , $err] = $run('undo', [(string) $id, '--yes']);
        $h->assertSame(1, $code);
        $h->assertContains($css, $err);
        $h->assertContains('Nothing was changed', $err);
        $h->assertSame("h1 { color: hotpink; }\n", (string) file_get_contents($f['site'] . '/' . $css));
        $h->assertSame('applied', (string) $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status']);
    });

    $h->run('BLAME: each run of lines is named for the change that wrote it, the rest as before Webgentic', function (Harness $h) use ($setup, $publish, $css): void {
        [$f, $run] = $setup($h);
        $id = $publish($f, [$css => "h1 { color: navy; }\nh2 { color: red; }\nh3 { color: red; }\n"], 'Add red subheadings');

        [$code, $out, $err] = $run('blame', [$css]);
        $h->assertSame(0, $code, $err);
        $rows = array_values(array_filter(explode("\n", trim($out))));
        $h->assertSame(2, count($rows), $out);
        $h->assertSame('1  before Webgentic', $rows[0]);
        $h->assertTrue(preg_match('/^2-3  #' . $id . ' .+, Owner, \d{1,2} [A-Z][a-z]{2} \d{4}$/', $rows[1]) === 1, $rows[1]);

        [$code, $out] = $run('blame', [$css . ':3']);
        $h->assertSame(0, $code);
        $h->assertContains('Change #' . $id . ':', $out);
        $h->assertContains('By:        Owner', $out);
        $h->assertContains('Files:     ' . $css, $out);
        $h->assertContains('/#change=' . $id, $out);

        [$code, $out] = $run('blame', [$css . ':1']);
        $h->assertContains('before Webgentic', $out);

        [$code, $out] = $run('blame', [$css, '--json']);
        $json = json_decode($out, true);
        $h->assertSame('change', $json[1]['kind'] ?? null, $out);
        $h->assertSame($id, $json[1]['id'] ?? null);

        // A line added on the server by hand has no commit.
        file_put_contents($f['site'] . '/' . $css, "h1 { color: navy; }\nh2 { color: red; }\nh3 { color: red; }\nh4 {}\n", LOCK_EX);
        [, $out] = $run('blame', [$css]);
        $h->assertContains('4  edited on the server, not through Webgentic', $out);

        // An absolute path inside the site works too.
        [$code, $out] = $run('blame', [$f['site'] . '/' . $css]);
        $h->assertSame(0, $code);
        $h->assertContains('before Webgentic', $out);
    });

    $h->run('BLAME: a path outside the site, a folder, a missing file and a protected file are refused', function (Harness $h) use ($setup): void {
        [$f, $run] = $setup($h);
        file_put_contents($f['site'] . '/wp-config.php', "<?php define('DB_PASSWORD', 'hunter2');\n");
        $outside = basename($f['site']) . '-outside.txt';
        file_put_contents(dirname($f['site']) . '/' . $outside, "secret\n");

        foreach (
            [
            '../' . $outside, dirname($f['site']) . '/' . $outside, 'wp-content/../../' . $outside,
            'wp-content', 'nothing-here.css', 'wp-config.php', $f['site'] . '/wp-config.php',
            ] as $path
        ) {
            [$code, $out, $err] = $run('blame', [$path]);
            $h->assertSame(1, $code, $path);
            $h->assertSame('', trim($out), $path);
            $h->assertNotContains('hunter2', $out . $err);
            $h->assertSame(1, count(array_filter(explode("\n", trim($err)))), $path . ': ' . $err);
        }

        [, , $err] = $run('blame', ['wp-config.php']);
        $h->assertContains('protected', $err);

        [$code, , $err] = $run('blame', []);
        $h->assertSame(2, $code);
        $h->assertContains('Usage: wgl blame', $err);
        [$code] = $run('blame', ['wp-includes/version.php', '--loud']);
        $h->assertSame(2, $code);
    });

    $h->run('BLAME: splitTarget keeps a drive letter out of the line number', function (Harness $h): void {
        $h->assertSame(['a/b.css', 12], Blame::splitTarget('a/b.css:12'));
        $h->assertSame(['C:/site/b.css', null], Blame::splitTarget('C:/site/b.css'));
        $h->assertSame(['C:/site/b.css', 3], Blame::splitTarget('C:/site/b.css:3'));
    });
};
