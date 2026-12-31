<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * `wgl changes` filters by day and by person, counts by state, takes a change number on its own or
 * as #N, shows each file with its lines and the link that opens it, and refuses an option it does
 * not know. The drawer can rename a change from its review (R), and its word hints are built
 * without markup.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-cli-17');
        $made = $h->makeApp(['database_path' => $dir . '/wgl.sqlite', 'base_url' => 'https://agent.example.test'], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        Migrations::run($app->database());

        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $db = $app->database();
        $now = time();
        $today = intdiv($now, 86400) * 86400;

        // Conversations made directly, so each belongs to its person whatever the API wants.
        $db->execute('INSERT INTO conversations (user_id, title, created_at, updated_at) VALUES (?, ?, ?, ?)', [(int) $owner, 'Mine', $now, $now]);
        $mine = (int) $db->selectOne('SELECT MAX(id) AS id FROM conversations')['id'];
        $db->execute('INSERT INTO conversations (user_id, title, created_at, updated_at) VALUES (?, ?, ?, ?)', [(int) $other, 'Theirs', $now, $now]);
        $theirs = (int) $db->selectOne('SELECT MAX(id) AS id FROM conversations')['id'];

        $add = static function (int $conversation, string $status, string $title, int $at) use ($db): int {
            $db->execute('INSERT INTO changes (conversation_id, status, title, created_at) VALUES (?, ?, ?, ?)', [$conversation, $status, $title, $at]);

            return (int) $db->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        };
        $old = $add($mine, 'applied', 'Fix the footer year', $today - 10 * 86400);
        $yesterday = $add($theirs, 'rejected', 'Make the logo bigger', $today - 86400 + 60);
        $waiting = $add($mine, 'proposed', 'Make the prices bold', $today + 60);
        $db->execute(
            'INSERT INTO change_files (change_id, path, operation, lines_added, lines_removed) VALUES (?, ?, ?, ?, ?), (?, ?, ?, ?, ?)',
            [$waiting, 'style.css', 'modify', 3, 1, $waiting, 'images/new.txt', 'add', 2, 0]
        );
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($app->config()->all(), true) . ';');

        $run = static function (array $args) use ($config): array {
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', 'changes', '--config', $config], $args),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out, $err];
        };

        return compact('run', 'old', 'yesterday', 'waiting');
    };

    $h->run('WGL CHANGES FILTERS BY DAY AND BY PERSON, AND COUNTS BY STATE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out] = $run(['--since', 'today', '--json']);
        $h->assertSame(0, $code);
        $h->assertSame(['Make the prices bold'], array_column(json_decode($out, true), 'title'), 'Only what was asked today.');

        [, $out] = $run(['--since', 'yesterday', '--json']);
        $h->assertSame(['Make the prices bold', 'Make the logo bigger'], array_column(json_decode($out, true), 'title'));

        [, $out] = $run(['--since', '30d', '--json']);
        $h->assertSame(3, count(json_decode($out, true)), 'Thirty days back reaches all three.');

        [, $out] = $run(['--since', gmdate('Y-m-d', time() - 2 * 86400), '--json']);
        $h->assertSame(2, count(json_decode($out, true)), 'A day written as a date.');

        [, $out] = $run(['--by', 'OTHER@example.test', '--json']);
        $h->assertSame(['Make the logo bigger'], array_column(json_decode($out, true), 'title'), 'One person, any case.');

        [, $out] = $run(['--by', 'nobody@example.test']);
        $h->assertContains('No changes match.', $out);

        [$code, $out] = $run(['--count']);
        $h->assertSame(0, $code);
        $h->assertTrue((bool) preg_match('/^waiting\s+1$/m', $out), $out);
        $h->assertTrue((bool) preg_match('/^published\s+1$/m', $out), $out);
        $h->assertTrue((bool) preg_match('/^rejected\s+1$/m', $out), $out);
        $h->assertTrue((bool) preg_match('/^total\s+3$/m', $out), $out);
        $h->assertTrue(strpos($out, 'waiting') < strpos($out, 'published'), 'Waiting first: it is what needs a person.');

        [, $out] = $run(['--count', '--by', 'owner@example.test', '--json']);
        $h->assertSame(['waiting' => 1, 'published' => 1], json_decode($out, true));
    });

    $h->run('WGL CHANGES TAKES A NUMBER ON ITS OWN OR AS #N, AND SHOWS EACH FILE WITH ITS LINES AND THE LINK', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out] = $run([(string) $s['waiting']]);
        $h->assertSame(0, $code);
        $h->assertContains('Change ' . $s['waiting'] . ': Make the prices bold', $out);
        $h->assertContains('Files:   images/new.txt (new, +2 -0)', $out);
        $h->assertContains('         style.css (changed, +3 -1)', $out);
        $h->assertContains('Open:    https://agent.example.test/webgentic-local/#change=' . $s['waiting'], $out);

        [$code, $hash] = $run(['--id', '#' . $s['waiting']]);
        $h->assertSame(0, $code);
        $h->assertSame($out, $hash, '#N reads as N.');

        [, $json] = $run(['#' . $s['waiting'], '--json']);
        $one = json_decode($json, true);
        $h->assertSame(['images/new.txt', 'style.css'], $one['files'], 'The plain list stays as it was.');
        $h->assertSame(['path' => 'style.css', 'operation' => 'changed', 'lines_added' => 3, 'lines_removed' => 1], $one['file_changes'][1]);
        $h->assertSame('https://agent.example.test/webgentic-local/#change=' . $s['waiting'], $one['link']);
    });

    $h->run('WGL CHANGES REFUSES WHAT IT DOES NOT KNOW, WITH THE OPTIONS IT DOES', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out, $err] = $run(['--wating']);
        $h->assertSame(2, $code, 'A typo stops it.');
        $h->assertSame('', $out, 'Nothing listed.');
        $h->assertContains('does not know --wating', $err);
        $h->assertContains('--waiting', $err);

        foreach (
            [[['--limit', 'lots'], '--limit takes a number'], [['--limit', '0'], '--limit takes a number'], [['--since', 'last week'], '--since takes a day'],
            [['--since', '2026-02-30'], '--since takes a day'], [['--by'], '--by takes an email'], [['twelve'], 'is not a change number'], [['--id'], 'is not a change number'],
            [['3', '4'], 'One change at a time']] as [$args, $said]
        ) {
            [$code, , $err] = $run($args);
            $h->assertSame(2, $code, implode(' ', $args));
            $h->assertContains($said, $err, implode(' ', $args));
        }

        [$code, , $err] = $run(['999']);
        $h->assertSame(1, $code);
        $h->assertContains('There is no change 999', $err);
    });

    $h->run('THE DRAWER RENAMES FROM THE REVIEW WITH R, AND ITS WORD HINTS ARE TEXT, NOT MARKUP', function (Harness $h): void {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/assets/app.js');
        $view = (string) file_get_contents($root . '/src/Http/View.php');
        $h->assertContains('<kbd>R</kbd></dt><dd>Rename the change</dd>', $view);
        $h->assertContains("reviewRenameButton.classList.add('review-rename')", $js);
        $h->assertContains("event.key === 'r' && !typing", $js);

        $start = (int) strpos($js, 'function reviewHints(');
        $end = strpos($js, "\n    function ", $start + 10);
        $body = substr($js, $start, ($end === false ? strlen($js) : $end) - $start);
        $h->assertFalse(str_contains($body, 'innerHTML'), 'Hints are text nodes.');
        $h->assertContains("'a comma or full stop typed twice'", $body);
        $h->assertContains("'a sentence that starts with a small letter'", $body);
        $h->assertContains("'a full stop missing at the end'", $body);
        $h->assertContains("button(slip.text, 'link-btn slip-go'", $body, 'A hint shows its line.');
    });
};
