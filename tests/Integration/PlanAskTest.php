<?php

declare(strict_types=1);

use Webgentic\Local\Agent\StreamLog;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** What the AI is told about a plan, and the plan kept from the answer it ends with. */
return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $turn = static function (string $status = 'running') use ($f, $chat): int {
            $f['db']->execute(
                "INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context) VALUES (?, 'plan', 'x', ?, '', 0, '')",
                [$chat, $status]
            );

            return $f['db']->lastInsertId();
        };

        return [$f, $chat, $turn];
    };

    $h->run('PLAN ASK: A TURN THAT ENDS WITH GROUPS IS KEPT AS A PLAN, WITH WHAT ONLY THE OWNER CAN DO, AND SAYS WHICH IT IS', function (Harness $h) use ($setUp): void {
        [$f, $chat, $turn] = $setUp($h);
        $log = new StreamLog($h->tempDir('stream') . '/s.jsonl');
        $log->create();
        $f['call']('planFromTurn', [$chat, $turn(), "What is wrong with my shop?",
            "TITLE: Put the shop right\nPLAN: Two things.\nGROUP: Write descriptions | Nothing sells without words.\nEACH: Two sentences.\n"
            . "ITEMS: product/1/content, product/2/content\nYOU: Take new photographs | In your media library", $log]);

        $plan = $f['db']->selectOne('SELECT * FROM plans');
        $h->assertSame('Put the shop right', $plan['title']);
        $h->assertSame('What is wrong with my shop?', $plan['request']);
        $h->assertSame([['what' => 'Take new photographs', 'where' => 'In your media library']], json_decode($plan['you'], true));
        $h->assertContains('"kind":"plan"', (string) file_get_contents($log->path()));
        $h->assertContains('"plan_id":' . $plan['id'], (string) file_get_contents($log->path()));

        // The drawer is told which answer it belongs to. A later answer that looks like a plan and gave none changes nothing.
        $asked = (int) $f['db']->selectOne('SELECT MAX(id) AS id FROM turns')['id'];
        $h->assertSame([(int) $plan['id'] => $asked], $f['client']->call('conversation.show', $f['owner']['auth'] + ['conversation_id' => $chat])['plan_turns']);
        $turn('complete');

        // An answer with no groups, and a turn that was stopped, leave no plan.
        $f['call']('planFromTurn', [$chat, $turn(), 'x', "TITLE: Darker header\nPLAN: One thing.\nCHANGES:\n- darker", $log]);
        $f['call']('planFromTurn', [$chat, $turn('interrupted'), 'x', "GROUP: A | a\nITEMS: product/1/content", $log]);
        $h->assertSame(1, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM plans')['n']);
    });

    $h->run('PLAN ASK: EVERY THING ON THE SITE IS LISTED, IN FILES SMALL ENOUGH TO READ WHOLE', function (Harness $h) use ($setUp): void {
        [$f] = $setUp($h);
        $dir = $h->tempDir('lists');
        $items = array_map(static fn (int $id): array => [
            'ref' => "product/$id", 'title' => "Thing $id", 'categories' => ['Tables'], 'words' => str_repeat("word\n", 240),
        ], range(1, 200));
        $files = $f['call']('planLists', [$dir, ['items' => $items, 'pictures' => [['ref' => 'attachment/9', 'name' => 'a.jpg', 'alt' => '', 'used' => ['product/1']]]]]);

        $h->assertSame('everything.md', $files[0]);
        $h->assertTrue(count($files) > 2, 'Split.');
        $all = '';

        foreach ($files as $file) {
            $text = (string) file_get_contents($dir . '/' . $file);
            $h->assertTrue(strlen($text) <= 90000, 'Read in one go.');
            $all .= $text;
        }

        $h->assertSame(201, substr_count($all, "\n"), 'One line for each thing.');
        $h->assertContains('product/200 | Thing 200 | in Tables | word word', $all);
        $h->assertContains('attachment/9 | picture a.jpg | no description | on product/1', $all);
    });
    $h->run('PLAN ASK: A SITE SERVED ON HTTP ONLY IS TOLD TO THE AI AS ONE FOR THE OWNER', function (Harness $h): void {
        foreach (['http://site.example' => true, 'https://site.example' => false] as $url => $said) {
            $f = FeatureFixture::make($h, ['site_url' => $url]);
            $f['db']->execute("INSERT INTO conversations (user_id, title, created_at, updated_at) VALUES (1, 'x', 0, 0)");
            $f['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context) VALUES (?, 'plan', 'x', 'running', '', 0, '')", [$f['db']->lastInsertId()]);
            [$told] = $f['call']('planForTurn', ['plan', $f['db']->lastInsertId(), null]);
            $h->assertSame($said, str_contains($told, 'not https'), $url);
        }
    });

    $h->run('PLAN ASK: WHAT IT SAYS IT LEAVES ALONE IS A SHOP\'S LIST ONLY WHERE THERE IS A SHOP', function (Harness $h) use ($setUp): void {
        [$f, , $turn] = $setUp($h);
        $rows = [['id' => 1, 'type' => 'page', 'title' => 'Rooms', 'url' => 'https://site.example/rooms/', 'words' => 'Six rooms.', 'length' => 10]];
        $f['handler']->useContentTransport(static function () use (&$rows): array {
            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'next' => 0, 'total' => count($rows), 'search' => false, 'items' => $rows, 'pictures' => []])];
        });
        $told = static fn (): string => $f['call']('planForTurn', ['plan', $turn(), ['dir' => $h->tempDir('pages'), 'names' => []]])[0];

        $noShop = $told();
        $h->assertContains('the server, the mailbox and email, https, files outside the website and user accounts', $noShop);
        $h->assertFalse(str_contains($noShop, 'delivery settings, user accounts and prices are left alone'), 'No shop, so no shop\'s list.');

        $rows[] = ['id' => 2, 'type' => 'product', 'title' => 'Oak table', 'url' => 'https://site.example/product/oak-table/', 'words' => 'A table.', 'length' => 8];
        $h->assertContains('orders, customers, payment, tax, delivery settings, user accounts and prices are left alone', $told());
    });

    $h->run('PLAN ASK: THE SITE AS THE WEBSITE LISTS IT IS TOLD TO THE AI, FILLS A GROUP BY ITS CHECK, AND GIVES THE MAKER ITS STYLE', function (Harness $h) use ($setUp): void {
        [$f, $chat, $turn] = $setUp($h);
        $good = 'A solid oak table with four legs and a drawer. ' . str_repeat('It sits well in a small kitchen or a hall. ', 6);
        $rows = [
            ['id' => 1, 'type' => 'product', 'title' => 'Elm stool', 'url' => 'https://site.example/product/elm-stool/', 'words' => '', 'length' => 0, 'categories' => ['Chairs'], 'picture' => 9, 'uses' => [9]],
            ['id' => 2, 'type' => 'product', 'title' => 'Oak table', 'url' => 'https://site.example/product/oak-table/', 'words' => $good, 'length' => strlen($good), 'categories' => ['Tables']],
        ];
        $f['handler']->useContentTransport(static fn (string $url, string $body): array => ['status' => 200, 'body' => (string) json_encode([
            'ok' => true, 'next' => 0, 'total' => 2, 'search' => false, 'items' => $rows,
            'pictures' => [['id' => 9, 'name' => 'elm-stool.jpg', 'url' => 'https://site.example/elm.jpg', 'alt' => '', 'bytes' => 100]],
        ])]);

        $dir = $h->tempDir('pages');
        [$told, $pages] = $f['call']('planForTurn', ['plan', $turn(), ['dir' => $dir, 'names' => []]]);
        $h->assertContains('- no_words (no words at all): 1', $told);
        $h->assertContains('- no_alt (a picture with no description): 1', $told);
        $h->assertContains('everything.md', $told);
        $h->assertContains('What only reading finds', $told, 'How a job is weighed comes from skills/plan/SKILL.md.');
        $h->assertContains('The fault itself is a YOU line, whatever is done to the words', $told, 'Rewording a report of a fault mends nothing.');
        $h->assertTrue(isset($pages['names']['everything.md']));
        $h->assertContains('product/1 | Elm stool | in Chairs |', (string) file_get_contents($dir . '/everything.md'));

        $log = new StreamLog($h->tempDir('stream') . '/s.jsonl');
        $log->create();
        $f['call']('planFromTurn', [$chat, $turn(), 'What is wrong?', "GROUP: Write the descriptions | a\nEACH: Write.\nALL: no_words", $log]);
        $h->assertSame(['product/1/content'], array_column($f['db']->select('SELECT ref FROM plan_items'), 'ref'));

        $known = $f['call']('planKnown', [1, [5 => ['ref' => 'product/1/content', 'title' => 'Elm stool', 'field' => 'content', 'value' => '']]]);
        $h->assertSame(['Chairs'], $known['things'][0]['categories']);
        $h->assertSame('elm-stool.jpg', $known['things'][0]['picture']);
        $h->assertContains("a product's content: A solid oak table", $known['style']);
    });

    $h->run('PLAN ASK: A THING THE GROUP NAMES AS THE ONE TO FOLLOW IS GIVEN TO THE MAKER, WHEREVER IT STANDS IN THE LIST', function (Harness $h) use ($setUp): void {
        [$f] = $setUp($h);
        $row = static fn (int $id, string $words): array => ['id' => $id, 'type' => 'product', 'title' => "Thing $id", 'url' => "https://site.example/?p=$id",
            'words' => $words, 'length' => strlen($words), 'categories' => []];
        $long = str_repeat('It sits well in a small kitchen or a hall. ', 6);
        $rows = [$row(1, 'First words. ' . $long), $row(2, 'Second words. ' . $long), $row(3, 'The words to follow.'), $row(4, '')];
        $f['handler']->useContentTransport(static fn (): array => ['status' => 200, 'body' => (string) json_encode(
            ['ok' => true, 'next' => 0, 'total' => 4, 'search' => false, 'items' => $rows, 'pictures' => []]
        )]);
        $read = [5 => ['ref' => 'product/4/content', 'title' => 'Thing 4', 'field' => 'content', 'value' => '']];

        $style = $f['call']('planKnown', [1, $read, 'Write it like product/3/content: warm, two sentences.'])['style'];
        $h->assertTrue(str_starts_with($style, "- the one to follow, a product's content: The words to follow."), $style);
        $h->assertContains('First words.', $style);
        $h->assertFalse(str_contains($style, 'Second words.'), 'Still two at most.');
    });

    $h->run('PLAN ASK: A QUESTION IS GIVEN THE NAMES THE CHECKS FOUND, WHAT HISTORY HOLDS, AND WHAT IS NEW SINCE THE LAST PLAN', function (Harness $h) use ($setUp): void {
        [$f, $chat, $turn] = $setUp($h);
        $rows = [['id' => 1, 'type' => 'product', 'title' => 'Elm stool', 'url' => 'https://site.example/product/elm-stool/', 'words' => '', 'length' => 0]];
        $f['handler']->useContentTransport(static function () use (&$rows): array {
            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'next' => 0, 'total' => count($rows), 'search' => false, 'items' => $rows, 'pictures' => []])];
        });
        $ask = static fn (): string => $f['call']('planForTurn', ['plan', $turn(), ['dir' => $h->tempDir('pages'), 'names' => []]])[0];

        $told = $ask();
        $h->assertContains('- no_words (no words at all): 1: Elm stool', $told);
        $h->assertContains('nothing has been published here', $told);
        $h->assertContains('orders, customers, payment', $told);
        $h->assertContains('OFFER:', $told);
        $h->assertFalse(str_contains($told, 'last plan'), 'No plan yet.');

        $f['db']->execute("INSERT INTO changes (conversation_id, title, summary, status, created_at, decided_at) VALUES (?, 'Shorter answer time', '', 'applied', 0, ?)", [$chat, 86400]);
        $f['db']->execute("INSERT INTO changes (conversation_id, title, summary, status, created_at, decided_at) VALUES (?, 'A draft', '', 'proposed', 0, null)", [$chat]);
        $told = $ask();
        $h->assertContains('| 2 January 1970 | live | Shorter answer time', $told);
        $h->assertContains('take in the past seven days up to today', $told, '"Last week" leaves nothing out from a few days ago.');
        // More than forty in one week: each of them is told, and an older one past the forty is not.
        for ($n = 1; $n <= 45; $n++) {
            $f['db']->execute("INSERT INTO changes (conversation_id, title, summary, status, created_at, decided_at) VALUES (?, ?, '', 'applied', 0, ?)", [$chat, 'Week change ' . $n . '.', time() + 3600]);
        }

        $many = $ask();
        $h->assertContains('Week change 1.', $many);
        $h->assertFalse(str_contains($many, 'Shorter answer time'), 'Old, and past the newest forty.');
        $h->assertContains('only the newest 45 of', $many);
        $f['db']->execute("DELETE FROM changes WHERE title LIKE 'Week change %'");
        $h->assertFalse(str_contains($told, 'A draft'), 'Only what was published.');
        $h->assertContains('CHANGE: <number>', $told);

        $log = new StreamLog($h->tempDir('stream') . '/s.jsonl');
        $log->create();
        $f['call']('planFromTurn', [$chat, $turn(), 'What is wrong with my shop?', "GROUP: Write | a\nEACH: Write.\nALL: no_words", $log]);
        $h->assertContains('nothing new', $ask());
        $rows[] = ['id' => 2, 'type' => 'product', 'title' => 'Ash bench', 'url' => 'https://site.example/product/ash-bench/', 'words' => '', 'length' => 0];
        $told = $ask();
        $h->assertContains('"What is wrong with my shop?"', $told);
        $h->assertContains('product/2/content', $told);
        $h->assertContains('1 new product (product/2)', $told);
        $h->assertFalse(str_contains($told, 'product/1/content'), 'Only the new.');

        // A thing seen for one fault is new for another.
        $rows[0]['words'] = 'Elm.';
        $rows[0]['length'] = 4;
        $h->assertContains('product/1/content', $ask());

        // Another person is told nothing of what this one asked.
        $theirs = (int) $f['client']->call('conversation.create', $f['editor']['auth'] + ['title' => 'theirs'])['id'];
        $f['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, stream_path, started_at, context) VALUES (?, 'plan', 'x', 'running', '', 0, '')", [$theirs]);
        $told = $f['call']('planForTurn', ['plan', $f['db']->lastInsertId(), ['dir' => $h->tempDir('pages2'), 'names' => []]])[0];
        $h->assertFalse(str_contains($told, 'What is wrong with my shop?') || str_contains($told, 'last plan'), $told);
    });
    $h->run('PLAN ASK: THE MAKER IS TOLD WHERE A PICTURE IS, SO THAT IT DESCRIBES WHAT IT SHOWS, AND NEVER A FILE THAT IS NOT A PICTURE OF THE SITE', function (Harness $h) use ($setUp): void {
        [$f] = $setUp($h);
        @mkdir($f['site'] . '/uploads', 0700, true);
        file_put_contents($f['site'] . '/uploads/IMG 1.jpg', 'picture');
        file_put_contents($f['site'] . '/uploads/notes.txt', 'words');
        $outside = basename($f['site']) . '-outside.jpg';
        file_put_contents(dirname($f['site']) . '/' . $outside, 'picture');
        $see = static function (string $url) use ($f): ?string {
            $item = ['ref' => 'attachment/9/alt', 'title' => 'IMG 1', 'field' => 'alt', 'value' => '', 'url' => $url];

            return $f['call']('planKnown', [1, [5 => $item]])['things'][0]['see'] ?? null;
        };
        $f['handler']->useContentTransport(static fn (): array => ['status' => 200, 'body' => '{"ok":true,"next":0,"total":0,"search":false,"items":[],"pictures":[]}']);

        $h->assertSame(realpath($f['site'] . '/uploads/IMG 1.jpg'), $see('https://site.example/uploads/IMG%201.jpg?v=2'));
        $h->assertSame(null, $see('https://site.example/uploads/notes.txt'));
        $h->assertSame(null, $see('https://site.example/uploads/gone.jpg'));
        $h->assertSame(null, $see('https://site.example/../' . $outside));
        $h->assertSame(null, $see('https://site.example/uploads/%2e%2e/%2e%2e/' . $outside));
        $h->assertSame(null, $see(''));
    });
};
