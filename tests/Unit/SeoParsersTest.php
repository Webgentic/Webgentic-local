<?php

declare(strict_types=1);

use Webgentic\Local\Seo\Crawlers;
use Webgentic\Local\Seo\PageFacts;
use Webgentic\Local\Seo\Robots;
use Webgentic\Local\Tests\Harness;

/**
 * The readers the SEO check is built on, robots.txt and a page's own HTML: the plain cases, then
 * the awkward ones real sites bring.
 */

return static function (Harness $h): void {
    $allows = static fn (string $txt, string $token, string $path): bool => Robots::allows(Robots::parse($txt), $token, $path)['allowed'];

    $sample = <<<'TXT'
        # comment
        User-agent: *
        Disallow: /admin/
        Disallow: /search
        Allow: /search/help

        User-agent: GPTBot
        User-agent: CCBot
        Disallow: /

        User-agent: Googlebot
        Allow: /

        Sitemap: https://example.com/sitemap.xml
        TXT;

    $h->run('robots: the sitemap line is read', function (Harness $h) use ($sample): void {
        $h->assertSame(['https://example.com/sitemap.xml'], Robots::parse($sample)['sitemaps']);
    });

    $h->run('robots: the * group holds for a crawler with no group of its own', function (Harness $h) use ($sample, $allows): void {
        $h->assertFalse($allows($sample, 'Bingbot', '/admin/x'));
        $h->assertTrue($allows($sample, 'Bingbot', '/services/'));
    });

    $h->run('robots: the longest rule wins', function (Harness $h) use ($sample, $allows): void {
        $h->assertTrue($allows($sample, 'PerplexityBot', '/search/help'));
        $h->assertFalse($allows($sample, 'PerplexityBot', '/search?q=x'));
    });

    $h->run('robots: a group shared by two crawlers blocks both, and nobody else', function (Harness $h) use ($sample, $allows): void {
        $h->assertFalse($allows($sample, 'GPTBot', '/'));
        $h->assertFalse($allows($sample, 'CCBot', '/x'));
        $h->assertTrue($allows($sample, 'OAI-SearchBot', '/'));
    });

    $h->run('robots: a named group replaces the * group', function (Harness $h) use ($sample, $allows): void {
        $h->assertTrue($allows($sample, 'Googlebot', '/admin/x'));
    });

    $h->run('robots: blocked by default blocks every crawler not named', function (Harness $h) use ($allows): void {
        $deny = "User-agent: *\nDisallow: /\n\nUser-agent: Googlebot\nAllow: /\n";

        foreach (['Bingbot', 'OAI-SearchBot', 'Claude-SearchBot', 'PerplexityBot'] as $token) {
            $h->assertFalse($allows($deny, $token, '/pricing'), $token);
        }

        $h->assertTrue($allows($deny, 'Googlebot', '/pricing'));
    });

    $h->run('robots: * and $ in a rule', function (Harness $h) use ($allows): void {
        $wild = "User-agent: *\nDisallow: /*?sort=\nDisallow: /*.pdf$\n";
        $h->assertFalse($allows($wild, 'Bingbot', '/shop?sort=price'));
        $h->assertFalse($allows($wild, 'Bingbot', '/a/b.pdf'));
        $h->assertTrue($allows($wild, 'Bingbot', '/a/b.pdf?x=1'));
        $h->assertTrue($allows($wild, 'Bingbot', '/shop'));
        $h->assertFalse($allows($wild, 'Bingbot', '/a.pdf/b.pdf'));
    });

    $h->run('robots: an empty file allows everything', function (Harness $h) use ($allows): void {
        $h->assertTrue($allows('', 'Bingbot', '/'));
        $h->assertTrue($allows("User-agent: *\nDisallow:\n", 'Bingbot', '/'));
    });

    $h->run('robots: lines crawlers pass over do not split a group, and a version is no part of a name', function (Harness $h) use ($allows): void {
        $txt = "\u{FEFF}User-agent: Bingbot/2.0\r\nCrawl-delay: 5\r\nUser-agent: GPTBot\r\nDisallow: /private\r\n";
        $h->assertFalse($allows($txt, 'Bingbot', '/private/a'));
        $h->assertFalse($allows($txt, 'GPTBot', '/private/a'));
        $h->assertTrue($allows($txt, 'Googlebot', '/private/a'));
        $h->assertTrue($allows("User-agent: Googlebot-Image\nDisallow: /\n", 'Googlebot', '/'));
    });

    $h->run('robots: Allow wins a tie, and a rule says which line decided', function (Harness $h): void {
        $read = Robots::allows(Robots::parse("User-agent: *\nDisallow: /a\nAllow: /a\n"), 'Bingbot', '/a');
        $h->assertTrue($read['allowed']);
        $h->assertSame('Allow: /a', $read['rule']);
        $h->assertSame('*', $read['group']);
    });

    $h->run('robots: a rule of many stars is read at once', function (Harness $h) use ($allows): void {
        $rule = 'User-agent: *' . "\n" . 'Disallow: /' . str_repeat('*a', 400) . '$' . "\n";
        $began = hrtime(true);
        $h->assertTrue($allows($rule, 'Bingbot', '/' . str_repeat('a', 2000) . 'b'));
        $h->assertTrue((hrtime(true) - $began) / 1e6 < 200, 'A rule of 400 stars took too long.');
    });

    $h->run('crawlers: search, user and training are told apart', function (Harness $h): void {
        $kinds = array_column(Crawlers::ALL, 'kind', 'token');
        $h->assertSame(['search', 'training', 'user'], (static function (array $all): array {
            $all = array_values(array_unique($all));
            sort($all);

            return $all;
        })($kinds));
        $h->assertSame('search', $kinds['OAI-SearchBot']);
        $h->assertSame('search', $kinds['Claude-SearchBot']);
        $h->assertSame('training', $kinds['GPTBot']);
        $h->assertSame('user', $kinds['ChatGPT-User']);
        $h->assertCount(17, Crawlers::ALL);
    });

    $page = '<!doctype html><html lang="en-GB"><head><title>Boiler repair in Leeds | Acme Heating</title>
<meta name="description" content="Same-day boiler repair across Leeds from Gas Safe engineers.">
<meta name=\'robots\' content=\'index, follow\'><link rel="canonical" href="https://acme.example/boiler-repair/">
<link rel="alternate" hreflang="en-gb" href="https://acme.example/boiler-repair/">
<meta property="og:title" content="Boiler repair"><meta property="og:image" content="https://acme.example/a.jpg">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Plumber","name":"Acme"},{"@type":["WebSite","Thing"]}]}</script>
<script type="application/ld+json">{ broken </script>
<!-- <h1>commented out</h1> -->
</head><body><nav><a href="/">Home</a><a href="/contact/">Contact</a></nav>
<main><h1>Boiler repair in <em>Leeds</em></h1><h2>How much does a repair cost?</h2><p>' . str_repeat('word ', 150) . '</p>
<table><tr><td>Callout</td><td>£80</td></tr></table>
<img src="a.jpg" alt="Engineer" width="10" height="10"><img src="b.jpg">
<a href="https://other.example/">Other</a><a href="#top">Top</a><a href="mailto:a@b.c">Mail</a></main>
<script>var hidden = "<h1>not a heading</h1>";</script></body></html>';
    $facts = PageFacts::read($page, 'https://acme.example/boiler-repair/');

    $h->run('page: title, description, canonical, language and viewport', function (Harness $h) use ($facts): void {
        $h->assertSame(['Boiler repair in Leeds | Acme Heating'], $facts['titles']);
        $h->assertContains('Same-day', (string) $facts['description']);
        $h->assertSame(['https://acme.example/boiler-repair/'], $facts['canonical']);
        $h->assertSame('en-GB', $facts['lang']);
        $h->assertTrue($facts['viewport'] !== null);
    });

    $h->run('page: one h1, its tags stripped, comments and scripts passed over', function (Harness $h) use ($facts): void {
        $h->assertSame(['Boiler repair in Leeds'], $facts['h1']);
        $h->assertCount(1, $facts['h2']);
        $h->assertSame(1, $facts['tables']);
    });

    $h->run('page: structured data in @graph and in lists; a broken block is said', function (Harness $h) use ($facts): void {
        $h->assertCount(2, $facts['jsonld']);
        $h->assertSame(['Plumber', 'WebSite', 'Thing'], $facts['jsonld'][0]['types']);
        $h->assertFalse($facts['jsonld'][1]['ok']);
    });

    $h->run('page: the words of the main part, without scripts', function (Harness $h) use ($facts): void {
        $h->assertTrue($facts['mainWords'] > 150 && $facts['mainWords'] < 175, (string) $facts['mainWords']);
    });

    $h->run('page: pictures, missing alt text and missing sizes', function (Harness $h) use ($facts): void {
        $h->assertSame([2, 1, 1], [$facts['images'], $facts['imagesNoAlt'], $facts['imagesNoSize']]);
    });

    $h->run('page: links inside and outside, not anchors or mail', function (Harness $h) use ($facts): void {
        $h->assertSame([2, 1], [$facts['internalLinks'], $facts['externalLinks']]);
    });

    $h->run('page: robots, hreflang and the share preview', function (Harness $h) use ($facts): void {
        $h->assertSame('index, follow', $facts['robots']);
        $h->assertSame('en-gb', $facts['hreflang'][0]['lang']);
        $h->assertSame('Boiler repair', $facts['og']['title']);
    });

    $h->run('page: an empty app shell is seen, and a filled one is not', function (Harness $h): void {
        $shell = PageFacts::read('<html><head><title>App</title></head><body><div id="root"></div><script src="/a.js"></script></body></html>', 'https://x.example/');
        $h->assertTrue($shell['appShell']);
        $h->assertSame(0, $shell['mainWords']);
        $h->assertSame([], $shell['h1']);
        $h->assertFalse(PageFacts::read('<body><div id="root"><p>Hello</p></div></body>', 'https://x.example/')['appShell']);
        // A page with its text beside an empty holder for a widget is no shell.
        $h->assertFalse(PageFacts::read('<body><main>' . str_repeat('word ', 200) . '</main><div id="app"></div></body>', 'https://x.example/')['appShell']);
    });

    $h->run('page: noindex is the directive, not a word that holds it', function (Harness $h): void {
        $blocked = static fn (string $robots, string $header = ''): bool => PageFacts::noindex(
            PageFacts::read('<head><meta name="robots" content="' . $robots . '"></head>', 'https://x.example/'),
            $header === '' ? [] : [$header]
        ) !== [];
        $h->assertTrue($blocked('noindex, follow'));
        $h->assertTrue($blocked('NONE'));
        $h->assertFalse($blocked('index, max-image-preview:none, max-snippet:-1'));
        $h->assertTrue($blocked('index', 'noindex'));
        $h->assertTrue($blocked('index', 'googlebot: noindex, nofollow'));
        $h->assertFalse($blocked('index', 'otherbot: noindex, nofollow'));
        $h->assertFalse($blocked('index', 'unavailable_after: 25 Jun 2040 15:00:00 GMT'));
        // Two tags: the stricter one holds, whichever comes first.
        $two = PageFacts::read('<meta name="robots" content="index"><meta name="robots" content="noindex">', 'https://x.example/');
        $h->assertTrue(PageFacts::noindex($two, []) !== []);
    });

    $h->run('page: a tag in quotes, a > in an attribute, an entity and old encoding', function (Harness $h): void {
        $read = PageFacts::read('<head><meta charset="windows-1252"><title>Caf' . "\xE9" . ' &amp; bar</title><meta content="a > b" name="description"></head><body><h1 title="<h1>">Caf&eacute;</h1></body>', 'https://x.example/');
        $h->assertSame(["Caf\u{E9} & bar"], $read['titles']);
        $h->assertSame('a > b', $read['description']);
        $h->assertSame(["Caf\u{E9}"], $read['h1']);
    });

    $h->run('page: a title in a drawing is not the page\'s, and a logo in the h1 is read by its alt text', function (Harness $h): void {
        $read = PageFacts::read('<body><svg><title>Icon</title></svg><h1><img src="l.png" alt="Acme Heating"></h1></body>', 'https://x.example/');
        $h->assertSame([], $read['titles']);
        $h->assertSame(['Acme Heating'], $read['h1']);
    });

    $h->run('page: a language that writes no spaces still has words', function (Harness $h): void {
        $read = PageFacts::read('<body><main>' . str_repeat('東京の配管工です。', 60) . '</main></body>', 'https://x.example/');
        $h->assertTrue($read['mainWords'] > 150, (string) $read['mainWords']);
    });

    $h->run('page: a fact in the structured data is looked for in the words people see', function (Harness $h): void {
        $data = static fn (string $body): array => array_column(PageFacts::read(
            '<script type="application/ld+json">{"@type":"Product","offers":{"@type":"Offer","price":"1299.00"},"aggregateRating":{"@type":"AggregateRating","ratingValue":4.8,"reviewCount":"212"},"telephone":"+44 113 496 0000"}</script><body>' . $body . '</body>',
            'https://x.example/'
        )['claims'], 'seen', 'key');
        $h->assertSame(
            ['price' => true, 'ratingValue' => true, 'reviewCount' => true, 'telephone' => true],
            $data('<p>£1,299, rated 4.8 by 212 people. Call 0113 496 0000.</p>')
        );
        $h->assertSame(
            ['price' => false, 'ratingValue' => false, 'reviewCount' => false, 'telephone' => false],
            $data('<p>£12990, in 14.8 days, 2120 sold, 0113 496 0001</p>')
        );
    });

    $h->run('page: two million bytes of open tags are read in a moment', function (Harness $h): void {
        $best = static function (string $html): float {
            $times = [];

            for ($i = 0; $i < 3; $i++) {
                $began = hrtime(true);
                PageFacts::read($html, 'https://x.example/');
                $times[] = (hrtime(true) - $began) / 1e9;
            }

            return min($times);
        };

        foreach (['<img ', '<script ', '<script>', '<svg>', '<!--', '<h1>', '<a href="', '<div id="root">', '<title>', '<meta name=robots content=', '<', '</', '<noscript>', '<x a=\'', '<h1><h2>'] as $piece) {
            $took = $best(str_repeat($piece, intdiv(1_000_000, strlen($piece))));
            $h->assertTrue($took < 4.0, $piece . ' took ' . round($took, 2) . ' s');
        }
    });
};
