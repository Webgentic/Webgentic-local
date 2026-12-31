<?php

declare(strict_types=1);

use Webgentic\Local\Seo\Audit;
use Webgentic\Local\Seo\Draft;
use Webgentic\Local\Seo\Report;
use Webgentic\Local\Seo\SiteReader;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\SeoSite;

require_once dirname(__DIR__) . '/SeoSite.php';

/**
 * The check before Publish: what a draft would do to the page, held against the live one.
 */
return static function (Harness $h): void {
    $url = SeoSite::HOME . '/boilers/';
    $check = static fn (SeoSite $site, Draft $draft, string $at = ''): array => (new Audit(new SiteReader(SeoSite::HOME, $site->transport()), SeoSite::HOME . '/', $draft))
        ->run('page', [$at ?: $url], 1_800_000_000);
    $live = static fn (string $more = '', string $head = ''): string => SeoSite::page('Boiler repair in Leeds | Acme Heating', 'Boiler repair in Leeds', '/boilers/', $more, $head);
    $shows = static fn (int $id): string => '<meta name="webgentic-preview" content="' . $id . '">';
    $found = static fn (array $r): array => array_map(static fn ($f): string => $f->check, $r['findings']);

    $h->run('SEO DRAFT: a draft the website renders itself, with a noindex in it, is told before anything else', function (Harness $h) use ($check, $live, $shows, $found): void {
        $r = $check(new SeoSite(), new Draft(7, $live('', $shows(7) . '<meta name="robots" content="noindex">')));
        $h->assertSame(['change_id' => 7, 'how' => 'site', 'new' => ['indexable'], 'visitors' => '', 'whole' => true], $r['draft']);
        $h->assertContains('Published as it is, this draft can take the page out of search', $r['verdict']);
        $h->assertContains('"none" to "', $r['verdict']);
        $h->assertSame('indexable', $found($r)[0], 'What the draft adds comes first.');
        $h->assertContains('check of draft #7 before Publish', Report::markdown($r));
        $h->assertContains('## What the draft changes', Report::markdown($r));
        $h->assertNotContains('Put right since then', Report::markdown($r));
    });

    $h->run('SEO DRAFT: the same page with nothing worse in the draft says so, and the faults the live page has already are told apart', function (Harness $h) use ($check, $live, $shows): void {
        $site = new SeoSite(['/boilers/' => str_replace('<meta property="og:image" content="/a.jpg">', '', $live())]);
        $r = $check($site, new Draft(7, str_replace('<meta property="og:image" content="/a.jpg">', '', $live('<p>New words.</p>', $shows(7)))));
        $h->assertSame([], $r['draft']['new']);
        $h->assertContains('This draft adds nothing that keeps the page from being found.', $r['verdict']);
        $h->assertContains('on the live page already', $r['verdict']);
        $h->assertSame([], array_values(array_filter($r['results'], static fn (array $one): bool => $one['url'] !== SeoSite::HOME . '/boilers/')), 'The rest of the site is the audit\'s to say.');
    });

    $h->run('SEO DRAFT: a page that shows another draft, or none, is not taken for this one', function (Harness $h) use ($check, $live, $shows): void {
        foreach ([$shows(8), '', '<meta name="webgentic-preview" content="70">'] as $mark) {
            $r = $check(new SeoSite(), new Draft(7, $live('', $mark . '<meta name="robots" content="noindex">')));
            $h->assertSame('words', $r['draft']['how'], $mark);
            $h->assertSame([], $r['changes'], 'The live page is judged, with the words of the draft, of which there are none.');
        }
    });

    $h->run('SEO DRAFT: where the website does not render drafts, its new words are put into the live page', function (Harness $h) use ($check, $live): void {
        $site = new SeoSite(['/boilers/' => $live('<p class="don&#8217;t">We don&#8217;t   charge &amp; never will.</p><script>var a = "Boiler repair in Leeds";</script>')]);
        $r = $check($site, new Draft(7, '', [
            ['before' => 'Boiler repair in Leeds', 'after' => 'TO CONFIRM: the town'],
            ['before' => "We don't charge & never will.", 'after' => 'We charge < 10.'],
            ['before' => 'Words of another page', 'after' => 'New words of another page'],
        ], ['functions.php'], ['page.php']));
        $h->assertSame('words', $r['draft']['how']);
        $h->assertSame([['main heading', 'Boiler repair in Leeds', 'TO CONFIRM: the town']], array_map(static fn (array $c): array => [$c['field'], $c['before'], $c['after']], $r['changes']));
        $h->assertSame(['placeholder'], $r['draft']['new']);
        $h->assertContains('This draft adds 1 thing to put right first', $r['verdict']);
        $h->assertContains('Not all of the draft could be judged', $r['verdict']);
        $unknown = implode("\n", $r['unknowns']);
        $h->assertContains('"New words of another page"', $unknown);
        $h->assertContains('functions.php, page.php change on the page', $unknown);
        $h->assertNotContains('"We charge', $unknown);
    });

    $h->run('SEO DRAFT: new markup, and a title and description for a search result, are put in too', function (Harness $h) use ($check, $live): void {
        $site = new SeoSite(['/boilers/' => $live('<ul><li>One</li></ul>')]);
        $r = $check($site, new Draft(7, '', [
            ['before' => '<ul><li>One</li></ul>', 'after' => '<h1>Second heading</h1>', 'as' => 'markup'],
            ['before' => 'Boiler repair in Leeds', 'after' => 'Boilers', 'as' => 'title'],
            ['before' => '', 'after' => 'What a repair costs.', 'as' => 'description'],
        ]));
        $by = array_column($r['changes'], 'after', 'field');
        $h->assertSame('Boilers | Acme Heating', $by['title'], 'The part the website adds stays.');
        $h->assertSame('What a repair costs.', $by['description']);
        $h->assertContains('Second heading', $by['main heading']);
        $h->assertSame([], array_filter($r['unknowns'], static fn (string $u): bool => str_contains($u, 'not found on this page')));
        $h->assertTrue($r['draft']['whole']);
    });

    $h->run('SEO DRAFT: a shorter version of the old words is not taken for being there already', function (Harness $h) use ($check, $live): void {
        $r = $check(new SeoSite(['/boilers/' => $live()]), new Draft(7, '', [['before' => 'Boiler repair in Leeds', 'after' => 'Boiler repair']]));
        $h->assertSame('Boiler repair', array_column($r['changes'], 'after', 'field')['main heading']);
        // And a longer one that the website shows already is not put in twice.
        $r = $check(new SeoSite(['/boilers/' => $live()]), new Draft(7, '', [['before' => 'Boiler repair', 'after' => 'Boiler repair in Leeds']]));
        $h->assertSame([], $r['changes']);
        $h->assertNotContains('not found on this page', implode(' ', $r['unknowns']));
    });

    $h->run('SEO DRAFT: a page visitors cannot open yet is read as the person sees it, and what only a published page can tell is left open', function (Harness $h) use ($check, $live, $found): void {
        $at = SeoSite::HOME . '/new-page/?preview=true';
        $r = $check(new SeoSite(), new Draft(0, str_replace(SeoSite::HOME . '/boilers/', SeoSite::HOME . '/?page_id=9', $live())), $at);
        $h->assertSame('seen', $r['draft']['how']);
        $h->assertSame([], $found($r), 'Neither the 404 a visitor gets nor the canonical link of a page with no address yet is a fault.');
        $h->assertSame('Visitors cannot open it, it answers 404. Nothing was found in the page itself that would hold it back once it is published.', $r['verdict']);
        $h->assertContains('it answers 404', implode(' ', $r['unknowns']));
        $h->assertSame([], array_values(array_filter($r['results'], static fn (array $one): bool => in_array($one['check'], ['answers', 'speed', 'canonical-away'], true))));

        $r = $check(new SeoSite(), new Draft(0, $live('<p>Lorem ipsum dolor.</p>', '<meta name="robots" content="noindex">')), $at);
        $h->assertContains('Put that right before the page is published', $r['verdict']);
        $h->assertTrue(in_array('placeholder', $found($r), true));
    });

    $h->run('SEO DRAFT: a page with no draft on it that visitors can open is checked as they get it, whatever the browser handed over', function (Harness $h) use ($check, $live, $found): void {
        $r = $check(new SeoSite(), new Draft(0, $live('', '<meta name="robots" content="noindex">')));
        $h->assertSame(null, $r['draft']);
        $h->assertFalse(in_array('indexable', $found($r), true));
        $h->assertNotContains('noindex', $r['verdict']);
    });

    $h->run('SEO DRAFT: a page led to a sign-in is not the sign-in page, and without a page from the browser it says what a visitor gets', function (Harness $h) use ($check, $live, $found): void {
        $site = new SeoSite(['/secret/' => [302, '', ['Location: /sign-in/']], '/sign-in/' => $live('', '<meta name="robots" content="noindex">')]);
        $r = $check($site, new Draft(0, $live()), SeoSite::HOME . '/secret/');
        $h->assertSame('seen', $r['draft']['how']);
        $h->assertContains('Visitors are led to /sign-in/ instead.', $r['verdict']);
        $h->assertFalse(in_array('indexable', $found($r), true));
        $r = $check($site, new Draft(0, ''), SeoSite::HOME . '/secret/');
        $h->assertSame(null, $r['draft']);
        $h->assertTrue(in_array('indexable', $found($r), true));
    });

    $h->run('SEO DRAFT: a page that is down for visitors is told as down, whatever the browser handed over', function (Harness $h) use ($check, $live, $found): void {
        foreach ([500, 503, 429, 0] as $answer) {
            $r = $check(new SeoSite(['/boilers/' => [$answer, '', []]]), new Draft(0, $live()));
            $h->assertSame(null, $r['draft'], (string) $answer);
            $h->assertTrue(in_array('answers', $found($r), true), $answer . ': ' . $r['verdict']);
        }
    });

    $h->run('SEO DRAFT: on a page that is not published, the words of a draft the website does not show are judged too', function (Harness $h) use ($check, $live, $found): void {
        $words = [['before' => 'Boiler repair in Leeds', 'after' => 'TO CONFIRM: the town'], ['before' => 'Elsewhere', 'after' => 'Not here']];
        $r = $check(new SeoSite(), new Draft(7, $live(), $words, ['functions.php'], [], ['/other/']), SeoSite::HOME . '/new-page/');
        $h->assertSame('seen', $r['draft']['how']);
        $h->assertTrue(in_array('placeholder', $found($r), true));
        $h->assertContains('Not all of the draft could be judged', $r['verdict']);
        $unknown = implode("\n", $r['unknowns']);
        $h->assertContains('What functions.php changes', $unknown);
        $h->assertContains('"Not here"', $unknown);
        $h->assertContains('on other pages: /other/. Audit those too', $unknown);
    });

    $h->run('SEO DRAFT: words after a script, a title or a comment are changed without breaking the tag before them', function (Harness $h) use ($check, $live): void {
        foreach (['<script>a("</scripture>")</script>', '<style>b</style >', '<textarea>c</textarea>', '<!-- d > e -->', '<template>f</template>'] as $before) {
            $site = new SeoSite(['/boilers/' => $live($before . 'Old words here<h2>After it</h2>' . str_repeat('<p>Six more words in this line.</p>', 60))]);
            $r = $check($site, new Draft(7, '', [['before' => 'Old words here', 'after' => 'New words here'], ['before' => 'script', 'after' => 'x']]));
            $h->assertSame([], $r['changes'], $before . ' ' . json_encode($r['changes']));
            $h->assertNotContains('"New words here"', implode(' ', $r['unknowns']), $before);
        }
    });

    $h->run('SEO DRAFT: words are put in all at once, so that none is put into another, and new markup is not put in twice', function (Harness $h) use ($check, $live): void {
        $site = new SeoSite(['/boilers/' => $live('<section><h2>Prices</h2></section>')]);
        $r = $check($site, new Draft(7, '', [['before' => 'Boiler repair', 'after' => 'Heating'], ['before' => 'Heating', 'after' => 'Wrong']]));
        $h->assertSame('Heating in Leeds', array_column($r['changes'], 'after', 'field')['main heading']);

        $new = '<h1>What it costs</h1><section><h2>Prices</h2></section>';
        $site = new SeoSite(['/boilers/' => $live($new)]);
        $r = $check($site, new Draft(7, '', [['before' => '<section><h2>Prices</h2></section>', 'after' => $new, 'as' => 'markup']]));
        $h->assertSame([], $r['changes']);
    });

    $h->run('SEO DRAFT: what the website rendered is judged as it is, and only what it does not render is put in', function (Harness $h) use ($check, $live, $shows): void {
        $page = str_replace('Boiler repair in Leeds</h1>', 'Boilers</h1>', $live('<p>Leeds</p>', $shows(7)));
        $r = $check(new SeoSite(['/boilers/' => $live('<p>Leeds</p>')]), new Draft(7, $page, [
            ['before' => 'Leeds', 'after' => 'TO CONFIRM: never'], ['before' => 'Boilers', 'after' => 'Heating', 'late' => true],
        ]));
        $h->assertSame('Heating', array_column($r['changes'], 'after', 'field')['main heading']);
        $h->assertNotContains('never', json_encode($r['findings']) . json_encode($r['pages']));
    });

    $h->run('SEO DRAFT: words that are only added or only taken away are named when they are not on the page', function (Harness $h) use ($check, $live): void {
        $r = $check(new SeoSite(['/boilers/' => $live()]), new Draft(7, '', [
            ['before' => '', 'after' => 'A line of its own'], ['before' => 'Gone from here', 'after' => ''],
            ['before' => '<ul><li>A list</li></ul>', 'after' => '', 'as' => 'markup'], ['before' => '', 'after' => 'Boiler repair in Leeds'],
        ]));
        $unknown = implode("\n", $r['unknowns']);

        foreach (['"A line of its own"', '"Gone from here"', '"A list"'] as $words) {
            $h->assertContains($words, $unknown);
        }

        $h->assertNotContains('"Boiler repair in Leeds"', $unknown, 'It is there.');
        $h->assertContains('in what could be judged', $r['verdict']);
    });

    $h->run('SEO DRAFT: which draft a page shows is read from its own tag, however that is written', function (Harness $h) use ($check, $live, $shows): void {
        foreach (["<meta content='7' name='webgentic-preview' />" => 'site', '<!-- ' . $shows(7) . ' -->' => 'words', '<script>"' . $shows(7) . '"</script>' => 'words', $shows(7) . $shows(8) => 'words'] as $mark => $how) {
            $h->assertSame($how, $check(new SeoSite(), new Draft(7, $live('', $mark)))['draft']['how'], $mark);
        }
    });

    $h->run('SEO DRAFT: another fault of a kind the live page has already is the draft\'s own', function (Harness $h) use ($check, $live, $shows): void {
        $long = static fn (string $words): string => str_replace('Boiler repair in Leeds | Acme Heating', $words . ' ' . str_repeat('and so on ', 7), $live());
        $draft = str_replace('</head>', $shows(7) . '</head>', $long('Another title'));
        $h->assertSame(['title-length'], $check(new SeoSite(['/boilers/' => $long('A title')]), new Draft(7, $draft))['draft']['new']);
    });

    $h->run('SEO DRAFT: a blocker of the live page stays before what the draft adds, and robots.txt still counts', function (Harness $h) use ($check, $live, $shows, $found): void {
        $live = $live('', '<meta name="robots" content="noindex">');
        $site = new SeoSite(['/boilers/' => $live, '/robots.txt' => [200, "User-agent: *\nDisallow: /boilers/\n", ['Content-Type: text/plain']]]);
        $r = $check($site, new Draft(7, str_replace(['</head>', '<h1>'], [$shows(7) . '</head>', '<h1>TO CONFIRM: '], $live)));
        $h->assertSame(['placeholder'], $r['draft']['new']);
        $h->assertTrue(in_array('robots-blocks', $found($r), true));
        $place = array_flip($found($r));
        $h->assertTrue($place['indexable'] < $place['placeholder'] && $place['robots-blocks'] < $place['placeholder']);
    });

    $h->run('SEO DRAFT: two sections that change places are both on the page', function (Harness $h) use ($check, $live): void {
        [$a, $b] = ['<div class="a"><h2>TO CONFIRM: the price</h2></div>', '<div class="b"><h2>Our prices</h2></div>'];
        $r = $check(new SeoSite(['/boilers/' => $live($a . $b)]), new Draft(7, '', [['before' => $a, 'after' => $b, 'as' => 'markup'], ['before' => $b, 'after' => $a, 'as' => 'markup']]));
        $h->assertTrue($r['draft']['whole']);
        $h->assertTrue(in_array('placeholder', array_map(static fn ($f): string => $f->check, $r['findings']), true), 'The first section is still there.');
        $put = \Closure::bind(static fn (Draft $d, string $html): string => $d->put($html), null, Draft::class);
        $h->assertSame($b . $a, $put(new Draft(7, '', [['before' => $a, 'after' => $b, 'as' => 'markup'], ['before' => $b, 'after' => $a, 'as' => 'markup']]), $a . $b));
    });

    $h->run('SEO DRAFT: forty long sections that begin alike are put in without reading each at every place', function (Harness $h): void {
        $put = \Closure::bind(static fn (Draft $d, string $html): string => $d->put($html), null, Draft::class);
        $row = '<div class="wp-block-columns"><div class="wp-block-column">';
        $one = static fn (int $i): string => $row . '<p>Section ' . $i . '</p>' . str_repeat($row . '<p>Words</p></div></div>', 1000 + $i * 10) . '</div></div>';
        $words = array_map(static fn (int $i): array => ['before' => $one($i), 'after' => 'x' . $i, 'as' => 'markup'], range(0, 39));
        $best = INF;

        for ($try = 0; $try < 3 && $best > 2.5; $try++) {
            $from = microtime(true);
            $out = $put(new Draft(7, '', $words), str_repeat($row . '<p>Words</p></div></div>', 9000) . $one(0) . $one(39));
            $best = min($best, microtime(true) - $from);
        }

        $h->assertTrue(str_ends_with($out, 'x39') && $best < 5, 'It took ' . round($best, 1) . ' s');
    });

    $h->run('SEO DRAFT: words that would make the page grow without end are not put in, and are named', function (Harness $h) use ($check): void {
        $page = '<html><body>' . str_repeat('<p>aa aa aa aa</p>', 50_000) . '</body></html>';
        $from = memory_get_usage();
        memory_reset_peak_usage();
        $r = $check(new SeoSite(['/boilers/' => $page]), new Draft(7, '', [['before' => 'aa', 'after' => str_repeat('b', 5000)], ['before' => '<p>', 'after' => str_repeat('<b>', 5000), 'as' => 'markup']]));
        $h->assertTrue(memory_get_peak_usage() - $from < 120_000_000, (string) (memory_get_peak_usage() - $from));
        $h->assertFalse($r['draft']['whole']);
    });

    $h->run('SEO DRAFT: a hostile page is put together in one pass', function (Harness $h) use ($check): void {
        $words = [];

        for ($i = 0; $i < 100; $i++) {
            $words[] = ['before' => 'old words ' . $i, 'after' => 'new words ' . $i];
        }

        $words[] = ['before' => 'zq', 'after' => 'x'];

        foreach (['<script', '<!--', '<a ', '<title>x', '<', '</p>a', '</p>old words 9'] as $piece) {
            $page = str_repeat($piece, intdiv(1_000_000, strlen($piece)));
            $best = INF;

            for ($try = 0; $try < 3 && $best > 2.5; $try++) {
                $site = new SeoSite(['/boilers/' => $page]);
                $from = microtime(true);
                $check($site, new Draft(7, '', $words));
                $best = min($best, microtime(true) - $from);
            }

            $h->assertTrue($best < 5, $piece . ' took ' . round($best, 1) . ' s');
        }
    });
};
