<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A text fix finds words typed with other capitals, or with a straight apostrophe where the site
 * has a curly one, and says how the site writes them; the change log can hold just the changes
 * History shows; the review can read and keep a note on the change.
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
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'words'])['id'];

        return compact('app', 'client', 'auth', 'conversation', 'site');
    };

    $publish = static function (array $s, int $changeId, string $path): string {
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);

        return (string) file_get_contents($s['site'] . '/' . $path);
    };

    $h->run('TEXT FIX: WORDS TYPED WITH OTHER CAPITALS ARE FOUND AS THE SITE WRITES THEM', function (Harness $h) use ($setUp, $publish): void {
        $s = $setUp($h, [
            'index.php' => "<?php \$x = 1; ?>\n<h1>Harbour View Guest House</h1>\n<p>Six rooms above the harbour.</p>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'harbour view guest house', 'replace' => 'Harbour View Rooms',
        ]);
        $h->assertSame('made', $made['status'], 'Found though typed in small letters.');
        $h->assertSame('Harbour View Guest House', $made['written_as'], 'The reply says how the site writes the words.');
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => (int) $made['change_id']]);
        $h->assertTrue(str_contains($shown['change']['title'], 'Harbour View Guest House'), 'The title names the words as the site has them.');
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, '<h1>Harbour View Rooms</h1>'), 'The new words are written in their place.');

        // Words typed exactly as the site has them: no "written as".
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Six rooms', 'replace' => 'Seven rooms',
        ]);
        $h->assertSame('made', $made['status']);
        $h->assertSame(null, $made['written_as'], 'Nothing to say when the words were typed as written.');

        // Words that are not there at all are still not found.
        $none = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'swimming pool', 'replace' => 'sauna',
        ]);
        $h->assertSame('not_found', $none['status'], 'Other capitals do not make words appear that are not there.');
    });

    $h->run('TEXT FIX: A STRAIGHT APOSTROPHE FINDS THE SITE\'S CURLY ONE, AND THE NEW WORDS KEEP IT CURLY', function (Harness $h) use ($setUp, $publish): void {
        $s = $setUp($h, [
            'footer.php' => "<footer><p>We’re hiring cooks</p><p>Call   us\n   on 01234</p></footer>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => "we're hiring cooks", 'replace' => "We're hiring chefs",
        ]);
        $h->assertSame('made', $made['status'], 'A straight apostrophe finds the curly one.');
        $h->assertSame('We’re hiring cooks', $made['written_as']);
        $bytes = $publish($s, (int) $made['change_id'], 'footer.php');
        $h->assertTrue(str_contains($bytes, '<p>We’re hiring chefs</p>'), 'The new words use the site\'s curly apostrophe.');

        // Other capitals and spaces broken over a line at once.
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'call us on', 'replace' => 'Ring us on',
        ]);
        $h->assertSame('made', $made['status'], 'Found across the spaces and the line break too.');
        $bytes = $publish($s, (int) $made['change_id'], 'footer.php');
        $h->assertTrue(str_contains($bytes, '<p>Ring us on 01234</p>'), 'The words were changed where they were.');
    });

    $h->run('TEXT FIX: OTHER CAPITALS FIND WORDS A PHP STRING WRITES WITH \\\', AND THE REPLY READS AS THE PAGE DOES', function (Harness $h) use ($setUp, $publish): void {
        $s = $setUp($h, [
            'hiring.php' => "<?php\n\$t = 'We\\'re hiring now';\necho \$t;\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => "we're hiring now", 'replace' => "We're open now",
        ]);
        $h->assertSame('made', $made['status'], 'Found though the file writes the apostrophe escaped.');
        $h->assertSame("We're hiring now", $made['written_as'], 'Said as the page reads it, without the backslash.');
        $bytes = $publish($s, (int) $made['change_id'], 'hiring.php');
        $h->assertTrue(str_contains($bytes, "\$t = 'We\\'re open now';"), 'The new words are escaped for the PHP string.');
    });

    $h->run('CHANGE LOG: ONLY THE CHANGES HISTORY SHOWS, BY NUMBER', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<?php \$x = 1; ?>\n<h1>One</h1>\n<h2>Two</h2>\n<h3>Three</h3>\n",
        ]);
        $ids = [];

        foreach (['One' => 'Uno', 'Two' => 'Dos', 'Three' => 'Tres'] as $find => $replace) {
            $ids[] = (int) $s['client']->call('change.text_fix', $s['auth'] + [
                'conversation_id' => $s['conversation'], 'find' => $find, 'replace' => $replace,
            ])['change_id'];
        }

        $rows = static fn (array $log): array => array_values(array_filter(explode("\n", trim((string) $log['csv']))));
        $all = $rows($s['client']->call('change.log', $s['auth']));
        $h->assertSame(4, count($all), 'Without numbers: every change, after the header.');

        $some = $rows($s['client']->call('change.log', $s['auth'] + ['ids' => $ids[0] . ',' . $ids[2]]));
        $h->assertSame(3, count($some), 'With two numbers: those two.');
        $h->assertTrue(str_contains($some[1] . $some[2], 'Tres') && str_contains($some[1] . $some[2], 'Uno') && !str_contains(implode('', $some), 'Dos'), 'The right two.');

        $other = $rows($s['client']->call('change.log', $s['auth'] + ['ids' => '99999']));
        $h->assertSame(1, count($other), 'A number that is not the caller\'s change adds nothing.');
    });

    $h->run('REVIEW: CHANGE.SHOW CARRIES THE NOTE, SO THE REVIEW CAN SHOW AND EDIT IT', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['index.php' => "<?php \$x = 1; ?>\n<h1>Hello there</h1>\n"]);
        $id = (int) $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Hello there', 'replace' => 'Welcome',
        ])['change_id'];

        $h->assertSame('', $s['client']->call('change.show', $s['auth'] + ['change_id' => $id])['change']['note'], 'No note yet.');
        $s['client']->call('change.note', $s['auth'] + ['change_id' => $id, 'note' => 'Agreed with Sam by phone']);
        $h->assertSame('Agreed with Sam by phone', $s['client']->call('change.show', $s['auth'] + ['change_id' => $id])['change']['note']);
    });
};
