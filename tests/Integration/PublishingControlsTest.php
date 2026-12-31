<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * The owner can pause publishing and set a daily limit on requests, a person can keep a note on a
 * change, the owner sees who uses the install, a revised version can be compared with the one it
 * replaced, and the conversation list says where each began and when it last had a reply.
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
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('editor@example.test', 'a long enough password 12', '', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];

        $call = static function (string $method, array $arguments) use ($handler) {
            return (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };

        $db = $app->database();
        $now = $app->clock()->now();
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];

        $propose = static function (array $files, int $in, string $asked, string $title, array $extra = []) use ($call, $db, $now): int {
            $db->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at) VALUES (?, 'plan', ?, 'complete', ?, ?)",
                [$in, $asked, $now, $now + 20]
            );
            $id = (int) $call('prepareStage', [$in, ['files' => array_keys($files), 'plan' => 'Plan.', 'title' => $title] + $extra]);
            $db->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at) VALUES (?, 'edit', ?, 'complete', ?, ?)",
                [$in, $asked, $now, $now + 60]
            );
            $db->execute('UPDATE changes SET turn_id = ? WHERE id = ?', [$db->lastInsertId(), $id]);
            $stageDir = (string) $db->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

            foreach ($files as $path => $bytes) {
                file_put_contents($stageDir . '/' . $path, $bytes);
            }

            $call('finaliseProposal', [$id, 'Done.']);

            return $id;
        };

        $settings = static function (array $extra = []) use ($client, $auth): array {
            return $client->call('settings.save', $auth + ['model' => '', 'notes' => ''] + $extra);
        };

        return compact('app', 'client', 'auth', 'otherAuth', 'db', 'conversation', 'propose', 'call', 'settings', 'now', 'other', 'site');
    };

    $h->run('PUBLISHING PAUSED BY THE OWNER: APPROVE IS REFUSED WITH THE REASON AND NOTHING IS WRITTEN; UNDO STILL WORKS', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $published = $s['propose'](['wp-content/themes/demo/style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: teal; }\n"], $s['conversation'], 'Teal heading', 'Teal heading');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $published]);
        $id = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n"], $s['conversation'], 'Say hello', 'Footer hello');

        $shown = $s['settings'](['publish_paused' => true, 'pause_reason' => "The winter sale\n is on"]);
        $h->assertTrue($shown['publish_paused'], 'The pause is stored.');
        $h->assertSame('The winter sale is on', $shown['pause_reason'], 'The reason is one plain line.');

        $view = $s['client']->call('change.show', $s['auth'] + ['change_id' => $id]);
        $h->assertTrue($view['publish_paused'], 'The review knows publishing is paused.');

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]),
            'Publishing is paused by the owner: The winter sale is on.'
        );
        $h->assertSame("<footer>Hi</footer>\n", (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'), 'The site file is unchanged.');
        $h->assertSame('proposed', $s['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'], 'The change still waits.');

        // Undo is a way back, so it is never paused.
        $undone = $s['client']->call('change.revert', $s['auth'] + ['change_id' => $published]);
        $h->assertTrue(isset($undone['commit']), 'Undo works while publishing is paused.');

        // An older drawer that does not send the pause keeps it; turning it off publishes.
        $s['settings']();
        $h->assertTrue($s['client']->call('settings.show', $s['auth'])['publish_paused'], 'A save without the field keeps the pause.');
        $s['settings'](['publish_paused' => false]);
        $result = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $h->assertTrue(isset($result['commit']), 'With the pause off, Approve publishes.');
    });

    $h->run('THE DAILY LIMIT REFUSES A NEW REQUEST PAST THE LIMIT, NOT THE OWNER, AND NOT AN EDITING STEP', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertThrows(static fn () => $s['settings'](['daily_limit' => 'ten']), 'whole number');
        $h->assertThrows(static fn () => $s['settings'](['daily_limit' => 501]), 'at most 500');
        $shown = $s['settings'](['daily_limit' => '2']);
        $h->assertSame(2, $shown['daily_limit']);

        $theirs = (int) $s['client']->call('conversation.create', $s['otherAuth'] + ['title' => 'mine'])['id'];
        $start = static fn (array $auth, int $in, string $phase = 'plan') => $s['client']->call(
            'turn.start',
            $auth + ['conversation_id' => $in, 'phase' => $phase, 'prompt' => 'Make it blue']
        );

        // Under the limit the request goes on to the next check (no Claude here), so the
        // refusal is about Claude, not the limit.
        $first = $h->assertThrows(static fn () => $start($s['otherAuth'], $theirs));
        $h->assertNotContains('requests today', $first->getMessage());

        $midnight = (int) strtotime('today', $s['now']);
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'a', 'complete', ?)", [$theirs, $midnight - 60]);
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'b', 'complete', ?)", [$theirs, $midnight + 60]);
        $h->assertSame(1, $s['client']->call('settings.show', $s['otherAuth'])['used_today'], 'Yesterday\'s request does not count.');
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'c', 'complete', ?)", [$theirs, $midnight + 120]);
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'edit', 'c', 'complete', ?)", [$theirs, $midnight + 130]);
        $h->assertSame(2, $s['client']->call('settings.show', $s['otherAuth'])['used_today'], 'An editing step is not a new request.');

        $before = (int) $s['db']->selectOne('SELECT COUNT(*) AS n FROM turns')['n'];
        $h->assertThrows(static fn () => $start($s['otherAuth'], $theirs), 'You have sent 2 requests today');
        $h->assertSame($before, (int) $s['db']->selectOne('SELECT COUNT(*) AS n FROM turns')['n'], 'A refused request writes nothing.');

        // The editing step of a request already made, and the owner, are not limited.
        $edit = $h->assertThrows(static fn () => $start($s['otherAuth'], $theirs, 'edit'));
        $h->assertNotContains('requests today', $edit->getMessage());

        // Once that plan has its editing step, another one asked for directly is a request.
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'edit', 'b', 'complete', ?)", [$theirs, $midnight + 140]);
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'edit', 'a', 'complete', ?)", [$theirs, $midnight + 145]);
        $h->assertThrows(static fn () => $start($s['otherAuth'], $theirs, 'edit'), 'requests today');
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'edit', 'd', 'complete', ?)", [$theirs, $midnight + 150]);
        $h->assertSame(4, $s['client']->call('settings.show', $s['otherAuth'])['used_today'], 'An editing step with no plan is counted.');

        foreach ([1, 2, 3] as $i) {
            $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'o', 'complete', ?)", [$s['conversation'], $midnight + $i]);
        }

        $mine = $h->assertThrows(static fn () => $start($s['auth'], $s['conversation']));
        $h->assertNotContains('requests today', $mine->getMessage(), 'The owner is never limited.');

        // 0 is no limit.
        $s['settings'](['daily_limit' => 0]);
        $none = $h->assertThrows(static fn () => $start($s['otherAuth'], $theirs));
        $h->assertNotContains('requests today', $none->getMessage());
    });

    $h->run('only the owner can pause publishing or set the limit', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertThrows(static fn () => $s['client']->call('settings.save', $s['otherAuth'] + ['model' => '', 'notes' => '', 'publish_paused' => true]));
        $h->assertFalse($s['client']->call('settings.show', $s['otherAuth'])['publish_paused']);
        $h->assertThrows(static fn () => $s['client']->call('people.list', $s['otherAuth']));
    });

    $h->run('A NOTE ON A CHANGE: OWN CHANGES ONLY, PLAIN AND CAPPED, IN THE LIST, THE RECEIPT AND THE CHANGE LOG', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $id = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n"], $s['conversation'], 'Say hello', 'Footer hello');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);

        $saved = $s['client']->call('change.note', $s['auth'] + ['change_id' => $id, 'note' => "Agreed with Sam by phone\u{0007}"]);
        $h->assertSame('Agreed with Sam by phone', $saved['note'], 'Control characters are removed.');

        $listed = array_column($s['client']->call('change.list', $s['auth'])['changes'], null, 'id');
        $h->assertSame('Agreed with Sam by phone', $listed[$id]['note']);
        $h->assertContains("## Note\n\nAgreed with Sam by phone", $s['client']->call('change.receipt', $s['auth'] + ['change_id' => $id])['markdown']);
        $csv = $s['client']->call('change.log', $s['auth'])['csv'];
        $h->assertContains('"Note"', $csv);
        $h->assertContains('"Agreed with Sam by phone"', $csv);

        $h->assertThrows(static fn () => $s['client']->call('change.note', $s['otherAuth'] + ['change_id' => $id, 'note' => 'mine now']));
        $h->assertThrows(static fn () => $s['client']->call('change.note', $s['auth'] + ['change_id' => $id, 'note' => str_repeat('a', 501)]), 'at most 500');

        $s['client']->call('change.note', $s['auth'] + ['change_id' => $id, 'note' => '  ']);
        $h->assertNull($s['db']->selectOne('SELECT note FROM changes WHERE id = ?', [$id])['note'], 'An empty note removes it.');
    });

    $h->run('THE VERSION BEFORE: A REPLACED VERSION KEEPS ITS DIFF, AND THE NEW ONE CARRIES IT FOR COMPARISON', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $first = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n"], $s['conversation'], 'Say hello', 'Footer hello');
        $plain = $s['client']->call('change.show', $s['auth'] + ['change_id' => $first]);
        $h->assertNull($plain['previous'], 'A first version has nothing before it.');

        $second = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello there</footer>\n"], $s['conversation'], 'Warmer', 'Footer hello', ['revise_of' => $first]);
        $view = $s['client']->call('change.show', $s['auth'] + ['change_id' => $second]);
        $h->assertSame($first, $view['previous']['id']);
        $h->assertSame('wp-content/themes/demo/footer.php', $view['previous']['files'][0]['path']);
        $h->assertContains('+<footer>Hello</footer>', $view['previous']['files'][0]['unified'], 'The old version\'s added line is kept.');
        $h->assertContains('+<footer>Hello there</footer>', $view['diffs'][0]['unified']);

        // The snapshot is capped.
        $big = new \Webgentic\Local\Change\FileDiff('a.css', 'modified', null, null, 1, 0, str_repeat('+x' . "\n", 50000));
        $snap = json_decode(Handler::diffSnapshot([$big, $big, $big, $big, $big]), true);
        $h->assertTrue(strlen($snap[0]['unified']) <= 65536 && $snap[0]['truncated'], 'One file is cut at 64 KB.');
        $total = array_sum(array_map(static fn (array $f): int => strlen($f['unified']), $snap));
        $h->assertTrue($total <= 262144, 'All files together stay under 256 KB.');
    });

    $h->run('people: the owner sees everyone with requests and published changes this week, no request text', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $id = $s['propose'](['wp-content/themes/demo/footer.php' => "<footer>Hello</footer>\n"], $s['conversation'], 'Secret wording', 'Footer hello');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);
        $s['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'old', 'complete', ?)", [$s['conversation'], $s['now'] - 8 * 86400]);

        $people = $s['client']->call('people.list', $s['auth']);
        $byMail = array_column($people['people'], null, 'email');
        $h->assertSame(1, $byMail['owner@example.test']['requests_week'], 'A request older than 7 days is not counted.');
        $h->assertSame(1, $byMail['owner@example.test']['published_week']);
        $h->assertTrue($byMail['owner@example.test']['is_owner']);
        $h->assertSame(0, $byMail['editor@example.test']['requests_week']);
        $h->assertNull($byMail['editor@example.test']['last_request_at']);
        $h->assertNotContains('Secret wording', (string) json_encode($people), 'No request text.');
        $h->assertSame('owner@example.test', $people['people'][0]['email'], 'The owner comes first.');
    });

    $h->run('the conversation list carries the page each began on and its last reply', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $context = json_encode(['url' => 'https://site.example/about/team?x=1#top', 'title' => 'Team']);
        $s['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at, context) VALUES (?, 'plan', 'a', 'complete', ?, ?, ?)",
            [$s['conversation'], $s['now'], $s['now'] + 30, $context]
        );
        $s['db']->execute(
            "INSERT INTO turns (conversation_id, phase, prompt, status, started_at, ended_at) VALUES (?, 'plan', 'b', 'failed', ?, ?)",
            [$s['conversation'], $s['now'] + 40, $s['now'] + 90]
        );
        $empty = (int) $s['client']->call('conversation.create', $s['auth'] + ['title' => 'empty'])['id'];

        $list = array_column($s['client']->call('conversation.list', $s['auth'])['conversations'], null, 'id');
        $h->assertSame('/about/team', $list[$s['conversation']]['page'], 'The path only: no host, query or fragment.');
        $h->assertSame('Team', $list[$s['conversation']]['page_title'], 'And the page title, for Simple view.');
        $h->assertSame($s['now'] + 30, (int) $list[$s['conversation']]['last_reply_at'], 'A failed step is not a reply.');
        $h->assertNull($list[$empty]['page']);
        $h->assertNull($list[$empty]['last_reply_at']);
        $h->assertFalse(array_key_exists('context', $list[$empty]), 'The stored context itself is not sent.');
        $h->assertNull(Handler::contextPage('not json'));
        $h->assertNull(Handler::contextPage(json_encode(['url' => 'javascript:alert(1)'])), 'Only a real path.');
    });
};
