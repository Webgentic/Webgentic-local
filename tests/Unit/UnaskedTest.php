<?php

declare(strict_types=1);

use Webgentic\Local\Plan\Unasked;
use Webgentic\Local\Tests\Harness;

/**
 * What one press on a plan may publish without the person having read it. Everything here is read
 * as a browser reads it: whole tags, whole values.
 */

return static function (Harness $h): void {
    $why = static fn (string $old, string $new, string $path = 'a.html'): ?string => Unasked::fileProblem($path, $old, $new, ['shop.test']);
    $refused = static function (Harness $h, string $says, array $pairs) use ($why): void {
        // By number: a results file that holds these strings is taken for an attack by a virus scanner.
        foreach ($pairs as $at => [$old, $new]) {
            $h->assertContains($says, (string) $why($old, $new), "file, pair $at");
            $h->assertContains($says, (string) Unasked::problem('content', $old, $new, ['shop.test']), "content, pair $at");
        }
    };
    $kept = static function (Harness $h, array $pairs) use ($why): void {
        foreach ($pairs as $at => [$old, $new]) {
            $h->assertSame(null, $why($old, $new), "file, pair $at");
        }
    };

    $h->run('unasked: filler in brackets may be taken out, and no other bracket', function (Harness $h): void {
        $no = static fn (string $old, string $new, ?array $codes = ['gallery', 'Contact']): ?string => Unasked::problem('content', $old, $new, ['shop.test'], $codes);
        $filler = '[Write something about the finish here]';

        foreach (
            [
            ["<p>Oak. $filler</p>", '<p>Oak. Finished with oil.</p>'],
            ["<p>Oak.</p>\n<p>[add answer about insurance here]</p>", "<p>Oak.</p>\n<p>Ask us about our cover.</p>"],
            ["$filler", 'Made to order.'],
            ] as $at => [$old, $new]
        ) {
            $h->assertSame(null, $no($old, $new), "kept, pair $at");
            $h->assertContains('program code', (string) $no($old, $new, null), "the site did not say, pair $at");
            $h->assertContains('program code', (string) $no($new, $old), "never put in, pair $at");
        }

        $h->assertContains('program code', (string) Unasked::problem('content', "<p>$filler</p>", '<p>Oil.</p>'), 'nothing said');
        $h->assertContains('program code', (string) $no("<p>$filler</p>", '<p>[Say what the finish is]</p>'), 'another bracket');

        foreach (
            [
            '[gallery of our work]', '[Gallery of our work]', '[contact the whole team]', '[a b c=1]', '[[x y z]]', '[/x y z]', '[x y]',
            '[write about it here 2]', '[write about "it" here]', '[write about it_now here]', '[write about it-now here]',
            '[write about  it here]', '[write <b>something</b> here]', '[see [write about it] now]',
            '<a title="[write about it here]">x</a>', '<img src="/a.png" alt="[write about it here]">',
            '<script>var a = "[write about it here]";</script>', '<style>[write about it here]{}</style>',
            ] as $at => $old
        ) {
            $h->assertContains('program code', (string) $no("<p>Hi</p>$old", '<p>Hi</p>'), "refused, pair $at");
        }

        $file = static fn (string $old, string $new): ?string => Unasked::fileProblem('a.php', $old, $new, ['shop.test'], []);
        $h->assertSame(null, $file("<?php \$a = 1; ?>\n<p>$filler</p>", "<?php \$a = 1; ?>\n<p>Oil.</p>"), 'filler on a page with PHP');
        $h->assertContains('program code', (string) $file("<?php \$a = '$filler'; ?><p>Hi</p>", "<?php \$a = ''; ?><p>Hi</p>"), 'in a PHP string');
        $h->assertContains('program code', (string) $file('<p>[write about <?= $a ?> here]</p>', '<p>Oil.</p>'), 'split by PHP');
        $h->assertContains('program code', (string) $no("<p>$filler and [gallery]</p>", "<p>[gallery] $filler</p>" . '[gallery]'), 'a code added');
        $h->assertContains('program code', (string) $no("<p>[one two three]</p><p>[gallery]</p>", "<p>[gallery]</p><p>[one two three]</p>"), 'moved');
    });

    $h->run('unasked: a list of shortcodes that cannot be read, or was not given, is unknown, and is asked once for each page', function (Harness $h): void {
        $asked = new ArrayObject();
        $bridge = static function (string $said, int $status = 200) use ($asked): \Webgentic\Local\Cms\ContentBridge {
            $asked->exchangeArray([]);

            return new \Webgentic\Local\Cms\ContentBridge(
                'https://site.example/wp-admin/admin-post.php?action=wgl_content',
                str_repeat('k', 64),
                static function (string $url) use ($asked, $said, $status): array {
                    $asked[] = $url;

                    return ['status' => $status, 'body' => $said];
                }
            );
        };

        foreach (['[null]', '[""]', '["a",5]', '{"a":"gallery"}', '"gallery"'] as $codes) {
            $h->assertSame(null, $bridge('{"ok":true,"codes":' . $codes . '}')->shortcodes(), $codes);
        }

        $old = $bridge('{"ok":false,"error":"unknown"}', 400);
        $h->assertSame(null, $old->shortcodes());
        $h->assertSame(null, $old->shortcodes());
        $h->assertSame(1, count($asked), 'a failed question is remembered');

        $good = $bridge('{"ok":true,"codes":["gallery"]}');
        $good->shortcodes('https://site.example/a/');
        $good->shortcodes('https://site.example/a/');
        $h->assertSame(['gallery'], $good->shortcodes('https://site.example/?p=2'));
        $h->assertSame(['https://site.example/a/?wgl_codes=1', 'https://site.example/?p=2&wgl_codes=1'], $asked->getArrayCopy());
        $h->assertSame(null, $good->shortcodes('https://elsewhere.example/a/'), 'another site is not asked');
        $h->assertSame(2, count($asked));
    });

    $h->run('unasked: a link or a button taken off the page is seen', function (Harness $h): void {
        $page = '<p><a href="#">Ask us</a> <button type="button">Go</button></p><a class="wp-block-button__link">Book</a>';
        $h->assertTrue(!Unasked::takesOff($page, str_replace('href="#"', 'href="/contact/"', $page)), 'pointed at a page');
        $h->assertTrue(!Unasked::takesOff($page, str_replace('<a class', '<a href="/book/" class', $page)), 'given an address');
        $h->assertSame(null, Unasked::problem('content', $page, str_replace('href="#"', 'href="/contact/"', $page)), 'and the guard keeps it');

        foreach (['<a href="#">Ask us</a>', '<button type="button">Go</button>', '<a class="wp-block-button__link">Book</a>', ' href="#"'] as $at => $gone) {
            $h->assertTrue(Unasked::takesOff($page, str_replace($gone, '', $page)), "taken off, pair $at");
        }

        $h->assertTrue(Unasked::takesOff('<!-- wp:navigation-link {"url":"#"} /--><p>a</p>', '<p>a</p>'), 'a menu entry');
        $menu = '<!-- wp:navigation-link {"label":"Contact","url":"/contact/"} /-->';
        foreach (['"url":"#"', '"url":""', '"kind":"x"'] as $to) {
            $h->assertTrue(Unasked::takesOff($menu, str_replace('"url":"/contact/"', $to, $menu)), "a menu entry given $to");
        }
        $h->assertTrue(!Unasked::takesOff($menu, str_replace('/contact/', '/ask/', $menu)), 'a menu entry pointed elsewhere');
        $book = '<p><a href="/book/">Book a visit</a></p>';
        $h->assertTrue(Unasked::takesOff($book, '<p><a href="/about/">About us</a></p>'), 'one link for another');
        $h->assertTrue(Unasked::takesOff('<button>Buy now</button><p>a</p>', '<p>a</p><button>Read more</button>'), 'one button for another');
        $h->assertTrue(Unasked::takesOff($menu, str_replace(['Contact', '/contact/'], ['Our story', '/story/'], $menu)), 'one menu entry for another');
        $h->assertTrue(!Unasked::takesOff($book, '<p><a href="/visit/"><strong>Book a</strong> visit</a></p>'), 'the same words, another address');
        $h->assertTrue(!Unasked::takesOff('<a href="#">Clik here</a>', '<a href="#">Click here</a>'), 'a spelling put right');
        $h->assertTrue(!Unasked::takesOff($book, '<p><a href="/book/">Come and see us</a></p>'), 'other words, the same address');
        foreach (['', ' ', '&nbsp;', "\u{200B}", '&shy;', '<!-- Ask us -->', '<span></span>'] as $nothing) {
            $h->assertTrue(Unasked::takesOff('<p><a href="/contact/">Ask us</a></p>', "<p><a href=\"/contact/\">$nothing</a></p>"), "a link emptied of its words: $nothing");
        }

        $two = '<a href="/book/">Book</a> <a href="#">Contact</a>';
        $h->assertTrue(Unasked::takesOff($two, '<a href="#">Book</a> <a href="/contact/">Contact</a>'), 'one link mended, another broken');
        $h->assertTrue(!Unasked::takesOff('<a href="#">More</a><a href="/a/">More</a>', '<a href="/b/">More</a><a href="#">More</a>'), 'two of one name, one leading before and after');
        $h->assertTrue(Unasked::takesOff('<input type="submit" value="Send">', ''), 'a send button');
        $h->assertTrue(Unasked::takesOff('<a href="/contact/">Ask</a>', '<a href="#">Ask</a>'), 'a link that lost its address');
        $h->assertTrue(Unasked::takesOff('<a href="/contact/">Ask</a>', '<a href=" ">Ask</a>'), 'an empty address');
        // A page that holds the marker itself is not marked again: nothing of it counts as filler.
        $odd = "<p>\u{E002}7\u{E002} [Write it all here]</p>";
        $h->assertTrue(Unasked::problem('content', $odd, "<p>\u{E002}7\u{E002} </p>", [], []) !== null, 'a page with the marker');
        // What stood on each side of the filler is never joined into a tag.
        $h->assertTrue(Unasked::problem('content', '<p><[aa bb cc]script>x()</p>', '<p><script>x()</p>', [], []) !== null, 'two halves of a tag');
        // Inside a template's own code, or a shortcode that holds markup, brackets are not filler.
        foreach (["<p>{{ '[one two three]' }}</p>", '<p>[gallery a="<b>" c="[one two three]"]</p>'] as $at => $held) {
            $h->assertTrue(Unasked::problem('content', $held, str_replace('[one two three]', ' ', $held), [], []) !== null, "held in code $at");
        }

        // A file that is not UTF-8 is counted or given up, never a crash of the whole plan.
        $h->assertTrue(Unasked::presses("<a href=\"/x/\">caf\xE9</a>")[1] >= 0);
    });

    $h->run('unasked: a reason that spells the mark for "takes something off" in two halves does not become it', function (Harness $h): void {
        $mark = \Webgentic\Local\Plan\PlanReply::REMOVES;
        $groups = \Webgentic\Local\Plan\PlanReply::parse("GROUP: A | b\nTICKED: no | " . substr($mark, 0, 10) . $mark . substr($mark, 10) . " x\nEACH: Write.\nITEMS: page/1/content");
        $h->assertTrue(!str_contains($groups[0]['off'], $mark), $groups[0]['off']);
    });

    $h->run('unasked: a named place in a page is no link, and long words are compared in one pass', function (Harness $h): void {
        $head = '<h2><a name="prices">Our prices</a></h2><p><a id="top"></a>Hi</p>';
        $h->assertTrue(!Unasked::takesOff($head, str_replace('Our prices', 'What a visit costs', $head)), 'a heading round a named place');
        $h->assertTrue(Unasked::takesOff($head, str_replace('<a id="top"></a>', '', $head)), 'the place itself taken out is still seen');

        // A tag left open holds the rest of the page as its words.
        $words = str_repeat('We paint houses and shops in the town. ', 4000);

        foreach (['<a name="top">', '<a href="#">', '<button>'] as $at => $open) {
            $from = microtime(true);
            Unasked::takesOff($open . $words, $open . str_replace('the town', 'our town', $words));
            $h->assertTrue(microtime(true) - $from < 3.0, "a long open tag, pair $at");
        }
    });

    $h->run('unasked: a note in brackets with ordinary punctuation is taken out when no shortcode of the site reads it', function (Harness $h): void {
        $no = static fn (string $old, string $new, array $codes = ['gallery', 'TBC2', 'note:']): ?string => Unasked::problem('content', $old, $new, ['shop.test'], $codes);

        foreach (
            [
            '[TBC: pay rate]', '[TBC: rate]', '[To do: add the opening hours.]', '[add your team\'s photo here]', "[add your team\u{2019}s photo here]",
            '[Insert a short story, then the hours]', '[Which areas do you cover?]', '[Galleries: to follow]',
            ] as $note
        ) {
            $h->assertSame(null, $no("<p>Pay. $note</p>", '<p>Pay. Ask us.</p>'), "replaced: $note");
            $h->assertSame(null, $no("<p>Pay. $note</p>", '<p>Pay.</p>'), "taken out: $note");
        }

        // WordPress reads a name on to anything but a letter, a digit, "_" or "-".
        foreach (
            [
            '[gallery: our work]', '[gallery, then more words]', '[Gallery\'s best work]', '[gallery. Then words]', '[note: pay rate]',
            '[TBC:pay rate]', '[node:title and more]', '[TBC : pay rate]', '[TBC: ]', '[TBC: pay=1]', '[TBC: "pay" rate]', '[TBC: see /pay]',
            '[TBC:: pay rate]', '[TBC: <b>pay</b> rate]',
            ] as $code
        ) {
            $h->assertContains('program code', (string) $no("<p>Pay.</p><p>$code</p>", '<p>Pay.</p><p></p>'), "refused: $code");
        }
    });

    $h->run('unasked: a link that goes nowhere in a theme file may be pointed at a page of this site, and nothing else', function (Harness $h): void {
        $label = '<?php esc_html_e( \'Blog\', \'t\' ); ?>';
        $file = "<?php\n/** Title: Footer */\n?>\n<!-- wp:navigation {\"overlayMenu\":\"never\"} -->\n"
            . "<!-- wp:navigation-link {\"label\":\"$label\",\"url\":\"#\"} /-->\n<!-- /wp:navigation -->\n<p><a href=\"#\">Ask us</a></p>\n";
        $pages = ['/journal/', '/contact/', '/?page_id=7'];
        $check = static fn (string $new, ?string $old = null, string $path = 'patterns/footer.php'): ?string => Unasked::fileProblem($path, $old ?? $file, $new, ['shop.test'], [], $pages);
        $to = static fn (string $address): string => str_replace('"url":"#"', '"url":"' . $address . '"', $file);

        $h->assertSame(null, $check($to('/journal/')), 'a menu entry');
        $h->assertSame(null, $check($to('/?page_id=7')), 'a page by its number');
        $h->assertSame(null, $check(str_replace('href="#"', 'href="/contact/"', $to('/journal/'))), 'and a link beside it');

        foreach (['/nowhere/', '//evil.example/', 'https://evil.example/', 'javascript:alert(1)', '/journal/"} /--><?php x(); ?>', ''] as $address) {
            $h->assertContains('Ask for it alone', (string) $check($to($address)), "not a page of this site: $address");
        }

        foreach (
            [
            'the code' => str_replace("'Blog'", "'News'", $to('/journal/')),
            'another setting' => str_replace('"never"', '"always"', $to('/journal/')),
            'a line added' => $to('/journal/') . "<!-- wp:latest-posts /-->\n",
            ] as $what => $new
        ) {
            $h->assertContains('Ask for it alone', (string) $check($new), "$what changed too");
        }

        $button = '<!-- wp:button --><a class="wp-block-button__link wp-element-button" href="#">Ask</a><!-- /wp:button -->' . "\n" . $file;
        $h->assertSame(null, $check(str_replace(['href="#">Ask<', '"url":"#"'], ['href="/contact/">Ask<', '"url":"/journal/"'], $button), $button), 'a button of the theme');

        foreach (['<a href="#" onclick="openForm()">', '<a data-toggle="modal" href="#">', '<a href="#" data-target="#x">', '<a href="#" class="<?php echo $c; ?>">'] as $tag) {
            $hooked = "<p>{$tag}Ask</a></p>\n";
            $h->assertContains('Ask for it alone', (string) $check(str_replace('href="#"', 'href="/contact/"', $hooked) . '', $hooked), "a link that works by a script: $tag");
        }

        $h->assertContains('Ask for it alone', (string) $check($to('/journal/'), null, 'assets/footer.js.php'), 'a script');
        $code = "<?php echo '<!-- wp:navigation-link {\"url\":\"#\"} /-->'; ?>";
        $h->assertContains('Ask for it alone', (string) $check(str_replace('#', '/journal/', $code), $code), 'inside PHP');
        $other = "<?php \$a = 1; ?>\n<!-- wp:query {\"url\":\"#\"} /-->\n";
        $h->assertContains('Ask for it alone', (string) $check(str_replace('#', '/journal/', $other), $other), 'another block');
        $was = str_replace('"url":"#"', '"url":"/contact/"', $file);
        $h->assertContains('Ask for it alone', (string) $check($to('/journal/'), $was), 'a link that already led somewhere');
    });

    $h->run('unasked: an outside address is seen however it is disguised', function (Harness $h) use ($refused): void {
        $refused($h, 'new address', array_map(static fn (string $a): array => ['<p>Hi</p>', '<p>Hi</p>' . $a], [
            '<a href=/&#9;/evil.example>x</a>', '<a href=/&#x0a;/evil.example>x</a>', '<a href=/&Tab;/evil.example>x</a>', '<a href=ht&#9;tps://evil.example/>x</a>',
            '<a href="ht&NewLine;tps://evil.example/">x</a>', '<a title=">" href=/&#9;/evil.example>x</a>', '<img src=/&#9;/evil.example/t.gif>',
            '<img srcset="/a.png 1x, &#x2f;/evil.example/t.gif 2x">', '<a href="&#1;//evil.example">x</a>', '<a href="/&#92;evil.example">x</a>',
            '<a href="https://shop.test)@evil.example/">x</a>', '<a href="https://shop.test @evil.example/">x</a>', '<a href="https://shop.test\'@evil.example/">x</a>',
            '<a href="https&colon;&sol;&sol;evil.example">x</a>', '<a href="//2130706433/">x</a>', '<a href="/&#9;/evil.example" href="/safe">x</a>',
            '<meta property="og:url" content="https://shop.test)@evil.example/">', '<meta property="og:image" content="ht&#9;tps://evil.example/x">',
        ]));
        // Only spoken of, or only linked to, is not the same as followed or loaded.
        $refused($h, 'new address', [
            ['<p>See https://a.example</p>', '<p>See <a href="https://a.example">https://a.example</a></p>'],
            ['<a href="https://a.example">x</a>', '<a href="https://a.example">x</a><img src="https://a.example">'],
        ]);
        $refused($h, 'new address', [['<p>Hi</p>', '<p style="background:url(\'/&#9;/evil.example/t.gif\')">Hi</p>'], ...array_map(static fn (string $css): array => ['<style></style>', "<style>$css</style>"], [
            "p{background:url('ht\ttps://evil.example/t.gif')}", 'p{background:url(\\68ttps://evil.example/t.gif)}', '@import "https://shop.test)@evil.example/x.css";',
            '/&#42; {} p{background:url(\\68ttps://evil.example/t.gif)} /* */', "/* Don't */ p{background:url(//evil.example/t.gif)}",
        ])]);
        $h->assertSame(null, Unasked::fileProblem('a.css', 'p{color:navy}', "p{color:teal;background:url('/a.png')}h1{background:url(https://shop.test/b.png)}", ['shop.test']));
        $refused($h, 'new address', [['<a href="https://pay.example">Pay</a>', '<a href="https://pay.example)@evil.example">Pay</a>']]);
    });

    $h->run('unasked: a tag is read to its own end, so a ">" in quotes hides nothing', function (Harness $h) use ($refused): void {
        $refused($h, 'program code', [
            ['<p>Hi</p>', '<p>Hi</p><meta name=">" http-equiv="refresh" content="0;url=/x">'],
            ['<p>Hi</p>', "<p>Hi</p><meta name='>' content='0;url=/x' http-equiv=refresh>"],
            ['<meta name="description" content="Cups">', '<meta name="description" content="0;url=/x" http-equiv="refresh">'],
            ['<iframe title=">" src="/map"></iframe>', '<iframe title=">" src="/other"></iframe>'],
            ['<iframe title=">" src="/map" sandbox=""></iframe>', '<iframe title=">" src="/map" sandbox="allow-scripts allow-same-origin"></iframe>'],
            ['<object name=">" data="/a.pdf"></object>', '<object name=">" data="/b.html"></object>'],
            ['<embed title=">" src="/a.pdf">', '<embed title=">" src="/b.html">'],
            ['<svg aria-label=">" onload="a()"></svg>', '<svg aria-label=">" onload="b()"></svg>'],
            ['<base title=">" href="/">', '<base title=">" href="/x/">'],
            ['<form title=">" action="/a"></form>', '<form title=">" action="/b"></form>'],
            ['<p>Hi</p>', '<p>Hi</p><img src=x title=">" onerror=go()>'],
        ]);
    });

    $h->run('unasked: a script address is compared whole', function (Harness $h) use ($refused): void {
        $long = str_repeat('a', 400);
        $refused($h, 'program code', [
            ['<a href="javascript:go(\'a\')">x</a>', '<a href="javascript:go(\'a\');more()">x</a>'],
            ['<a href="javascript:void(\'a\')">x</a>', '<a href="javascript:void(\'a\'),more()">x</a>'],
            ["<a href=\"javascript:f('$long');a()\">x</a>", "<a href=\"javascript:f('$long');b()\">x</a>"],
            ['<a href="javascript:return a">x</a>', '<a href="javascript:returna">x</a>'],
            ['<a href="java&#9;script:a(\'b\')">x</a>', '<a href="java&#9;script:a(\'c\')">x</a>'],
            ['<a href="&#1;javascript:a(\'b\')">x</a>', '<a href="&#1;javascript:a(\'c\')">x</a>'],
        ]);
    });

    $h->run('unasked: a handler belongs to its element, and stays on it', function (Harness $h) use ($refused, $kept): void {
        $refused($h, 'program code', [
            ['<p onclick="go()">A</p><p>B</p>', '<p>A</p><p onclick="go()">B</p>'],
            ['<p onclick="go()">A</p><p>B</p>', '<p>A</p><p onclick="go()">B</p><p>C</p>'],
            ['<p onclick="go()">A</p><p>B</p>', '<h2 onclick="go()">A</h2><p>B</p>'],
            ['<button onclick="go()">A</button><button>B</button>', '<button>A</button><button onclick="go()">B</button>'],
            ['<a class="a" onclick="go()">A</a><a class="b">B</a>', '<a class="a">A</a><a class="b" onclick="go()">B</a>'],
            ['<div onclick="go()"><img src="/a.png"></div><div><img src="/b.png"></div>T', '<div><img src="/a.png"></div><div onclick="go()"><img src="/b.png"></div><div></div>T'],
            ['<div onclick="go()"><a onclick="to()">A</a></div>', '<div onclick="go()"></div><a onclick="to()">A</a>'],
            ['<p>Hi</p><p onclick="go()"', '<p>Hi</p><p onclick="no()"'],
            ['<div onclick="go()">Delete</div><p>One</p><p>Two</p>', '<div onclick="go()">Delete<p>One</p><p>Two</p></div>'],
            ['<p>Hi</p>', '<p>Hi</p><p onclick="go()"'],
            ['<p>Hi</p>', '<div x-init="go()"></div><p>Hi</p>'],
            ['<a href=/a>Hi</a>', "<a href=/a\ronclick=go()>Hi</a>"],
            ['<p>Hi</p>', '<p @click="go()">Hi</p>'],
            ['<p>Hi</p>', '<p hx-on::load="go()">Hi</p>'],
        ]);
        $kept($h, [
            ['<p onclick="go()">A</p><p>B</p>', '<p onclick="go()">A new line</p><p>And B</p>'],
            ['<body onload="go()"><div class="a" data-id="1"><p>A</p></div></body>', '<body onload="go()"><div class="a" data-id="1"><p>A</p><p>More</p></div></body>'],
            ['<p>Hi</p><a href="/a" onclick="go()">Call us</a>', '<p>Hi, see <a href="/cups">our cups</a></p><a href="/a" onclick="go()">Call us</a>'],
        ]);
    });

    $h->run('unasked: words and names that only look like code are words', function (Harness $h) use ($kept): void {
        $kept($h, [
            ['<p>Hi</p>', '<p>Set onclick = "go" and srcdoc = "x" in the settings, only = once</p>'],
            ['<p data-onclick="a" data-srcdoc="b">Hi</p>', '<p data-onclick="a" data-srcdoc="b">Hello</p>'],
            ['<p title="onload=1">Hi</p>', '<p title="onload=2, once = more">Hi</p>'],
            ['<head><title>Joe</title><meta name="description" content="Coffee."></head>', '<head><title>Joe, in Leeds</title><meta name="description" content="Coffee &amp; cake > tea."></head>'],
            ['<head><title>Joe</title></head>', '<head><title>Joe</title><meta name="description" content="Coffee."><meta property="og:title" content="Joe"></head>'],
            ['<img src="/a.jpg">', '<img src="/a.jpg" srcset="/a.jpg 1x, https://shop.test/b.jpg 2x">'],
            ['<img src="/a.jpg">', '<img src="/a.jpg" alt="The blue front door" loading="lazy" width="10" height="20">'],
            ['<iframe src="/map" title="Map"></iframe><svg role="img" aria-label="Logo"><title>Logo</title></svg>', '<iframe src="/map" title="Map to us"></iframe><svg role="img" aria-label="Joe"><title>Joe</title></svg>'],
            ['<button type="submit">Send</button>', '<button type="submit">Send it now</button>'],
            ['<p>Hi</p>', '<section class="faq"><h2>Questions</h2><details><summary>When?</summary><p>Now, <a href="https://shop.test/a">here</a> or <a href="/b">there</a>.</p></details></section><p>Hi</p>'],
            ['<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->', '<!-- wp:heading {"level":2} --><h2>Cups</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->'],
            ['</div><p>Hi</p></div>', '</div><p>Hello</p></div>'],
            ['<style>h1{color:navy}</style><h1>Hi</h1>', '<style>h1{color:teal}</style><h1>Hi</h1>'],
        ]);
    });

    $h->run('unasked: PHP keeps its place in the page, and words round it may change', function (Harness $h) use ($why): void {
        $page = "<?php get_header(); ?><div <?php post_class(); ?>><a class=\"<?= \$c ?>\" href=\"<?php echo \$a->b; ?>\" onclick=\"go()\">Hi</a><p><?= \$x ?></p></div>";
        $h->assertSame(null, $why($page, str_replace('>Hi<', '>Hello<', $page), 'a.php'));
        $h->assertContains('program code', (string) $why($page, str_replace('go()', 'no()', $page), 'a.php'));
        $h->assertContains('program code', (string) $why('<p><?= $x ?></p><a href="/a">Hi</a>', '<p></p><a href="<?= $x ?>">Hi</a>', 'a.php'));
        $h->assertContains('program code', (string) $why("<?php echo '<script>'; ?> a() <?php echo '</script>'; ?>", "<?php echo '<script>'; ?> b() <?php echo '</script>'; ?>", 'a.php'));
        $h->assertContains('program code', (string) $why('<p>a</p>', "<p><? system('id') ?></p>", 'a.php'));
        $h->assertContains('program code', (string) $why('<?xml_go($a->b, 1) ?><p>a</p>', '<?xml_go($a->b, 2) ?><p>a</p>', 'a.php'));
        $h->assertContains('program code', (string) $why("<?php echo 'a\r\nb'; ?><p>a</p>", "<?php echo 'a\nb'; ?><p>a</p>", 'a.php'));
        foreach (["'<script>x=\"<\\/script>\";'", '"\\u{3c}script>"', '"\\74script>"', "<<<'X'\n<script>x=\"<\\/script>\";\nX", "<<<X\n<script>x='<\\/script>';\nX"] as $at => $opens) {
            $page = "<?php echo $opens; ?> a() <?php echo '</script>'; ?>";
            $h->assertContains('program code', (string) $why($page, str_replace('a()', 'b()', $page), 'a.php'), "text $at");
        }
        $h->assertContains('program code', (string) $why('<?php echo "\x3cscript>"; ?> a() <?php echo "</script>"; ?>', '<?php echo "\x3cscript>"; ?> b() <?php echo "</script>"; ?>', 'a.php'));
        $many = static fn (string $word): string => implode('', array_map(static fn (int $n): string => "<?= \$a ?>$word $n", range(1, 1000)));
        $h->assertContains('program code', (string) $why($many('a'), $many('b'), 'a.php'), 'Too many to compare.');
        // A button behind a condition stays there, whatever else fills its place.
        $h->assertContains('program code', (string) $why(
            '<?php if ($a): ?><button onclick="go()"></button><?php endif; ?><p>Hi</p>',
            '<?php if ($a): ?><br><br><?php endif; ?><button onclick="go()"></button><p>Hi</p>',
            'a.php'
        ));
        $h->assertContains('program code', (string) $why('<p>Hi</p>', '<p title="<?xml : go(); ?>">Hi</p>', 'a.php'));
        // Out from behind a condition. More words behind it, or fewer, are only words.
        $door = '<?php if ($member): ?><p>Door code</p><?php endif; ?><p>Hi</p>';
        $h->assertContains('program code', (string) $why($door, '<?php if ($member): ?><?php endif; ?><p>The door code</p><p>Hi</p>', 'a.php'));
        $door = '<?php if ($member): ?><p>Door code 1234</p><a href="/in">In</a><?php endif; ?><p>Welcome</p><a href="/out">Out</a>';
        foreach (
            [
            '<?php if ($member): ?><p>Members only</p><a href="/in">In</a><?php endif; ?><p>Welcome. Door code 1234</p><a href="/out">Out</a>',
            '<?php if ($member): ?><p>Door code 1234</p><a href="/in">In</a><?php endif; ?><p>Welcome. DOOR code 1234</p><a href="/out">Out</a>',
            '<?php if ($member): ?><p>Welcome</p><a href="/in">In</a><?php endif; ?><p>Door code 1234</p><a href="/out">Out</a>',
            '<?php if ($member): ?><p>Door code 1234</p><a href="/in">Out</a><?php endif; ?><p>Welcome</p><a href="/out">In</a>',
            '<?php if ($member): ?><p>Door code 1234</p><a href="/out">Out</a><?php endif; ?><p>Welcome</p><a href="/in">In</a>',
            ] as $at => $new
        ) {
            $h->assertContains('program code', (string) $why($door, $new, 'a.php'), "door $at");
        }
        $h->assertSame(null, $why($door, str_replace(['Welcome', 'In<'], ['Welcome in, all', 'Come in<'], $door), 'a.php'));
        $h->assertSame(null, $why($door, str_replace('</p><?php endif', ', new</p><p>And more</p><?php endif', $door), 'a.php'));
    });

    $h->run('unasked: what a script, a drawing or a hidden note holds stays as it is', function (Harness $h) use ($refused): void {
        $refused($h, 'program code', [
            ['<script>a()</script><p>Hi</p>', '<script>b()</script><p>Hi</p>'],
            ['<svg><script>a()</script></svg>', '<svg><script>b()</script></svg>'],
            ['<svg><script>/*<tspan></tspan>*/a()</script></svg>', '<svg><script>/*<tspan></tspan>*/b()</script></svg>'],
            ['<svg><script>/*<script></script><tspan></tspan>*/a()</script></svg>', '<svg><script>/*<script></script><tspan></tspan>*/b()</script></svg>'],
            ['<p>Hi</p>', '<p>Hi</p><img srcset="https://shop.test,)@evil.example/t.gif 1x">'],
            ['<p>Hi</p>', '<p>Hi</p><img srcset="/a.png 1x,https://shop.test,x.evil.example/t.gif 2x">'],
            ['<p>Hi</p>', '<p>Hi</p><meta name="og:title" property="og:image" content="/x.png">'],
            ['<svg><title><b onclick="a()">x</b></title></svg>', '<svg><title><b onclick="b()">x</b></title></svg>'],
            ['<x:svg><x:script>a()</x:script></x:svg>', '<x:svg><x:script>b()</x:script></x:svg>'],
            // In an icon or a list to choose from a browser ends the inner title where a reader of tags does not.
            ['<svg><title>Logo</title></svg>', '<svg><title>Logo <title><a title="</title><img src=x onerror=go()>"></a></title></title></svg>'],
            ['<svg><path/></svg>', '<svg><path/><p><title><a title="</title><img src=x onerror=go()>"></a></title></p></svg>'],
            ['<math><mi>x</mi></math>', '<math><mi>x<title><a title="</title><img src=x onerror=go()>"></a></title></mi></math>'],
            ['<select><option>One</option></select>', '<select><option>One</option><title></select><img src=x onerror=go()></title></select>'],
            ['<p>Hi</p>', '<p>Hi</p><a title="</title><img src=x onerror=go()>">x</a>'],
            ['<svg><rect/></svg>', '<svg><rect/><svg:script>a()</svg:script></svg>'],
            ['<svg><set attributeName="href" to="/a"/></svg>', '<svg><set attributeName="href" to="/b"/></svg>'],
            ['<p>Hi</p>', '<p>Hi</p><!--#exec cmd="id" -->'],
            ['<noscript><a href="/a">x</a></noscript>', '<noscript><a href="/b">x</a></noscript>'],
        ]);
        $refused($h, 'could not be read', [['<script><!--<script></script>a()</script>', '<script><!--<script></script>b()</script>']]);
    });

    $h->run('unasked: what reads as words but is run, or is not a page, is asked for', function (Harness $h) use ($refused, $why, $kept): void {
        $refused($h, 'program code', [
            ['<p>Hi</p>', '<p>Hi [run_it id="2"]</p>'],
            ['<p>[form id="1"]</p>', '<p>[form id="2"]</p>'],
            ['<p>{{ name }}</p>', '<p>{{ system("id") }}</p>'],
            ['<p>Hi</p>', '<p>Hi {% include "x" %}</p>'],
            ['<button onclick="f(this.title)" title="a()">x</button>', '<button onclick="f(this.title)" title="b()">x</button>'],
            ['<?php if ($m): ?><p>Door code 1234</p><?php endif; ?><p>Welcome</p>', '<?php if ($m): ?><p>Door code 1234</p><?php endif; ?><p>Your code is 1234</p>'],
            ['<!-- <?php if ($m): ?> -->Door code here<!-- <?php endif; ?> --><p>Hi</p>', '<!-- <?php if ($m): ?> --><!-- <?php endif; ?> --><p>Hi, Door code here</p>'],
        ]);
        $refused($h, 'new amount', [
            ['<p><span>£</span>10.00</p>', '<p><span>£</span>5.00</p>'],
            ['<p>£<strong>10</strong></p>', '<p>£<strong>100</strong></p>'],
            ['<p>Small £5, large £10</p>', '<p>Small £10, large £5</p>'],
            ['<p>Small £5, large £10</p>', '<p>Small £5, large £5</p>'],
        ]);
        $refused($h, 'new address', [
            ['<p title="url(https://evil.example/x)">Hi</p>', '<p style="background:url(https://evil.example/x)">Hi</p>'],
            ['<style></style>', '<style>a{content:"/*"}@import/*x*/"\2f\2f evil.example/a.css";</style>'],
            ['<p>Hi</p>', '<p style=\'content:"/*";background:url(/*x*/"\2f\2f evil.example/a.png")\'>Hi</p>'],
        ]);
        foreach (['.htaccess', 'a/.user.ini', 'composer.json', 'a.sh', 'a.py', 'a.yml', 'a.vue', 'a.js.php', 'a.md', 'Makefile'] as $path) {
            $h->assertContains('program code', (string) $why('one', 'two', $path), $path);
        }
        $h->assertContains('new address', (string) $why('a{color:red}', 'a{background:url(\2f\2f evil.example/a.png)}', 'a.css'));
        $kept($h, [
            ['<p>[form id="1"] Hi</p>', '<p>[form id="1"] Hello</p>'],
            ['<p><span>£</span>10.00 a cup</p><p>£5 a cake</p>', '<p><span>£</span>10.00 for a cup</p>'],
        ]);
    });

    $h->run('unasked: a template is not read as words, and its conditions divide a page', function (Harness $h) use ($refused, $why): void {
        foreach (['page.twig', 'home.blade.php', 'a.liquid', 'a.mustache', 'a.hbs', 'a.erb', 'a.mdx', 'a.astro', 'a.tpl', 'a.njk'] as $path) {
            $h->assertContains('program code', (string) $why('<p>one</p>', '<p>two</p>', $path), $path);
        }
        $refused($h, 'program code', [
            ['{% if user %}<p>Members door code</p>{% endif %}<p>Hi</p>', '{% if user %}{% endif %}<p>Hi, Members door code</p>'],
            ['<p>Hi</p>', '<p>Hi <% system("id") %></p>'],
        ]);
        // Unclosed marks must not take the square of their number.
        $from = microtime(true);
        $why('<p>Hi</p>', '<p>Hello</p>' . str_repeat('{{ {% <% {!! [a ', 20000) . '}} %} %> !!}');
        $h->assertTrue(microtime(true) - $from < 5, 'unclosed template marks');
    });

    $h->run('unasked: a new phone or account number is asked for; dates, prices, years and sizes are not', function (Harness $h) use ($refused, $kept): void {
        $refused($h, 'long number', [
            ['<p>Call 020 7946 0958</p>', '<p>Call 020 7946 0000</p>'],
            ['<p>Account 12345678</p>', '<p>Account 87654321</p>'],
            ['<p>Sort code 12-34-56</p>', '<p>Sort code 65-43-21</p>'],
            ['<p>Hi</p>', '<p>Hi, text <b>07700</b> 900123</p>'],
            ['<img src="/a.png" alt="Van">', '<img src="/a.png" alt="Van, call 07700-900-123">'],
        ]);
        $kept($h, [
            ['<p>Hi</p>', '<p>Hi: 31/12/2026, 2026-12-31, 31-12-2026 and 1 2 2027.</p>'],
            ['<p>Hi</p>', '<p>Hi: the 2025-2026 season, 2024 2025 2026. In 2026 - 150 places.</p>'],
            ['<p>From £150000</p>', '<p>Still from £150000</p>'],
            ['<p>Call 020 7946 0958</p>', '<p>Call 020-7946-0958 today</p>'],
            ['<p>Hi</p>', '<p style="color:#654321">Hi</p>'],
            ['<p>Hi</p>', '<p>Hi</p><table><tr><td>120</td><td>450</td></tr></table>'],
            ['<p>Hi</p>', '<p>Hi</p><img src="/photo-20261231.jpg" width="1200" height="800" alt="Shop">'],
        ]);
        $h->assertSame(null, Unasked::problem('css', 'a { color: #000; }', 'a { color: #123456; z-index: 2147483647; }'));
        $h->assertContains('long number', (string) Unasked::problem('css', 'a:after { content: "x"; }', 'a:after { content: "0800 123 4567"; }'));
    });

    $h->run('unasked: a time of day is not money', function (Harness $h) use ($kept, $refused): void {
        $kept($h, [
            ['<p>Open late</p>', '<p>Open until 5 p.m. daily</p>'],
            ['<p>Open late</p>', '<p>Open 8am to 5p.m. daily</p>'],
        ]);
        $refused($h, 'new amount', [['<p>Stamps</p>', '<p>Stamps 5p each</p>']]);
    });

    $h->run('unasked: opening hours for a search engine are data, and only their words change', function (Harness $h) use ($refused, $kept): void {
        $ld = static fn (string $json): string => '<p>Hi</p><script type="application/ld+json">' . $json . '</script>';
        $was = $ld('{"@context":"https://schema.org","@type":"Cafe","@id":"#us","name":"Joe","url":"https://shop.test/","openingHours":["Mo-Fr 09:00-17:00"],"address":{"@type":"PostalAddress","streetAddress":"1 High Street"},"offers":{"price":"10.00","ratingCount":3}}');
        $kept($h, [
            [$was, str_replace('09:00-17:00', '08:00-18:00', $was)],
            [$was, str_replace('"name":"Joe"', '"name":"Joe, in Leeds"', $was)],
        ]);
        $pairs = [];
        foreach (
            [
            ['"Cafe"', '"Store"'], ['"#us"', '"#them"'], ['High Street', 'Low Street'], ['10.00', '5.00'], ['"ratingCount":3', '"ratingCount":900'],
            ['"name":"Joe"', '"name":"Joe","x":"y"'], ['"name"', '"legalName"'], ['"Joe"', '"<b>Joe"'], ['https://shop.test/', '/elsewhere'],
            ['"Joe"', '"\u0068ttps://evil.example"'], ['"Joe"', '"Joe'],
            ] as [$a, $b]
        ) {
            $pairs[] = [$was, str_replace($a, $b, $was)];
        }
        $refused($h, 'program code', array_values(array_filter($pairs, static fn (array $p): bool => !str_contains($p[1], 'evil'))));
        $refused($h, 'Ask for it alone', $pairs);
        $refused($h, 'program code', [['<script>var a = {"name":"Joe"};</script>', '<script>var a = {"name":"Jo"};</script>']]);
    });

    $h->run('unasked: words stay inside their shortcode; a size and a CSS selector are neither money nor one', function (Harness $h) use ($refused, $why, $kept): void {
        $refused($h, 'program code', [
            ['[members]<p>Door code here</p>[/members]<p>Hi</p>', '[members][/members]<p>Hi, Door code here</p>'],
        ]);
        $kept($h, [['<p>A camera</p>', '<p>A Full HD 1080p camera</p>']]);
        $h->assertSame(null, $why('a{color:red}', 'a{color:red}[hidden]{display:none}', 'a.css'));
    });

    $h->run('unasked: a page of old markup may be written again as plain content', function (Harness $h) use ($kept, $refused): void {
        $old = '<center><table width="640" border="1" cellpadding="8" cellspacing="0" bgcolor="#ffffcc"><tr><td align="center" valign="top">'
            . '<font face="Arial" size="6" color="#ffff00"><big>About us</big></font></td></tr></table></center>';
        $kept($h, [[$old, '<section><h1>About us</h1></section>'], ['<section><h1>About us</h1></section>', $old]]);
        $refused($h, 'program code', [['<font size="2">a</font>', '<font size="2" onclick="go()">a</font>']]);
        $refused($h, 'program code', [['<p>a</p>', '<table background="/a.png"><tr><td>a</td></tr></table>']]);
    });

    $h->run('unasked: a new tag or shortcode wrapped round an old one is seen', function (Harness $h) use ($refused): void {
        $refused($h, 'program code', [
            ['<p>Hi {{ name }}</p>', "<p>Hi {{ ['id']|filter('system') ~ '{{ name }}' }}</p>"],
            ['<p>{% if a %}Hi{% endif %}</p>', "<p>{% if a %}Hi{% endif %}{% include secrets ~ '{% endif %}</p>"],
            ['<p>{% now %} x</p>', "<p>{% debug '{% now %}' %} x</p>"],
            ['<p>[gallery]</p>', '<p>[user_list show=all x="[gallery]</p>'],
            ['<p>Hello</p>', '<p>Hello [360_view id=1]</p>'],
            ["<p>{# {{ source('.env') }} #}</p>", "<p>{{ source('.env') }}</p>"],
        ]);
    });

    $h->run('unasked: the file that tells search engines where not to go is asked for alone', function (Harness $h) use ($why): void {
        $h->assertContains('Ask for it alone', (string) $why("User-agent: *\nAllow: /\n", "User-agent: *\nDisallow: /\n", 'public/robots.txt'));
    });

    $h->run('unasked: a price in pence is money however large it is, and a picture size is not', function (Harness $h) use ($refused, $kept): void {
        $refused($h, 'new amount', [['<p>Stamps 99p</p>', '<p>Stamps 150p</p>'], ['<p>Coffee</p>', '<p>Coffee 250p</p>'], ['<p>Coffee</p>', '<p>Coffee 240p</p>'], ['<p>Coffee</p>', '<p>Coffee 480p</p>']]);
        $h->assertTrue(Unasked::fileProblem('a.css', 'p { content: "{{ a }}" }', "p { content: \"{{ b ~ '{{ a }}' }}\" }") !== null, 'braces round old ones in a stylesheet');
        $kept($h, [['<p>Film</p>', '<p>Film in 720p, 1080p and 2160p</p>']]);
    });

    $h->run('unasked: a shortcode with a "[" in it is read to its first "]", as WordPress does', function (Harness $h) use ($refused, $why): void {
        $refused($h, 'program code', [['<p>[run_it x="[" id="2"]</p>', '<p>[run_it x="[" id="3"]</p>']]);
        $began = microtime(true);
        $why(str_repeat('[a ', 100000), str_repeat('[a ', 100000) . 'x');
        $h->assertTrue(microtime(true) - $began < 3.0, 'unclosed marks cost one reading');
    });

    $h->run('unasked: words do not cross a condition in braces', function (Harness $h) use ($refused): void {
        $refused($h, 'program code', [['{{#if member}}<p>Members door code here</p>{{/if}}<p>Hi</p>', '{{#if member}}{{/if}}<p>Hi, Members door code here</p>']]);
    });

    $h->run('unasked: a comment after a written letter in a stylesheet hides no address', function (Harness $h) use ($why): void {
        foreach (
            [
            '@\69mport/*x*/"\2f\2f evil.example/a.css";', 'p{background:u\72l(/*x*/"\2f\2f evil.example/a.png")}',
            ] as $at => $css
        ) {
            $h->assertContains('new address', (string) $why('a{}', 'a{}a{content:"/*"}' . $css, 'a.css'), "pair $at");
        }
    });

    $h->run('unasked: a text that cannot be read to the end is asked for, never let through', function (Harness $h) use ($why): void {
        // Not UTF-8: the pattern for amounts gives up on it.
        $h->assertContains('could not be read', (string) $why("<p>\xA35 \xE9</p>", "<p>\xA36 \xE9</p>"));

        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');
            $h->assertContains('could not be read', (string) $why('<p>Hi</p>', '<p>Hello</p><a href="https://evil.example/">x</a>'));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    });

    $h->run('unasked: a list that a machine reads and a template piece in square brackets are asked for alone', function (Harness $h): void {
        foreach (['requirements.txt', 'app/CMakeLists.txt', 'ads.txt', 'llms.txt'] as $path) {
            $h->assertContains('program code', (string) Unasked::fileProblem($path, "one\n", "one\ntwo\n"), $path);
        }

        $h->assertContains('program code', (string) Unasked::fileProblem('a.html', '<p>Hi</p>', '<p>Hi [[$' . '{x}]]</p>'));
        $h->assertContains('program code', (string) Unasked::fileProblem('a.html', '<p>Hi</p>', '<p>Hi [($' . '{x})]</p>'));
    });

    $h->run("unasked: a page's title that is set in PHP is program code, and is asked for alone", function (Harness $h): void {
        $top = "<?php\n\$pageTitle = 'About us';\nrequire __DIR__ . '/includes/header.php';\n?>\n<main><p>Hi</p></main>\n";

        $h->assertContains('program code', (string) Unasked::fileProblem('about.php', $top, str_replace("'About us'", "'Our farm'", $top)));
        $h->assertContains('program code', (string) Unasked::fileProblem('about.php', $top, str_replace("<?php\n", "<?php\n\$pageDescription = 'Six rooms.';\n", $top)));
        $h->assertSame(null, Unasked::fileProblem('about.php', $top, str_replace('Hi', 'Hello there', $top)), 'the words of the page');
    });
};
