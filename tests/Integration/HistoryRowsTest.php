<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * An Undo counts and names the files it put back; History rows carry their files and whether
 * Claude made them; the conversation list says which conversation has a change waiting; the page a
 * change was asked on reaches the review, the receipt and the CSV log; a translation file is named
 * as one; a much longer text fix gets a caution; nothing to search is said plainly.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, bool $withTheme = true): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];

        if ($withTheme) {
            $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
            $h->writeFile($site . '/wp-content/themes/demo/header.php', "<header>\n  <h1>Harbour View</h1>\n</header>\n");
            $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>\n  <p>Harbour View, Quay Street.</p>\n</footer>\n");
            // As WordPress writes en_GB: the original words are the key, the shown words the value.
            $h->writeFile($site . '/wp-content/languages/themes/demo-en_GB.l10n.php', "<?php\nreturn ['messages' => ['Harbour View' => 'Harbour View']];\n");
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

    $h->run('UNDO: THE UNDO ROW COUNTS AND NAMES THE FILES IT PUT BACK; HISTORY ROWS CARRY THEIR FILES AND WHO MADE THEM', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights', 'place' => 'all',
        ]);
        $h->assertSame(3, $made['places_changed'], 'Made in the three places a visitor reads: header, footer and the translation\'s shown words.');
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);

        $changes = $s['client']->call('change.list', $s['auth'])['changes'];
        $undo = $changes[0];
        $done = $changes[1];
        $h->assertSame((int) $made['change_id'], (int) $undo['undo_of'], 'The first row is the Undo.');
        $h->assertSame(3, (int) $done['file_count'], 'The change touched three files.');
        $h->assertSame(3, (int) $undo['file_count'], 'The Undo counts the files it put back, not 0.');
        $h->assertSame($done['files'], $undo['files'], 'And names the same files.');
        $h->assertTrue(in_array('wp-content/themes/demo/header.php', $done['files'], true), 'Files are listed by path.');
        $h->assertSame('text_fix', $done['by_hand'], 'A text fix is marked as made without Claude.');

        $s['app']->database()->execute(
            "INSERT INTO changes (conversation_id, summary, plan, title, status, created_at) VALUES (?, 'x', 'PLAN: change the colour', 'Claude made', 'rejected', 1)",
            [$s['conversation']]
        );
        $claude = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $h->assertSame('', $claude['by_hand'], 'A change with a plan from Claude is not.');
        $h->assertSame([], $claude['files'], 'A change with no files lists none.');

        $csv = $s['client']->call('change.log', $s['auth'])['csv'];
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\r\n", $csv))));
        $undoRow = array_values(array_filter($rows, static fn (array $row): bool => str_starts_with((string) ($row[3] ?? ''), 'Undo:')))[0];
        $h->assertSame('3', $undoRow[5], 'The CSV log counts the Undo\'s files too.');

        $s['app']->database()->execute(
            "INSERT INTO changes (conversation_id, summary, plan, title, status, created_at) VALUES (?, '', '', 'Refused one', 'refused', 2)",
            [$s['conversation']]
        );
        $csv = $s['client']->call('change.log', $s['auth'])['csv'];
        $h->assertTrue(str_contains($csv, '"Refused one","Not made"'), 'A change that was never made says "Not made", as the drawer does.');
    });

    $h->run('LIST: A CONVERSATION WITH A CHANGE WAITING SAYS SO; THE PAGE REACHES THE REVIEW, THE RECEIPT AND THE CSV', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights',
            'place' => ['path' => 'wp-content/themes/demo/header.php', 'n' => 1],
            'context' => ['url' => 'https://site.example/rooms/', 'title' => 'Rooms'],
        ]);
        $list = $s['client']->call('conversation.list', $s['auth'])['conversations'];
        $h->assertSame(1, (int) $list[0]['waiting'], 'One change waits in this conversation.');

        $show = $s['client']->call('change.show', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame(['path' => '/rooms/', 'title' => 'Rooms'], $show['page'], 'The review knows the page it was asked on.');

        $receipt = $s['client']->call('change.receipt', $s['auth'] + ['change_id' => $made['change_id']])['markdown'];
        $h->assertTrue(str_contains($receipt, '- Asked on: Rooms (/rooms/)'), 'The receipt says where it was asked.');

        $csv = $s['client']->call('change.log', $s['auth'])['csv'];
        $h->assertTrue(str_contains($csv, '"Asked on"'), 'The CSV log has a page column.');
        $h->assertTrue(str_contains($csv, '"Rooms (/rooms/)"'), 'And fills it.');

        $s['client']->call('change.reject', $s['auth'] + ['change_id' => $made['change_id']]);
        $list = $s['client']->call('conversation.list', $s['auth'])['conversations'];
        $h->assertSame(0, (int) $list[0]['waiting'], 'Nothing waits once it is rejected.');
        $h->assertSame('', Handler::pageWords(null), 'No page known: nothing said.');
        $h->assertSame('/a/', Handler::pageWords('{"url":"https://x.example/a/"}'), 'A page with no title: its path.');
    });

    $h->run('TEXT FIX: A TRANSLATION FILE IS NAMED AS ONE; MUCH LONGER WORDS GET A CAUTION; NOTHING TO SEARCH IS SAID', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $many = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights',
        ]);
        $h->assertSame('many', $many['status'], 'Four places.');
        $tags = [];
        $inTranslation = [];

        foreach ($many['places'] as $place) {
            $tags[$place['path']] = $place['tag'];

            if ($place['path'] === 'wp-content/languages/themes/demo-en_GB.l10n.php') {
                $inTranslation[$place['n']] = $place['code'];
            }
        }

        $h->assertSame('translation', $tags['wp-content/languages/themes/demo-en_GB.l10n.php'], 'The translation file is named as one.');
        $h->assertSame([1 => true, 2 => false], $inTranslation, 'The key a translation is looked up by is code; the shown words are not.');
        $h->assertSame('h1', $tags['wp-content/themes/demo/header.php'], 'A template keeps its element.');
        $h->assertTrue(Handler::isTranslationFile('app/design/frontend/Acme/shop/i18n/en_GB.csv'), 'Magento i18n.');
        $h->assertTrue(Handler::isTranslationFile('web/themes/custom/x/translations/fr.po'), 'Drupal translations.');
        $h->assertFalse(Handler::isTranslationFile('wp-content/themes/demo/languages.php'), 'A file named like the folder is not.');

        $long = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour View Guest House and Sea Kitchen',
            'place' => ['path' => 'wp-content/themes/demo/header.php', 'n' => 1],
        ]);
        $checks = $s['client']->call('change.show', $s['auth'] + ['change_id' => $long['change_id']])['change']['checks'];
        $length = array_values(array_filter($checks, static fn (array $check): bool => ($check['kind'] ?? '') === 'length'));
        $h->assertSame(1, count($length), 'Much longer words get one caution.');
        $h->assertSame('caution', $length[0]['status'], 'A caution, which does not stop Approve.');
        $h->assertTrue(str_contains($length[0]['message'], '40 characters, the old ones 12'), 'It gives both lengths.');
        $h->assertSame(null, Handler::lengthCaution('Harbour View', 'Harbour Lights', 'x.php'), 'A similar length gets none.');
        $h->assertSame(null, Handler::lengthCaution('Hi', 'Hello', 'x.php'), 'Short words that double get none.');

        $empty = $setUp($h, false);
        $none = $empty['client']->call('change.text_fix', $empty['auth'] + [
            'conversation_id' => $empty['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights',
        ]);
        $h->assertSame('not_found', $none['status'], 'Nothing found.');
        $h->assertTrue(($none['nothing_to_search'] ?? false) === true, 'And it says there was nothing to search.');
        $h->assertTrue(str_contains($none['message'], 'no template files'), 'In those words.');
    });
};
