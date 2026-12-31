<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A file of a change downloads as it read before the change too; one file of a change comes as its
 * own patch; the change list comes as JSON for a script.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, array $files): array {
        $made = $h->makeApp([], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];

        foreach ($files as $path => $bytes) {
            $h->writeFile($site . '/' . $path, $bytes);
        }

        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $client = new \Webgentic\Local\Tests\ScreenClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'words'])['id'];

        return compact('app', 'client', 'auth', 'otherAuth', 'conversation', 'site');
    };

    $h->run('A FILE OF A CHANGE DOWNLOADS AS IT READ BEFORE THE CHANGE, WAITING AND PUBLISHED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<h1>Harbour View Guest House</h1>\n",
            'footer.php' => "<footer>Harbour View Guest House</footer>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View Guest House', 'replace' => 'Harbour View Rooms', 'place' => 'all',
        ]);
        $h->assertSame('made', $made['status']);
        $changeId = (int) $made['change_id'];

        $before = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php', 'version' => 'before']);
        $h->assertSame('index.before.php', $before['name'], 'Named apart from the file after the change.');
        $h->assertSame("<h1>Harbour View Guest House</h1>\n", base64_decode($before['content']), 'Waiting: the file as the site has it now.');
        $after = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']);
        $h->assertSame('index.php', $after['name']);
        $h->assertSame("<h1>Harbour View Rooms</h1>\n", base64_decode($after['content']));

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);
        $published = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php', 'version' => 'before']);
        $h->assertSame("<h1>Harbour View Guest House</h1>\n", base64_decode($published['content']), 'Published: the file at the commit before.');

        // An edit by hand afterwards changes neither version.
        file_put_contents($s['site'] . '/index.php', "<h1>Edited by hand</h1>\n");
        $still = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php', 'version' => 'before']);
        $h->assertSame("<h1>Harbour View Guest House</h1>\n", base64_decode($still['content']));

        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['otherAuth'] + ['change_id' => $changeId, 'path' => 'index.php', 'version' => 'before']),
            'No such change',
            'Nobody else can read the earlier version either.'
        );
    });

    $h->run('A FILE THE CHANGE ADDS HAS NO EARLIER VERSION', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['index.php' => "<h1>Home</h1>\n"]);
        $s['app']->database()->execute(
            "INSERT INTO changes (conversation_id, summary, plan, title, status, created_at) VALUES (?, 'x', 'PLAN: add a page', 'Add a page', 'applied', ?)",
            [$s['conversation'], $s['app']->clock()->now()]
        );
        $id = $s['app']->database()->lastInsertId();
        $s['app']->database()->execute(
            'INSERT INTO change_files (change_id, path, operation, lines_added, lines_removed) VALUES (?, ?, ?, 1, 0)',
            [$id, 'new-page.php', 'add']
        );
        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['auth'] + ['change_id' => $id, 'path' => 'new-page.php', 'version' => 'before']),
            'no earlier version'
        );
    });

    $h->run('ONE FILE OF A CHANGE AS ITS OWN PATCH, WAITING AND PUBLISHED, ONLY THE CHANGE\'S FILES', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<h1>Harbour View Guest House</h1>\n",
            'footer.php' => "<footer>Harbour View Guest House</footer>\n",
            'other.php' => "<p>Harbour View</p>\n",
        ]);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View Guest House', 'replace' => 'Harbour View Rooms', 'place' => 'all',
        ]);
        $changeId = (int) $made['change_id'];

        $whole = $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId]);
        $h->assertContains('diff --git a/index.php', $whole['patch']);
        $h->assertContains('diff --git a/footer.php', $whole['patch']);

        $one = $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId, 'path' => 'footer.php']);
        $h->assertSame('webgentic-change-' . $changeId . '-footer.php.patch', $one['name']);
        $h->assertContains('diff --git a/footer.php b/footer.php', $one['patch']);
        $h->assertContains('+<footer>Harbour View Rooms</footer>', $one['patch']);
        $h->assertNotContains('index.php', $one['patch'], 'Only the one file.');

        $h->assertThrows(
            static fn () => $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId, 'path' => 'other.php']),
            'not part of this change'
        );

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);
        $published = $s['client']->call('change.patch', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']);
        $h->assertContains('diff --git a/index.php b/index.php', $published['patch']);
        $h->assertContains('-<h1>Harbour View Guest House</h1>', $published['patch']);
        $h->assertNotContains('footer.php', $published['patch'], 'git show limited to the one path.');
    });

    $h->run('THE CHANGE LIST AS JSON: TYPED VALUES, OWN CHANGES ONLY, THE SAME FILTER', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<h1>Harbour View Guest House</h1>\n",
            'rooms.php' => "<h1>Our rooms</h1>\n",
        ]);
        $first = (int) $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View Guest House', 'replace' => 'Harbour View Rooms',
        ])['change_id'];
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $first]);
        $second = (int) $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Our rooms', 'replace' => 'The rooms',
        ])['change_id'];
        $s['client']->call('change.note', $s['auth'] + ['change_id' => $second, 'note' => '=Agreed with Sam']);

        $log = $s['client']->call('change.log', $s['auth'] + ['format' => 'json']);
        $h->assertTrue((bool) preg_match('/^webgentic-changes-\d{8}\.json$/', $log['name']), $log['name']);
        $h->assertSame(2, $log['count']);
        $h->assertCount(2, $log['changes']);
        $newest = $log['changes'][0];
        $h->assertSame($second, $newest['id'], 'Newest first, as in the CSV.');
        $h->assertSame('proposed', $newest['status']);
        $h->assertSame('Waiting for review', $newest['state']);
        $h->assertSame('=Agreed with Sam', $newest['note'], 'No apostrophe: JSON is not read as a formula.');
        $h->assertNull($newest['commit']);
        $h->assertSame(1, $newest['files']);
        $h->assertTrue((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $newest['asked_at']), (string) $newest['asked_at']);
        $h->assertSame('Text fix, no AI request used', $newest['made_with']);
        $older = $log['changes'][1];
        $h->assertSame('applied', $older['status']);
        $h->assertSame(40, strlen((string) $older['commit']));
        $h->assertTrue(is_int($older['lines_added']) && $older['lines_added'] >= 1);

        $only = $s['client']->call('change.log', $s['auth'] + ['format' => 'json', 'ids' => (string) $first]);
        $h->assertSame(1, $only['count']);
        $h->assertSame($first, $only['changes'][0]['id']);

        $theirs = $s['client']->call('change.log', $s['otherAuth'] + ['format' => 'json']);
        $h->assertSame(0, $theirs['count'], 'Nobody else\'s changes.');

        $csv = $s['client']->call('change.log', $s['auth']);
        $h->assertTrue(isset($csv['csv']) && !isset($csv['changes']), 'Without format the CSV is unchanged.');
    });

    $h->run('THE ROUTES: JSON AND THE BEFORE VERSION ARE DOWNLOADS WITH THEIR OWN NAMES', function (Harness $h): void {
        $kernel = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Kernel.php');
        $h->assertContains("\$request->input('version') === 'before' ? 'before' : 'after'", $kernel, 'Only two versions reach the daemon.');
        $h->assertContains("preg_match('/^webgentic-changes-\\d{8}\\.json\$/D', \$name)", $kernel);
        $h->assertContains("preg_match('/^webgentic-change-\\d+(-[A-Za-z0-9._-]{1,80})?\\.patch\$/D', \$name)", $kernel);
    });
};
