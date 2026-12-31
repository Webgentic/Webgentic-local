<?php

declare(strict_types=1);

use Webgentic\Local\Agent\TurnRunner;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * Restore to a point in History, sign out other sessions, saved requests, the conversation
 * export, health checks, the diagnostics file and usage per request. Through the bridge verbs
 * the browser uses.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>Hi</footer>\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $other = $app->users()->createLocal('editor@example.test', 'a long enough password 12', '', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];

        $call = static function (string $method, array $arguments) use ($handler) {
            $reflection = new ReflectionMethod(Handler::class, $method);

            return $reflection->invokeArgs($handler, $arguments);
        };

        $db = $app->database();
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];
        $otherConversation = (int) $client->call('conversation.create', $otherAuth + ['title' => 'theirs'])['id'];

        $propose = static function (array $files, int $in) use ($call, $db): int {
            $id = (int) $call('prepareStage', [$in, ['files' => array_keys($files), 'plan' => 'Colours.', 'title' => 'Change ' . implode(',', array_keys($files))]]);
            $stageDir = (string) $db->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

            foreach ($files as $path => $bytes) {
                file_put_contents($stageDir . '/' . $path, $bytes);
            }

            $call('finaliseProposal', [$id, 'Done.']);

            return $id;
        };

        return compact('app', 'site', 'handler', 'client', 'auth', 'otherAuth', 'call', 'db', 'conversation', 'otherConversation', 'propose', 'owner', 'session');
    };

    $css = static fn (string $colour): string => "/*\nTheme Name: Demo\n*/\nh1 { color: " . $colour . "; }\n";

    $h->run('restore to before a change makes a waiting change, writes nothing live, and takes back later changes', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $live = $s['site'] . '/wp-content/themes/demo/style.css';
        $first = $s['propose'](['wp-content/themes/demo/style.css' => $css('red')], $s['conversation']);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $first]);
        $second = $s['propose'](['wp-content/themes/demo/style.css' => $css('green'), 'wp-content/themes/demo/footer.php' => "<footer>Bye</footer>\n"], $s['conversation']);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $second]);
        $h->assertContains('green', (string) file_get_contents($live));

        $restore = $s['client']->call('change.restore', $s['auth'] + ['change_id' => $first]);
        $id = (int) $restore['change_id'];
        $row = $s['db']->selectOne('SELECT status, title, summary FROM changes WHERE id = ?', [$id]);
        $h->assertSame('proposed', $row['status'], 'The restore waits for review.');
        $h->assertContains('Restore to before', (string) $row['title']);
        $h->assertContains('green', (string) file_get_contents($live), 'Nothing live changes until it is approved.');
        $h->assertSame(1, count($restore['undoes']), 'It names the later change it takes back.');

        $files = $s['db']->select('SELECT path FROM change_files WHERE change_id = ? ORDER BY path', [$id]);
        $h->assertSame(['wp-content/themes/demo/footer.php', 'wp-content/themes/demo/style.css'], array_column($files, 'path'));

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $h->assertContains('navy', (string) file_get_contents($live), 'Approved, the file is as it was before the first change.');
        $h->assertSame("<footer>Hi</footer>\n", (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'));
    });

    $h->run('restore leaves out a file edited outside Webgentic, and one changed later by someone else', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $first = $s['propose'](['wp-content/themes/demo/style.css' => $css('red'), 'wp-content/themes/demo/footer.php' => "<footer>One</footer>\n"], $s['conversation']);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $first]);

        // Someone else's later change to the stylesheet, and a hand edit to the footer.
        $theirs = $s['propose'](['wp-content/themes/demo/style.css' => $css('purple')], $s['otherConversation']);
        $s['client']->call('change.approve', $s['otherAuth'] + ['change_id' => $theirs]);
        file_put_contents($s['site'] . '/wp-content/themes/demo/footer.php', "<footer>Edited by hand</footer>\n");

        $h->assertThrows(
            static fn () => $s['client']->call('change.restore', $s['auth'] + ['change_id' => $first]),
            'nothing can be restored safely'
        );
        $h->assertContains('Edited by hand', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'));
        $h->assertContains('purple', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'));
    });

    $h->run('restore is refused for a change that was never published, and for another person', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $waiting = $s['propose'](['wp-content/themes/demo/style.css' => $css('red')], $s['conversation']);
        $h->assertThrows(static fn () => $s['client']->call('change.restore', $s['auth'] + ['change_id' => $waiting]), 'was published');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $waiting]);
        $h->assertThrows(static fn () => $s['client']->call('change.restore', $s['otherAuth'] + ['change_id' => $waiting]), 'No such change');
        $h->assertThrows(static fn () => $s['client']->call('change.restore', ['token' => $s['auth']['token'], 'csrf' => 'wrong', 'change_id' => $waiting]), 'refused');
    });

    $h->run('sign out other sessions keeps this one and ends the rest of this person only', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $second = $s['app']->sessions()->create($s['owner']);
        $third = $s['app']->sessions()->create($s['owner']);
        $h->assertSame(2, (int) $s['client']->call('settings.show', $s['auth'])['other_sessions']);

        $ended = $s['client']->call('session.end_others', $s['auth']);
        $h->assertSame(2, (int) $ended['ended']);
        $h->assertNull($s['app']->sessions()->resolve($second['token']));
        $h->assertNull($s['app']->sessions()->resolve($third['token']));
        $h->assertTrue($s['app']->sessions()->resolve($s['auth']['token']) !== null, 'This session stays.');
        $h->assertTrue($s['app']->sessions()->resolve($s['otherAuth']['token']) !== null, 'Another person is untouched.');
        $h->assertSame(0, (int) $s['client']->call('settings.show', $s['auth'])['other_sessions']);
        $h->assertThrows(static fn () => $s['client']->call('session.end_others', ['token' => $s['auth']['token'], 'csrf' => 'x']), 'refused');
    });

    $h->run('saved requests belong to one person, are kept once, capped, and deleted only by their owner', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $list = $s['client']->call('saved.save', $s['auth'] + ['body' => "Make the footer text smaller.\u{202E}"]);
        $h->assertSame(1, count($list['saved']));
        $h->assertSame('Make the footer text smaller', $list['saved'][0]['title']);
        $h->assertFalse(str_contains($list['saved'][0]['body'], "\u{202E}"), 'Control characters are removed.');
        $again = $s['client']->call('saved.save', $s['auth'] + ['body' => 'Make the footer text smaller.']);
        $h->assertSame(1, count($again['saved']), 'The same words are kept once.');
        $h->assertSame([], $s['client']->call('saved.list', $s['otherAuth'])['saved'], 'Another person sees none.');

        $id = (int) $again['saved'][0]['id'];
        $s['client']->call('saved.delete', $s['otherAuth'] + ['saved_id' => $id]);
        $h->assertSame(1, count($s['client']->call('saved.list', $s['auth'])['saved']), 'Another person cannot delete it.');
        $h->assertThrows(static fn () => $s['client']->call('saved.save', $s['auth'] + ['body' => '  ']), 'Type the request');
        $h->assertThrows(static fn () => $s['client']->call('saved.save', $s['auth'] + ['body' => str_repeat('a', Handler::SAVED_BODY_MAX + 1)]), 'too long');

        for ($i = 1; $i < Handler::SAVED_MAX; $i++) {
            $s['client']->call('saved.save', $s['auth'] + ['body' => 'Request number ' . $i]);
        }

        $h->assertThrows(static fn () => $s['client']->call('saved.save', $s['auth'] + ['body' => 'One too many']), 'Delete one');
        $s['client']->call('saved.delete', $s['auth'] + ['saved_id' => $id]);
        $h->assertSame(Handler::SAVED_MAX - 1, count($s['client']->call('saved.list', $s['auth'])['saved']));
    });

    $h->run('the export is Markdown of what the person saw, and only for their own conversation', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $id = $s['propose'](['wp-content/themes/demo/style.css' => $css('red')], $s['conversation']);
        $s['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at) VALUES (?, 'plan', ?, 'complete', 1, 2)",
            [$s['conversation'], 'Make the heading red']
        );
        $export = $s['client']->call('conversation.export', $s['auth'] + ['conversation_id' => $s['conversation']]);
        $h->assertSame('webgentic-conversation-' . $s['conversation'] . '.md', $export['name']);
        $h->assertContains('# colours', $export['markdown']);
        $h->assertContains('> Make the heading red', $export['markdown']);
        $h->assertContains('`wp-content/themes/demo/style.css` (modify)', $export['markdown']);
        $h->assertContains('(Waiting for review)', $export['markdown']);
        $h->assertFalse(str_contains($export['markdown'], $s['site']), 'No server path.');
        $h->assertThrows(static fn () => $s['client']->call('conversation.export', $s['otherAuth'] + ['conversation_id' => $s['conversation']]), 'No such conversation');
        unset($id);
    });

    $h->run('change history counts edits in the folders Webgentic edits, not the rest of the website', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $history = static fn (): array => array_column($s['client']->call('site.health', $s['auth'])['checks'], null, 'name')['Change history'];

        // A WordPress site's own files are never committed, so git calls every one of them new.
        $h->writeFile($s['site'] . '/readme.html', "WordPress\n");
        $h->writeFile($s['site'] . '/wp-includes/version.php', "<?php\n");
        $h->assertSame('Every file matches the last recorded version.', $history()['detail']);

        $h->writeFile($s['site'] . '/wp-content/themes/demo/style.css', "h1 { color: red; }\n");
        $h->assertSame('1 file was edited outside Webgentic since the last change.', $history()['detail']);

        // The whole folder gone is an edit too, not a folder there is nothing to say about.
        rename($s['site'] . '/wp-content/themes', $h->tempDir('away') . '/themes');
        $h->assertContains('edited outside Webgentic', $history()['detail']);
    });

    $h->run('health checks and the diagnostics file are owner only, and the file holds no secret, path or words', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $s['client']->call('settings.save', $s['auth'] + ['model' => 'opus', 'notes' => 'Secret note sk-ant-oat01-abcdefghijklmnop owner@example.test']);
        $s['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, failure_reason, started_at) VALUES (?, 'plan', ?, 'failed', ?, 1)",
            [$s['conversation'], 'My private request about ' . $s['site'], 'claude exited with code 1 in ' . $s['site'] . '/x']
        );

        $health = $s['client']->call('site.health', $s['auth']);
        $names = array_column($health['checks'], 'name');
        $h->assertTrue(in_array('Database', $names, true) && in_array('Claude Code', $names, true) && in_array('Change history', $names, true));
        $h->assertFalse(str_contains(json_encode($health) ?: '', $s['site']), 'No server path in the checks.');

        $report = $s['client']->call('site.diagnostics', $s['auth']);
        $json = json_encode($report) ?: '';
        $h->assertSame(1, preg_match('/^webgentic-diagnostics-\d{8}-\d{6}\.json$/', $report['name']));
        $h->assertSame('opus', $report['report']['settings']['model']);
        $h->assertSame('set', $report['report']['settings']['notes_for_claude']);
        $h->assertSame(1, $report['report']['recent_failures']['claude stopped with an error'] ?? 0);

        foreach (['sk-ant', 'Secret note', 'owner@example.test', 'editor@example.test', 'My private request', $s['site'], 'password'] as $never) {
            $h->assertFalse(str_contains($json, $never), 'The diagnostics file must not contain: ' . $never);
        }

        $h->assertThrows(static fn () => $s['client']->call('site.health', $s['otherAuth']), 'Only the owner');
        $h->assertThrows(static fn () => $s['client']->call('site.diagnostics', $s['otherAuth']), 'Only the owner');
    });

    $h->run('usage comes from the CLI result line and only its numbers are kept', function (Harness $h) use ($setUp): void {
        $usage = TurnRunner::usageFrom([
            'type' => 'result', 'num_turns' => 4, 'duration_ms' => 12345, 'total_cost_usd' => 0.1234567,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 500, 'cache_read_input_tokens' => 20000, 'cache_creation_input_tokens' => 3000, 'note' => 'x'],
        ]);
        $h->assertSame(['input' => 23010, 'output' => 500, 'cached' => 23000, 'steps' => 4, 'seconds' => 12.3, 'cost' => 0.1235], $usage);
        $h->assertNull(TurnRunner::usageFrom(['type' => 'assistant', 'usage' => ['input_tokens' => 1]]));
        $h->assertNull(TurnRunner::usageFrom(['type' => 'result']));

        $s = $setUp($h);
        $s['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at, usage) VALUES (?, 'plan', 'Hi', 'complete', 1, 2, ?)",
            [$s['conversation'], json_encode($usage + ['extra' => 'dropped'])]
        );
        $shown = $s['client']->call('conversation.show', $s['auth'] + ['conversation_id' => $s['conversation']]);
        $h->assertSame(500, $shown['turns'][0]['usage']['output']);
        $h->assertFalse(isset($shown['turns'][0]['usage']['extra']), 'Only the known numbers reach the browser.');
    });

    $h->run('the new verbs are in the protocol, need a session, and the state-changing ones need the CSRF token', function (Harness $h) use ($setUp): void {
        foreach (['session.end_others', 'saved.list', 'saved.save', 'saved.delete', 'conversation.export', 'site.health', 'site.diagnostics', 'change.restore'] as $verb) {
            $h->assertTrue(in_array($verb, Protocol::VERBS, true), $verb . ' is a protocol verb');
        }

        $s = $setUp($h);
        $h->assertThrows(static fn () => $s['client']->call('saved.list', ['token' => 'nope']), 'session');
        $h->assertThrows(static fn () => $s['client']->call('saved.save', ['token' => $s['auth']['token'], 'csrf' => 'x', 'body' => 'Hi']), 'refused');
        $h->assertThrows(static fn () => $s['client']->call('saved.delete', ['token' => $s['auth']['token'], 'csrf' => 'x', 'saved_id' => 1]), 'refused');

        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Router.php');
        $h->assertContains("self::route('POST', '/api/changes/{id}/restore', 'restoreChange', self::AUTH_REQUIRED, true)", $router);
        $h->assertContains("self::route('POST', '/api/sessions/others', 'endOtherSessions', self::AUTH_REQUIRED, true)", $router);
        $h->assertContains("self::route('DELETE', '/api/saved/{id}', 'deleteSaved', self::AUTH_REQUIRED, true)", $router);
    });
};
