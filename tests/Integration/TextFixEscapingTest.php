<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A text fix keeps PHP, JSON and CSV strings working (an apostrophe in the new words is escaped
 * where the place needs it), finds words written with an escaped apostrophe and words a template
 * breaks over two lines, and searches Magento's translation CSVs (the key column counts as code).
 * The CSV log and the receipt say how each change was made, and the owner can choose the view
 * people start with.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, string $cms, array $files): array {
        $made = $h->makeApp([], $cms);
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

    // The file as it would be published: approve, then read the site's copy.
    $publish = static function (array $s, int $changeId, string $path): string {
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);

        return (string) file_get_contents($s['site'] . '/' . $path);
    };

    $runs = static function (string $php): bool {
        try {
            token_get_all($php, TOKEN_PARSE);

            return true;
        } catch (\ParseError) {
            return false;
        }
    };

    $h->run('TEXT FIX: AN APOSTROPHE IN THE NEW WORDS IS ESCAPED INSIDE A PHP STRING, SO THE CODE STILL RUNS', function (Harness $h) use ($setUp, $publish, $runs): void {
        $s = $setUp($h, 'plainphp', [
            'index.php' => "<?php\n\$title = 'Rooms for two';\n\$note = \"Breakfast from 8\";\n?>\n<h1><?= \$title ?></h1>\n<p>Sea view</p>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Rooms for two', 'replace' => "Guests' rooms",
        ]);
        $h->assertSame('made', $made['status'], 'One place: the change is made.');
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, "\$title = 'Guests\\' rooms';"), 'Inside single quotes the apostrophe is written \\\'.');
        $h->assertTrue($runs($bytes), 'And the PHP still parses.');

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Breakfast from 8', 'replace' => 'Breakfast "from" $8',
        ]);
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, '$note = "Breakfast \\"from\\" \\$8";'), 'Inside double quotes " and $ are escaped.');
        $h->assertTrue($runs($bytes), 'And the PHP still parses.');

        // In the page's HTML the words go in as typed.
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Sea view', 'replace' => "Sea view, it's lovely",
        ]);
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, "<p>Sea view, it's lovely</p>"), 'Outside PHP the apostrophe is left as it is.');
    });

    $h->run('TEXT FIX: WORDS WRITTEN WITH AN ESCAPED APOSTROPHE, AND WORDS BROKEN OVER TWO LINES, ARE FOUND', function (Harness $h) use ($setUp, $publish, $runs): void {
        $s = $setUp($h, 'plainphp', [
            'index.php' => "<?php \$label = 'Guest\\'s room'; ?>\n<p class=\"lead\">Walks from\n    the door</p>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => "Guest's room", 'replace' => "Guests' rooms",
        ]);
        $h->assertSame('made', $made['status'], 'The page says Guest\'s room; the file writes Guest\\\'s room: found.');
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, "'Guests\\' rooms'"), 'The new words are escaped the same way.');
        $h->assertTrue($runs($bytes), 'And the PHP still parses.');

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Walks from the door', 'replace' => 'Steps from the sea',
        ]);
        $h->assertSame('made', $made['status'], 'Words the template breaks over two lines are found as the page reads them.');
        $bytes = $publish($s, (int) $made['change_id'], 'index.php');
        $h->assertTrue(str_contains($bytes, '<p class="lead">Steps from the sea</p>'), 'And changed where the file has them.');

        $missing = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Walks to the moon', 'replace' => 'x y',
        ]);
        $h->assertSame('not_found', $missing['status'], 'Words that are not there are still not found.');
    });

    $h->run('TEXT FIX: MAGENTO TRANSLATION CSVS ARE SEARCHED, THE KEY IS CODE, A QUOTE IS DOUBLED; A DATA CSV IS NOT SEARCHED', function (Harness $h) use ($setUp, $publish): void {
        $theme = 'app/design/frontend/Demo/harbour';
        $s = $setUp($h, 'magento2', [
            $theme . '/i18n/en_GB.csv' => "\"Add to Cart\",\"Add to Cart\"\n\"Sign In\",\"Sign In\"\n",
            $theme . '/Magento_Theme/templates/html/notice.phtml' => "<p><?= \$block->escapeHtml(__('Add to Cart')) ?></p>\n",
            $theme . '/web/data/prices.csv' => "\"Sign In\",4\n",
        ]);

        $many = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Add to Cart', 'replace' => 'Add to "Basket"',
        ]);
        $h->assertSame('many', $many['status'], 'Three places: the key and the shown words in the CSV, and the template.');
        $csvPlaces = array_values(array_filter($many['places'], static fn (array $p): bool => str_ends_with($p['path'], '.csv')));
        $h->assertSame(2, count($csvPlaces), 'Both cells of the translation line are places.');
        $h->assertTrue($csvPlaces[0]['code'], 'The first cell is the key a translation is looked up by: code.');
        $h->assertTrue(!$csvPlaces[1]['code'], 'The second cell is the words shown.');
        $h->assertSame('translation', $csvPlaces[1]['tag'], 'And is named as a translation.');

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Add to Cart', 'replace' => 'Add to "Basket"', 'place' => 'all',
        ]);
        $h->assertSame(2, $made['places_changed'], 'Change all: the shown words and the template, never the key.');
        $csv = $publish($s, (int) $made['change_id'], $theme . '/i18n/en_GB.csv');
        $h->assertTrue(str_starts_with($csv, "\"Add to Cart\",\"Add to \"\"Basket\"\"\"\n"), 'The key is kept; in the quoted cell the quote is doubled.');
        $template = (string) file_get_contents($s['site'] . '/' . $theme . '/Magento_Theme/templates/html/notice.phtml');
        $h->assertTrue(str_contains($template, "__('Add to \"Basket\"')"), 'In single quotes a double quote needs nothing.');

        $one = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Sign In', 'replace' => 'Log in',
        ]);
        $h->assertSame('many', $one['status'], 'Sign In: the key and the shown words in the translation, not the data CSV.');
        $paths = array_values(array_unique(array_map(static fn (array $p): string => $p['path'], $one['places'])));
        $h->assertSame([$theme . '/i18n/en_GB.csv'], $paths, 'A CSV outside a translation folder is data, never searched.');
    });

    $h->run('HOW A CHANGE WAS MADE: THE CSV LOG HAS A "MADE WITH" COLUMN AND THE RECEIPT A LINE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, 'plainphp', ['index.php' => "<h1>Harbour View</h1>\n"]);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights',
        ]);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
        $s['app']->database()->execute(
            "INSERT INTO changes (conversation_id, summary, plan, title, status, created_at) VALUES (?, 'x', 'PLAN: change the colour', 'From the AI', 'rejected', 1)",
            [$s['conversation']]
        );

        $csv = $s['client']->call('change.log', $s['auth'])['csv'];
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\r\n", ltrim($csv, "\u{FEFF}")))));
        $h->assertSame('Made with', end($rows[0]), 'The last column says how each change was made.');
        $by = [];

        foreach (array_slice($rows, 1) as $row) {
            $by[$row[3]] = end($row);
        }

        $h->assertSame('Text fix, no AI request used', $by['Change “Harbour View” to “Harbour Lights”'] ?? null, 'A text fix.');
        $h->assertSame('Undo of an earlier change', $by['Undo: Change “Harbour View” to “Harbour Lights”'] ?? null, 'Its Undo.');
        $h->assertSame('An AI request', $by['From the AI'] ?? null, 'A change from an AI request.');

        $receipt = $s['client']->call('change.receipt', $s['auth'] + ['change_id' => $made['change_id']])['markdown'];
        $h->assertTrue(str_contains($receipt, '- Made with: Text fix, no AI request used'), 'The receipt says it too.');

        $h->assertSame('Edited on the page, no AI request used', Handler::madeWith('Edits made on the page: 2', false), 'An edit on the page.');
        $h->assertSame('', Handler::madeWith('', false), 'Unknown: empty, not a guess.');
    });

    $h->run('UNDO: A LIVE UNDO CAN BE UNDONE ("PUBLISH AGAIN"), ALSO ONE THAT KEPT NO FILES OF ITS OWN', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, 'plainphp', ['index.php' => "<h1>Harbour View</h1>\n"]);
        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View', 'replace' => 'Harbour Lights',
        ]);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame("<h1>Harbour View</h1>\n", file_get_contents($s['site'] . '/index.php'), 'Undone.');

        $undo = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $rows = $s['app']->database()->select('SELECT path, operation FROM change_files WHERE change_id = ?', [(int) $undo['id']]);
        $h->assertSame([['path' => 'index.php', 'operation' => 'modify']], $rows, 'The Undo records its own file.');
        $check = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => (int) $undo['id']]);
        $h->assertTrue($check['can_undo'], 'And can itself be undone, from the files of the change it undid.');

        $s['client']->call('change.revert', $s['auth'] + ['change_id' => (int) $undo['id']]);
        $h->assertSame("<h1>Harbour Lights</h1>\n", file_get_contents($s['site'] . '/index.php'), 'Published again.');
        $redo = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $h->assertSame('Publish again: Change “Harbour View” to “Harbour Lights”', $redo['title'], 'Named by what it did.');

        // An Undo made by an older version has no files of its own: it is undone from the files
        // of the change it undid.
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => (int) $redo['id']]);
        $again = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $s['app']->database()->execute('DELETE FROM change_files WHERE change_id = ?', [(int) $again['id']]);
        $check = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => (int) $again['id']]);
        $h->assertTrue($check['can_undo'], 'An older Undo without files can still be undone.');
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => (int) $again['id']]);
        $h->assertSame("<h1>Harbour Lights</h1>\n", file_get_contents($s['site'] . '/index.php'), 'And is.');
    });

    $h->run('SETTINGS: THE OWNER CHOOSES THE VIEW PEOPLE START WITH', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, 'plainphp', ['index.php' => "<h1>Harbour View</h1>\n"]);
        $shown = $s['client']->call('settings.show', $s['auth']);
        $h->assertSame('simple', $shown['default_view'], 'Simple until the owner chooses.');
        $saved = $s['client']->call('settings.save', $s['auth'] + ['model' => '', 'notes' => '', 'default_view' => 'detailed']);
        $h->assertSame('detailed', $saved['default_view'], 'Detailed once chosen.');

        // A save from an older drawer, without the field, keeps the choice.
        $saved = $s['client']->call('settings.save', $s['auth'] + ['model' => '', 'notes' => 'Be brief']);
        $h->assertSame('detailed', $saved['default_view'], 'A save without the field keeps it.');

        $refused = false;

        try {
            $s['client']->call('settings.save', $s['auth'] + ['model' => '', 'notes' => '', 'default_view' => 'expert']);
        } catch (\Throwable $e) {
            $refused = str_contains($e->getMessage(), 'Simple or Detailed');
        }

        $h->assertTrue($refused, 'Anything but Simple or Detailed is refused, with the reason.');
    });

    $h->run('TEXT FIX: IN A JSON FILE THE NEW WORDS ARE WRITTEN THE JSON WAY', function (Harness $h): void {
        $bytes = "{\"title\": \"Rooms for two\"}\n";
        $at = (int) strpos($bytes, 'Rooms for two');
        $new = \Webgentic\Local\Bridge\Handler::fitReplacement($bytes, $at, 'lang/en.json', 'Say "hi" \\ now');
        $h->assertSame('Say \\"hi\\" \\\\ now', $new, 'A quote and a backslash are escaped as JSON writes them.');
        $decoded = json_decode(substr_replace($bytes, $new, $at, strlen('Rooms for two')), true);
        $h->assertSame('Say "hi" \\ now', $decoded['title'] ?? null, 'And the file still reads as JSON, with the new words.');
    });
};
