<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A change can be renamed by its own person only, with its own route and CSRF token; `wgl changes`
 * lists changes and shows one in full for a developer, read only; a text fix's title is cut at a
 * whole word; the drawer names the new keys.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, array $overrides = []): array {
        $made = $h->makeApp($overrides, 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        Migrations::run($app->database());

        $client = new DirectClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];
        $conversation = $client->call('conversation.create', $auth);
        $conversationId = (int) ($conversation['id'] ?? $conversation['conversation']['id'] ?? 0);
        $db = $app->database();
        $db->execute(
            'INSERT INTO changes (conversation_id, status, title, created_at) VALUES (?, ?, ?, ?)',
            [$conversationId, 'proposed', 'Make the prices bold', 1763640000]
        );
        $changeId = (int) $db->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        $db->execute('INSERT INTO change_files (change_id, path, operation) VALUES (?, ?, ?)', [$changeId, 'style.css', 'modify']);

        return compact('app', 'client', 'auth', 'otherAuth', 'changeId', 'made');
    };

    $h->run('A CHANGE TAKES A NEW NAME; ITS FILES AND STATE ARE UNTOUCHED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $done = $s['client']->call('change.rename', $s['auth'] + ['change_id' => $s['changeId'], 'title' => "  Bold prices\n on every   page\u{202E} "]);
        $h->assertSame('Bold prices on every page', $done['title'], 'Spaces folded, control characters removed.');
        $row = $s['app']->database()->selectOne('SELECT title, status FROM changes WHERE id = ?', [$s['changeId']]);
        $h->assertSame('Bold prices on every page', $row['title']);
        $h->assertSame('proposed', $row['status'], 'Still waiting for review.');
        $list = $s['client']->call('change.list', $s['auth']);
        $titles = array_column($list['changes'] ?? [], 'title');
        $h->assertTrue(in_array('Bold prices on every page', $titles, true), 'History shows the new name.');
    });

    $h->run('ONLY ITS OWN PERSON RENAMES A CHANGE; AN EMPTY OR TOO LONG NAME IS REFUSED; THE ROUTE NEEDS CSRF', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertThrows(static fn () => $s['client']->call('change.rename', $s['otherAuth'] + ['change_id' => $s['changeId'], 'title' => 'Mine now']), 'No such change');
        $h->assertThrows(static fn () => $s['client']->call('change.rename', $s['auth'] + ['change_id' => $s['changeId'], 'title' => "  \n "]), 'Type a name');
        $h->assertThrows(static fn () => $s['client']->call('change.rename', $s['auth'] + ['change_id' => $s['changeId'], 'title' => str_repeat('a', Handler::CHANGE_TITLE_MAX + 1)]), 'too long');
        $h->assertThrows(static fn () => $s['client']->call('change.rename', ['token' => $s['auth']['token'], 'csrf' => 'x', 'change_id' => $s['changeId'], 'title' => 'x']), 'refused');
        $h->assertSame('Make the prices bold', $s['app']->database()->selectOne('SELECT title FROM changes WHERE id = ?', [$s['changeId']])['title']);

        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Router.php');
        $h->assertContains("self::route('POST', '/api/changes/{id}/title', 'renameChange', self::AUTH_REQUIRED, true)", $router);
    });

    $h->run('WGL CHANGES LISTS CHANGES, ONLY THE WAITING ONES, AND ONE IN FULL, AS TEXT OR JSON', function (Harness $h) use ($setUp): void {
        $dir = $h->tempDir('wgl-cli');
        $s = $setUp($h, ['database_path' => $dir . '/wgl.sqlite']);
        $db = $s['app']->database();
        $db->execute('UPDATE changes SET note = ? WHERE id = ?', ['Agreed with Sam', $s['changeId']]);
        $conversationId = (int) $db->selectOne('SELECT conversation_id FROM changes WHERE id = ?', [$s['changeId']])['conversation_id'];
        $db->execute(
            'INSERT INTO changes (conversation_id, status, title, created_at, decided_at, commit_hash) VALUES (?, ?, ?, ?, ?, ?)',
            [$conversationId, 'applied', 'Fix the footer year', 1763640100, 1763640200, str_repeat('ab', 20)]
        );
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($s['app']->config()->all(), true) . ';');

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

        [$code, $out] = $run([]);
        $h->assertSame(0, $code);
        $h->assertContains('published', $out);
        $h->assertContains('waiting', $out);
        $h->assertContains('Fix the footer year', $out);
        $h->assertContains('owner@example.test', $out);

        [, $waiting] = $run(['--waiting', '--json']);
        $rows = json_decode($waiting, true);
        $h->assertSame(1, count($rows), 'Only the waiting change.');
        $h->assertSame('Make the prices bold', $rows[0]['title']);
        $h->assertSame(1, $rows[0]['files']);

        [$code, $one] = $run(['--id', (string) $s['changeId']]);
        $h->assertSame(0, $code);
        $h->assertContains('Change ' . $s['changeId'] . ': Make the prices bold', $one);
        $h->assertContains('Note:    Agreed with Sam', $one);
        $h->assertContains('Files:   style.css', $one);

        [$code, , $err] = $run(['--id', '999']);
        $h->assertSame(1, $code);
        $h->assertContains('There is no change 999', $err);
    });

    $h->run('A TEXT FIX TITLE IS CUT AT A WHOLE WORD', function (Harness $h): void {
        $short = new ReflectionMethod(Handler::class, 'shortText');
        $h->assertSame('Six rooms, all with their…', $short->invoke(null, 'Six rooms, all with their own shower room', 28));
        $h->assertSame('Six rooms, each with its…', $short->invoke(null, 'Six rooms, each with its own shower room', 28));
        $h->assertSame('Short words', $short->invoke(null, 'Short words', 28), 'Short enough: untouched.');
        $h->assertSame('Supercalifragilisticexpialidociousn…', $short->invoke(null, 'Supercalifragilisticexpialidociousness and more', 36), 'One long word is cut where it falls.');
    });

    $h->run('THE DRAWER NAMES THE NEW KEYS AND BUILDS ITS HINTS WITHOUT MARKUP', function (Harness $h): void {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/assets/app.js');
        $view = (string) file_get_contents($root . '/src/Http/View.php');
        $h->assertContains('<kbd>S</kbd>', $view);
        $h->assertContains('<kbd>P</kbd> <kbd>E</kbd>', $view);

        $start = strpos($js, 'function reviewHints(');
        $h->assertTrue($start !== false, 'reviewHints exists');
        // The whole function, up to the next one.
        $end = strpos($js, "\n    function ", (int) $start + 10);
        $body = substr($js, (int) $start, ($end === false ? strlen($js) : $end) - (int) $start);
        $h->assertFalse(str_contains($body, 'innerHTML'), 'Hints are text nodes.');
        $h->assertContains("link.rel = 'noopener noreferrer'", $body, 'A new link opens without access to the drawer.');
    });
};
