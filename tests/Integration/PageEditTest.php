<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * Edit on the page: edits a person makes on the website itself become one waiting change,
 * without Claude. Words in the theme's files are changed there; words in WordPress's own page
 * content go through the plugin's signed content bridge (a stand-in here, which checks every
 * signature and nonce the way the plugin does). Approve writes both, all or nothing; Undo puts
 * both back, and stops when the page was changed on the website since.
 */

return static function (Harness $h): void {
    $secret = str_repeat('c', 64);

    // A stand-in for the WordPress plugin's content endpoint.
    $wordpress = static function () use ($secret): array {
        $pages = new ArrayObject([
            'page/12/content' => ['type' => 'page', 'id' => 12, 'field' => 'content', 'title' => 'Home', 'url' => 'https://site.example/', 'builder' => '',
                'value' => "<!-- wp:paragraph -->\n<p>Welcome to the Harbour View, a small guest house by the sea.</p>\n<!-- /wp:paragraph -->\n"],
            'page/14/content' => ['type' => 'page', 'id' => 14, 'field' => 'content', 'title' => 'Offers', 'url' => 'https://site.example/offers/', 'builder' => 'Elementor',
                'value' => '<p>Winter rooms from 60 a night.</p>'],
        ]);
        $log = new ArrayObject();
        $nonces = new ArrayObject();
        $transport = static function (string $url, string $body, array $headers) use ($pages, $log, $nonces, $secret): array {
            $log[] = ['url' => $url, 'body' => $body];

            if (!hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $headers['X-Webgentic-Signature'] ?? '')) {
                return ['status' => 403, 'body' => '{"ok":false,"error":"bad signature"}'];
            }

            $data = json_decode($body, true);

            if (abs(time() - (int) $data['ts']) > 120 || isset($nonces[$data['nonce']])) {
                return ['status' => 403, 'body' => '{"ok":false,"error":"replayed"}'];
            }

            $nonces[$data['nonce']] = true;
            $item = static fn (string $ref): array => ['ref' => $ref] + $pages[$ref];

            if ($data['op'] === 'find') {
                $items = [];

                foreach ($pages as $ref => $page) {
                    if (str_contains($page['value'], $data['word'])) {
                        $items[] = $item($ref);
                    }
                }

                return ['status' => 200, 'body' => json_encode(['ok' => true, 'items' => $items])];
            }

            if ($data['op'] === 'read') {
                return ['status' => 200, 'body' => json_encode(['ok' => true, 'item' => $item($data['ref'])])];
            }

            if ($data['op'] === 'write') {
                $page = $pages[$data['ref']];

                if (hash('sha256', $page['value']) !== $data['expect']) {
                    return ['status' => 409, 'body' => '{"ok":false,"error":"changed"}'];
                }

                $page['value'] = $data['value'];
                $pages[$data['ref']] = $page;

                return ['status' => 200, 'body' => json_encode(['ok' => true, 'sha' => hash('sha256', $data['value'])])];
            }

            return ['status' => 400, 'body' => '{"ok":false}'];
        };

        return [$pages, $log, $transport];
    };

    $setUp = static function (Harness $h, string $cms = 'wordpress') use ($wordpress): array {
        $made = $h->makeApp(['site_url' => 'https://site.example'], $cms);
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $theme = $cms === 'wordpress' ? '/wp-content/themes/demo' : '';
        $h->writeFile($site . $theme . '/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . $theme . '/footer.php', "<footer>\n  <p>Two guests, a window\n    on the <strong>harbour</strong>.</p>\n</footer>\n");
        $h->writeFile($site . $theme . '/header.php', "<header><a href=\"/book\">Book now</a> <a href=\"/book\">Book now</a></header>\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());
        [$pages, $log, $transport] = $wordpress();
        $handler = $app->handler();
        $handler->useContentTransport($transport);

        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'edits'])['id'];
        $footer = $site . $theme . '/footer.php';

        return compact('app', 'client', 'auth', 'conversation', 'site', 'pages', 'log', 'footer', 'handler', 'transport');
    };

    $edit = static fn (array $s, array $edits): array => $s['client']->call('change.page_edit', $s['auth'] + [
        'conversation_id' => $s['conversation'], 'edits' => $edits,
    ]);

    $home = 'Welcome to the Harbour View, a small guest house by the sea.';
    $homeAfter = 'Welcome to the Harbour View, a small guest house on the quay.';

    $h->run('PAGE EDIT: EDITS IN A FILE AND IN PAGE CONTENT ARE ONE WAITING CHANGE; EACH OTHER EDIT SAYS WHY; NOTHING IS WRITTEN BEFORE APPROVE', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $footerBefore = (string) file_get_contents($s['footer']);
        $made = $edit($s, [
            ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the quay.'],
            ['before' => $home, 'after' => $homeAfter],
            ['before' => 'Book now', 'after' => 'Book today'],
            ['before' => 'Winter rooms from 60 a night.', 'after' => 'Winter rooms from 55 a night.'],
            ['before' => 'Words that are nowhere', 'after' => 'Words that are somewhere'],
            ['before' => 'Same words', 'after' => 'Same  words'],
        ]);

        $h->assertSame('made', $made['status']);
        $h->assertSame(['made', 'made', 'many', 'builder', 'not_found', 'unchanged'], array_column($made['results'], 'status'), 'Each edit has its own answer.');
        $h->assertSame('wp-content/themes/demo/footer.php', $made['results'][0]['path']);
        $h->assertSame('wordpress:page/12/content', $made['results'][1]['path']);
        $h->assertContains('page builder', $made['results'][3]['message']);
        $h->assertSame($footerBefore, (string) file_get_contents($s['footer']), 'The file is unchanged until Approve.');
        $h->assertSame($home, strip_tags(trim(explode("\n", $s['pages']['page/12/content']['value'])[1])), 'The page is unchanged until Approve.');

        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame('proposed', $shown['change']['status']);
        $h->assertSame(['wordpress:page/12/content', 'wp-content/themes/demo/footer.php'], array_column($shown['diffs'], 'path'), 'Page content is listed beside the file.');
        $h->assertSame('“Home” page', $shown['diffs'][0]['label'] ?? null, 'It has a name a person reads.');
        $h->assertContains('+<p>Welcome to the Harbour View, a small guest house on the quay.</p>', $shown['diffs'][0]['unified']);
        $h->assertContains('<strong>quay</strong>', $shown['diffs'][1]['unified'], 'Only the word changed; the tag around it stays.');

        $preview = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertTrue(in_array(['before' => $home, 'after' => $homeAfter], $preview['text'], true), 'The preview swaps the words as the page showed them.');
    });

    $h->run('PAGE EDIT: THE PREVIEW CHANGES A FILE\'S WORDS IN THE KIND OF ELEMENT THEY SIT IN, NOT WHEREVER THE PAGE READS THE SAME', function (Harness $h) use ($setUp, $edit): void {
        $s = $setUp($h);
        // A page's heading reads "Rooms". So does a link in the site's menu, which is no part of this file.
        $h->writeFile(dirname($s['footer']) . '/rooms.php', "<main>\n<h1>Rooms</h1>\n<p>Six of them.</p>\n</main>\n");
        $made = $edit($s, [['before' => 'Rooms', 'after' => 'Our rooms']]);

        $h->assertSame(['made'], array_column($made['results'], 'status'));
        $h->assertSame('wp-content/themes/demo/rooms.php', $made['results'][0]['path']);

        $preview = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $made['change_id']]);
        $pairs = array_values(array_filter(
            array_merge($preview['text'], $preview['server_text']),
            static fn (array $pair): bool => $pair['before'] === 'Rooms'
        ));

        $h->assertTrue($pairs !== [], 'The words are still swapped in the browser.');

        foreach ($pairs as $pair) {
            $h->assertSame('h1', $pair['in'] ?? null, 'No pair is left that would change "Rooms" in the menu too.');
            $h->assertSame('Our rooms', $pair['after']);
        }

        $h->assertTrue(in_array('Our rooms', $preview['highlight'], true), 'The new words are still pointed at.');

        // The same words changed in the CMS as well (a second edit of the same draft, kept in a
        // page's content): no file pair stands for that one, so its own pair stays.
        $stored = json_decode((string) ($s['app']->database()->selectOne('SELECT page_text FROM changes WHERE id = ?', [$made['change_id']])['page_text'] ?? ''), true);
        $h->assertSame('file', $stored[0]['where'] ?? null, 'An edit made in a file says so.');
        $stored[] = ['before' => 'Rooms', 'after' => 'Our rooms'];
        $s['app']->database()->execute('UPDATE changes SET page_text = ? WHERE id = ?', [json_encode($stored), $made['change_id']]);

        $both = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $made['change_id']]);
        $plain = array_values(array_filter(
            array_merge($both['text'], $both['server_text']),
            static fn (array $pair): bool => $pair['before'] === 'Rooms' && !isset($pair['in'])
        ));
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms']], $plain, 'The edit kept in the CMS is still shown, once.');

        // A longer heading with one word changed. The page's pairs for it are the whole text
        // and the changed word with a few words either side. The second would change the same
        // phrase in any other part of the page that holds it, so it leaves with the first.
        $t = $setUp($h);
        $h->writeFile(dirname($t['footer']) . '/long.php', "<main>\n<h1>Six rooms with a view over the boats and the quay</h1>\n</main>\n");
        $long = $edit($t, [['before' => 'Six rooms with a view over the boats and the quay', 'after' => 'Seven rooms with a view over the boats and the quay']]);
        $h->assertSame(['made'], array_column($long['results'], 'status'));
        $shown = $t['client']->call('change.preview', $t['auth'] + ['change_id' => $long['change_id']]);
        $seven = array_values(array_filter(
            array_merge($shown['text'], $shown['server_text']),
            static fn (array $pair): bool => str_contains($pair['after'], 'Seven')
        ));
        $h->assertTrue($seven !== []);

        foreach ($seven as $pair) {
            $h->assertSame('h1', $pair['in'] ?? null, 'No shorter pair is left to change "' . $pair['before'] . '" elsewhere on the page.');
        }
    });

    $h->run('PAGE EDIT: REPEATED WORDS GO WHERE THE PERSON CLICKED, BY WHAT STANDS AROUND THEM ON THE PAGE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $theme = $s['site'] . '/wp-content/themes/demo';
        $h->writeFile($theme . '/cards.php', "<div class=\"card\"><h3>Harbour Room</h3><p>Over the boats.</p><a href=\"/a\">Read more</a></div>\n"
            . "<div class=\"card\"><h3><?php echo 'Quay Room'; ?></h3><p>At the front &amp; bright.</p><a href=\"/b\">Read more</a></div>\n"
            . "<div class=\"card\"><h3>Garden Room</h3><p>At the back.</p><a href=\"/c\">Read more</a></div>\n");
        $made = $s['client']->call('change.page_edit', $s['auth'] + ['conversation_id' => $s['conversation'], 'edits' => [[
            'before' => 'Read more', 'after' => 'See the Quay Room',
            'near' => ['before' => 'Harbour Room Over the boats. Read more Quay Room At the front & bright.', 'after' => 'Garden Room At the back. Read more'],
        ]]]);

        $h->assertSame('made', $made['status']);
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertContains('+<div class="card"><h3><?php echo \'Quay Room\'; ?></h3><p>At the front &amp; bright.</p><a href="/b">See the Quay Room</a></div>', $shown['diffs'][0]['unified']);
        $h->assertNotContains('+<div class="card"><h3>Harbour', $shown['diffs'][0]['unified'], 'The other two stay.');
        $h->assertNotContains('+<div class="card"><h3>Garden', $shown['diffs'][0]['unified']);
    });

    $h->run('PAGE EDIT: WORDS THAT READ THE SAME IN SEVERAL PLACES GET ONE QUESTION, AND NOTHING IS MADE UNTIL IT IS ANSWERED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, 'plainphp');

        foreach (['index', 'rooms', 'visit'] as $name) {
            $h->writeFile($s['site'] . '/' . $name . '.php', "<nav><a href=\"/\">Home</a> <a href=\"/book\">Book a room</a></nav>\n<h1>" . $name . "</h1>\n");
        }

        $send = static fn (array $more): array => $s['client']->call('change.page_edit', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'context' => ['url' => 'https://site.example/rooms.php'],
            'edits' => [
                ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the quay.'],
                ['before' => 'Book a room', 'after' => 'Book your room', 'near' => ['before' => 'Home', 'after' => '']] + $more,
            ],
        ]);
        $asked = $send([]);

        $h->assertSame('choose', $asked['status']);
        $h->assertFalse(isset($asked['change_id']), 'No change is made while a question is open.');
        $question = $asked['results'][1];
        $h->assertSame('choose', $question['status']);
        $h->assertSame(3, $question['count']);
        $h->assertSame([['index.php', false], ['rooms.php', true], ['visit.php', false]], array_map(static fn (array $p): array => [$p['label'], $p['here']], $question['places']), 'The page the person is on is marked.');

        $all = $send(['place' => 'all']);
        $h->assertSame(['made', 'made'], array_column($all['results'], 'status'));
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $all['change_id']]);
        $h->assertSame(['footer.php', 'index.php', 'rooms.php', 'visit.php'], array_column($shown['diffs'], 'path'));

        $one = $send(['place' => $question['places'][1]['key']]);
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $one['change_id']]);
        $h->assertSame(['footer.php', 'rooms.php'], array_column($shown['diffs'], 'path'));

        $h->assertSame('choose', $send(['place' => 'nonsense'])['status'], 'An answer that fits no place is asked again, never guessed.');

        // Twice in one file, longer words in: the second place must not move under the first.
        $h->writeFile($s['site'] . '/prices.php', "<p>Ask us</p><p>x</p>\n<p>Ask us</p><p>x</p>\n");
        $both = $s['client']->call('change.page_edit', $s['auth'] + ['conversation_id' => $s['conversation'], 'edits' => [
            ['before' => 'Ask us', 'after' => 'Please do ask us', 'near' => ['before' => '', 'after' => ''], 'place' => 'all'],
        ]]);
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $both['change_id']]);
        $h->assertContains("+<p>Please do ask us</p><p>x</p>\n+<p>Please do ask us</p><p>x</p>", $shown['diffs'][0]['unified']);
    });

    $h->run('PAGE EDIT: HISTORY IS TOLD THE PAGE EACH CHANGE WAS MADE ON, NOT THE PAGE ITS CONVERSATION BEGAN ON', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, 'plainphp');
        $h->writeFile($s['site'] . '/index.php', "<h1>Welcome</h1>\n<p>Six rooms above the harbour.</p>\n");
        $h->writeFile($s['site'] . '/visit.php', "<h1>Your visit</h1>\n<p>The station is ten minutes away.</p>\n");
        $edit = static fn (string $url, string $title, string $before, string $after): array => $s['client']->call('change.page_edit', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'context' => ['url' => $url, 'title' => $title],
            'edits' => [['before' => $before, 'after' => $after]],
        ]);
        $first = $edit('https://site.example/', 'Harbour View Guest House', 'Welcome', 'Welcome back');
        $second = $edit('https://site.example/visit.php', 'Your visit to Harbour View', 'Your visit', 'Finding the house');
        $h->assertSame(['made', 'made'], [$first['status'], $second['status']]);

        $listed = array_column($s['client']->call('change.list', $s['auth'])['changes'], null, 'id');
        $one = $listed[$first['change_id']];
        $two = $listed[$second['change_id']];
        $h->assertSame(['/', 'Harbour View Guest House'], [$one['page'] ?? null, $one['page_title'] ?? null]);
        $h->assertSame(['/visit.php', 'Your visit to Harbour View'], [$two['page'] ?? null, $two['page_title'] ?? null], 'The second change was made on the visit page, in a conversation that began on the home page.');
        $h->assertFalse(array_key_exists('context', $two), 'Only the path and the title leave: the rest of what the page said stays where it is.');

        // The same answer counts the drafts of each conversation, for the chat list.
        $h->assertSame([$s['conversation'] => 2], (array) $s['client']->call('change.list', $s['auth'])['waiting']);

        // The conversation still says where it began, as the chat list shows it.
        $conversation = array_column($s['client']->call('conversation.list', $s['auth'])['conversations'], null, 'id')[$s['conversation']];
        $h->assertSame('/', $conversation['page']);

        // An Undo is listed under the page of the change it undid, and so is a Publish again:
        // neither was asked on a page of its own.
        $h->assertTrue($s['client']->call('change.approve', $s['auth'] + ['change_id' => $second['change_id']])['applied']);
        $h->assertSame([$s['conversation'] => 1], (array) $s['client']->call('change.list', $s['auth'])['waiting'], 'One draft was published: one still waits.');
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $second['change_id']]);
        $undo = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $h->assertSame((int) $second['change_id'], (int) $undo['undo_of'], 'The newest change is the Undo.');
        $h->assertSame(['/visit.php', 'Your visit to Harbour View'], [$undo['page'], $undo['page_title']], 'The Undo of a change made on the visit page is listed under the visit page.');
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $undo['id']]);
        $again = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $h->assertSame((int) $undo['id'], (int) $again['undo_of'], 'The newest change is the Publish again.');
        $h->assertSame('/visit.php', $again['page'], 'And so is the Publish again that followed.');

        // An Undo written before it kept a page of its own (an older install) still finds the
        // page of the change it undid.
        $s['app']->database()->execute('UPDATE changes SET context = NULL WHERE id = ?', [(int) $undo['id']]);
        $older = array_column($s['client']->call('change.list', $s['auth'])['changes'], null, 'id')[$undo['id']];
        $h->assertSame('/visit.php', $older['page']);
        $log = $s['client']->call('change.log', $s['auth'] + ['format' => 'json'])['changes'];
        $h->assertSame('Your visit to Harbour View (/visit.php)', array_column($log, 'asked_on', 'id')[$undo['id']], 'The log an agency downloads says the same.');

        // A stored page that is empty words counts as none, in the list as for one change.
        $s['app']->database()->execute('UPDATE changes SET context = \'\' WHERE id = ?', [(int) $undo['id']]);
        $h->assertSame('/visit.php', array_column($s['client']->call('change.list', $s['auth'])['changes'], null, 'id')[$undo['id']]['page']);

        // A Publish again and its Undo written before either kept a page: an Undo made now
        // still finds the page, two steps back, and keeps it for good.
        $s['app']->database()->execute('UPDATE changes SET context = NULL WHERE id IN (?, ?)', [(int) $undo['id'], (int) $again['id']]);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $again['id']]);
        $third = $s['client']->call('change.list', $s['auth'])['changes'][0];
        $h->assertSame((int) $again['id'], (int) $third['undo_of']);
        $h->assertSame('/visit.php', $third['page'], 'The page is found through the Publish again and the Undo before it.');

        // With the first draft discarded no draft waits anywhere, and the answer says so.
        $s['client']->call('change.reject', $s['auth'] + ['change_id' => $first['change_id']]);
        $h->assertSame([], (array) $s['client']->call('change.list', $s['auth'])['waiting']);
    });

    $h->run('PAGE EDIT: WORDS ALSO IN ANOTHER PAGE GO TO THE PAGE THE PERSON IS ON', function (Harness $h) use ($setUp, $home, $homeAfter): void {
        $s = $setUp($h);
        $s['pages']['page/13/content'] = ['title' => 'Home, old copy', 'id' => 13] + $s['pages']['page/12/content'];
        $send = static fn (array $context): array => $s['client']->call('change.page_edit', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'context' => $context,
            'edits' => [['before' => $home, 'after' => $homeAfter, 'near' => ['before' => 'Book now', 'after' => 'Two guests']]],
        ]);

        $h->assertSame('wordpress:page/12/content', $send(['url' => 'https://site.example/', 'body_classes' => 'home page page-id-12'])['results'][0]['path'] ?? null);
        $asked = $send(['url' => 'https://site.example/', 'body_classes' => 'home blog']);
        $h->assertSame(['“Home, old copy” page', '“Home” page'], (static function (array $l): array {
            sort($l);
            return $l;
        })(array_column($asked['results'][0]['places'], 'label')));
    });

    $h->run('PAGE EDIT: APPROVE WRITES THE FILE AND THE PAGE; UNDO PUTS BOTH BACK', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $pageBefore = $s['pages']['page/12/content']['value'];
        $footerBefore = (string) file_get_contents($s['footer']);
        $made = $edit($s, [
            ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the quay.'],
            ['before' => $home, 'after' => $homeAfter],
        ]);
        $approved = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertTrue($approved['applied']);
        $h->assertContains('on the <strong>quay</strong>.', (string) file_get_contents($s['footer']));
        $h->assertContains('<p>' . $homeAfter . '</p>', $s['pages']['page/12/content']['value'], 'The page content was written through the bridge.');
        $h->assertContains('<!-- wp:paragraph -->', $s['pages']['page/12/content']['value'], 'The block comments are kept.');

        $check = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertTrue($check['can_undo']);
        $h->assertSame(['ready', 'ready'], array_column($check['files'], 'state'));

        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame($footerBefore, (string) file_get_contents($s['footer']));
        $h->assertSame($pageBefore, $s['pages']['page/12/content']['value'], 'Undo put the page back exactly.');
    });

    $h->run('PAGE EDIT: A PAGE CHANGED IN WORDPRESS SINCE STOPS APPROVE AND UNDO; A FILE CONFLICT PUTS THE PAGE BACK', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $made = $edit($s, [['before' => $home, 'after' => $homeAfter]]);
        $page = $s['pages']['page/12/content'];
        $page['value'] .= '<p>Added in WordPress.</p>';
        $s['pages']['page/12/content'] = $page;
        $h->assertThrows(static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]), 'was changed on the website since');
        $h->assertContains('by the sea.', $s['pages']['page/12/content']['value'], 'Nothing was written.');
        $h->assertSame('proposed', $s['client']->call('change.show', $s['auth'] + ['change_id' => $made['change_id']])['change']['status'], 'The change still waits.');

        // Both: the page is written first; the file then meets an edit made outside Webgentic.
        $s = $setUp($h);
        $pageBefore = $s['pages']['page/12/content']['value'];
        $made = $edit($s, [
            ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the quay.'],
            ['before' => $home, 'after' => $homeAfter],
        ]);
        file_put_contents($s['footer'], "<footer>edited by hand</footer>\n");
        $h->assertThrows(static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]));
        $h->assertSame($pageBefore, $s['pages']['page/12/content']['value'], 'The page written first was put back.');

        // Undo stops when the page was edited in WordPress after the change.
        $s = $setUp($h);
        $made = $edit($s, [['before' => $home, 'after' => $homeAfter]]);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $page = $s['pages']['page/12/content'];
        $page['value'] .= '<p>Later edit.</p>';
        $s['pages']['page/12/content'] = $page;
        $check = $s['client']->call('change.undo_check', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertFalse($check['can_undo']);
        $h->assertThrows(static fn () => $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]), 'Undo would overwrite that');
        $h->assertContains('Later edit.', $s['pages']['page/12/content']['value'], 'The later edit is kept.');
    });

    $h->run('PAGE EDIT: A CHANGE OF PAGE CONTENT ONLY HAS NO COMMIT, AND IS PUBLISHED AND UNDONE', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $made = $edit($s, [['before' => $home, 'after' => $homeAfter]]);
        $approved = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertNull($approved['commit']);
        $h->assertSame(['wordpress:page/12/content'], $approved['files']);
        $list = $s['client']->call('change.list', $s['auth'] + []);
        $h->assertSame('applied', $list['changes'][0]['status'] ?? null);
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertContains('by the sea.', $s['pages']['page/12/content']['value']);
    });

    $h->run('PAGE EDIT: AN UNDO THAT KEPT NO COPY OF THE PAGE IS STILL PUBLISHED AGAIN; WITH NOTHING KEPT, NOTHING IS OFFERED', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $before = $s['pages']['page/12/content']['value'];
        $made = $edit($s, [['before' => $home, 'after' => $homeAfter]]);
        $call = static fn (string $verb, array $more = []): array => $s['client']->call($verb, $s['auth'] + $more);
        $newest = static fn (): array => $call('change.list')['changes'][0];
        $call('change.approve', ['change_id' => $made['change_id']]);
        $after = $s['pages']['page/12/content']['value'];
        $call('change.revert', ['change_id' => $made['change_id']]);

        // An Undo stored with no files and no copy of the page.
        $undo = (int) $newest()['id'];
        $s['app']->database()->execute('DELETE FROM change_content WHERE change_id = ?', [$undo]);
        $h->assertFalse($newest()['nothing_kept'], 'The change it undid still holds the page.');
        $check = $call('change.undo_check', ['change_id' => $undo]);
        $h->assertTrue($check['can_undo'], (string) $check['reason']);
        $h->assertSame(1, $call('change.revert', ['change_id' => $undo])['content']);
        $h->assertSame($after, $s['pages']['page/12/content']['value'], 'Publish again put the new words back.');

        // And that one kept its own copy, so it is undone like any other.
        $again = (int) $newest()['id'];
        $h->assertTrue($again > $undo);
        $call('change.revert', ['change_id' => $again]);
        $h->assertSame($before, $s['pages']['page/12/content']['value']);

        // Edited in WordPress since: it stops, and the later words stay.
        $undo = (int) $newest()['id'];
        $s['app']->database()->execute('DELETE FROM change_content WHERE change_id = ?', [$undo]);
        $page = $s['pages']['page/12/content'];
        $page['value'] .= '<p>Later edit.</p>';
        $s['pages']['page/12/content'] = $page;
        $h->assertFalse($call('change.undo_check', ['change_id' => $undo])['can_undo']);
        $h->assertThrows(static fn () => $call('change.revert', ['change_id' => $undo]), 'would overwrite that');
        $h->assertContains('Later edit.', $s['pages']['page/12/content']['value']);

        // Nothing kept anywhere: the list says so, and so do the check and the press.
        $s['app']->database()->execute('DELETE FROM change_content');
        $h->assertTrue($newest()['nothing_kept']);
        $h->assertFalse($call('change.undo_check', ['change_id' => $undo])['can_undo']);
        $h->assertThrows(static fn () => $call('change.revert', ['change_id' => $undo]), 'kept no copy');
    });

    $h->run('PAGE EDIT: AN UNDO OF A PAGE AND A FILE IS PUBLISHED AGAIN WHOLE OR NOT AT ALL', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        // An Undo as it was stored before Undos kept a copy of the page.
        $undone = static function () use ($h, $setUp, $edit, $home, $homeAfter): array {
            $s = $setUp($h);
            $s['call'] = static fn (string $verb, array $more = []): array => $s['client']->call($verb, $s['auth'] + $more);
            $made = $edit($s, [
                ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the quay.'],
                ['before' => $home, 'after' => $homeAfter],
            ]);
            $s['call']('change.approve', ['change_id' => $made['change_id']]);
            $s['call']('change.revert', ['change_id' => $made['change_id']]);
            $s['undo'] = (int) $s['call']('change.list')['changes'][0]['id'];
            $s['made'] = (int) $made['change_id'];
            $s['app']->database()->execute('DELETE FROM change_content WHERE change_id = ?', [$s['undo']]);

            return $s;
        };

        // The file was edited by hand since: refused before the page is written, not put back after.
        $s = $undone();
        $page = $s['pages']['page/12/content']['value'];
        file_put_contents($s['footer'], "<footer>edited by hand</footer>\n");
        $writes = count(array_filter($s['log']->getArrayCopy(), static fn (array $one): bool => str_contains($one['body'], '"op":"write"')));
        $h->assertFalse($s['call']('change.undo_check', ['change_id' => $s['undo']])['can_undo']);
        $h->assertThrows(static fn () => $s['call']('change.revert', ['change_id' => $s['undo']]), 'Nothing has been altered');
        $h->assertSame($page, $s['pages']['page/12/content']['value'], 'The page is as it was.');
        $h->assertSame($writes, count(array_filter($s['log']->getArrayCopy(), static fn (array $one): bool => str_contains($one['body'], '"op":"write"'))), 'And was never written.');

        // The file is edited in the very moment the page is written: the page is set back. Where
        // WordPress refuses that as well, the answer says the page was changed.
        foreach ([[false, 'Nothing has been altered'], [true, 'The words of the page were changed']] as [$stuck, $words]) {
            $s = $undone();
            $page = $s['pages']['page/12/content']['value'];
            $written = 0;
            $s['handler']->useContentTransport(static function (string $url, string $body, array $headers) use ($s, $stuck, &$written): array {
                if (str_contains($body, '"op":"write"') && ++$written > 1 && $stuck) {
                    return ['status' => 500, 'body' => '{"ok":false,"error":"down"}'];
                }

                $answer = ($s['transport'])($url, $body, $headers);

                if ($written > 0) {
                    file_put_contents($s['footer'], "<footer>edited by hand</footer>\n");
                }

                return $answer;
            });
            try {
                $s['call']('change.revert', ['change_id' => $s['undo']]);
                $h->assertTrue(false, 'It was not refused.');
            } catch (\Webgentic\Local\Bridge\BridgeException $e) {
                $h->assertContains($words, $e->getMessage());
                $h->assertSame($stuck, ($e->data['part_way'] ?? false) === true, 'The drawer is told by a mark, not by the sentence.');
            }
            $h->assertSame(2, $written, 'Written once, and set back once.');
            $h->assertSame(!$stuck, $page === $s['pages']['page/12/content']['value']);
            $h->assertSame("<footer>edited by hand</footer>\n", (string) file_get_contents($s['footer']), 'The edit by hand is kept.');
            $h->assertSame('applied', $s['call']('change.list')['changes'][0]['status']);
        }

        // Nothing in the way: both are put back. The page's words were read from the change that
        // was undone, and that change's own record stays as it was.
        $s = $undone();
        $h->assertFalse($s['call']('change.list')['changes'][0]['nothing_kept']);
        $kept = static fn (): array => $s['app']->database()->select('SELECT id, change_id, path, before_value, after_value, before_sha, after_sha, made FROM change_content WHERE change_id = ?', [$s['made']]);
        $lent = $kept();
        $h->assertCount(1, $lent);
        $h->assertSame(1, $s['call']('change.revert', ['change_id' => $s['undo']])['content']);
        $h->assertSame($lent, $kept());
        $h->assertContains($homeAfter, $s['pages']['page/12/content']['value']);
        $h->assertContains('quay', (string) file_get_contents($s['footer']));

        // No copy of the page anywhere, though the file has one: not offered, and nothing is written.
        $s = $undone();
        $s['app']->database()->execute('DELETE FROM change_content');
        $footer = (string) file_get_contents($s['footer']);
        $h->assertTrue($s['call']('change.list')['changes'][0]['nothing_kept'], 'The page cannot be put back, so no button.');
        $check = $s['call']('change.undo_check', ['change_id' => $s['undo']]);
        $h->assertFalse($check['can_undo']);
        $h->assertContains('kept no copy', $check['reason']);
        $h->assertThrows(static fn () => $s['call']('change.revert', ['change_id' => $s['undo']]), 'kept no copy');
        $h->assertSame($footer, (string) file_get_contents($s['footer']), 'The file was not written alone.');
    });

    $h->run('PAGE EDIT: AN UNDO OF TWO PAGES THAT STOPS HALF WAY SETS THE FIRST BACK, OR SAYS IT WAS CHANGED', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        foreach ([false, true] as $stuck) {
            $s = $setUp($h);
            $offers = $s['pages']['page/14/content'];
            $s['pages']['page/14/content'] = ['builder' => ''] + $offers;
            $made = $edit($s, [
                ['before' => $home, 'after' => $homeAfter],
                ['before' => 'Winter rooms from 60 a night.', 'after' => 'Winter rooms with a view.'],
            ]);
            $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
            $live = [$s['pages']['page/12/content']['value'], $s['pages']['page/14/content']['value']];
            $written = 0;
            $s['handler']->useContentTransport(static function (string $url, string $body, array $headers) use ($s, $stuck, &$written): array {
                if (str_contains($body, '"op":"write"') && ++$written > 1 && ($stuck || $written === 2)) {
                    return ['status' => 500, 'body' => '{"ok":false,"error":"down"}'];
                }

                return ($s['transport'])($url, $body, $headers);
            });

            try {
                $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
                $h->assertTrue(false, 'It was not refused.');
            } catch (\Webgentic\Local\Bridge\BridgeException $e) {
                $h->assertSame($stuck, ($e->data['part_way'] ?? false) === true);
                $h->assertSame($stuck, str_contains($e->getMessage(), 'could not be set back'));
            }

            $h->assertSame(3, $written, 'One written, one refused, one set back.');
            $h->assertSame(!$stuck, $live === [$s['pages']['page/12/content']['value'], $s['pages']['page/14/content']['value']]);
        }
    });

    $h->run('PAGE EDIT: NEW WORDS NEVER BECOME MARKUP OR A SHORTCODE, IN A FILE OR IN PAGE CONTENT', function (Harness $h) use ($setUp, $edit, $home): void {
        $s = $setUp($h);
        $made = $edit($s, [
            ['before' => 'Two guests, a window on the harbour.', 'after' => 'Two guests, a window on the <script>x</script>.'],
            ['before' => $home, 'after' => 'Welcome to the Harbour View, a small guest house [gallery] <b>bold</b>.'],
        ]);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertContains('&lt;script&gt;x&lt;/script&gt;', (string) file_get_contents($s['footer']));
        $h->assertContains('&#91;gallery&#93; &lt;b&gt;bold&lt;/b&gt;', $s['pages']['page/12/content']['value']);
    });

    $h->run('PAGE EDIT: EVERY CONTENT REQUEST IS SIGNED, TO THE WEBSITE\'S OWN HOST ONLY', function (Harness $h) use ($setUp, $edit, $home, $homeAfter): void {
        $s = $setUp($h);
        $edit($s, [['before' => $home, 'after' => $homeAfter]]);
        $h->assertTrue(count($s['log']) >= 1);

        foreach ($s['log'] as $request) {
            $h->assertSame('https://site.example/wp-admin/admin-post.php?action=wgl_content', $request['url']);
        }

        $h->assertNull(ContentBridge::endpointFor('https://elsewhere.example/x', 'wordpress', 'https://site.example'), 'Another host is refused.');
        $h->assertNull(ContentBridge::endpointFor('off', 'wordpress', 'https://site.example'), 'off turns it off.');
        $h->assertNull(ContentBridge::endpointFor('', 'plainphp', 'https://site.example'), 'A plain PHP site has none unless it is set.');
        $h->assertSame('https://www.site.example/c', ContentBridge::endpointFor('https://www.site.example/c', 'plainphp', 'https://site.example'));
        $h->assertThrows(static fn () => new ContentBridge('https://site.example/x', 'short'), 'secret');
    });

    $h->run('PAGE EDIT: WITHOUT PAGE CONTENT, WORDS NOT IN THE FILES SAY SO; LIMITS AND CSRF HOLD', function (Harness $h) use ($setUp, $edit): void {
        $s = $setUp($h, 'plainphp');
        $none = $edit($s, [['before' => 'Words that are nowhere', 'after' => 'Somewhere else']]);
        $h->assertSame('none', $none['status']);
        $h->assertContains('content kept in the CMS', $none['results'][0]['message']);
        $h->assertSame(0, count($s['log']), 'No request is made to the website.');

        $made = $edit($s, [['before' => 'Two guests, a window on the harbour.', 'after' => 'Three guests, a window on the harbour.']]);
        $h->assertSame('made', $made['status']);

        $h->assertThrows(static fn () => $edit($s, []), 'no edits');
        $h->assertThrows(static fn () => $edit($s, array_fill(0, 31, ['before' => 'a b', 'after' => 'a c'])), 'up to 30');
        $h->assertThrows(static fn () => $s['client']->call('change.page_edit', ['token' => $s['auth']['token'], 'csrf' => 'wrong',
            'conversation_id' => $s['conversation'], 'edits' => [['before' => 'a b', 'after' => 'a c']]]));
    });

    // A shop with product 58, and one page of the site on which edits are made by hand.
    $shop = static function (Harness $h, string $words, array $more = [], string $classes = 'single single-product postid-58') use ($setUp): array {
        $s = $setUp($h);
        file_put_contents($s['footer'], "<footer><p>Nothing here</p></footer>\n");

        foreach (['product/58/title' => 'Belt', 'product/58/content' => $words] + $more as $ref => $value) {
            [$type, $id, $field] = explode('/', $ref);
            $s['pages'][$ref] = ['type' => $type, 'id' => (int) $id, 'field' => $field, 'title' => $type === 'product' ? 'Belt' : 'Other', 'url' => "https://site.example/?p=$id", 'builder' => '', 'value' => $value];
        }

        return [$s, static fn (string $before, string $after, string $above = 'Related products Cap Beanie', string $below = 'Privacy Terms'): array => $s['client']->call('change.page_edit', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'context' => ['url' => 'https://site.example/product/belt/', 'body_classes' => $classes],
            'edits' => [['before' => $before, 'after' => $after, 'near' => ['before' => $above, 'after' => $below]]],
        ])];
    };

    $h->run('PAGE EDIT: A PRODUCT IS NEVER FOUND BY A SEARCH FOR WORDS: A WIDGET\'S OR A MENU\'S WORDS ARE NOT FOUND, ON ANY PAGE', function (Harness $h) use ($shop): void {
        $words = '<p>Full grain leather. Not sure of your size? Contact us before you order.</p>';

        foreach (['single single-product postid-58', 'home page page-id-12'] as $classes) {
            [$s, $send] = $shop($h, $words, [], $classes);
            $made = $send('Contact us', 'Get in touch', 'Shop Basket My account');
            $h->assertSame(['not_found', false], [$made['results'][0]['status'], isset($made['change_id'])], $classes);
            $h->assertSame($words, $s['pages']['product/58/content']['value']);
        }

        // Nor are the product's own whole name and whole paragraph, and nor is another product with them.
        [, $send] = $shop($h, '<p>Warm wool.</p>', ['product/59/content' => '<p>Warm wool.</p>']);
        $h->assertSame('not_found', $send('Belt', 'Strap')['results'][0]['status']);
        $h->assertSame('not_found', $send('Warm wool.', 'Soft wool.')['results'][0]['status']);
    });

    $h->run('PAGE EDIT: A TEMPLATE\'S OWN LINE RIGHT UNDER A DESCRIPTION WITH THE SAME WORDS IS THE TEMPLATE\'S', function (Harness $h) use ($shop): void {
        $words = '<p>Full grain leather belt, cut and stitched by hand. Free delivery on every order this week.</p>';
        $template = "<!-- wp:post-title /-->\n<!-- wp:post-content /-->\n<!-- wp:paragraph -->\n<p>Free delivery</p>\n<!-- /wp:paragraph -->\n<!-- wp:woocommerce/related-products /-->";
        [$s, $send] = $shop($h, $words, ['wp_template/90/content' => $template]);
        $made = $send('Free delivery', 'Free postage', 'Belt £55.00 Add to basket Description Reviews (0) ' . strip_tags($words), 'Related products Cap Beanie');
        $h->assertSame('wordpress:wp_template/90/content', $made['results'][0]['path'] ?? null);
        $h->assertTrue($s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']])['applied']);
        $h->assertSame([str_replace('delivery', 'postage', $template), $words], [$s['pages']['wp_template/90/content']['value'], $s['pages']['product/58/content']['value']]);
    });

    $h->run('PAGE EDIT: WORDS IN TWO FILES ARE ASKED ABOUT, AND A PRODUCT THAT HOLDS THEM IS NOT ONE OF THE ANSWERS', function (Harness $h) use ($shop): void {
        [$s, $send] = $shop($h, '<p>Full grain leather belt, cut and stitched by hand. Free delivery on every order this week.</p>');
        file_put_contents(dirname($s['footer']) . '/header.php', "<header><?php the_custom_logo(); ?><p>Free delivery</p><?php wp_nav_menu(); ?></header>\n");
        file_put_contents($s['footer'], "<?php the_content(); ?><p>Free delivery</p><?php wp_footer(); ?>\n");

        foreach (['Skip to content', 'Description Reviews (0) Full grain leather belt, cut and stitched by hand. Free delivery on every order this week.'] as $above) {
            $asked = $send('Free delivery', 'Free postage', $above, 'Related products Cap Beanie');
            $h->assertSame(['choose', false], [$asked['status'], isset($asked['change_id'])], 'No change is made while the question is open.');
            $labels = array_column($asked['results'][0]['places'], 'label');
            sort($labels);
            $h->assertSame(['wp-content/themes/demo/footer.php', 'wp-content/themes/demo/header.php'], $labels);
        }
    });

    $h->run('PAGE EDIT: ON A PRODUCT\'S PAGE, WORDS OF A HEADER KEPT IN THE DATABASE OR OF A FILE ARE CHANGED THERE, NEVER IN THE PRODUCT', function (Harness $h) use ($shop): void {
        $words = '<p>Full grain leather. Free delivery on every order this week.</p>';
        [$s, $send] = $shop($h, $words, ['wp_template_part/70/content' => '<p>Free delivery</p>']);
        $made = $send('Free delivery', 'Free postage', 'Skip to content', 'Seaside Shop Home Shop Basket');
        $h->assertTrue($s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']])['applied']);
        $h->assertSame(['<p>Free postage</p>', $words], [$s['pages']['wp_template_part/70/content']['value'], $s['pages']['product/58/content']['value']]);

        file_put_contents($s['footer'], "<footer><p>Belt</p><a href=\"/contact\">Contact us</a></footer>\n");
        $s['pages']['product/58/content'] = ['value' => '<p>Not sure of your size? Contact us before you order.</p>'] + $s['pages']['product/58/content'];
        $h->assertSame(['file', 'file'], [$send('Contact us', 'Get in touch')['results'][0]['where'] ?? null, $send('Belt', 'Strap')['results'][0]['where'] ?? null]);
    });

    $h->run('A LINK, A PICTURE AND A TEXT FIX: A PRODUCT THAT HOLDS THE SAME ONE IS NEVER CHANGED OR OFFERED', function (Harness $h) use ($shop): void {
        $words = '<p>Not sure of your size? <a href="/contact">Contact us</a> before you order.</p><img src="https://site.example/wp-content/uploads/strap-300x200.jpg" alt="Close up of the stitching">';
        [$s] = $shop($h, $words);
        $ask = $s['auth'] + ['conversation_id' => $s['conversation'], 'context' => ['url' => 'https://site.example/', 'body_classes' => 'home page page-id-12']];
        $link = $ask + ['href' => '/contact', 'words' => 'Contact us', 'to' => '/get-in-touch'];
        $h->assertSame('not_found', $s['client']->call('change.link', $link)['status'], 'A link of a widget or a classic menu.');
        $h->assertSame('not_found', $s['client']->call('change.picture', $ask + ['src' => 'https://site.example/wp-content/uploads/strap.jpg', 'alt' => 'Seaside Shop'])['status'], 'A logo kept in a setting.');
        $h->assertFalse(isset($s['client']->call('change.text_fix', $ask + ['find' => 'before you order', 'replace' => 'before you buy'])['change_id']), 'A text fix.');

        $s['pages']['wp_template_part/70/content'] = ['type' => 'wp_template_part', 'id' => 70, 'field' => 'content', 'title' => 'Footer', 'url' => 'https://site.example/', 'builder' => '', 'value' => '<p><a href="/contact">Contact us</a></p>'];
        $made = $s['client']->call('change.link', $link);
        $h->assertTrue($s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']])['applied']);
        $h->assertSame(['<p><a href="/get-in-touch">Contact us</a></p>', $words], [$s['pages']['wp_template_part/70/content']['value'], $s['pages']['product/58/content']['value']]);
    });

    // Edits on the page of product 58, each [before, after, what the page says was edited].
    $said = static fn (array $s, array $edits, string $classes = 'single single-product postid-58'): array => $s['client']->call('change.page_edit', $s['auth'] + [
        'conversation_id' => $s['conversation'], 'context' => ['url' => 'https://site.example/product/belt/', 'body_classes' => $classes],
        'edits' => array_map(static fn (array $e): array => ['before' => $e[0], 'after' => $e[1], 'near' => ['before' => '', 'after' => '']]
            + (isset($e[2]) ? ['on' => is_array($e[2]) ? $e[2] : ['product' => 58, 'field' => $e[2]]] : []), $edits),
    ]);

    $h->run('PAGE EDIT: A PRODUCT\'S OWN NAME AND A WHOLE BLOCK OF ITS DESCRIPTION, SAID BY THE PAGE, WAIT AS A DRAFT, ARE PUBLISHED AND UNDONE', function (Harness $h) use ($shop, $said): void {
        $words = '<p>Warm wool for a cold harbour.</p><p>Made to last for years.</p>';
        [$s] = $shop($h, $words, ['product/59/title' => 'Belt', 'product/59/content' => $words]);
        $footer = "<footer><p>Belt</p><p>Open late on Fridays</p></footer>\n";
        file_put_contents($s['footer'], $footer);
        $now = static fn (): array => [...array_map(static fn (string $ref): string => $s['pages'][$ref]['value'], ['product/58/title', 'product/58/content', 'product/59/title', 'product/59/content']), (string) file_get_contents($s['footer'])];
        $was = $now();
        $made = $said($s, [
            ['Belt', 'Harbour belt', 'name'], ['Warm wool for a cold harbour.', 'Soft wool for a cold harbour.', 'description'],
            ['Made to last for years.', 'Made to last for decades.', 'description'], ['Open late on Fridays', 'Open late on Sundays'],
        ]);
        $h->assertSame(['“Belt” product name', '“Belt” product', '“Belt” product'], array_slice(array_column($made['results'], 'label'), 0, 3));
        $h->assertSame(['content', 'content', 'content', 'file'], array_column($made['results'], 'where'));
        $h->assertSame($was, $now(), 'Nothing is live before Publish.');
        $h->assertTrue($s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']])['applied']);
        $h->assertSame(['Harbour belt', '<p>Soft wool for a cold harbour.</p><p>Made to last for decades.</p>', 'Belt', $words, str_replace('Fridays', 'Sundays', $footer)], $now(), 'Not the other product, nor the word Belt in the footer.');
        $s['client']->call('change.revert', $s['auth'] + ['change_id' => $made['change_id']]);
        $h->assertSame($was, $now(), 'Undo puts all of it back.');
    });

    $h->run('PAGE EDIT: WHAT THE PAGE SAYS IS BELIEVED ONLY ABOUT THE NAME OR THE DESCRIPTION OF THE PRODUCT IT IS THE PAGE OF', function (Harness $h) use ($shop, $said): void {
        [$s] = $shop($h, '<p>Belt buckle</p><p>Not sure of your size? Contact us before you order.</p>', ['product/59/title' => 'Belt']);
        $status = static fn (array $edit, string $classes = 'single single-product postid-58'): string => $said($s, [$edit], $classes)['results'][0]['status'];

        foreach (
            [
            ['product' => 59, 'field' => 'name'], ['product' => '58', 'field' => 'name'], ['product' => 58.0, 'field' => 'name'], ['product' => true, 'field' => 'name'], ['product' => 58, 'field' => 'title'],
            ['product' => 58, 'field' => 'price'], ['product' => 58, 'field' => ['name']], ['product' => 58], ['field' => 'name'], [],
            ] as $on
        ) {
            $h->assertSame('not_found', $status(['Belt', 'Strap', $on]), json_encode($on) ?: '');
        }

        foreach (['home page page-id-12', 'single single-post postid-58', 'single-product postid-59x', 'archive tax-product_cat'] as $classes) {
            $h->assertSame('not_found', $status(['Belt', 'Strap', 'name'], $classes), $classes);
        }

        $h->assertSame('not_found', $status(['Belt buckle', 'Belt clasp', 'name']), 'Words of the description are not the name.');
        $h->assertSame('not_found', $status(['Belt', 'Strap', 'description']), 'The name is not a block of the description.');
        $h->assertSame('not_found', $status(['Contact us', 'Get in touch', 'description']), 'Part of a sentence is not a block.');
        $h->assertSame('made', $status(['Belt buckle', 'Belt clasp', 'description']));
    });

    $h->run('PAGE EDIT: A PRODUCT\'S NAME IS KEPT AS IT IS TYPED, AND NEVER GAINS A TAG; ITS DESCRIPTION IS HTML', function (Harness $h) use ($shop, $said): void {
        foreach (['Salt & "Pepper" belt', "Men's belt", 'Belt < 100 cm'] as $typed) {
            [$s] = $shop($h, '<p>Real leather.</p>');
            $made = $said($s, [['Belt', $typed, 'name'], ['Real leather.', 'Leather & wool.', 'description']]);
            $s['client']->call('change.approve', $s['auth'] + ['change_id' => $made['change_id']]);
            $h->assertSame([$typed, '<p>Leather &amp; wool.</p>'], [$s['pages']['product/58/title']['value'], $s['pages']['product/58/content']['value']]);
        }

        foreach (['Belt <script src="//x.example/a.js"></script>', 'Belt <b>new</b>', 'Belt [products]'] as $typed) {
            [$s] = $shop($h, '<p>Real leather.</p>');
            $made = $said($s, [['Belt', $typed, 'name']]);
            $h->assertContains('plain words', $made['results'][0]['message']);
            $h->assertFalse(isset($made['change_id']));
        }
    });

    $h->run('PAGE EDIT: A BLOCK THAT A DESCRIPTION HOLDS TWICE IS REFUSED, NEVER THE FIRST OF THEM', function (Harness $h) use ($shop, $said): void {
        [$s] = $shop($h, '<p>Warm wool.</p><p>Real leather.</p><p>Warm wool.</p>');
        file_put_contents($s['footer'], "<footer><p>Warm wool.</p></footer>\n");
        $made = $said($s, [['Warm wool.', 'Soft wool.', 'description']]);
        $h->assertSame(['many', false], [$made['results'][0]['status'], isset($made['change_id'])]);
        $h->assertContains('more than once', $made['results'][0]['message']);
    });

    $h->run('PAGE EDIT: A BLOCK OF A DESCRIPTION IS ONE WHATEVER STANDS BETWEEN THE BLOCKS, AND HOWEVER WORDPRESS PRINTS ITS QUOTES', function (Harness $h) use ($shop, $said): void {
        foreach (
            [
            "Cut from one hide.\n\nMade to <em>last</em> for years.\n\nWaxed by hand." => 'Made to last for years.',
            "<!-- wp:list -->\n<ul class=\"x\"><li>One hide</li><li>Made to&nbsp;last for\n years.</li></ul>\n<!-- /wp:list -->" => 'Made to last for years.',
            '<p>Cut from one hide.<br />Made to last for years.</p>' => 'Made to last for years.',
            '<p>Cut from one hide.<br />Made to last for many years.</p>' => "Cut from one hide.\nMade to last for many years.",
            "<p>It's warm for years.</p>" => 'It’s warm for years.',
            '<p>A "warm" belt for years.</p>' => 'A “warm” belt for years.',
            ] as $value => $before
        ) {
            [$s] = $shop($h, $value, ['product/59/content' => $value]);
            $h->assertSame('wordpress:product/58/content', $said($s, [[$before, str_replace('years', 'winters', $before), 'description']])['results'][0]['path'] ?? null, $value);
        }

        // A line break after a letter such as ą ends no block: half a sentence is not one.
        [$s] = $shop($h, "<p>Torba z wełną\nowczą z Yorku.</p>");
        file_put_contents($s['footer'], "<footer><p>owczą z Yorku.</p></footer>\n");
        $h->assertSame('not_found', $said($s, [['owczą z Yorku.', 'owczą z Leeds.', 'description']])['results'][0]['status']);
    });

    $h->run('PAGE EDIT: AN EDIT THAT NAMES A PRODUCT AND HAS NO PLACE IN IT IS REFUSED, NEVER LOOKED FOR IN THE SITE\'S FILES OR PAGES', function (Harness $h) use ($shop, $said): void {
        [$s] = $shop($h, '<p>Real leather.</p>', ['wp_template_part/70/content' => '<p>Old belt</p>']);
        $footer = "<footer><p>Strap</p></footer>\n";
        file_put_contents($s['footer'], $footer);

        // The product was renamed since the page was opened; another product; no product at all.
        foreach ([['Strap', 'name'], ['Strap', 'description'], ['Old belt', 'name'], ['Strap', ['product' => 59, 'field' => 'name']], ['Strap', ['product' => 58, 'field' => 'price']]] as [$before, $on]) {
            $answer = $said($s, [[$before, 'Buckle', $on]]);
            $h->assertSame(['not_found', false], [$answer['results'][0]['status'], isset($answer['change_id'])], json_encode([$before, $on]) ?: '');
            $h->assertContains('Ask the AI', $answer['results'][0]['message']);
        }

        $h->assertSame('file', $said($s, [['Strap', 'Buckle']])['results'][0]['where'] ?? null, 'An edit that names no product is looked for as before.');
        $h->assertSame($footer, (string) file_get_contents($s['footer']));
    });

    $h->run('PAGE EDIT: A PRODUCT\'S NAME KEEPS THE TAGS AND BRACKETS IT HAS, WORD FOR WORD, AND GAINS NONE IN THEIR PLACE', function (Harness $h) use ($shop, $said): void {
        foreach (
            [
            ['Belt [red]', 'Belt [red]', 'Belt <img src=x onerror=alert(1)>', 'plain words'], ['Belt [red]', 'Belt [red]', 'Belt [products]', 'plain words'],
            ['Belt [red]', 'Belt [red]', 'Belt [red] <img src=x onerror=alert(1)', 'could not find'], ['Belt [[red]]', 'Belt [[red]]', 'Belt [red]', 'plain words'],
            ['Belt [red]', 'Belt [red]', 'Strap [red]', ''], ['Belt [red]', 'Belt [red]', 'Belt red', ''],
            // Square brackets alone are read one by one: the words between two are plain words, and one may go.
            ['Belt [red] leather [large]', 'Belt [red] leather [large]', 'Belt [red] suede [large]', ''],
            ['Belt [red] leather [large]', 'Belt [red] leather [large]', 'Belt leather [large]', ''],
            ['Belt [red] leather [large]', 'Belt [red] leather [large]', 'Belt [red] leather [small]', 'plain words'],
            ['Belt [red] leather [large]', 'Belt [red] leather [large]', 'Belt [red] leather [large] [new]', 'could not find'],
            ['Belt [red] leather [large', 'Belt [red] leather [large', 'Belt [red] leather [large]', 'plain words'],
            // Not where a closing bracket makes the words before it its own, a doubled one is undone, or a tag stands.
            ['Belt [b]wide[/b] tan', 'Belt [b]wide[/b] tan', 'Belt [b]thin[/b] tan', 'plain words'],
            ['Belt [[red]] tan', 'Belt [[red]] tan', 'Belt [[red] tan', 'plain words'],
            ['Belt <b>wide</b> tan <i>x</i>', 'Belt wide tan x', 'Belt wide brown x', 'plain words'],
            ] as [$name, $before, $after, $why]
        ) {
            [$s] = $shop($h, '<p>Real leather.</p>');
            $s['pages']['product/58/title']['value'] = $name;
            $answer = $said($s, [[$before, $after, 'name']]);
            $h->assertSame($why === '', isset($answer['change_id']), $name . ' to ' . $after);

            if ($why !== '') {
                $h->assertContains($why, $name . ' to ' . $after . ': ' . $answer['results'][0]['message']);
            }
        }

        // The rule itself. Each tag read by itself, as each bracket is, would pass the last three:
        // a ">" in a tag's quoted value, a tag that opens inside a bracket, and the words a script runs.
        $kept = new ReflectionMethod(Handler::class, 'nameCodeKept');

        foreach (
            [
            ['Belt [red]', 'Belt [red] over 5 > 3', true], ['Belt [red]', 'Belt [red] or ] so', true], ['Belt [a] [a] x', 'Belt [a] x', true],
            ['Belt [a] x', 'Belt [a] [a] x', false], ['Belt [a] [b]', 'Belt [b] [a]', false], ['Belt [a', 'Belt [a b', false],
            ['Belt', 'Belt [a]', false], ['Belt [red] tan', 'Belt [red]] tan', false], ['Belt [a]', 'Belt [A]', false], ['Belt [a]', 'Belt [a] <b', false], ['Belt [a] <b>', 'Belt [a] <b> >', false],
            ['<a title="a>b" c>x</a>', '<a title="a>b" onclick=alert(1) c>x</a>', false],
            ['Belt [a <b] c> d', 'Belt [a <b] onmouseover=alert(1) c> d', false],
            ['Belt <script>a()</script> x <b>', 'Belt <script>b()</script> x <b>', false],
            // "<[" is a tag once a shortcode prints a letter there: nothing is added inside a closed one, and none is gained.
            ['Belt <[a]> tan', 'Belt <[a] onmouseover=alert(1)> tan', false], ['Belt [a] tan', 'Belt <[a] onmouseover=alert(1) tan', false],
            ['Belt <[a]> tan', 'Belt <[a]> brown', true], ['Belt [[a] [b] tan', 'Belt [[a] [b] brown', true],
            // A name too long to read is not a name with no code in it.
            ['Belt', 'Belt ' . str_repeat('[', 20000) . ' <img src=x onerror=alert(1)>', false],
            ] as [$was, $now, $ok]
        ) {
            $h->assertSame($ok, $kept->invoke(null, $was, $now), $was . ' to ' . $now);
        }
    });

    $h->run('PAGE EDIT: AN EDIT OF ONE BLOCK OF A DESCRIPTION NEVER CHANGES ANOTHER SENTENCE THAT HOLDS THE CHANGED WORDS', function (Harness $h) use ($shop, $said): void {
        $made = '<p>Belts <strong>made</strong> by hand in York.</p>';

        foreach (
            [
            [$made . '<p>Each one is made by hand and waxed.</p>', 'Belts made by hand in York.', 'Belts cut by machine in York.'],
            // The words typed are in the description already: that is not the block that was edited.
            [$made . '<p>Belts cut by machine in York.</p><p>Each one is made by hand and waxed.</p>', 'Belts made by hand in York.', 'Belts cut by machine in York.'],
            // Two blocks that read the same, and only one of them holds the words without a tag.
            [$made . '<p>Belts made by hand in York.</p>', 'Belts made by hand in York.', 'Belts cut by machine in York.'],
            ["<p>Wool -- soft</p><p>Our Wool \u{2013} soft and warm.</p>", "Wool \u{2013} soft", "Wool \u{2013} smooth"],
            ] as [$value, $before, $after]
        ) {
            [$s] = $shop($h, $value);
            $answer = $said($s, [[$before, $after, 'description']]);
            $h->assertFalse(isset($answer['change_id']), $value);
            $h->assertTrue(in_array($answer['results'][0]['status'], ['not_found', 'many'], true), $value);
            $h->assertSame($value, $s['pages']['product/58/content']['value']);
        }

        // Signs a browser prints as they are typed do not stop an edit.
        [$s] = $shop($h, '<p>Fits a small waist.</p>');
        $h->assertSame('made', $said($s, [['Fits a small waist.', 'Fits a waist <100 cm & up.', 'description']])['results'][0]['status']);
    });

    $h->run('PAGE EDIT: WORDS IN A COMMENT OF A TEMPLATE ARE REFUSED IN PLAIN WORDS', function (Harness $h) use ($setUp, $edit): void {
        $s = $setUp($h);
        $h->writeFile($s['footer'], "<?php\n/**\n * The template for displaying the footer\n */\n?>\n<p>x</p>\n");
        $made = $edit($s, [['before' => 'The template for displaying the footer', 'after' => 'The footer */ phpinfo(); /*']]);

        $h->assertSame('not_found', $made['results'][0]['status']);
        $h->assertContains('part of the site\'s code', $made['results'][0]['message']);
    });
};
