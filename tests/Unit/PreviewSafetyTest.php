<?php

declare(strict_types=1);

use Webgentic\Local\Change\PreviewSafety;
use Webgentic\Local\Tests\Harness;

/**
 * What may be shown on the website before approval. The rule: nothing that runs new code.
 * Each refusal below is a way a prompt-injected agent could otherwise make the preview run
 * something in the owner's signed-in browser, or on the server, before anyone read the diff.
 */

return static function (Harness $h): void {
    $judge = static fn (string $path, ?string $before, ?string $after): array => PreviewSafety::judge($path, $before, $after);

    $h->run('a stylesheet is shown, with its new content for the browser', function (Harness $h) use ($judge): void {
        $result = $judge('wp-content/themes/demo/style.css', "h1 { color: navy; }\n", "h1 { color: red; }\n");

        $h->assertTrue($result['safe']);
        $h->assertSame("h1 { color: red; }\n", $result['css']);
    });

    $h->run('a stylesheet that starts loading from another website is not shown early', function (Harness $h) use ($judge): void {
        $result = $judge('style.css', "h1 { color: navy; }\n", "h1 { background: url(https://evil.example/x.gif); }\n");

        $h->assertFalse($result['safe']);
        $h->assertContains('evil.example', $result['reason']);

        // A host the live stylesheet already used is not new.
        $kept = $judge('style.css', "@import url('https://fonts.example/a.css');\n", "@import url('https://fonts.example/a.css');\nh1{}\n");
        $h->assertTrue($kept['safe']);
    });

    $h->run('a script is never shown early', function (Harness $h) use ($judge): void {
        $result = $judge('wp-content/themes/demo/app.js', "a();\n", "b();\n");

        $h->assertFalse($result['safe']);
        $h->assertContains('Scripts', $result['reason']);
    });

    $h->run('a PHP template whose code is unchanged and only its markup differs is shown', function (Harness $h) use ($judge): void {
        $before = "<header><h1>Welcome</h1><?php get_search_form(); ?></header>\n";
        $after = "<header class=\"dark\"><h1>Hello there</h1><?php  get_search_form(); // search ?></header>\n";
        $result = $judge('wp-content/themes/demo/header.php', $before, $after);

        $h->assertTrue($result['safe'], $result['reason']);
        $h->assertSame([['before' => 'Welcome', 'after' => 'Hello there', 'in' => 'h1']], $result['text']);
    });

    $h->run('a class added to an element whose text is known travels with its wording; one on a wrapper is structural', function (Harness $h) use ($judge): void {
        $result = $judge('index.php', "<main>\n<h1>Harbour View Guest House</h1>\n</main>\n", "<main>\n<h1 class=\"home-title\">Harbour View, on the quay</h1>\n</main>\n");

        $h->assertTrue($result['safe'], $result['reason']);
        $h->assertFalse($result['structural'], 'The class can be set on the element the wording finds.');
        $h->assertSame([[
            'before' => 'Harbour View Guest House',
            'after' => 'Harbour View, on the quay',
            'in' => 'h1',
            'tag' => 'h1',
            'was' => '',
            'class' => 'home-title',
        ]], $result['text']);

        // A class on an element with no text of its own cannot be placed by its wording, so the whole
        // one-line element is swapped and it still shows.
        $wrapper = $judge('header.php', "<header><h1>Welcome</h1></header>\n", "<header class=\"dark\"><h1>Welcome</h1></header>\n");
        $h->assertFalse($wrapper['structural']);
        $h->assertSame([['before' => '<header><h1>Welcome</h1></header>', 'after' => '<header class="dark"><h1>Welcome</h1></header>']], $wrapper['blocks']);

        // An attribute other than class: the same.
        $link = $judge('header.php', "<p><a href=\"/a\">Shop</a></p>\n", "<p><a href=\"/b\">Shop</a></p>\n");
        $h->assertSame(1, count($link['blocks']));

        // Two elements on one line: no element round the change, so it waits for Approve.
        $two = $judge('header.php', "<a href=\"/a\">Shop</a> <a href=\"/c\">Blog</a>\n", "<a href=\"/b\">Shop</a> <a href=\"/c\">Blog</a>\n");
        $h->assertTrue($two['structural']);
        $h->assertSame([], $two['blocks']);
    });

    $h->run('a printed string may change: echo, esc_html_e, __ inside escaping, Magento escapeHtml', function (Harness $h) use ($judge): void {
        $cases = [
            ["<?php esc_html_e( 'Read more', 'demo' ); ?>", "<?php esc_html_e( 'Find out more', 'demo' ); ?>"],
            ["<?php echo esc_html__( 'Contact', 'demo' ); ?>", "<?php echo esc_html__( 'Get in touch', 'demo' ); ?>"],
            ["<?= 'Old' ?>", "<?= 'New' ?>"],
            ["<?= \$block->escapeHtml(__('Add to Cart')) ?>", "<?= \$block->escapeHtml(__('Buy now')) ?>"],
        ];

        foreach ($cases as [$before, $after]) {
            $result = $judge('template.phtml', $before, $after);
            $h->assertTrue($result['safe'], $before . ' => ' . $after . ': ' . $result['reason']);
            $h->assertCount(1, $result['text']);
        }
    });

    $h->run('a change to PHP code is not shown early, however small', function (Harness $h) use ($judge): void {
        $cases = [
            'a new call' => ["<?php get_header(); ?>", "<?php get_header(); wp_mail('x@example.com', 's', 'b'); ?>"],
            'a changed condition' => ["<?php if (is_front_page()) : ?>A<?php endif; ?>", "<?php if (true) : ?>A<?php endif; ?>"],
            'a string passed to a function that runs it' => ["<?php call_user_func('get_header'); ?>", "<?php call_user_func('phpinfo'); ?>"],
            'a string called as a function' => ["<?php echo \$f('a'); ?>", "<?php echo \$f('b'); ?>"],
            'a string in an array key' => ["<?php echo \$config['a']; ?>", "<?php echo \$config['b']; ?>"],
            'an include path' => ["<?php echo include 'a.php'; ?>", "<?php echo include 'b.php'; ?>"],
            'a string in a non-printing function' => ["<?php echo get_option('blogname'); ?>", "<?php echo get_option('admin_email'); ?>"],
            'a shell command in backticks' => ["<?php echo `date`; ?>", "<?php echo `id`; ?>"],
            'code given to eval' => ["<?php echo eval('return 1;'); ?>", "<?php echo eval('return phpinfo();'); ?>"],
            'an include path in brackets' => ["<?php echo include('a.php'); ?>", "<?php echo include('b.php'); ?>"],
            'a new PHP block' => ["<p>Hi</p>", "<p>Hi</p><?php echo file_get_contents('/etc/passwd'); ?>"],
        ];

        foreach ($cases as $name => [$before, $after]) {
            $result = $judge('header.php', $before, $after);
            $h->assertFalse($result['safe'], $name . ' must not be shown early.');
            $h->assertContains('PHP code', $result['reason'], $name);
        }
    });

    $h->run('a text value inside PHP code is never run early, but its new wording can be swapped in the browser', function (Harness $h) use ($judge): void {
        $before = "<?php\n\$site = ['hours' => 'Monday to Friday, 9am to 5.30pm', 'accent' => '#b8763e'];\necho '<p>' . esc_html(\$site['hours']) . '</p>';\n";
        $after = "<?php\n\$site = ['hours' => 'Monday to Saturday, 9am to 6pm', 'accent' => '#1b5e20'];\necho '<p>' . esc_html(\$site['hours']) . '</p>';\n";
        $result = $judge('wp-content/mu-plugins/site.php', $before, $after);

        $h->assertFalse($result['safe'], 'The site does not run it before approval.');
        $h->assertTrue($result['wording']);
        $h->assertSame([
            ['before' => 'Monday to Friday, 9am to 5.30pm', 'after' => 'Monday to Saturday, 9am to 6pm'],
            ['before' => '#b8763e', 'after' => '#1b5e20'],
        ], $result['text']);

        // Any change to the code around the values: no wording either.
        $code = $judge('site.php', $before, str_replace("echo '<p>'", "echo strtoupper('<p>')", $after));
        $h->assertFalse($code['wording']);
        $h->assertSame([], $code['text']);

        // A value that starts loading from another website is not swapped in either.
        $remote = $judge('site.php', $before, str_replace('#1b5e20', 'url(https://tracker.example/x.png)', $after));
        $h->assertFalse($remote['wording']);
    });

    $h->run('markup that adds a script, a frame, a form or a handler is not shown early', function (Harness $h) use ($judge): void {
        $cases = [
            'script' => '<p>Hi</p><script>fetch("/wp-admin/")</script>',
            'event handler' => '<p onmouseover="steal()">Hi</p>',
            'script address' => '<a href="javascript:steal()">Hi</a>',
            'frame' => '<p>Hi</p><iframe src="/wp-admin/"></iframe>',
            'form' => '<form action="/x"><p>Hi</p></form>',
            'shortcode block' => '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode --><p>Hi</p>',
            'picture from elsewhere' => '<p>Hi</p><img src="https://tracker.example/p.gif">',
            'printed string with a script' => null,
        ];

        foreach ($cases as $name => $after) {
            if ($after === null) {
                $result = $judge('a.php', "<?php echo esc_html__('Hi'); ?>", "<?php echo wp_kses_post('<script>x()</script>'); ?>");
            } else {
                $result = $judge('parts/header.html', '<p>Hi</p>', $after);
            }

            $h->assertFalse($result['safe'], $name . ' must not be shown early.');
        }

        // A script the live template already had is not new, so a text edit next to it is fine.
        $kept = $judge('parts/footer.html', "<script>a()</script><p>Old</p>", "<script>a()</script><p>New</p>");
        $h->assertTrue($kept['safe'], $kept['reason']);
    });

    $h->run('Twig: text between tags may change, the tags may not', function (Harness $h) use ($judge): void {
        $ok = $judge('web/themes/custom/x/templates/page.html.twig', "<h1>{{ title }}</h1><p>Old words</p>{# note #}", "<h1>{{title}}</h1><p>New words</p>");
        $h->assertTrue($ok['safe'], $ok['reason']);
        $h->assertSame([['before' => 'Old words', 'after' => 'New words', 'in' => 'p']], $ok['text']);

        $bad = $judge('page.html.twig', "<h1>{{ title }}</h1>", "<h1>{{ title|raw }}</h1>");
        $h->assertFalse($bad['safe']);
        $h->assertContains('template code', $bad['reason']);
    });

    $h->run('a theme setting that would add code or load from elsewhere is not shown early', function (Harness $h) use ($judge): void {
        $json = static fn (array $styles): string => (string) json_encode(['$schema' => 'https://schemas.wp.org/trunk/theme.json', 'version' => 3] + $styles);
        $old = $json([]);

        foreach (
            [
            ['theme.json', ['styles' => ['css' => '</style><script>alert(1)</script>']]],
            ['wp-content/themes/ollie/styles/dark.json', ['settings' => ['custom' => ['</style><script>x()</script>' => '1']]]],
            ['theme.json', ['styles' => ['css' => 'body{background:url(https://elsewhere.example/a.png)}']]],
            ['theme.json', ['styles' => ['background' => ['backgroundImage' => ['url' => 'https://elsewhere.example/a.png']]]]],
            ['styles/colors/dark.json', ['settings' => ['typography' => ['fontFamilies' => [['fontFace' => [['src' => ['//elsewhere.example/a.woff2']]]]]]]]],
            // Only theme.json and its variations are read: nothing says how other data is printed.
            ['wp-content/themes/ollie/block.json', ['viewScript' => 'a']],
            ['wp-content/themes/ollie/data.json', ['title' => 'x']],
            ] as [$path, $styles]
        ) {
            $h->assertFalse($judge($path, $old, $json($styles))['safe'], $path . ' ' . $json($styles));
        }

        $everyday = $json(['styles' => ['color' => ['text' => 'var:preset|color|contrast'], 'css' => '.a > .b { color: red }']]);
        $h->assertTrue($judge('theme.json', $old, $everyday)['safe'], $judge('theme.json', $old, $everyday)['reason']);
        $new = $judge('styles/dusk.json', null, $json(['settings' => ['typography' => ['fontFamilies' => [['fontFace' => [['src' => ['file:./assets/a.woff2']]]]]]]]));
        $h->assertTrue($new['safe'], $new['reason']);
    });

    $h->run('block templates and theme.json are shown; invalid JSON and pictures are not', function (Harness $h) use ($judge): void {
        $block = $judge('wp-content/themes/ollie/parts/header.html', "<!-- wp:heading --><h2>Old</h2><!-- /wp:heading -->", "<!-- wp:heading --><h2>New</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Free delivery</p><!-- /wp:paragraph -->");
        $h->assertTrue($block['safe'], $block['reason']);
        $h->assertTrue($block['structural'], 'A new paragraph is a change in structure.');

        $h->assertTrue($judge('theme.json', '{"version":3}', '{"version":3,"styles":{"color":{"background":"#000"}}}')['safe']);
        $h->assertFalse($judge('theme.json', '{"version":3}', '{"version":3,')['safe']);
        $h->assertFalse($judge('assets/logo.png', 'x', "\x89PNG\0")['safe']);
        $h->assertTrue($judge('parts/old.html', '<p>x</p>', null)['safe'], 'Showing the site without a file runs nothing.');
    });

    $h->run('wording changes are paired in order, additions mark the change as structural', function (Harness $h): void {
        $same = PreviewSafety::textChanges(['A', 'B', 'C'], ['A', 'B2', 'C']);
        $h->assertSame([['before' => 'B', 'after' => 'B2']], $same['pairs']);
        $h->assertFalse($same['structural']);

        $added = PreviewSafety::textChanges(['A', 'C'], ['A', 'B', 'C']);
        $h->assertSame([], $added['pairs']);
        $h->assertTrue($added['structural']);

        $h->assertSame(['Hello & welcome', 'Shop'], PreviewSafety::runs(['<p>Hello &amp;  welcome</p><!-- note --><a>Shop</a><span> | </span>']));
    });

    $h->group('Whole elements swapped in the browser');

    $page = static fn (array $parts): string => "<?php require __DIR__ . '/includes/header.php'; ?>\n<main>\n"
        . implode("\n", $parts) . "\n</main>\n<?php require __DIR__ . '/includes/footer.php';\n";
    $faq = static fn (array $items): string => "  <section class=\"faq\">\n    <h2>Good to know</h2>\n    <ul class=\"faq-list\">\n"
        . implode("\n", array_map(static fn (string $q): string => '      <li>' . $q . '</li>', $items)) . "\n    </ul>\n  </section>";
    $reviews = static fn (array $quotes): string => "  <section class=\"reviews\">\n"
        . implode("\n", array_map(static fn (string $q): string => "    <blockquote>\n      <p>" . $q . "</p>\n    </blockquote>", $quotes))
        . "\n  </section>";

    $h->run('a new list item, moved quotes and a new section each become a swap of the element around them', function (Harness $h) use ($judge, $page, $faq, $reviews): void {
        $before = $page([
            "  <h1>Harbour View</h1>",
            $faq(['Breakfast is at eight.', 'Check in from three.']),
            $reviews(['Lovely stay.', 'Great views.']),
            "  <section class=\"cta\">\n    <p>Book now</p>\n  </section>",
        ]);
        $after = $page([
            "  <h1>Wake up to the harbour</h1>",
            $faq(['Breakfast is at eight.', 'Check in from three.', 'Free parking on Quay Street.']),
            $reviews(['Great views.', 'Lovely stay.']),
            "  <section class=\"offer\">\n    <h2>Winter offer</h2>\n    <p>Three nights for two.</p>\n  </section>",
            "  <section class=\"cta\">\n    <p>Book now</p>\n  </section>",
        ]);

        $result = $judge('index.php', $before, $after);

        $h->assertTrue($result['safe']);
        $h->assertFalse($result['structural'], 'Every change is shown, so nothing waits for Approve.');
        $h->assertTrue($result['blocks'] !== [], 'Swaps were found.');
        $h->assertSame([], $result['text'], 'The wording rides inside the swaps, never twice.');

        $joined = implode("\n", array_column($result['blocks'], 'after'));
        $h->assertContains('Free parking on Quay Street.', $joined);
        $h->assertContains('Winter offer', $joined);
        $h->assertContains('Wake up to the harbour', $joined);
        $h->assertContains('Free parking on Quay Street.', implode('|', $result['marks']), 'New words are pointed at.');
        $h->assertContains('Winter offer', implode('|', $result['marks']));

        foreach ($result['blocks'] as $block) {
            $h->assertSame(1, preg_match('/^<[a-z]/', $block['before']), 'A swap starts at an element.');
            $h->assertSame(1, preg_match('/<\/[a-z0-9]+>$/', $block['after']), 'A swap ends at its closing tag.');
            $h->assertNotContains('<?php', $block['before'] . $block['after'], 'No PHP is ever in a swap.');
        }
    });

    $h->run('separate changes far apart swap separate small elements, not the whole page', function (Harness $h) use ($judge): void {
        $card = static fn (string $name, string $price): string => "  <article class=\"room\">\n    <h3>" . $name . "</h3>\n    <p class=\"price\">\n      " . $price . "\n    </p>\n  </article>";
        $before = "<main>\n" . $card('Harbour Room', 'from £95') . "\n" . $card('Garden Room', 'from £85') . "\n" . $card('Loft', 'from £120') . "\n</main>\n";
        $after = "<main>\n" . $card('Harbour Room', 'from £99') . "\n" . $card('Garden Room', 'from £85') . "\n" . $card('Loft', 'from £125') . "\n</main>\n";

        $result = $judge('rooms.html', $before, $after);

        // Wording only: swapped as words, the old way.
        $h->assertSame([], $result['blocks']);
        $h->assertSame(2, count($result['text']));

        // A new badge in two cards: two swaps of a card each, not one of <main>.
        $badged = str_replace(["<h3>Harbour Room</h3>", "<h3>Loft</h3>"], ["<h3>Harbour Room</h3>\n    <span class=\"badge\">Dogs welcome</span>", "<h3>Loft</h3>\n    <span class=\"badge\">Sea view</span>"], $before);
        $twice = $judge('rooms.html', $before, $badged);
        $h->assertSame(2, count($twice['blocks']));
        $h->assertSame(1, preg_match('/^<article class="room">/', $twice['blocks'][0]['before']));
        $h->assertFalse($twice['structural']);
    });

    $h->run('no swap when the change has no unchanged element round it, or touches the page itself', function (Harness $h): void {
        // A new top-level element in a piece with no element round it: shown after approval.
        $loose = PreviewSafety::blocks(["<p>One</p>\n"], ["<p>One</p>\n<p>Two</p>\n"]);
        $h->assertSame([], $loose['blocks']);
        $h->assertSame([], $loose['covered']);

        // The body is never swapped: the drawer lives in it.
        $body = PreviewSafety::blocks(["<body>\n<p>One</p>\n</body>\n"], ["<body>\n<p>One</p>\n<p>Two</p>\n</body>\n"]);
        $h->assertSame([], $body['blocks']);

        // Pieces that do not line up (the code changed) give nothing.
        $h->assertSame([], PreviewSafety::blocks(['<div>a</div>'], ['<div>a</div>', '<div>b</div>'])['blocks']);

        // A script element's inside is not read as markup.
        $script = PreviewSafety::blocks(
            ["<div class=\"x\">\n<script>if (a < b) { x = '<div>'; }</script>\n<p>One</p>\n</div>\n"],
            ["<div class=\"x\">\n<script>if (a < b) { x = '<div>'; }</script>\n<p>One</p>\n<p>Two</p>\n</div>\n"]
        );
        $h->assertSame(1, count($script['blocks']));
        $h->assertSame(1, preg_match('/^<div class="x">/', $script['blocks'][0]['before']));
    });

    $h->run('a swap never carries what the preview refuses: a new form or script stops the file being shown at all', function (Harness $h) use ($judge, $page): void {
        $before = $page(["  <section class=\"contact\">\n    <p>Call us.</p>\n  </section>"]);
        $form = $page(["  <section class=\"contact\">\n    <p>Call us.</p>\n    <form method=\"post\"><input name=\"email\"></form>\n  </section>"]);
        $script = $page(["  <section class=\"contact\">\n    <p>Call us.</p>\n    <script>alert(1)</script>\n  </section>"]);

        foreach ([$form, $script] as $after) {
            $result = $judge('contact.php', $before, $after);
            $h->assertFalse($result['safe']);
            $h->assertSame([], $result['blocks']);
        }
    });

    $h->run('a wording pair names the element its old words sit in, so the same words elsewhere on the page are left alone', function (Harness $h) use ($judge): void {
        // A page's heading reads "Rooms". So does a link in the site's menu, which is another file.
        $one = $judge('rooms.php', "<main>\n<h1>Rooms</h1>\n<p>Six rooms.</p>\n</main>\n", "<main>\n<h1>Our rooms</h1>\n<p>Six rooms.</p>\n</main>\n");
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms', 'in' => 'h1']], $one['text']);

        // The same words in two kinds of element of one file: the kind that changed is named.
        $two = $judge(
            'page.php',
            "<nav><a href=\"/rooms\">Rooms</a></nav>\n<h1>Rooms</h1>\n",
            "<nav><a href=\"/rooms\">Rooms</a></nav>\n<h1>Our rooms</h1>\n"
        );
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms', 'in' => 'h1']], $two['text']);

        // Both kinds changed: no one element can be named, so none is.
        $both = $judge(
            'page.php',
            "<nav><a href=\"/rooms\">Rooms</a></nav>\n<h1>Rooms</h1>\n",
            "<nav><a href=\"/rooms\">Our rooms</a></nav>\n<h1>Our rooms</h1>\n"
        );
        $h->assertTrue($both['text'] !== [], 'The wording is still paired.');

        foreach ($both['text'] as $pair) {
            $h->assertSame(['before' => 'Rooms', 'after' => 'Our rooms'], $pair);
        }

        // Words with no element of their own in their piece of markup (PHP prints the tag): not named.
        $bare = $judge('part.php', "<?php a(); ?>Old words here<?php b(); ?>\n", "<?php a(); ?>New words here<?php b(); ?>\n");
        $h->assertSame([['before' => 'Old words here', 'after' => 'New words here']], $bare['text']);

        $named = static fn (array $result): array => array_values(array_filter($result['text'], static fn (array $pair): bool => isset($pair['in'])));

        // Markup that changed with the words: the link became a second heading. Counting which
        // element lost the words would name the link. Nothing is named.
        $moved = $judge('page.php', "<h1>Rooms</h1><a href=\"/r\">Rooms</a>\n", "<h1>Our rooms</h1><h1>Rooms</h1>\n");
        $h->assertSame([], $named($moved));

        // The same change in a heading and in words PHP prints with no element of their own:
        // naming the heading would leave the bare words unchanged in the preview.
        $mixed = $judge('part.php', "<h1>Rooms</h1>\n<?php a(); ?>Rooms<?php b(); ?>\n", "<h1>Our rooms</h1>\n<?php a(); ?>Our rooms<?php b(); ?>\n");
        $h->assertTrue($mixed['text'] !== []);
        $h->assertSame([], $named($mixed));

        // Words after a line break, and after an inline element that has closed, sit in the
        // element around them, as the browser has it.
        $broken = $judge('page.php', "<p>One<br>Rooms</p>\n", "<p>One<br>Our rooms</p>\n");
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms', 'in' => 'p']], $broken['text']);
        $inline = $judge('page.php', "<a href=\"/r\"><span>x</span> Rooms</a>\n", "<a href=\"/r\"><span>x</span> Our rooms</a>\n");
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms', 'in' => 'a']], $inline['text']);

        // A template's own component is not an element the browser sees under that name.
        $component = $judge('page.php', "<x-button>Rooms</x-button>\n", "<x-button>Our rooms</x-button>\n");
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms']], $component['text']);

        // A class change on the same element still travels with the pair.
        $classed = $judge('index.php', "<main>\n<h1>Rooms</h1>\n</main>\n", "<main>\n<h1 class=\"big\">Our rooms</h1>\n</main>\n");
        $h->assertSame([['before' => 'Rooms', 'after' => 'Our rooms', 'in' => 'h1', 'tag' => 'h1', 'was' => '', 'class' => 'big']], $classed['text']);
    });

    $h->run('preview safety: a form placed on a page is no new words to point at', function (Harness $h): void {
        $form = "<!-- wp:shortcode -->\n[contact-form-7 id=\"12\" title=\"Contact form 1\"]\n<!-- /wp:shortcode -->\n";
        $h->assertSame(['Write to us today.'], PreviewSafety::newWords('', $form . "<!-- wp:paragraph -->\n<p>Write to us today.</p>\n<!-- /wp:paragraph -->\n"));
        // A shortcode that only starts like a form's is not one.
        $h->assertSame(['[wpforms-other]'], PreviewSafety::newWords('', '<p>[wpforms-other]</p>'));
    });

    $h->group('A preview compares what code says, not how much of it there is');

    $h->run('code that was rewritten, hidden in the writing of an address, or freed by a lost closing tag is not shown early', function (Harness $h) use ($judge): void {
        $cases = [
            'a rewritten inline script' => ['a.html', '<script>a()</script><p>Hi</p>', '<script>steal()</script><p>Hi</p>'],
            'a rewritten script in a PHP template' => ['header.php', "<?php a(); ?><script>a()</script>\n", "<?php a(); ?><script>steal()</script>\n"],
            'a script rewritten through a printed string' => ['header.php', "<script><?= 'a()' ?></script>", "<script><?= 'steal()' ?></script>"],
            'a changed onclick' => ['a.html', '<button onclick="menu()">Menu</button>', '<button onclick="steal()">Menu</button>'],
            'a changed Alpine start' => ['a.phtml', '<div x-init="open = false">Hi</div>', '<div x-init="fetch(\'/admin\')">Hi</div>'],
            'a script address written as an entity' => ['a.html', '<a href="/a">Hi</a>', '<a href="javascript&#58;steal()">Hi</a>'],
            'entities with no semicolon' => ['a.html', '<a href="/a">Hi</a>', '<a href="&#106avascript&#x3asteal()">Hi</a>'],
            'a tab inside the scheme' => ['a.html', '<a href="/a">Hi</a>', "<a href=\"java\tscr&#10;ipt:steal()\">Hi</a>"],
            'a named colon' => ['a.html', '<a href="/a">Hi</a>', '<a href="javascript&colon;steal()">Hi</a>'],
            'a link moved to another website' => ['a.html', '<a href="/a">Hi</a>', '<a href="https://evil.example/">Hi</a>'],
            'backslashes for slashes' => ['a.html', '<a href="/a">Hi</a>', '<a href="\\\\evil.example/">Hi</a>'],
            'a moved form action' => ['a.html', '<form action="/send"><p>Hi</p></form>', '<form action="https://evil.example/send"><p>Hi</p></form>'],
            'a moved button action' => ['a.html', '<button formaction="/send">Go</button>', '<button formaction="//evil.example/send">Go</button>'],
            'an encoded url()' => ['a.html', '<div style="color:red">Hi</div>', '<div style="background:url(&#47;&#47;evil.example/x)">Hi</div>'],
            'an escaped url()' => ['a.html', '<div style="color:red">Hi</div>', '<div style="background:u\\72l(\\2f\\2f evil.example/x)">Hi</div>'],
            'an escaped import in a changed style block' => ['a.html', '<style>h1{}</style>', '<style>@\\69mport "//evil.example/a.css";</style>'],
            'an encoded url() in an SVG fill' => ['a.html', '<svg><path fill="red"/></svg>', '<svg><path fill="url(&#47;&#47;evil.example/x.svg#a)"/></svg>'],
            'an escaped url() in a stylesheet' => ['style.css', "h1{}\n", "h1 { background: url(\\68 ttps://evil.example/x) }\n"],
            'a removed closing script tag' => ['a.html', '<script>a()</script><p>steal()</p>', '<script>a()<p>steal()</p>'],
            'a removed closing textarea tag' => ['a.html', '<textarea>Hi</textarea><p>More</p>', '<textarea>Hi<p>More</p>'],
            'a lost end of a comment' => ['a.html', '<!-- note --><p>More</p>', '<!-- note <p>More</p>'],
            'a script taken out of a comment' => ['a.html', '<!-- <script>a()</script> --><p>Hi</p>', '<script>a()</script><p>Hi</p>'],
            'a frame pointed somewhere else' => ['a.html', '<iframe src="/map"></iframe>', '<iframe src="/wp-admin/"></iframe>'],
            'a changed refresh' => ['a.html', '<meta http-equiv="refresh" content="900">', '<meta http-equiv="refresh" content="0;url=//evil.example">'],
            'a changed shortcode block' => ['a.html', '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->', '<!-- wp:shortcode -->[run]<!-- /wp:shortcode -->'],
            'a script put together from printed pieces' => ['a.php', "<?= '<p>' . 'Hi' . '</p>' ?>", "<?= '<scr' . 'ipt>steal()</' . 'script>' ?>"],
            'a tag name filled in by printf' => ['a.php', "<?php printf( '<h2>%s</h2>', 'Rooms' ); ?>", "<?php printf( '<%s>steal()</script>', 'script' ); ?>"],
            'a script written with PHP escapes' => ['a.php', '<?= "Hi" ?>', '<?= "\u{3C}script>steal()\x3C/script>" ?>'],
            'escapes in a printed string with a value in it' => ['a.php', '<?php echo "Hi $name"; ?>', '<?php echo "\x3Cscript>$name"; ?>'],
            'a script taken out of a template tag' => ['a.html', '<template><script>a()</script></template>', '<template></template><script>a()</script>'],
            'words changed after a tag that is never closed' => ['a.html', '<div class="x><p>Hi</p>', '<div class="x><p onclick=a()>Hi</p>'],
            'a stray byte beside an outside address' => ['a.html', '<a href="/a">Hi</a>', "<a href=\"https://evil.example/\xFF\">Hi</a>"],
            'a stray byte beside an encoded script address' => ['a.html', '<a href="/a">Hi</a>', "<a href=\"javascript&#58;steal()//\xFF\">Hi</a>"],
            'an SVG animation that writes a script address' => ['a.html', '<svg><a><animate attributeName="href" values="/a"/></a></svg>', '<svg><a><animate attributeName="href" values="javascript&#58;steal()"/></a></svg>'],
        ];

        foreach ($cases as $name => [$path, $before, $after]) {
            $h->assertFalse($judge($path, $before, $after)['safe'], $name . ' must not be shown early.');
        }
    });

    $h->run('harmless edits beside code that was already there are still shown', function (Harness $h) use ($judge): void {
        $code = '<meta charset="utf-8"><script>if (a < b) { a() }</script><style>h1{}</style><form action="/send"></form>'
            . '<noscript><iframe src="https://tags.example/ns.html"></iframe></noscript><a href="https://social.example/us">Us</a>';
        $cases = [
            'wording beside code' => ['a.html', $code . '<p>Old</p>', $code . '<p>New</p>'],
            'a class on a button with a handler' => ['a.html', '<button class="a" onclick="menu()">Menu</button>', '<button class="b" onclick="menu()">Menu</button>'],
            'a new plain section' => ['a.html', '<main><p>Hi</p></main>', '<main><p>Hi</p><section><h2>Visit</h2><a href="/find-us?x=1&amp;y=2">Find us</a> <a href="tel:+441234">Ring</a> <a href="mailto:a@b.example">Write</a></section></main>'],
            'a changed phone link' => ['a.html', '<a href="tel:+441234">Ring</a>', '<a href="tel:+449876">Ring</a>'],
            'a changed page link' => ['a.php', '<a href="<?= \'/rooms\' ?>">Rooms</a>', '<a href="<?= \'/our-rooms\' ?>">Rooms</a>'],
            'a changed colour beside a picture already there' => ['a.html', '<div style="color:red;background:url(https://cdn.example/a.png)">Hi</div>', '<div style="color:blue;background:url(https://cdn.example/a.png)">Hi</div>'],
            'words printed through a format' => ['a.php', "<?php printf( '<h2>%s</h2>', 'Rooms' ); ?>", "<?php printf( '<h2>%s</h2>', 'Our rooms' ); ?>"],
            'words in a text box' => ['a.html', '<textarea>Old</textarea>', '<textarea>New</textarea>'],
            'a new comment' => ['a.html', '<p>Hi</p>', '<!-- the welcome --><p>Hi</p>'],
            'an escape in a stylesheet' => ['style.css', "h1{}\n", "h1::before { content: \"\\201C\" } /* it's a quote */\n"],
        ];

        foreach ($cases as $name => [$path, $before, $after]) {
            $result = $judge($path, $before, $after);
            $h->assertTrue($result['safe'], $name . ': ' . $result['reason']);
        }
    });

    $h->run('many unclosed tags and comments are judged quickly', function (Harness $h) use ($judge): void {
        foreach (['<img ', '<!--', '<a href="', '<script></script', '<svg><style>'] as $piece) {
            $long = str_repeat($piece, 20000);
            $started = hrtime(true);
            $judge('a.html', '<p>Hi</p>', $long);
            $h->assertTrue((hrtime(true) - $started) / 1e9 < 3.0, $piece . ' repeated took too long.');
        }
    });

    $h->group('Only plainly written words and content markup may change (review r-13a054)');

    $h->run('odd markup, printf tricks, PHP escapes and outside addresses in a change are not shown early', function (Harness $h) use ($judge): void {
        $link = '<a href="https://social.example/us">Us</a>';
        $cases = [
            'F1 a comment that only looks finished' => ['a.html', '<p onclick="a()">x</p>', '<!--!><p title="--><p onclick="a()">x</p>">'],
            'F1 a short comment' => ['a.html', '<p>x</p>', '<!---!><p title="--><img src=x onerror=steal()>">'],
            'F2 CDATA in svg' => ['a.html', '<p>x</p>', '<svg><![CDATA[><p title="]]><img src=x onerror=steal()>"></svg>'],
            'F3 a kept backslash' => ['a.php', '<?= "<p>x</p>" ?>', '<?= "<p title=\\\'><img src=x alt=y>\\\'>" ?>'],
            'F4 precision' => ['a.php', "<?php printf( '<h2>%s</h2>', 'a' ); ?>", "<?php printf( '<%1.6s>steal()</script>', 'script' ); ?>"],
            'F5 space flag' => ['a.php', "<?php printf( '<h2>%s</h2>', 'a' ); ?>", "<?php printf( '<% s>steal()', 'script' ); ?>"],
            'F5 custom pad' => ['a.php', "<?php printf( '<h2>%s</h2>', 'a' ); ?>", "<?php printf( '<%\\'*1s>steal()', 'script' ); ?>"],
            'F8 star precision' => ['a.php', "<?php printf( '<h2>%s</h2>', 'a' ); ?>", "<?php printf( '<%.*s>steal()', 6, 'script' ); ?>"],
            'F6 a tag split by a condition' => ['a.php', 'A <?php if ($x) { ?>sale<?php } ?> B', '<scr<?php if ($x) { ?>sale<?php } ?>ipt>steal()</script>'],
            'F7 a bracket as an argument' => ['a.php', "<?php printf( '<h2>%s</h2>', 'Rooms' ); ?>", "<?php printf( '<h2>%s</h2>', '<' ); ?>"],
            'F7 an address as an argument' => ['a.php', "<?php printf( '<a href=\"%s\">Hi</a>', '/a' ); ?>", "<?php printf( '<a href=\"%s\">Hi</a>', 'javascript&#58;steal()' ); ?>"],
            'F9 an argument inside a script' => ['a.php', "<?php printf( '<script>%s</script>', 'a()' ); ?>", "<?php printf( '<script>%s</script>', 'steal()' ); ?>"],
            'F11 an address moved to a loading element' => ['a.html', '<a href="https://x.example/i.svg">a</a>', '<svg><use href="https://x.example/i.svg"/></svg>'],
            'F14 three slashes' => ['style.css', "h1{}\n", "h1 { background: url(///evil.example/x) }\n"],
            'F14 no slash' => ['style.css', "h1{}\n", "h1 { background: url(http:evil.example/x) }\n"],
            'F14 a control character' => ['style.css', "h1{}\n", "h1 { background: url(\"\\1 https://evil.example/x\") }\n"],
            'F15 v-html' => ['a.html', '<div v-html="a">x</div>', '<div v-html="steal()">x</div>'],
            'F15 data-hx-on' => ['a.html', '<div data-hx-get="/a">x</div>', '<div data-hx-get="/wp-admin/">x</div>'],
            'F15 knockout comment' => ['a.html', '<p>x</p>', '<!-- ko if: steal() --><p>x</p><!-- /ko -->'],
            'F16 a self-closed template' => ['a.html', '<p>x</p>', '<template/><p>x</p>'],
            'F34 a bare shortcode' => ['a.html', '<p>x</p>', '<p>[run_it now]</p>'],
            'F35 a ping list' => ['a.html', '<a href="/a" ping="/ok">x</a>', '<a href="/a" ping="/ok https://evil.example/t">x</a>'],
            'F36 another picture on a known host' => ['a.html', '<div style="background:url(https://cdn.example/a.png)">x</div>', '<div style="background:url(https://cdn.example/b.png?who=me)">x</div>'],
            'F38 words that look like the end' => ['a.html', '<!-- wp:shortcode -->[a x="/wp:shortcode" y="1"]<!-- /wp:shortcode -->', '<!-- wp:shortcode -->[a x="/wp:shortcode" y="2"]<!-- /wp:shortcode -->'],
            'F49 an unfinished odd comment' => ['a.html', '<p>x</p>', '<p>x</p><!x'],
            'F50 a closing tag with no end' => ['a.html', '<textarea>a</textarea>', '<textarea>a</textarea '],
            'F51 an SVG picture written into the page' => ['a.html', '<a href="/a">x</a>', '<a href="data:image/svg+xml,x">x</a>'],
            'words changed inside a script' => ['a.php', "<script><?= 'a' ?></script>", "<script><?= 'b' ?></script>"],
            'a value changed inside a split tag' => ['a.php', '<p <?php a(); ?> title="x">y</p>', '<p <?php a(); ?> title="z">y</p>'],
            'a new data attribute' => ['a.html', '<p>x</p>', '<p data-controller="run">x</p>'],
            'a new block that runs code' => ['a.html', '<p>x</p>', '<p>x</p><!-- wp:acme/run /-->'],
            'a shortcode as a class' => ['a.html', '<p class="a">x</p>', '<p class="[run]">x</p>'],
            'a shortcode in a comment' => ['a.html', '<p>x</p>', '<!-- [run] --><p>x</p>'],
            'braces a front-end library would run' => ['a.html', '<p>x</p>', '<p>{{ steal() }}</p>'],
            'a printed link inside an SVG' => ['a.php', '<svg><a href="<?= \'/a\' ?>">x</a></svg>', '<svg><a href="<?= \'/b\' ?>">x</a></svg>'],
            'a value that only looks like an attribute' => ['a.php', '<p title=\'y href="<?= \'a\' ?>">\'>x</p>', '<p title=\'y href="<?= "b\' onclick=a() x=\'" ?>">\'>x</p>'],
            'a printf tag with ">" in a value' => ['a.php', "<?php printf( '<a title=\"a>b\" href=\"%s\">x</a>', '/a' ); ?>", "<?php printf( '<a title=\"a>b\" href=\"%s\">x</a>', 'javascript&#58;a()' ); ?>"],
            'a printf format in two strings' => ['a.php', "<?php printf( '<a href=\"' . '%s\">x</a>', '/a' ); ?>", "<?php printf( '<a href=\"' . '%s\">x</a>', 'javascript&#58;a()' ); ?>"],
            'a printf character after a custom pad' => ['a.php', "<?php printf( '%\\'a1c', '62' ); ?>", "<?php printf( '%\\'a1c', '60' ); ?>"],
            'an outside picture in a block setting' => ['a.html', '<p>x</p>', '<!-- wp:group {"style":{"background":{"backgroundImage":{"url":"https://e.example/a.png"}}}} --><p>x</p><!-- /wp:group -->'],
            'an import through url()' => ['style.css', "h1{}\n", "@import url(https://evil.example/a.css);\n"],
            'an import through a quoted url()' => ['style.css', "h1{}\n", "@import url('https://evil.example/a.css');\n"],
            'an address changed after a ";"' => ['style.css', "a{b:url(https://c.example/a;1)}\n", "a{b:url(https://c.example/a;2)}\n"],
            'an address changed after an escaped quote' => ['style.css', 'a{b:url("https://c.example/a")}', 'a{b:url("https://c.example/a\\"?n=2")}'],
            'printf in printf' => ['a.php', "<?php printf( '<a href=\"%s\">x</a>', sprintf( '%s', '/a' ) ); ?>", "<?php printf( '<a href=\"%s\">x</a>', sprintf( '%s', 'javascript:steal()' ) ); ?>"],
            'printf after a written percent' => ['a.php', "<?php printf( '<a title=\"100%%%s\">x</a>', 'a' ); ?>", "<?php printf( '<a title=\"100%%%s\">x</a>', '\" onclick=\"steal()' ); ?>"],
            'printf with quotes in its words' => ['a.php', "<?php printf( '<p>=\"Rooms</p><a href=\"%s\">x</a>', '/a' ); ?>", "<?php printf( '<p>=\"Rooms</p><a href=\"%s\">x</a>', 'javascript&#58;steal()' ); ?>"],
            'a shortcode as a style' => ['a.html', '<p>x</p>', '<p style="[run_it now]">x</p>'],
            'a shortcode in a style' => ['a.html', '<p>x</p>', '<p style="color:[run]">x</p>'],
            'braces written another way' => ['a.html', '<p>x</p>', '<p>&#123;&#123; steal() }}</p>'],
            'braces in a title' => ['a.html', '<p>x</p>', '<p title="{{steal()}}">x</p>'],
            'braces in two strings' => ['a.php', "<p><?= 'a' . 'b' ?></p>", "<p><?= '{' . '{ steal() }}' ?></p>"],
            'an attribute that runs, copied' => ['a.html', '<div v-html="a" class="x">x</div>', '<div v-html="a" class="x">x</div><div v-html="a" class="y">z</div>'],
            'an attribute that runs, on another tag' => ['a.html', '<p v-html="a" id="b">x</p><p>y</p>', '<p id="b">x</p><p v-html="a" v-on="b">y</p>'],
            'a script taken out beside new words' => ['a.html', '<script>guard()</script><p>a</p>', '<p>b</p>'],
            'an outside script taken out' => ['a.html', '<script src="/guard.js"></script><p>a</p>', '<p>a</p>'],
            'a script moved round printed words' => ['a.php', '<script>a()</script><?= esc_html($q) ?><p>x</p>', '</script><script>a()<?= esc_html($q) ?><p>x</p>'],
            'an address after one the code prints' => ['a.php', '<a href="<?= $home . \'/contact\' ?>">x</a>', '<a href="<?= $home . \'@evil.example/\' ?>">x</a>'],
            'an email address after one the code prints' => ['a.php', '<a href="<?= $home . \'/contact\' ?>">x</a>', '<a href="<?= $home . \'mailto:x@evil.example\' ?>">x</a>'],
            'a live address after one the code prints' => ['a.php', '<a href="about.html">y</a><a href="<?= $home . \'/contact\' ?>">x</a>', '<a href="about.html">y</a><a href="<?= $home . \'about.html\' ?>">x</a>'],
            'a printf tag changed after ">" in a value' => ['a.php', "<?php printf( '<a title=\">\" href=\"%s/a\">x</a>', \$u ); ?>", "<?php printf( '<a title=\">\" href=\"%s@evil.example/\">x</a>', \$u ); ?>"],
            'a printf whose format is partly a variable' => ['a.php', "<?php printf( \$before . '%s' . \$after, 'a' ); ?>", "<?php printf( \$before . '%s' . \$after, 'b' ); ?>"],
            'a style taken out of its comment' => ['a.html', '<p style="color:red;/*;background:url(/a.png);*/">x</p>', '<p style="background:url(/a.png)">x</p>'],
            'the second of two addresses' => ['a.html', '<a href="/safe" href="https://o.example/">x</a>', '<a href="https://o.example/">x</a>'],
            'words between braces of the code' => ['a.php', "<p>{{ <?= 'a' ?> }}</p>", "<p>{{ <?= 'steal()' ?> }}</p>"],
            'braces cut in two' => ['a.php', "<p><?= 'x' . 'y' ?></p>", "<p><?= 'x &#' . '123;' ?></p>"],
            'words a printf puts between braces' => ['a.php', "<?php printf( '<p>{{ %s }}</p>', 'a' ); ?>", "<?php printf( '<p>{{ %s }}</p>', 'steal()' ); ?>"],
            'a brace alone in a string' => ['a.php', "<?= '{' . '{ ' . 'a' . ' }}' ?>", "<?= '{' . '{ ' . 'steal()' . ' }}' ?>"],
            'a brace inside braces' => ['a.php', "<p>{{ f({a:1}, <?= 'a' ?>) }}</p>", "<p>{{ f({a:1}, <?= 'steal()' ?>) }}</p>"],
            'braces that shut before others open' => ['a.php', "<p>}} {{ <?= 'a' ?> }}</p>", "<p>}} {{ <?= 'steal()' ?> }}</p>"],
            'a declaration inside curly brackets' => ['a.html', '<p style="--x:{;background:url(/a.png);}">x</p>', '<p style="background:url(/a.png)">x</p>'],
            'a declaration inside square brackets' => ['a.html', '<p style="--x:[;background:url(/a.png);]">x</p>', '<p style="background:url(/a.png)">x</p>'],
            'a declaration inside brackets' => ['a.html', '<p style="--x:f(;background:url(/a.png);)">x</p>', '<p style="background:url(/a.png)">x</p>'],
            'a stylesheet address with an escaped tab' => ['style.css', "h1{}\n", 'h1{b:url("/\\9 /evil.example/x")}'],
            'a class AngularJS runs, another way' => ['a.html', '<p>x</p>', '<p class="ngInit:a()">x</p>'],
            'a class AngularJS runs, after a sign' => ['a.html', '<p>x</p>', '<p class="!ng-init:a()">x</p>'],
            'a class AngularJS runs' => ['a.html', '<p>x</p>', '<p class="ng-init:a()">x</p>'],
            'an address WordPress turns into an embed' => ['a.html', '<p>x</p>', '<p>https://other.example/page</p>'],
            'a shortcode in a pattern' => ['patterns/a.php', '<p>x</p>', '<p>[run_it now]</p>'],
            'a space inside a script' => ['a.php', "<script><?= \$a ?> <?= \$b ?></script>", "<script><?= \$a ?>\n<?= \$b ?></script>"],
            'texts of two scripts swapped' => ['a.html', '<script type="a">x()</script><script>y()</script>', '<script type="a">y()</script><script>x()</script>'],
            'a stylesheet address behind an escaped space' => ['style.css', "h1{}\n", 'h1{b:url("\\20 https://evil.example/x")}'],
            'a stylesheet address behind a quote that never shuts' => ['style.css', "h1{}\n", "/* url(\" */ a{content:'/*'} b{background:url(//evil.example/x)} /**/"],
            'a bare host in a block setting' => ['a.html', '<p>x</p>', '<!-- wp:social-link {"url":"evil.example"} /--><p>x</p>'],
            'an address that was only in a comment' => ['a.html', '<!-- <img src="https://t.example/a.png"> --><p>x</p>', '<!-- <img src="https://t.example/a.png"> --><p>x</p><img src="https://t.example/a.png">'],
            'an address with no slashes in a block setting' => ['a.html', '<p>x</p>', '<!-- wp:group {"url":"http:evil.example/a.png"} --><p>x</p><!-- /wp:group -->'],
            'a stylesheet address taken out of a comment' => ['style.css', "/* a{b:url(https://t.example/a)} */\n", "a{b:url(https://t.example/a)}\n"],
            'an address changed after an escaped bracket' => ['style.css', 'a{b:url(https://c.example/a)}', 'a{b:url(https://c.example/a\\)?n=2)}'],
            'a heredoc whose name is quoted' => ['a.php', "<?php echo <<<\"H\"\n<p>x</p>\nH; ?>", "<?php echo <<<\"H\"\n<p title=\\\"><img src=x onerror=a()>\\\">x</p>\nH; ?>"],
            'a second outside link written another way' => ['a.html', $link, $link . '<a href="https://social.example/us?x=1">x</a>'],
        ];

        foreach ($cases as $name => [$path, $before, $after]) {
            $h->assertFalse($judge($path, $before, $after)['safe'], $name . ' must not be shown early.');
        }
    });

    $h->run('wording beside thousands of unfinished or rewritten tags is judged quickly', function (Harness $h) use ($judge): void {
        $tail = str_repeat('<img ', 20000);
        $links = static fn (string $to): string => str_repeat('<a href="/' . $to . '">x</a>', 4000);

        foreach ([['<p>a</p>' . $tail, '<p>b</p>' . $tail], [$links('a'), $links('b')]] as [$before, $after]) {
            $started = hrtime(true);
            $judge('a.html', $before, $after);
            $h->assertTrue((hrtime(true) - $started) / 1e9 < 3.0, 'Too slow.');
        }
    });

    $h->run('ordinary edits in ordinary templates are still shown', function (Harness $h) use ($judge): void {
        $cases = [
            'words beside a split link' => ['a.php', '<a href="<?= $u ?>">Read more</a>', '<a href="<?= $u ?>">Find out more</a>'],
            'a list item in the middle' => ['a.html', '<ul><li>A</li><li>C</li></ul>', '<ul><li>A</li><li>B</li><li>C</li></ul>'],
            'a page title' => ['a.html', '<title>Old</title>', '<title>New</title>'],
            'a new picture' => ['a.html', '<p>x</p>', '<p>x</p><img src="images/b.jpg" alt="The quay" width="40" height="30" loading="lazy">'],
            'an outside link moved down' => ['a.html', '<a href="https://s.example/">Us</a><p>a</p>', '<p>a</p><a href="https://s.example/">Us</a>'],
            'translated words for a picture' => ['a.php', '<img src="/a.jpg" alt="<?php esc_attr_e( \'Boat\', \'t\' ); ?>">', '<img src="/a.jpg" alt="<?php esc_attr_e( \'Our boat\', \'t\' ); ?>">'],
            'words on both sides of a script' => ['a.html', '<p>a</p><script>x()</script><p>{{ keep }}</p><p>b</p>', '<p>c</p><script>x()</script><p>{{ keep }}</p><p>d</p>'],
            'a class on an icon that had none' => ['a.html', '<svg><path/></svg>', '<svg class="i"><path/></svg>'],
            'a colour beside a picture' => ['a.html', '<p style="background:url(/a.png);color:red">x</p>', '<p style="background:url(/a.png);color:blue">x</p>'],
            'a class for wide screens' => ['a.html', '<p class="a">x</p>', '<p class="a md:w-1/2 bg-[#fff]">x</p>'],
            'words of a translated sentence' => ['a.php', "<?php printf( esc_html__( 'From %s', 't' ), 'May' ); ?>", "<?php printf( esc_html__( 'Since %s', 't' ), 'June' ); ?>"],
            'a colour from the theme' => ['a.html', '<p class="a">x</p>', '<p class="a has-text-color" style="color:var(--wp--preset--color--accent);font-size:clamp(1rem, 2.5vw, 2rem)">x</p>'],
            'a class on two paths of an icon' => ['a.html', '<svg><path d="M0 0" class="a"/> <path d="M1 1" class="a"/></svg>', '<svg><path d="M0 0" class="b"/> <path d="M1 1" class="b"/></svg>'],
            'a title on a tag that runs something' => ['a.html', '<div data-wp-interactive="menu" title="a">x</div>', '<div data-wp-interactive="menu" title="b">x</div>'],
            'words after an icon' => ['a.html', '<svg/><p>a</p>', '<svg/><p>b</p>'],
            'an icon in a stylesheet' => ['style.css', "h1{}\n", "h1{background:url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'%3E%3C/svg%3E\")}\n"],
            'words filled into a sentence' => ['a.php', "<?php printf( '<p>From %s</p>', 'May' ); ?>", "<?php printf( '<p>From %s</p>', 'June' ); ?>"],
            'a printed page address' => ['a.php', '<a href="<?= esc_url( \'/a\' ) ?>">x</a>', '<a href="<?= esc_url( \'/b\' ) ?>">x</a>'],
            'an apostrophe in PHP' => ['a.php', "<?= 'Hi' ?>", "<?= 'It\\'s open' ?>"],
        ];

        foreach ($cases as $name => [$path, $before, $after]) {
            $result = $judge($path, $before, $after);
            $h->assertTrue($result['safe'], $name . ': ' . $result['reason']);
        }
    });
};
