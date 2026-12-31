<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * How one part of the page looks, one of the site's colours, a phone number or an address
 * everywhere, and the to do list. Each change waits for review; none of them writes to the site.
 */
return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';

    $conversation = static fn (array $f, string $who = 'owner'): int =>
        (int) $f['verb']('conversation.create', $f[$who]['auth'] + ['title' => 'work'])['id'];

    $staged = static function (array $f, int $id, string $path): string {
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

        return (string) @file_get_contents($dir . '/' . $path);
    };

    $items = static fn (array $f, int $id): array =>
        (array) json_decode((string) $f['db']->selectOne('SELECT items FROM changes WHERE id = ?', [$id])['items'], true);

    // ---------------------------------------------------------- how it looks --

    $h->run('LOOK: a rule at the end of the page\'s own stylesheet, as a waiting change', function (Harness $h) use ($theme, $conversation, $staged, $items): void {
        $f = F::make($h);
        $live = (string) file_get_contents($f['site'] . '/' . F::CSS);
        $r = $f['verb']('change.look', $f['owner']['auth'] + [
            'conversation_id' => $conversation($f),
            'selector' => 'main > section.intro:nth-of-type(2) > h1',
            'sheets' => ['/' . $theme . 'other.css?v=1', '/' . F::CSS . '?ver=6.4'],
            'styles' => ['color' => '#1D4ED8', 'background' => '#fff', 'size' => 40, 'weight' => 'bold', 'align' => 'center'],
            'was' => ['color' => '#000000', 'size' => 32],
            'words' => 'Rooms by the sea',
        ]);
        $h->assertSame('made', $r['status']);
        $now = $staged($f, $r['change_id'], F::CSS);
        $h->assertTrue(str_starts_with($now, $live), 'What was there stays as it was.');
        $h->assertContains("main > section.intro:nth-of-type(2) > h1 {\n    color: #1d4ed8 !important;\n    background-color: #ffffff !important;", $now);
        $h->assertContains('font-size: 40px !important;', $now);
        $h->assertContains('font-weight: 700 !important;', $now);
        $h->assertContains('text-align: center !important;', $now);
        $h->assertContains('/* Webgentic: Rooms by the sea */', $now);
        $h->assertSame($live, (string) file_get_contents($f['site'] . '/' . F::CSS), 'The site is untouched.');
        $h->assertSame('proposed', $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$r['change_id']])['status']);

        $item = $items($f, $r['change_id'])[0];
        $h->assertContains('“Rooms by the sea” is now blue, on a white background, bigger at 40 pixels, bold and in the middle.', $item['text']);
        $h->assertSame(['kind' => 'colour', 'from' => '#000000', 'to' => '#1d4ed8'], $item['show']);
        $got = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $r['change_id']]);
        $h->assertSame($item['show'], $got['change']['items'][0]['show'] ?? null, 'The review gets the colours too.');
    });

    $h->run('LOOK: space inside, above and below, corners and a font, each only within its limits', function (Harness $h) use ($conversation, $staged, $items): void {
        $f = F::make($h);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'selector' => '#offer', 'sheets' => ['/' . F::CSS], 'words' => 'Half price'];
        $r = $f['verb']('change.look', $ask + [
            'styles' => ['inside' => [24, 32, 24, 32], 'above' => 0, 'below' => 40, 'corner' => 12, 'font' => 'Georgia, "Times New Roman", serif'],
            'was' => ['inside' => [16, 24, 16, 24], 'above' => 10, 'below' => 60, 'corner' => 0],
        ]);
        $now = $staged($f, $r['change_id'], F::CSS);
        $h->assertContains("    padding: 24px 32px 24px 32px !important;\n    margin-top: 0px !important;\n    margin-bottom: 40px !important;\n    border-radius: 12px !important;\n    font-family: Georgia, \"Times New Roman\", serif !important;\n}", $now);
        $h->assertContains('with more space inside, with no space above (0 pixels), with less space below (40 pixels), with rounded corners and in Georgia', $items($f, $r['change_id'])[0]['text']);

        foreach ([['inside' => [1, 2, 3]], ['inside' => [1, 2, 3, 401]], ['inside' => ['1px', 2, 3, 4]], ['above' => -1], ['below' => '8px;color:red'], ['corner' => 401]] as $bad) {
            $h->assertContains('Choose what', F::refusal(fn () => $f['verb']('change.look', $ask + ['styles' => $bad])), (string) json_encode($bad));
        }

        $h->assertContains('fonts on offer', F::refusal(fn () => $f['verb']('change.look', $ask + ['styles' => ['font' => 'Comic Sans MS, cursive']])));
    });

    $h->run('LOOK: hiding a part, everywhere or on phones only', function (Harness $h) use ($conversation, $staged): void {
        $f = F::make($h);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'selector' => '#offer', 'sheets' => ['/' . F::CSS], 'words' => 'Half price'];
        $r = $f['verb']('change.look', $ask + ['hide' => 'all', 'styles' => ['color' => '#ff0000']]);
        $now = $staged($f, $r['change_id'], F::CSS);
        $h->assertContains("#offer {\n    display: none !important;\n}", $now);
        $h->assertFalse(str_contains($now, '#ff0000'), 'A hidden part has no colour to show.');
        $r = $f['verb']('change.look', $ask + ['hide' => 'phone']);
        $h->assertContains("@media (max-width: 767px) {\n    #offer {\n        display: none !important;\n    }\n}", $staged($f, $r['change_id'], F::CSS));
        $h->assertContains('on phones', (string) $f['db']->selectOne('SELECT title FROM changes WHERE id = ?', [$r['change_id']])['title']);
    });

    $h->run('LOOK: nothing sent can be read as code', function (Harness $h) use ($conversation, $staged): void {
        $f = F::make($h);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'sheets' => ['/' . F::CSS], 'styles' => ['color' => '#ff0000']];

        foreach (['', 'h1 { } body', 'h1, body', 'h1/*', '*', 'a[href="x"]', 'h1:hover', '@import', "h1\nbody", 'h1;', 'p::before', 'a  > b', '> a', 'h1 >', '\\68 1', str_repeat('div > ', 20) . 'p', 'div#x:nth-of-type(0)'] as $bad) {
            $h->assertContains('Point at', F::refusal(fn () => $f['verb']('change.look', $ask + ['selector' => $bad])), $bad);
        }

        foreach (['body', 'html', 'html > body', 'body > main', 'main', 'body.home', 'html > body#top.home', 'main:nth-of-type(1)'] as $whole) {
            $h->assertContains('whole page', F::refusal(fn () => $f['verb']('change.look', $ask + ['selector' => $whole])), $whole);
        }

        foreach (['form', 'h1', 'li:nth-of-type(2) > a', 'main > form', 'ul li'] as $any) {
            $h->assertContains('could change them all', F::refusal(fn () => $f['verb']('change.look', $ask + ['selector' => $any])), $any);
        }

        $h->assertContains('Choose what', F::refusal(fn () => $f['verb']('change.look', ['styles' => [], 'hide' => ['all']] + $ask + ['selector' => '.a'])));
        $bare = ['sheets' => ['/' . F::CSS], 'selector' => '.a h1', 'conversation_id' => $ask['conversation_id']] + $f['owner']['auth'];

        foreach ([[], 'red', ['color' => 'red'], ['color' => '#12345'], ['color' => "#fff;}"], ['size' => 4], ['size' => '40px'], ['size' => 4000], ['weight' => '700'], ['align' => 'justify'], ['color' => ['#fff']]] as $bad) {
            $h->assertContains('Choose what', F::refusal(fn () => $f['verb']('change.look', $bare + ['styles' => $bad])));
        }

        // Words that would end the comment they are written in, or start another.
        $r = $f['verb']('change.look', $ask + ['selector' => '.a h1', 'words' => 'a */ body { display: none } /* @import <?php {{ x }}']);
        $now = $staged($f, $r['change_id'], F::CSS);
        $h->assertSame(1, substr_count($now, '*/'), $now);
        $h->assertFalse(str_contains($now, '<?'), $now);
        $h->assertFalse(str_contains($now, '{{'), $now);
        $h->assertSame(2, substr_count($now, '{'), $now);
    });

    $h->run('LOOK: only a stylesheet of this site that Webgentic may change, and that is whole', function (Harness $h) use ($theme, $conversation, $staged): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'broken.css', "h1 { color: red;\n");
        $h->writeFile($f['site'] . '/' . $theme . 'open.css', "h1 { color: red; } /* not closed\n");
        $h->writeFile($f['site'] . '/' . $theme . 'site.min.css', "h1{color:red}");
        $h->writeFile($f['site'] . '/wp-includes/core.css', "h1 { color: red; }\n");
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'selector' => '.a h1', 'styles' => ['color' => '#ff0000']];

        foreach ([null, [], ['/' . $theme . 'broken.css'], ['/' . $theme . 'open.css'], ['/' . $theme . 'site.min.css'], ['/wp-includes/core.css'], ['https://elsewhere.test/' . F::CSS], ['/../../etc/passwd'], ['/' . $theme . '../../../wp-config.php'], ['file:///etc/x.css'], ["/x\0.css"], [['x']]] as $sheets) {
            $h->assertSame('not_found', $f['verb']('change.look', $ask + ['sheets' => $sheets])['status'], (string) json_encode($sheets));
        }

        $h->writeFile($f['site'] . '/' . F::CSS, "h1 { color: red; }\r\np { margin: 0; }");
        $r = $f['verb']('change.look', $ask + ['sheets' => ['/' . F::CSS, '/' . $theme . 'broken.css']]);
        $now = $staged($f, $r['change_id'], F::CSS);
        $h->assertContains("p { margin: 0; }\r\n\r\n/* Webgentic: one part of the page */\r\n.a h1 {\r\n", $now, 'Its own line endings.');
        $h->assertSame(substr_count($now, "\n"), substr_count($now, "\r\n"));
    });

    $h->run('LOOK: someone else\'s conversation, no sign-in and no CSRF are refused', function (Harness $h) use ($conversation): void {
        $f = F::make($h);
        $mine = $conversation($f);

        $payload = ['selector' => '.a h1', 'sheets' => ['/' . F::CSS], 'styles' => ['color' => '#ff0000'], 'conversation_id' => $mine];
        F::refusal(fn () => $f['verb']('change.look', $f['editor']['auth'] + $payload));
        F::refusal(fn () => $f['verb']('change.look', ['token' => $f['owner']['auth']['token']] + $payload));
        F::refusal(fn () => $f['verb']('change.look', $payload));

        $h->assertSame(0, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
    });

    // ------------------------------------------------------ the site's colours --

    $h->run('COLOUR: found by what is a colour, not by what looks like one', function (Harness $h): void {
        $css = "#abc { color: #ABC; background: url(#abc) }\n/* #abc */ .x:not(#abc) { border: 1px solid #aabbcc; content: '#abc' }\n@media (min-width: 1px) { a:hover { color: #abcd; fill: #abc } }\n.y { --brand: #AABBCC; background: url(x.png#abc) }";
        $found = Handler::scanCss($css);
        $h->assertTrue($found['whole']);
        $h->assertSame(['#ABC', '#aabbcc', '#abc', '#AABBCC'], array_map(static fn (array $c): string => substr($css, $c[0], $c[1]), $found['colours']));
        $h->assertSame(['#aabbcc'], array_values(array_unique(array_column($found['colours'], 2))));

        foreach (['a {', 'a { } }', '/* x', 'a { b: "x }', 'a { b: url(x ', "@import 'x.css'", 'a {} b', 'a {} b /* c */'] as $broken) {
            $h->assertFalse(Handler::scanCss($broken)['whole'], $broken);
        }

        foreach (['#ffffff' => 'white', '#000000' => 'black', '#1d4ed8' => 'blue', '#0b1f4d' => 'dark blue', '#dc2626' => 'red', '#fef9c3' => 'pale yellow', '#16a34a' => 'green', '#808080' => 'grey', '#e5e7eb' => 'pale grey'] as $hex => $name) {
            $h->assertSame($name, Handler::colourWord($hex), $hex);
        }
    });

    // ---------------------------------------- a phone number, an email address --

    // -------------------------------------------- what a hand-made change says --

    $h->run('A HAND-MADE CHANGE: the review has it in plain words', function (Harness $h) use ($theme, $conversation): void {
        $f = F::make($h);
        $h->writeFile($f['site'] . '/' . $theme . 'page.php', "<a href=\"/old\">Book a room</a>\n");
        $r = $f['verb']('change.link', $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'href' => '/old', 'words' => 'Book a room', 'to' => '/new']);
        $items = $f['verb']('change.show', $f['owner']['auth'] + ['change_id' => $r['change_id']])['change']['items'];
        $h->assertSame(1, count($items));
        $h->assertContains('/new', $items[0]['text']);
        $h->assertFalse($items[0]['code']);
    });

    $h->run('LOOK: a site in a folder, or with www in front, finds its own stylesheet', function (Harness $h) use ($conversation): void {
        $f = F::make($h, ['site_url' => 'https://example.test/shop']);
        $ask = $f['owner']['auth'] + ['conversation_id' => $conversation($f), 'selector' => '.a h1', 'styles' => ['color' => '#ff0000']];

        foreach (['/shop/' . F::CSS, 'https://www.example.test/shop/' . F::CSS] as $sheet) {
            $h->assertSame('made', $f['verb']('change.look', $ask + ['sheets' => [$sheet]])['status'], $sheet);
        }

        foreach (['https://other.test/shop/' . F::CSS, '/shop/../../secret.css', '/shop/%2e%2e/%2e%2e/x.css'] as $sheet) {
            $h->assertSame('not_found', $f['verb']('change.look', $ask + ['sheets' => [$sheet]])['status'], $sheet);
        }
    });

    $h->run('COLOUR: many named colours, or many comments, are still quick', function (Harness $h) use ($theme, $conversation): void {
        $f = F::make($h);
        $names = '';

        for ($at = 0; $at < 20000; $at++) {
            $names .= '--n' . $at . ': #' . sprintf('%06x', $at) . '; ';
        }

        $h->writeFile($f['site'] . '/' . $theme . 'names.css', ':root { ' . $names . "}\n");
        $start = microtime(true);
        $f['verb']('site.colours', $f['owner']['auth']);
        $h->assertTrue(microtime(true) - $start < 3, 'It took ' . round(microtime(true) - $start, 1) . ' seconds.');
        $start = microtime(true);
        Handler::scanCss('a' . str_repeat('/**/', 250000));
        $h->assertTrue(microtime(true) - $start < 2, 'It took ' . round(microtime(true) - $start, 1) . ' seconds.');
    });

    // ------------------------------------------------------------ the to do list --

    $h->run('TO DO: jobs kept for later, each person\'s own', function (Harness $h): void {
        $f = F::make($h);
        $mine = $f['owner']['auth'];
        $r = $f['verb']('todo.add', $mine + ['jobs' => ['Fix the menu', '  ', "Two\nlines\u{202E}", 'Fix the menu'], 'page' => '/rooms']);
        $h->assertSame(2, $r['added']);
        $h->assertSame(['Fix the menu', "Two\nlines"], array_column($r['todos'], 'body'));
        $h->assertSame('/rooms', $r['todos'][0]['page']);
        $h->assertSame(0, $f['verb']('todo.add', $mine + ['jobs' => ['Fix the menu']])['added'], 'Not kept twice.');

        $id = $r['todos'][0]['id'];
        $r = $f['verb']('todo.update', $mine + ['todo_id' => $id, 'done' => true]);
        $h->assertSame([["Two\nlines", false], ['Fix the menu', true]], array_map(static fn (array $t): array => [$t['body'], $t['done']], $r['todos']));
        $r = $f['verb']('todo.update', $mine + ['todo_id' => $id, 'done' => false, 'body' => 'Fix the top menu']);
        $h->assertSame('Fix the top menu', $r['todos'][0]['body']);

        // Nobody else's list, in any direction.
        $other = $f['editor']['auth'];
        $h->assertSame([], $f['verb']('todo.list', $other)['todos']);
        $h->assertContains('not on your list', F::refusal(fn () => $f['verb']('todo.update', $other + ['todo_id' => $id, 'done' => true])));
        $f['verb']('todo.delete', $other + ['todo_id' => $id]);
        $h->assertSame(2, count($f['verb']('todo.list', $mine)['todos']));
        $h->assertSame(1, count($f['verb']('todo.delete', $mine + ['todo_id' => $id])['todos']));

        F::refusal(fn () => $f['verb']('todo.add', ['token' => $mine['token'], 'jobs' => ['x']]));
        F::refusal(fn () => $f['verb']('todo.list', []));
        $h->assertContains('Write the job', F::refusal(fn () => $f['verb']('todo.add', $mine + ['jobs' => [' ', 4, ['x']]])));
        $h->assertContains('holds 100', F::refusal(fn () => $f['verb']('todo.add', $mine + ['jobs' => array_map(static fn (int $i): string => 'Job ' . $i, range(1, 101))])));
    });
};
