<?php

declare(strict_types=1);

use Webgentic\Local\Cms\PageMarkup;
use Webgentic\Local\Tests\Harness;

/**
 * What the AI may write into a WordPress page: words, pictures, links and layout. Nothing that
 * runs, and what a page had already may stay only exactly as it was.
 */

return static function (Harness $h): void {
    $h->run('PAGE MARKUP: ORDINARY PAGE CONTENT IS ALLOWED', function (Harness $h): void {
        foreach (
            [
            "<!-- wp:heading {\"level\":2} -->\n<h2 class=\"wp-block-heading\">Find us</h2>\n<!-- /wp:heading -->",
            '<!-- wp:paragraph --><p>Rooms < 60 a night & "breakfast". <a href="/rooms/" target="_blank" rel="noopener">See them</a></p><!-- /wp:paragraph -->',
            '<!-- wp:image {"id":7,"sizeSlug":"large","linkDestination":"none"} --><figure class="wp-block-image size-large"><img src="https://site.example/a.jpg" alt="The quay" class="wp-image-7"/></figure><!-- /wp:image -->',
            '<!-- wp:cover {"url":"https://site.example/a.jpg","id":7} --><div class="wp-block-cover"><img class="wp-image-7" alt="" src="https://site.example/a.jpg" data-object-fit="cover"/></div><!-- /wp:cover -->',
            '<p>As noted [1], and by them [2].</p>',
            '<a href="mailto:a@site.example">Write</a> <a href="tel:+44123">Ring</a> <a href="#top">Up</a>',
            '<!-- wp:group {"style":{"spacing":{"padding":{"top":"24px"}}}} --><div class="wp-block-group" style="padding-top:24px"></div><!-- /wp:group -->',
            ] as $markup
        ) {
            $h->assertNull(PageMarkup::problem('', $markup), $markup);
        }
    });

    $h->run('PAGE MARKUP: NOTHING THAT RUNS, EMBEDS OR HIDES IS ADDED', function (Harness $h): void {
        foreach (
            [
            '<script>x()</script>' => 'code', '<SCRIPT src="https://x.example/a.js"></SCRIPT>' => 'code', '<iframe src="https://x.example"></iframe>' => 'code',
            '<p onclick="x()">Hi</p>' => 'code', '<img src=x onerror=x()>' => 'code', '<img src="a.jpg" onerror="x()">' => 'code',
            '<form action="/x"><input name="a"></form>' => 'code', '<style>p{}</style>' => 'code', '<svg onload="x()"></svg>' => 'code', '<?php x(); ?>' => 'code',
            '<a href="javascript:x()">x</a>' => 'address', '<a href="java&#115;cript:x()">x</a>' => 'address', "<a href=\"java\tscript:x()\">x</a>" => 'address',
            '<img src="data:text/html,x" alt="">' => 'address', '<img srcset="a.jpg 1x, data:x 2x" alt="">' => 'address',
            '<p style="background:url(javascript:x())">x</p>' => 'style', '<p style="width:expression(x())">x</p>' => 'style',
            '<a href="javascript&#58x()">x</a>' => 'address', '<a href="&#106avascript:x()">x</a>' => 'address', '<a href="&#x6aavascript:x()">x</a>' => 'address',
            '<a href="&#1;javascript:x()">x</a>' => 'address', '<a href="java&Tab;script&colon;x()">x</a>' => 'address',
            '<p title="[run id=1]">x</p>' => 'shortcode', '<img src="a.jpg" alt="[run]">' => 'shortcode', '[run="" id="5"]' => 'shortcode', '[run/x id=1]' => 'shortcode', '[_run]' => 'shortcode',
            '<!-- wp:paragraph {"--!><img src=x onerror=x()>":1} --><p>x</p><!-- /wp:paragraph -->' => 'not plain',
            '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph {"a":1} -->' => 'hidden note',
            '<!-- wp:heading {"content":"[run]"} --><h2>x</h2><!-- /wp:heading -->' => 'not plain',
            '[contact-form id="1"]' => 'shortcode', '<!-- a note -->' => 'hidden note',
            '<!-- wp:html --><p>x</p><!-- /wp:html -->' => 'block', '<!-- wp:shortcode -->x<!-- /wp:shortcode -->' => 'block', '<!-- wp:acme/thing /-->' => 'block',
            '<!-- wp:button {"url":"javascript:x()"} --><!-- /wp:button -->' => 'not plain',
            '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta"}}}} --><p>x</p><!-- /wp:paragraph -->' => 'bound',
            ] as $markup => $why
        ) {
            $h->assertContains($why, (string) PageMarkup::problem('', (string) $markup), (string) $markup);
        }
    });

    $h->run('PAGE MARKUP: AN ATTRIBUTE CANNOT END EARLY ONCE WORDPRESS HAS REWRITTEN THE PAGE', function (Harness $h): void {
        foreach (
            [
            // The marker is taken out even from inside the quotes, and the quotes then pair up anew.
            '<p title="<!-- wp:paragraph {" class=\'} /-->\' id=" tabindex=0 autofocus onfocus=alert(1) ">hello</p>',
            // On a page of its own this marker becomes a tag with quotes.
            '<p title="<!--more-->" id="<img src=x onerror=alert(1)>">x</p>',
            // WordPress ends the tag at the first ">" and curls the quotes after it.
            '<p title="a>b" class="c">x</p><a href=" onmouseover=alert(1) ">y</a>',
            "<p title='a < b'>x</p>",
            ] as $markup
        ) {
            $h->assertContains('inside an attribute', (string) PageMarkup::problem('', $markup), $markup);
        }

        $h->assertNull(PageMarkup::problem('', '<img src="a.jpg" alt="Home &gt; Shop &lt; us">'), 'Written as WordPress writes them.');
        $h->assertNull(PageMarkup::problem('<p title="a>b">Old</p>', '<p title="a>b">New</p>'), 'The page had it.');
    });

    $h->run('PAGE MARKUP: A "<" CANNOT JOIN THE WORDS AFTER WHAT WORDPRESS TAKES OUT', function (Harness $h): void {
        foreach (
            [
            '<<!-- wp:paragraph -->img src=x onerror=alert(1)>',
            '<<!-- /wp:paragraph -->img src=x onerror=alert(1)>',
            '<<!--nextpage-->img src=x onerror=alert(1)>',
            // An empty paragraph is taken out of a page written without blocks.
            '<<p></p>img src=x onerror=alert(1)>',
            ] as $markup
        ) {
            $h->assertContains('it adds code', (string) PageMarkup::problem('', $markup), $markup);
        }

        $h->assertContains('it adds code', (string) PageMarkup::problem('[gap] x', '<[gap]img src=x onerror=alert(1)>'), 'A shortcode that shows nothing.');
        $had = '<<!-- wp:paragraph -->p>Old</p>';
        $h->assertNull(PageMarkup::problem($had, $had . '<p>New</p>'), 'The page had it.');
        $h->assertContains('it adds code', (string) PageMarkup::problem($had, '<<!-- wp:paragraph -->img src=x onerror=alert(1)>'), 'Other words after it.');
        $h->assertNull(PageMarkup::problem('', '<p><< Back, 1 < 2 and <3</p>'));
    });

    $h->run('PAGE MARKUP: WHAT THE PAGE HAD MAY STAY, EXACTLY AND NO MORE OFTEN; CODE INSIDE IT CANNOT CHANGE', function (Harness $h): void {
        $had = "<p>Old words</p>\n<script>count();</script>\n[contact-form id=\"1\"]\n<style>p { color: red; }</style>\n[run_php]echo 1;[/run_php]";
        $h->assertNull(PageMarkup::problem($had, str_replace('Old words', 'New words', $had)));
        $h->assertNull(PageMarkup::problem($had, '<p>All of it taken out</p>'));
        $h->assertContains('code', (string) PageMarkup::problem($had, $had . '<script>count();</script>'), 'A second one.');
        $h->assertContains('shortcode', (string) PageMarkup::problem($had, str_replace('id="1"', 'id="2"', $had)));
        $h->assertContains('code', (string) PageMarkup::problem($had, str_replace('count();', 'other();', $had)), 'The script is another one.');
        $h->assertContains('code', (string) PageMarkup::problem($had, str_replace('color: red', 'display: none', $had)));
        $h->assertContains('shortcode', (string) PageMarkup::problem($had, str_replace('echo 1;', 'echo 2;', $had)));
        $h->assertContains('shortcode', (string) PageMarkup::problem('[box]words[/box]', '[box]other[/box]'), 'What is inside a shortcode belongs to it.');
        $h->assertContains('shortcode', (string) PageMarkup::problem('[box]A[box]B[/box]', '[box]C[box]B[/box]'), 'From the first opening to the first end, as WordPress reads it.');
        $h->assertContains('shortcode', (string) PageMarkup::problem('<p>[[gallery]]</p>', '<p>[gallery]</p>'), 'Shown as words before, run after.');
        $h->assertContains('code', (string) PageMarkup::problem($had, str_replace('</script>', '', $had)), 'An end taken off a script takes in what follows.');
    });

    $h->run('PAGE MARKUP: A PAGE TOO LONG TO CHECK IS REFUSED, NOT WAVED THROUGH; AN ORDINARY LONG ONE IS FINE', function (Harness $h): void {
        $h->assertNull(PageMarkup::problem('', str_repeat("<!-- wp:paragraph -->\n<p>Some words here.</p>\n<!-- /wp:paragraph -->\n", 10000)));
        $long = '[contact-form id="1"]' . str_repeat('<p>Some words here.</p>', 20000);
        $h->assertNull(PageMarkup::problem($long, $long . '<p>More.</p>'), 'A shortcode with no end, and a long page after it.');
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '50');
        ini_set('pcre.jit', '0');

        try {
            $problem = PageMarkup::problem('', '<p>' . str_repeat('x', 500) . '</p><!-- ' . str_repeat('y', 5000) . ' --><script>x()</script>');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        $h->assertContains('to check', (string) $problem);
    });

    $h->run('page markup: a form the site offered may be placed once, exactly as offered', function (Harness $h): void {
        $simple = "<!-- wp:shortcode -->\n[wgl_contact_form]\n<!-- /wp:shortcode -->";
        $seven = "<!-- wp:shortcode -->\n[contact-form-7 id=\"12\" title=\"Contact form 1\"]\n<!-- /wp:shortcode -->";
        $offered = [$simple, $seven];
        $page = "<!-- wp:paragraph --><p>Write to us.</p><!-- /wp:paragraph -->\n";

        foreach ($offered as $block) {
            $h->assertNull(PageMarkup::problem($page, $page . $block . "\n", $offered), $block);
            $h->assertNull(PageMarkup::problem('', "<!-- wp:group --><div class=\"wp-block-group\">\n" . $block . "\n</div><!-- /wp:group -->", $offered), 'Inside a group.');
            $h->assertContains('shortcode', (string) PageMarkup::problem($page, $page . $block . "\n" . $block, $offered), 'Twice.');
            $h->assertContains('shortcode', (string) PageMarkup::problem($page . $block, $page . $block . "\n" . $block, $offered), 'A second one.');
            $h->assertNull(PageMarkup::problem($page . $block, str_replace('Write', 'Talk', $page) . $block, $offered), 'Kept.');
            $h->assertContains('shortcode', (string) PageMarkup::problem($page, $page . $block), 'Nothing offered.');
        }

        $h->assertNull(PageMarkup::problem($page, $page . $simple . "\n" . $seven, $offered), 'Each once.');

        foreach (
            [
            str_replace('id="12"', 'id="13"', $seven),
            str_replace('Contact form 1', 'Other', $seven),
            str_replace(']', ' to="x@example.test"]', $simple),
            "<!-- wp:shortcode -->\n[wpforms id=\"3\"]\n<!-- /wp:shortcode -->",
            '[wgl_contact_form]',
            "<!-- wp:shortcode -->\n[wgl_contact_form][gallery]\n<!-- /wp:shortcode -->",
            "<p title=\"" . $simple . "\">x</p>",
            "<p title='" . $seven . "'>x</p>",
            "<!-- " . $simple . " <b>x</b> -->",
            "<textarea>" . $simple . "</textarea>",
            $simple . "\n[/wgl_contact_form]",
            ] as $altered
        ) {
            $h->assertNotNull(PageMarkup::problem($page, $page . $altered, $offered), $altered);
        }
    });
};
