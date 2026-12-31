<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A text fix whose words are in a few places lists them, and the person picks one (or all) without
 * Claude; a text fix remembers the page it was asked on; an Undo has its own name.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/header.php', "<header>\n  <a class=\"cta\" href=\"/book\">Book now</a>\n</header>\n");
        $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>\r\n  <p>Call us, or Book now online.</p>\r\n  <p>Book now &amp; save</p>\r\n</footer>\r\n<?php echo 'Please book early'; ?>\r\n<p>We book quickly.</p>\r\n");
        $h->writeFile($site . '/wp-content/themes/demo/rooms.php', str_repeat("<p>Sea view</p>\n", 7));
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $client = new \Webgentic\Local\Tests\ScreenClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'words'])['id'];

        return compact('app', 'client', 'auth', 'conversation', 'site');
    };

    $h->run('TEXT FIX: WORDS IN A FEW PLACES ARE LISTED WITH THE FILE, THE LINE AND THE WORDS AROUND THEM; NOTHING IS MADE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $many = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Book now', 'replace' => 'Book today',
        ]);
        $h->assertSame('many', $many['status'], 'Three places: nothing is made yet.');
        $h->assertSame(3, count($many['places']), 'Each place is listed.');
        $first = $many['places'][0];
        $h->assertSame('wp-content/themes/demo/footer.php', $first['path'], 'Places are in file order.');
        $h->assertSame(2, $first['line'], 'The line is counted from 1.');
        $h->assertSame('Call us, or', $first['before'], 'The words before, tags taken out.');
        $h->assertSame('online.', $first['after'], 'The words after, tags taken out.');
        $h->assertSame(2, $many['places'][1]['n'], 'The second place in the same file is n 2.');
        $h->assertSame('& save', $many['places'][1]['after'], 'Entities are shown as the page shows them.');
        $h->assertSame('', $many['places'][2]['before'], 'A tag before the words leaves nothing to show.');
        $h->assertFalse($many['places'][2]['code'], 'Words between tags are words on the page.');
        $h->assertSame('a', $many['places'][2]['tag'], 'The words are in a link.');
        $h->assertSame('p', $many['places'][0]['tag'], 'And in a paragraph.');

        $inTag = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'book', 'replace' => 'reserve',
        ]);
        $h->assertSame('many', $inTag['status'], 'In the link address and in the link words.');
        $codes = array_map(static fn (array $place): bool => $place['code'], $inTag['places']);
        $h->assertSame([false, false, true], $codes, 'Only the one in href="/book" is marked as inside a tag (footer "Book" differs in case).');

        $allOnPage = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'book', 'replace' => 'reserve', 'place' => 'all',
        ]);
        $h->assertSame(2, $allOnPage['places_changed'], '"All" leaves the link address alone.');
        $staged = $s['client']->call('change.show', $s['auth'] + ['change_id' => $allOnPage['change_id']]);
        $paths = array_map(static fn (array $diff): string => (string) $diff['path'], $staged['diffs'] ?? []);
        $h->assertSame(['wp-content/themes/demo/footer.php'], $paths, 'Only the footer is in the change; the header link is untouched.');
        $s['app']->database()->execute("DELETE FROM changes WHERE id = ?", [$allOnPage['change_id']]);

        $lots = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Sea view', 'replace' => 'Sea views',
        ]);
        $h->assertSame('many', $lots['status'], 'Seven places is more than can be chosen from.');
        $h->assertSame([], $lots['places'], 'So no places are offered, and Claude is asked instead.');

        $count = (int) $s['app']->database()->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
        $h->assertSame(0, $count, 'Nothing is made by listing.');
    });

    $h->run('TEXT FIX: THE PLACE PICKED IS THE ONLY ONE CHANGED; ALL CHANGES EVERY PLACE; A PLACE NO LONGER THERE IS REFUSED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $footer = $s['site'] . '/wp-content/themes/demo/footer.php';
        $header = $s['site'] . '/wp-content/themes/demo/header.php';
        $beforeFooter = (string) file_get_contents($footer);
        $beforeHeader = (string) file_get_contents($header);
        $call = static fn (array $extra) => $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Book now', 'replace' => 'Book today',
        ] + $extra);

        $one = $call(['place' => ['path' => 'wp-content/themes/demo/footer.php', 'n' => 2]]);
        $h->assertSame('made', $one['status'], 'The picked place is made as a waiting change.');
        $h->assertSame(1, $one['places_changed'], 'One place.');
        $h->assertSame($beforeFooter, (string) file_get_contents($footer), 'Nothing is written before Approve.');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $one['change_id']]);
        $h->assertSame(
            "<footer>\r\n  <p>Call us, or Book now online.</p>\r\n  <p>Book today &amp; save</p>\r\n</footer>\r\n"
            . "<?php echo 'Please book early'; ?>\r\n<p>We book quickly.</p>\r\n",
            (string) file_get_contents($footer),
            'Only the second place in the footer changed, and CRLF is kept.'
        );
        $h->assertSame($beforeHeader, (string) file_get_contents($header), 'The header is untouched.');

        $h->assertThrows(static fn () => $call(['place' => ['path' => 'wp-content/themes/demo/footer.php', 'n' => 2]]), 'no longer in that place');

        $all = $call(['place' => 'all']);
        $h->assertSame('made', $all['status'], 'All places: one waiting change.');
        $h->assertSame(2, $all['places_changed'], 'Both places left.');
        $title = (string) $s['app']->database()->selectOne('SELECT title FROM changes WHERE id = ?', [$all['change_id']])['title'];
        $h->assertSame('Change “Book now” to “Book today” (2 places)', $title, 'The title says how many places.');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $all['change_id']]);
        $h->assertFalse(str_contains((string) file_get_contents($footer) . file_get_contents($header), 'Book now'), 'Every place changed.');
    });

    $h->run('TEXT FIX: THE PAGE IT WAS ASKED ON IS KEPT, SO HISTORY CAN SAY WHERE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Book now', 'replace' => 'Book today',
            'place' => ['path' => 'wp-content/themes/demo/header.php', 'n' => 1],
            'context' => ['url' => 'https://site.example/rooms/', 'title' => 'Rooms'],
        ]);
        $h->assertSame('made', $made['status'], 'Made.');
        $list = $s['client']->call('conversation.list', $s['auth'])['conversations'];
        $mine = array_values(array_filter($list, static fn (array $row): bool => (int) $row['id'] === $s['conversation']))[0];
        $h->assertSame('/rooms/', $mine['page'], 'The page path comes from the text fix, with no request to Claude.');
        $h->assertSame('Rooms', $mine['page_title'], 'And its title.');
    });

    $h->run('UNDO: THE UNDO HAS ITS OWN NAME, AND HISTORY SAYS WHICH CHANGE IT UNDID', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Book now', 'replace' => 'Book today', 'place' => 'all',
        ]);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);

        $changes = $s['client']->call('change.list', $s['auth'])['changes'];
        $undo = $changes[0];
        $h->assertSame('Undo: Change “Book now” to “Book today” (3 places)', $undo['title'], 'The Undo is named after the change.');
        $h->assertSame((int) $made['change_id'], (int) $undo['undo_of'], 'And points at it.');
        $h->assertSame(null, $changes[1]['undo_of'], 'The undone change itself undid nothing.');

        $h->assertSame('Undo: Make the heading navy', Handler::undoTitle('', 'Make the heading navy. It was black.'), 'No title: the summary\'s first sentence.');
        $h->assertSame('Publish again: X', Handler::undoTitle('Undo: X', ''), 'Undoing an Undo publishes again, not a nested name.');
        $h->assertSame('Undo: X', Handler::undoTitle('Publish again: X', ''), 'And undoing that is an Undo again.');
        $h->assertSame('Undo: X', Handler::undoTitle('Redo: X', ''), 'Also from an older "Redo: X".');
        $h->assertTrue(mb_strlen(Handler::undoTitle(str_repeat('word ', 40), '')) <= 80, 'At most 80 characters.');
    });
};
