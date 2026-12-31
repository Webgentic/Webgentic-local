<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A text fix without Claude (words in exactly one place become a waiting change; nowhere or in
 * several places changes nothing), and the owner sees how many changes wait for each person.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>\r\n  <p>Open 8 till 6.</p>\r\n  <p>Rooms &amp; Suites</p>\r\n</footer>\r\n");
        $h->writeFile($site . '/wp-content/themes/demo/header.php', "<header><a href=\"/book\">Book now</a> <a href=\"/book\">Book now</a></header>\n");
        $h->writeFile($site . '/wp-content/themes/demo/node_modules/x/readme.md', "Open 8 till 6.\n");
        $h->writeFile($site . '/wp-content/uploads/note.txt', "Open 8 till 6.\n");
        $h->writeFile($site . '/wp-config.php', "<?php // Unique phrase here\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $client = new \Webgentic\Local\Tests\ScreenClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('editor@example.test', 'a long enough password 12', '', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'words'])['id'];

        return compact('app', 'client', 'auth', 'otherAuth', 'conversation', 'site');
    };

    $h->run('TEXT FIX: WORDS IN ONE PLACE BECOME A WAITING CHANGE; THE SITE IS UNCHANGED UNTIL APPROVE; LINE ENDINGS KEPT', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $footer = $s['site'] . '/wp-content/themes/demo/footer.php';
        $before = (string) file_get_contents($footer);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Open 8 till 6.', 'replace' => 'Open 9 till 5.',
        ]);
        $h->assertSame('made', $made['status'], 'One place, so a change is made (node_modules and uploads are not looked in).');
        $h->assertSame('wp-content/themes/demo/footer.php', $made['path'], 'The file is named.');
        $h->assertSame($before, (string) file_get_contents($footer), 'Nothing is written to the site before Approve.');

        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame('proposed', $shown['change']['status'] ?? $shown['status'] ?? null, 'The change waits for review.');

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $after = (string) file_get_contents($footer);
        $h->assertSame(str_replace('Open 8 till 6.', 'Open 9 till 5.', $before), $after, 'Approve swaps exactly those words and keeps CRLF.');
    });

    $h->run('TEXT FIX: WORDS WRITTEN AS HTML ARE FOUND; SEVERAL PLACES OR NONE CHANGE NOTHING; BAD INPUT IS REFUSED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $call = static fn (array $extra) => $s['client']->call('change.text_fix', $s['auth'] + ['conversation_id' => $s['conversation']] + $extra);

        $made = $call(['find' => 'Rooms & Suites', 'replace' => 'Rooms & Breakfast']);
        $h->assertSame('made', $made['status'], 'An ampersand written as &amp; in the template is found.');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertTrue(str_contains((string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'), 'Rooms &amp; Breakfast'), 'The new words are written the same way.');

        $many = $call(['find' => 'Book now', 'replace' => 'Book today']);
        $h->assertSame('many', $many['status'], 'Two places: nothing is made.');
        $h->assertSame(2, $many['count'], 'The count is given.');
        $h->assertSame('wp-content/themes/demo/header.php', $many['files'][0]['path'] ?? null, 'The file is named.');

        $none = $call(['find' => 'Unique phrase here', 'replace' => 'x']);
        $h->assertSame('not_found', $none['status'], 'wp-config.php is not a file Webgentic may change, so its words are not found.');

        $h->assertThrows(static fn () => $call(['find' => 'a', 'replace' => 'b']), 'at least two');
        $h->assertThrows(static fn () => $call(['find' => 'Book now', 'replace' => 'Book now']), 'same as the old');
        $h->assertThrows(static fn () => $call(['find' => str_repeat('x', 301), 'replace' => 'y']), 'up to 300');

        $count = (int) $s['app']->database()->selectOne("SELECT COUNT(*) AS n FROM changes WHERE status = 'proposed'")['n'];
        $h->assertSame(0, $count, 'Nothing is left waiting by the refusals.');
    });

    $h->run('TEXT FIX: ONLY IN ONE\'S OWN CONVERSATION, AND IT NEEDS THE CSRF TOKEN', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertThrows(static fn () => $s['client']->call('change.text_fix', $s['otherAuth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Open 8 till 6.', 'replace' => 'x y',
        ]), 'No such conversation');
        $h->assertThrows(static fn () => $s['client']->call('change.text_fix', ['token' => $s['auth']['token']] + [
            'conversation_id' => $s['conversation'], 'find' => 'Open 8 till 6.', 'replace' => 'x y',
        ]));
    });

    $h->run('PEOPLE: THE OWNER SEES HOW MANY CHANGES WAIT FOR EACH PERSON', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Open 8 till 6.', 'replace' => 'Open 9 till 5.',
        ]);
        $people = $s['client']->call('people.list', $s['auth'])['people'];
        $byEmail = array_column($people, 'waiting', 'email');
        $h->assertSame(1, $byEmail['owner@example.test'] ?? null, 'One waiting for the owner.');
        $h->assertSame(0, $byEmail['editor@example.test'] ?? null, 'None for the editor.');
    });
};
