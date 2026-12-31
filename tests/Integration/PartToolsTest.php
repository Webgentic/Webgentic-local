<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\PlainMarkup;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Parts of a page found in the site's own files (a card, a list line, a table row, a menu entry):
 * another after it, moved past its siblings, or taken out. Always a change waiting for review.
 */
return static function (Harness $h): void {
    $T = 'wp-content/themes/demo/';

    $conversation = static fn (array $f, string $who = 'owner'): int =>
        (int) $f['verb']('conversation.create', $f[$who]['auth'] + ['title' => 'work'])['id'];

    $staged = static function (array $f, int $id, string $path): string {
        $dir = (string) $f['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

        return (string) @file_get_contents($dir . '/' . $path);
    };

    $changes = static fn (array $f): int => (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];

    /** A fixture with these files (name under the theme => bytes). */
    $site = static function (Harness $h, array $files) use ($T): array {
        $f = F::make($h);

        foreach ($files as $name => $bytes) {
            $h->writeFile($f['site'] . '/' . $T . $name, $bytes);
        }

        return $f;
    };

    /** The payload that points at a part (key is the words as typed, whitespace-free comparison is done by the server). */
    $point = static fn (array $f, int $conv, string $tag, string $words, array $more = []): array =>
        array_replace($f['owner']['auth'] + ['conversation_id' => $conv, 'tag' => $tag, 'key' => $words, 'words' => $words, 'seen' => 1], $more);

    $cards = "<div class=\"row\">\n    <div class=\"card\" id=\"c1\">\n        <h3>Garden Suite</h3>\n        <p>Sleeps four guests</p>\n        <a href=\"/rooms/garden\" id=\"b1\">See more</a>\n    </div>\n    <div class=\"card\">\n        <h3>Harbour View</h3>\n        <p>Sleeps two guests</p>\n        <a href=\"/rooms/harbour\">See more</a>\n    </div>\n</div>\n";

    // ------------------------------------------------------------------ add --

    $h->run('PART ADD: a card is copied after itself with new words and link, ids stripped, indentation kept', function (Harness $h) use ($site, $conversation, $point, $staged, $cards, $T): void {
        foreach (['card.php', 'card.html'] as $file) {
            $f = $site($h, [$file => $cards]);
            $r = $f['verb']('change.part', $point($f, $conversation($f), 'div', 'Garden Suite Sleeps four guests See more', [
                'action' => 'add', 'texts' => ['Tom & <Jerry> Suite', 'Sleeps six', 'Read on'], 'links' => ['/rooms/new?a=1&b=2'],
            ]));
            $h->assertSame('made', $r['status'], $file);
            $want = "<div class=\"row\">\n    <div class=\"card\" id=\"c1\">\n        <h3>Garden Suite</h3>\n        <p>Sleeps four guests</p>\n        <a href=\"/rooms/garden\" id=\"b1\">See more</a>\n    </div>\n"
                . "    <div class=\"card\">\n        <h3>Tom &amp; &lt;Jerry&gt; Suite</h3>\n        <p>Sleeps six</p>\n        <a href=\"/rooms/new?a=1&amp;b=2\">Read on</a>\n    </div>\n"
                . substr($cards, (int) strpos($cards, "    <div class=\"card\">\n        <h3>Harbour"));
            $h->assertSame($want, $staged($f, $r['change_id'], $T . $file), $file);
            $h->assertSame($cards, (string) file_get_contents($f['site'] . '/' . $T . $file), 'Live site untouched.');
            $row = $f['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$r['change_id']]);
            $h->assertSame('proposed', $row['status']);
        }
    });

    $h->run('PART ADD: a list item, a table row and a menu entry; a plain copy needs no texts', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $src = "<ul>\n  <li>Alpha</li>\n  <li>Bravo</li>\n</ul>\n<table>\n<tr><td>Cell one</td><td>Cell two</td></tr>\n<tr><td>Cell three</td><td>Cell four</td></tr>\n</table>\n<nav><ul class=\"menu\"><li><a href=\"/about\">About us</a></li></ul></nav>\n";
        $f = $site($h, ['l.php' => $src]);
        $conv = $conversation($f);
        $p = $T . 'l.php';

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => 'add', 'texts' => ['Delta']]));
        $h->assertContains("<ul>\n  <li>Alpha</li>\n  <li>Delta</li>\n  <li>Bravo</li>\n</ul>", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Bravo', ['action' => 'add']));
        $h->assertContains("  <li>Bravo</li>\n  <li>Bravo</li>\n</ul>", $staged($f, $r['change_id'], $p), 'A plain copy of the last item.');

        $r = $f['verb']('change.part', $point($f, $conv, 'tr', 'Cell one Cell two', ['action' => 'add', 'texts' => ['New one', 'New two']]));
        $h->assertContains("<tr><td>Cell one</td><td>Cell two</td></tr>\n<tr><td>New one</td><td>New two</td></tr>\n<tr><td>Cell three", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'About us', ['action' => 'add', 'texts' => ['Contact'], 'links' => ['/contact']]));
        $h->assertContains('<li><a href="/about">About us</a></li><li><a href="/contact">Contact</a></li></ul>', $staged($f, $r['change_id'], $p));
    });

    $h->run('PART WORDS: several cells of one table at once, where the same words are elsewhere too', function (Harness $h) use ($site, $conversation, $point, $staged, $changes, $T): void {
        $table = "<table id=\"prices\">\r\n<tr><td>Spring</td><td>&pound;85</td></tr>\r\n<tr><td>Summer</td><td>&pound;85</td></tr>\r\n</table>\r\n";
        $f = $site($h, ['p.php' => $table, 'other.php' => "<p>From <b>&pound;85</b> a night</p>\n"]);
        $conv = $conversation($f);
        $ask = $point($f, $conv, 'table', 'Spring £85 Summer £85', ['action' => 'words', 'texts' => ['Spring', '£85', 'High <b>summer</b>', '£99 & up']]);
        $r = $f['verb']('change.part', $ask);
        $h->assertSame('made', $r['status']);
        $h->assertSame(
            "<table id=\"prices\">\r\n<tr><td>Spring</td><td>&pound;85</td></tr>\r\n<tr><td>High &lt;b&gt;summer&lt;/b&gt;</td><td>£99 &amp; up</td></tr>\r\n</table>\r\n",
            $staged($f, $r['change_id'], $T . 'p.php'),
            'Its id stays, and only the cells that changed do.'
        );
        $row = $f['db']->selectOne('SELECT title, summary FROM changes WHERE id = ?', [$r['change_id']]);
        $h->assertSame('Change “Summer” and 1 more', $row['title']);
        $h->assertContains('“£85” becomes “£99 & up”', (string) $row['summary']);

        $before = $changes($f);
        $same = $f['verb']('change.part', array_replace($ask, ['texts' => ['Spring', '£85', 'Summer', '£85']]));
        $h->assertSame('not_found', $same['status'], 'Nothing different.');
        $few = $f['verb']('change.part', array_replace($ask, ['texts' => ['Spring', '£85']]));
        $h->assertSame('not_found', $few['status'], 'Not as many as are there.');
        $h->assertSame($before, $changes($f));
    });

    $h->run('PART: words nobody typed over stay byte for byte, and only links changed is no change of words', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $long = str_repeat('Every room has a view of the sea. ', 80);
        $src = "<ul>\n<li><h3>It\u{2019}s &ldquo;quiet&rdquo;</h3><p>{$long}</p><pre>one\n  two</pre><a href=\"/a\">More</a></li>\n<li><p>Other</p></li>\n</ul>\n";
        $f = $site($h, ['l.php' => $src]);
        $conv = $conversation($f);
        $words = 'It’s “quiet” ' . $long . ' one two More';
        $ask = $point($f, $conv, 'li', $words);

        $r = $f['verb']('change.part', $ask + ['action' => 'words', 'texts' => [null, null, null, 'Read on']]);
        $h->assertSame('made', $r['status']);
        $h->assertSame(str_replace('>More<', '>Read on<', $src), $staged($f, $r['change_id'], $T . 'l.php'));

        $r = $f['verb']('change.part', $ask + ['action' => 'add', 'texts' => ['Loud', null, null, null]]);
        $h->assertContains("<li><h3>Loud</h3><p>{$long}</p><pre>one\n  two</pre><a href=\"/a\">More</a></li>\n", $staged($f, $r['change_id'], $T . 'l.php'));

        $r = $f['verb']('change.part', $ask + ['action' => 'words', 'texts' => [null, null, null, null], 'links' => ['/b']]);
        $h->assertSame('not_found', $r['status']);
        $h->assertContains('like that already', $r['message']);
    });

    $h->run('PART ADD: an id with no space after it, and a page with no Latin letters', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $f = $site($h, ['l.php' => "<ul>\n<li id=\"one\"class=\"item\">Alpha</li>\n<li class=\"item\">Καλημέρα κόσμε</li>\n</ul>\n"]);
        $conv = $conversation($f);
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => 'add', 'texts' => ['Bravo']]));
        $h->assertContains("<li id=\"one\"class=\"item\">Alpha</li>\n<li class=\"item\">Bravo</li>\n", $staged($f, $r['change_id'], $T . 'l.php'));
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Καλημέρα κόσμε', ['action' => 'add', 'texts' => ['Νέο']]));
        $h->assertContains("Καλημέρα κόσμε</li>\n<li class=\"item\">Νέο</li>\n", $staged($f, $r['change_id'], $T . 'l.php'));
    });

    $h->run('PART: tied pieces are not copied, and "shown if, shown else" is left alone', function (Harness $h) use ($site, $conversation, $point, $changes): void {
        $f = $site($h, ['t.html' => "<div>\n<section><a href=\"#one\">Open it</a><div id=\"one\">Panel words</div></section>\n<div><label for=\"nl\">Email</label><input id=\"nl\" name=\"nl\"></div>\n</div>\n"
            . "<main><p v-if=\"a\">Alpha</p>\n<p v-else>Bravo</p>\n<p>Charlie</p></main>\n"]);
        $conv = $conversation($f);

        foreach ([['section', 'Open it Panel words'], ['div', 'Email']] as [$tag, $words]) {
            $r = $f['verb']('change.part', $point($f, $conv, $tag, $words, ['action' => 'add', 'texts' => []]));
            $h->assertSame('not_found', $r['status'], $words);
            $h->assertContains('tied', $r['message']);
        }

        foreach ([['Charlie', 'move'], ['Alpha', 'remove'], ['Alpha', 'add']] as [$words, $action]) {
            $r = $f['verb']('change.part', $point($f, $conv, 'p', $words, ['action' => $action, 'by' => -1]));
            $h->assertSame('not_found', $r['status'], $words . $action);
            $h->assertContains('own code decides', $r['message']);
        }

        $h->assertSame(0, $changes($f));
    });

    // ----------------------------------------------------------------- move --

    $h->run('PART MOVE: never past code, a script, or something the page does not show there', function (Harness $h) use ($site, $conversation, $point, $staged, $changes, $T): void {
        $src = "<div>\n<p>Alpha</p>\n<section><?php if (\$x): ?><p>One</p><?php else: ?><p>Two</p><?php endif; ?></section>\n<p>Bravo</p>\n<script>var a = 1;</script>\n<p>Charlie</p>\n<p>Delta</p>\n</div>\n";
        $f = $site($h, ['m.php' => $src]);
        $conv = $conversation($f);
        $move = fn (string $words, int $by, array $more = []): array => $f['verb']('change.part', $point($f, $conv, 'p', $words, $more + ['action' => 'move', 'by' => $by]));

        $h->assertContains('by itself', $move('Alpha', 1)['message']);
        $h->assertContains('by itself', $move('Bravo', -1)['message']);
        $h->assertContains('something else between', $move('Bravo', 1)['message']);
        $h->assertContains('shows something else', $move('Delta', -1, ['earlier' => ['p:Sale']])['message']);
        $h->assertContains('shows something else', $move('Delta', -1, ['earlier' => []])['message']);
        $h->assertContains('shows something else', $move('Delta', -1, ['earlier' => ['div:Charlie']])['message']);
        $h->assertSame(0, $changes($f));

        $r = $move('Delta', -1, ['earlier' => ['p:Charlie', 'p:Bravo'], 'later' => ['div:Anything']]);
        $h->assertSame('made', $r['status']);
        $h->assertContains("</script>\n<p>Delta</p>\n<p>Charlie</p>\n</div>", $staged($f, $r['change_id'], $T . 'm.php'));
    });


    $h->run('PART MOVE: earlier, later, past several; refused at the ends and past loose text', function (Harness $h) use ($site, $conversation, $point, $staged, $changes, $T): void {
        $src = "<ul>\n  <li>One1</li>\n  <li>Two2</li>\n  <li>Three3</li>\n</ul>\n<ol>\n<li>Aa1</li>\ntext in between\n<li>Bb2</li>\n</ol>\n";
        $f = $site($h, ['m.php' => $src]);
        $conv = $conversation($f);
        $p = $T . 'm.php';

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Three3', ['action' => 'move', 'by' => -2]));
        $h->assertContains("<ul>\n  <li>Three3</li>\n  <li>One1</li>\n  <li>Two2</li>\n</ul>", $staged($f, $r['change_id'], $p));
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => 1]));
        $h->assertContains("<ul>\n  <li>Two2</li>\n  <li>One1</li>\n  <li>Three3</li>\n</ul>", $staged($f, $r['change_id'], $p));
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => 2]));
        $h->assertContains("<ul>\n  <li>Two2</li>\n  <li>Three3</li>\n  <li>One1</li>\n</ul>", $staged($f, $r['change_id'], $p));

        $before = $changes($f);
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => -1]));
        $h->assertSame('not_found', $r['status'], 'First one cannot go earlier.');
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Three3', ['action' => 'move', 'by' => 1]));
        $h->assertSame('not_found', $r['status'], 'Last one cannot go later.');
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => 3]));
        $h->assertSame('not_found', $r['status'], 'Past the end.');
        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Aa1', ['action' => 'move', 'by' => 1]));
        $h->assertSame('not_found', $r['status'], 'Loose text between.');
        $h->assertContains('between', (string) $r['message']);
        $h->assertSame($before, $changes($f), 'Nothing proposed.');
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => 0]))) !== '');
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'move', 'by' => 31]))) !== '');
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', $point($f, $conv, 'li', 'One1', ['action' => 'fly']))) !== '');
    });

    // --------------------------------------------------------------- remove --

    $h->run('PART REMOVE: the whole line goes when alone on it; inline stays tidy', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $src = "<ul>\n  <li>Alpha</li>\n  <li>Bravo</li>\n</ul>\n<p>Hello <b>Bold bit</b> tail</p>\n";
        $f = $site($h, ['r.php' => $src]);
        $conv = $conversation($f);
        $p = $T . 'r.php';

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => 'remove']));
        $h->assertSame("<ul>\n  <li>Bravo</li>\n</ul>\n<p>Hello <b>Bold bit</b> tail</p>\n", $staged($f, $r['change_id'], $p));
        $r = $f['verb']('change.part', $point($f, $conv, 'b', 'Bold bit', ['action' => 'remove']));
        $now = $staged($f, $r['change_id'], $p);
        $h->assertNotContains('Bold', $now);
        $h->assertContains("<ul>\n  <li>Alpha</li>\n  <li>Bravo</li>\n</ul>\n<p>Hello", $now);
        $h->assertTrue(preg_match('#<p>Hello ?tail</p>#', $now) === 1, 'Inline removal leaves one space, not two: ' . json_encode($now));
    });

    // ----------------------------------------------------------- seen, place --

    $h->run('PART: seen greater than the files hold means code repeats it, so not_found', function (Harness $h) use ($site, $conversation, $point, $changes): void {
        $f = $site($h, ['s.php' => "<?php foreach (\$rooms as \$r): ?>\n<div class=\"card\"><h3>Loop Room</h3></div>\n<?php endforeach; ?>\n"]);
        $r = $f['verb']('change.part', $point($f, $conversation($f), 'div', 'Loop Room', ['action' => 'remove', 'seen' => 3]));
        $h->assertSame('not_found', $r['status']);
        $h->assertTrue(isset($r['message']) && $r['message'] !== '');
        $h->assertSame(0, $changes($f));
    });

    $h->run('PART: the same part in two files asks which; place picks one, all does both', function (Harness $h) use ($site, $conversation, $point, $staged): void {
        $one = "<ul>\n  <li>Twin Words</li>\n  <li>Other</li>\n</ul>\n";
        $f = $site($h, ['a.php' => $one, 'b.php' => $one]);
        $conv = $conversation($f);
        $ask = $point($f, $conv, 'li', 'Twin Words', ['action' => 'remove', 'seen' => 2]);

        $r = $f['verb']('change.part', $ask);
        $h->assertSame('many', $r['status']);
        $h->assertSame(2, count($r['places']));
        $h->assertSame(1, $r['places'][0]['n']);
        $h->assertSame(2, $r['places'][1]['n']);
        $h->assertSame(2, $r['places'][0]['line']);

        // n counts over all the places found, from 1, and the path has to be the one at that number.
        $second = $r['places'][1];
        $r2 = $f['verb']('change.part', $ask + ['place' => ['path' => $second['path'], 'n' => $second['n']]]);
        $h->assertSame('made', $r2['status']);
        $h->assertSame("<ul>\n  <li>Other</li>\n</ul>\n", $staged($f, $r2['change_id'], $second['path']));
        $h->assertSame('', $staged($f, $r2['change_id'], $r['places'][0]['path']), 'The other file is not part of the change.');

        $h->assertContains('changed since', F::refusal(fn () => $f['verb']('change.part', $ask + ['place' => ['path' => $r['places'][0]['path'], 'n' => 2]])));

        $r3 = $f['verb']('change.part', $ask + ['place' => 'all']);
        $h->assertSame('made', $r3['status']);

        foreach ($r['places'] as $place) {
            $h->assertSame("<ul>\n  <li>Other</li>\n</ul>\n", $staged($f, $r3['change_id'], $place['path']));
        }
    });

    $h->run('PART: a box in a box with the same words is told apart by depth', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $f = $site($h, ['n.php' => "<section>\n<div class=\"o\"><div class=\"i\">Nest Words</div></div>\n</section>\n"]);
        $conv = $conversation($f);
        $p = $T . 'n.php';
        $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Nest Words', ['action' => 'remove', 'depth' => 1]));
        $h->assertSame('made', $r['status']);
        $h->assertSame("<section>\n<div class=\"o\"></div>\n</section>\n", $staged($f, $r['change_id'], $p));
        $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Nest Words', ['action' => 'remove']));
        $h->assertSame("<section>\n</section>\n", $staged($f, $r['change_id'], $p), 'Depth 0 is the outer one.');
        $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Nest Words', ['action' => 'remove', 'depth' => 2]));
        $h->assertSame('not_found', $r['status']);
    });

    // ------------------------------------------------------- wrong counts --

    $h->run('PART ADD: the wrong number of texts or links proposes nothing', function (Harness $h) use ($site, $conversation, $point, $changes, $cards): void {
        $f = $site($h, ['c.php' => $cards]);
        $conv = $conversation($f);

        foreach ([['texts' => ['only one']], ['texts' => ['a', 'b', 'c', 'd']], ['links' => ['/a', '/b']], ['links' => ['/a'], 'texts' => ['x']]] as $more) {
            $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Garden Suite Sleeps four guests See more', ['action' => 'add'] + $more));
            $h->assertSame('not_found', $r['status'], json_encode($more));
        }

        $h->assertSame(0, $changes($f));
    });

    // ------------------------------------------------- not certain, not touched --

    $h->run('PART: template code printing the words, unclosed or half-in-an-if parts are not touched', function (Harness $h) use ($site, $conversation, $point, $changes): void {
        $f = $site($h, [
            'p1.php' => "<div class=\"card\"><h3>Printed Words</h3><p><?= \$x ?></p></div>\n",
            'p2.php' => "<div class=\"card\"><h3>Unclosed Words</h3>\n<p>more</p>\n",
            'p3.php' => "<?php if (\$a): ?><div class=\"card\"><?php else: ?><div class=\"card wide\"><?php endif; ?>\n<h3>Branch Words</h3></div>\n",
            'p4.php' => "<ul><li>Loose Alpha<li>Loose Bravo</ul>\n",
            'p5.php' => "<div class=\"card\"><h3>Half {{ title }}</h3></div>\n",
        ]);
        $conv = $conversation($f);

        foreach ([['div', 'Printed Words'], ['div', 'Unclosed Words'], ['div', 'Branch Words'], ['li', 'Loose Alpha'], ['li', 'Loose Bravo'], ['div', 'Half']] as [$tag, $words]) {
            foreach (['remove', 'add', 'move'] as $action) {
                $r = $f['verb']('change.part', $point($f, $conv, $tag, $words, ['action' => $action, 'by' => 1]));
                $h->assertSame('not_found', $r['status'], "$words $action");
            }
        }

        $h->assertSame(0, $changes($f));
    });

    // ------------------------------------------------------------ security --

    $h->run('PART ADD: words and links never become code or markup in .php, .twig or .phtml files', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $src = "<ul>\n  <li><a href=\"/x\">Safe Item</a></li>\n</ul>\n";
        $evil = ['<script>alert(1)</script>', '<?php system($_GET[0]); ?>', '{{ 7*7 }} {% include "x" %} {!! $a !!}', 'He said "hi" and \'bye\' ${x} @if(1) [shortcode] %s `ls`'];

        foreach (['php', 'twig', 'phtml'] as $ext) {
            $f = $site($h, ['sec.' . $ext => $src]);
            $conv = $conversation($f);
            $p = $T . 'sec.' . $ext;

            foreach ($evil as $words) {
                $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Safe Item', ['action' => 'add', 'texts' => [$words], 'links' => ['/ok']]));
                $h->assertSame('made', $r['status'], $ext);
                $now = $staged($f, $r['change_id'], $p);

                foreach (['<script', '<?php', '{{', '{%', '{!!', '${', '@if', '[shortcode]', '`', '"hi"', '%s'] as $raw) {
                    $h->assertNotContains($raw, $now, "$ext: raw $raw");
                }

                $h->assertSame(2, preg_match_all('/<li>/', $now), 'One new line, not more: ' . $ext);
                $h->assertSame(2, substr_count($now, '<a '), $ext);
            }

            foreach (['javascript:alert(1)', 'data:text/html,x', 'vbscript:x', '/x" onclick="y', "/x'><script>", '/a{{b}}', '//'] as $link) {
                $msg = F::refusal(fn () => $f['verb']('change.part', $point($f, $conv, 'li', 'Safe Item', ['action' => 'add', 'texts' => ['ok'], 'links' => [$link]])));
                $h->assertTrue($msg !== '', "$ext link refused: $link");
            }

            $h->assertSame($src, (string) file_get_contents($f['site'] . '/' . $p));
        }
    });

    // ------------------------------------------------------------- refused --

    $h->run('PART: the page itself and the site notice are refused', function (Harness $h) use ($site, $conversation, $point, $changes): void {
        $f = $site($h, [
            'page.php' => "<html><head><title>T</title></head><body><main><p>Whole Page</p></main></body></html>\n",
            'n.php' => "<div>\n<!-- Webgentic notice -->\n<div class=\"wgl-notice\"><p>Notice Words</p></div>\n<!-- /Webgentic notice -->\n<p>Outside Notice</p>\n</div>\n",
        ]);
        $conv = $conversation($f);

        foreach (['html', 'body', 'main', 'head'] as $tag) {
            $msg = F::refusal(fn () => $f['verb']('change.part', $point($f, $conv, $tag, 'Whole Page', ['action' => 'remove'])));
            $h->assertContains('whole page', $msg, $tag);
        }

        foreach (['remove', 'add', 'move'] as $action) {
            $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Notice Words', ['action' => $action, 'by' => 1]));
            $h->assertSame('not_found', $r['status'], $action);
            $h->assertContains('notice', strtolower((string) $r['message']));
            $r = $f['verb']('change.part', $point($f, $conv, 'p', 'Notice Words', ['action' => $action, 'by' => 1]));
            $h->assertSame('not_found', $r['status'], 'inside the notice: ' . $action);
        }

        $h->assertSame(0, $changes($f));
    });

    $h->run('PART: WordPress block comments move and copy with their element', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $src = "<ul>\n<!-- wp:list-item -->\n<li>Alpha</li>\n<!-- /wp:list-item -->\n<!-- wp:list-item {\"className\":\"x y\"} -->\n<li>Bravo</li>\n<!-- /wp:list-item -->\n</ul>\n"
            . "<!-- wp:group -->\n<div class=\"wp-block-group\">\n<!-- wp:paragraph -->\n<p>Inner Words</p>\n<!-- /wp:paragraph -->\n</div>\n<!-- /wp:group -->\n"
            . "";
        $f = $site($h, ["w.php" => $src, "w2.php" => "<!-- wp:paragraph -->
<p>Half Words</p>
"]);
        $conv = $conversation($f);
        $p = $T . 'w.php';
        $a = "<!-- wp:list-item -->\n<li>Alpha</li>\n<!-- /wp:list-item -->";
        $b = "<!-- wp:list-item {\"className\":\"x y\"} -->\n<li>Bravo</li>\n<!-- /wp:list-item -->";

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Bravo', ['action' => 'move', 'by' => -1]));
        $h->assertContains("<ul>\n$b\n$a\n</ul>", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Bravo', ['action' => 'add', 'texts' => ['Delta']]));
        $h->assertContains("$b\n<!-- wp:list-item {\"className\":\"x y\"} -->\n<li>Delta</li>\n<!-- /wp:list-item -->\n</ul>", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => 'remove']));
        $h->assertContains("<ul>\n$b\n</ul>", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'div', 'Inner Words', ['action' => 'add', 'texts' => ['Copied']]));
        $h->assertContains("<!-- /wp:group -->\n<!-- wp:group -->\n<div class=\"wp-block-group\">\n<!-- wp:paragraph -->\n<p>Copied</p>\n<!-- /wp:paragraph -->\n</div>\n<!-- /wp:group -->\n", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'p', 'Inner Words', ['action' => 'add', 'texts' => ['Para']]));
        $h->assertContains("<!-- wp:paragraph -->\n<p>Inner Words</p>\n<!-- /wp:paragraph -->\n<!-- wp:paragraph -->\n<p>Para</p>\n<!-- /wp:paragraph -->\n</div>", $staged($f, $r['change_id'], $p));

        $r = $f['verb']('change.part', $point($f, $conv, 'p', 'Half Words', ['action' => 'remove']));
        $h->assertSame('not_found', $r['status'], 'An opening comment with no closing one is half a block.');
    });

    // ------------------------------------------------------ CRLF, multibyte --

    $h->run('PART: CRLF files keep CRLF; multi-byte text and entities match and are kept', function (Harness $h) use ($site, $conversation, $point, $staged, $T): void {
        $crlf = "<ul>\r\n  <li>Alpha</li>\r\n  <li>Bravo</li>\r\n</ul>\r\n";
        $f = $site($h, ['crlf.php' => $crlf, 'mb.php' => "<p class=\"n\">Café “quoted” &amp; fine&nbsp;ok</p>\n<p>Next</p>\n"]);
        $conv = $conversation($f);
        $p = $T . 'crlf.php';

        foreach ([['remove', []], ['add', ['texts' => ['New']]], ['move', ['by' => 1]]] as [$action, $more]) {
            $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => $action] + $more));
            $now = $staged($f, $r['change_id'], $p);
            $h->assertSame(0, preg_match('/(?<!\r)\n/', $now), "No bare line feed after $action");
        }

        $r = $f['verb']('change.part', $point($f, $conv, 'li', 'Alpha', ['action' => 'add', 'texts' => ['New']]));
        $h->assertSame("<ul>\r\n  <li>Alpha</li>\r\n  <li>New</li>\r\n  <li>Bravo</li>\r\n</ul>\r\n", $staged($f, $r['change_id'], $p));

        $mb = $T . 'mb.php';
        $r = $f['verb']('change.part', $point($f, $conv, 'p', 'Café "quoted" & fine ok', ['action' => 'add', 'texts' => ['Crème “neuf” & beau']]));
        $h->assertSame('made', $r['status'], 'Curly quotes, entities and an accent match the typed words.');
        $h->assertSame("<p class=\"n\">Café “quoted” &amp; fine&nbsp;ok</p>\n<p class=\"n\">Crème “neuf” &amp; beau</p>\n<p>Next</p>\n", $staged($f, $r['change_id'], $mb));
        $r = $f['verb']('change.part', $point($f, $conv, 'p', 'Café “quoted” & fine ok', ['action' => 'add']));
        $h->assertSame('made', $r['status']);
        $h->assertContains("fine&nbsp;ok</p>\n<p class=\"n\">Café “quoted” &amp; fine&nbsp;ok</p>\n", $staged($f, $r['change_id'], $mb), 'A plain copy keeps the entities as written.');
    });

    // ------------------------------------------------------- who, deny list --

    $h->run('PART: another person\'s conversation, no sign-in and protected files are refused', function (Harness $h) use ($site, $conversation, $point, $changes): void {
        $f = $site($h, ['q.php' => "<ul>\n  <li>Alpha</li>\n  <li>Bravo</li>\n</ul>\n"]);
        $h->writeFile($f['site'] . '/wp-includes/core-part.php', "<ul>\n  <li>Core Words</li>\n  <li>Core Two</li>\n</ul>\n");
        $h->writeFile($f['site'] . '/wp-config.php', "<?php // x\n?>\n<ul>\n  <li>Config Words</li>\n  <li>Config Two</li>\n</ul>\n");
        $theirs = $conversation($f, 'editor');
        $mine = $conversation($f);

        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', $point($f, $theirs, 'li', 'Alpha', ['action' => 'remove']))) !== '', 'Not their conversation.');
        $h->assertSame(0, $changes($f));
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', ['conversation_id' => $mine, 'tag' => 'li', 'key' => 'Alpha', 'words' => 'Alpha', 'action' => 'remove'])) !== '', 'No sign-in.');
        $h->assertTrue(F::refusal(fn () => $f['verb']('change.part', ['token' => $f['owner']['auth']['token'], 'conversation_id' => $mine, 'tag' => 'li', 'key' => 'Alpha', 'words' => 'Alpha', 'action' => 'remove'])) !== '', 'No CSRF.');

        foreach (['Core Words', 'Config Words'] as $words) {
            $r = $f['verb']('change.part', $point($f, $mine, 'li', $words, ['action' => 'remove']));
            $h->assertSame('not_found', $r['status'], $words);
            $h->assertSame([], $f['verb']('part.find', $point($f, $mine, 'li', $words))['places'], $words);
        }

        $h->assertSame(0, $changes($f));
    });

    // ------------------------------------------------------------- part.find --

    $h->run('PART FIND: answers with the path and line, and proposes nothing', function (Harness $h) use ($site, $conversation, $point, $changes, $T): void {
        $f = $site($h, ['f.php' => "<?php // x ?>\n<ul>\n  <li>Find Me</li>\n  <li>Other</li>\n</ul>\n"]);
        $r = $f['verb']('part.find', $point($f, $conversation($f), 'li', 'Find Me'));
        $h->assertSame(1, count($r['places']));
        $h->assertSame($T . 'f.php', $r['places'][0]['path']);
        $h->assertSame(3, $r['places'][0]['line']);
        $h->assertSame(1, $r['places'][0]['n']);
        $h->assertSame([], $f['verb']('part.find', $point($f, 0, 'li', 'Nowhere Here'))['places']);
        $h->assertSame(0, $changes($f));
    });

    // ----------------------------------------------------------- PlainMarkup --

    $h->run('PLAINMARKUP elements: nesting, void tags, svg, comments, script and unbalanced closers', function (Harness $h): void {
        $names = static fn (array $els): array => array_column($els, 'name');

        $s = '<div><p>a</p><br><img src="x"><span>b</span></div>';
        $e = PlainMarkup::elements($s);
        $h->assertSame(['div', 'p', 'br', 'img', 'span'], $names($e));
        $h->assertSame(0, $e[0]['start']);
        $h->assertSame(strlen($s), $e[0]['end']);
        $h->assertSame(-1, $e[0]['parent']);
        $h->assertSame(0, $e[1]['parent']);
        $h->assertSame(8, $e[1]['open']);
        $h->assertSame(9, $e[1]['close']);
        $h->assertSame($e[2]['start'] + 4, $e[2]['end'], '<br> is only its tag.');
        $h->assertSame($e[2]['open'], $e[2]['end']);

        $e = PlainMarkup::elements('<svg><path d="x"/><circle r="1"/><g><rect/></g></svg><p>x</p>');
        $h->assertSame(['svg', 'path', 'circle', 'g', 'rect', 'p'], $names($e));

        $e = PlainMarkup::elements('<!-- <div> --><p>x</p><!-- </p> -->');
        $h->assertSame(['p'], $names($e));

        $s = '<div><script>var a = "</div>";</script><p>x</p></div>';
        $e = PlainMarkup::elements($s);
        $h->assertSame(['div', 'script', 'p'], $names($e));
        $h->assertSame(strlen($s), $e[0]['end']);

        $e = PlainMarkup::elements('<div><p>x</p></span></div>');
        $h->assertSame(['p'], $names($e), 'A closer with no opener makes everything open around it uncertain.');

        $e = PlainMarkup::elements('</div><p>x</p></span><b>y</b>');
        $h->assertSame(['p', 'b'], $names($e));

        $e = PlainMarkup::elements('<ul><li>a<li>b</ul>');
        $h->assertSame(['ul'], $names($e), 'An li with no end is not an element of its own.');
    });

    // ------------------------------------------------------------- to do list --

    $h->run('TODO: a spot is kept with its words; a spot with quotes or braces, or no page, is dropped', function (Harness $h): void {
        $f = F::make($h);
        $mine = $f['owner']['auth'];
        $spot = 'main > div.card:nth-of-type(2)';

        $r = $f['verb']('todo.add', $mine + ['jobs' => ['Change the card'], 'page' => '/rooms', 'spot' => $spot, 'spot_words' => 'Harbour View Sleeps']);
        $h->assertSame(1, $r['added']);
        $list = $f['verb']('todo.list', $mine)['todos'];
        $h->assertSame('/rooms', $list[0]['page']);
        $h->assertSame($spot, $list[0]['spot']);
        $h->assertSame('Harbour View Sleeps', $list[0]['spot_words']);

        foreach (['div[data-x="1"]', 'div.a{color:red}', "a'b", 'a;b', '<script>', 'div\\a'] as $i => $bad) {
            $f['verb']('todo.add', $mine + ['jobs' => ["Bad spot $i"], 'page' => '/rooms', 'spot' => $bad, 'spot_words' => 'x']);
        }

        $f['verb']('todo.add', $mine + ['jobs' => ['No page'], 'spot' => $spot, 'spot_words' => 'x']);
        $f['verb']('todo.add', $mine + ['jobs' => ['Relative page'], 'page' => 'rooms', 'spot' => $spot, 'spot_words' => 'x']);

        $all = $f['verb']('todo.list', $mine)['todos'];
        $h->assertSame(9, count($all));

        foreach (array_slice($all, 1) as $todo) {
            $h->assertSame('', $todo['spot'], $todo['body']);
            $h->assertSame('', $todo['spot_words'], $todo['body']);
        }

        $h->assertSame([], $f['verb']('todo.list', $f['editor']['auth'])['todos'], 'Each person has their own list.');
    });
};
