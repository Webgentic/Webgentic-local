<?php

declare(strict_types=1);

use Webgentic\Local\Seo\Audit;
use Webgentic\Local\Seo\Finding;
use Webgentic\Local\Seo\PageFacts;
use Webgentic\Local\Seo\Report;
use Webgentic\Local\Seo\SiteReader;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\SeoSite;

require_once __DIR__ . '/../SeoSite.php';

/** What was not looked at is never called good, and what could not be read is never called a fault. */
return static function (Harness $h): void {
    $run = static fn (SeoSite $site, string $mode = 'audit', ?array $before = null): array => (new Audit(new SiteReader(SeoSite::HOME, $site->transport()), SeoSite::HOME . '/'))
        ->run($mode, [SeoSite::HOME . '/'], 1_798_545_600, $before);
    $found = static fn (array $report): array => array_map(static fn (Finding $f): string => $f->check, $report['findings']);
    $did = static fn (array $report, string $check): array => array_values(array_unique(array_column(array_filter($report['results'], static fn (array $r): bool => $r['check'] === $check), 'status')));
    $read = static fn (string $html): array => PageFacts::read($html, 'https://x.example/dir/page');

    $h->run('a robots.txt that fails or cannot be read lets nobody in and keeps nobody out: it is not known', function (Harness $h) use ($run, $found, $did): void {
        foreach ([503 => ['robots'], 429 => [], 0 => []] as $status => $faults) {
            $report = $run(new SeoSite(['/robots.txt' => [$status, '', []]]));
            $h->assertSame($faults, $found($report), (string) $status);
            $h->assertSame([], $did($report, 'robots-blocks'), (string) $status);
            $h->assertSame([], $did($report, 'ai-blocked'), (string) $status);
            $h->assertNotContains('training crawler', implode(' ', $report['notes']));
            $h->assertContains('robots.txt', implode(' ', $report['unknowns']));
        }
    });

    $h->run('a sitemap that could not be read is not a missing one', function (Harness $h) use ($run, $found): void {
        foreach ([503, 429, 0] as $status) {
            $report = $run(new SeoSite(['/sitemap.xml' => [$status, '', []]]));
            $h->assertSame([], $found($report), (string) $status);
            $h->assertContains('sitemap', implode(' ', $report['unknowns']));
        }

        // An index that reads, and lists files that do not.
        $index = [200, '<sitemapindex><sitemap><loc>' . SeoSite::HOME . '/part.xml</loc></sitemap></sitemapindex>', []];

        foreach ([[503, '', []], [200, "\x1F\x8Bpacked", []]] as $part) {
            $report = $run(new SeoSite(['/sitemap.xml' => $index, '/part.xml' => $part]));
            $h->assertSame([], $found($report));
            $h->assertContains('What the sitemap lists', implode(' ', $report['unknowns']));
        }

        $away = $run(new SeoSite(['/robots.txt' => [200, "Sitemap: https://elsewhere.test/map.xml\n", []]]));
        $h->assertSame([], $found($away));
        $h->assertContains('another website', implode(' ', $away['unknowns']));
        // More files than are read: what one of the others lists is not known.
        $many = implode('', array_map(static fn (int $i): string => 'Sitemap: ' . SeoSite::HOME . '/s' . $i . ".xml\n", range(1, 11)));
        $maps = [];

        foreach (range(1, 11) as $i) {
            $maps['/s' . $i . '.xml'] = SeoSite::sitemap($i === 11 ? ['/'] : ['/boilers/']);
        }

        $h->assertSame([], $found($run(new SeoSite($maps + ['/robots.txt' => [200, $many, []]]))));
    });

    $h->run('a made-up address that is refused or fails does not answer as if it existed', function (Harness $h) use ($run, $found): void {
        foreach ([401, 403, 429, 500, 503, 0] as $status) {
            $report = $run(new SeoSite(['/no-such-page-' . substr(md5(SeoSite::HOME), 0, 8) => [$status, '', []]]));
            $h->assertSame([], $found($report), (string) $status);
            $h->assertContains('does not exist', implode(' ', $report['unknowns']));
        }
    });

    $h->run('a crawler is only called refused while a visitor is let in, and text is only called the same when it was compared', function (Harness $h) use ($run, $found, $did): void {
        $site = new SeoSite();
        $asked = 0;
        $inner = $site->transport();
        // The site starts to turn everybody away once the crawlers' names are tried.
        $busy = static function (string $url, string $agent) use ($inner, &$asked): array {
            $asked += str_contains($agent, 'Googlebot') || $asked > 0 ? 1 : 0;

            return $asked > 0 ? ['status' => 429, 'headers' => [], 'body' => '', 'ms' => 1] : $inner($url, $agent);
        };
        $report = (new Audit(new SiteReader(SeoSite::HOME, $busy), SeoSite::HOME . '/'))->run('audit', [SeoSite::HOME . '/'], 1);
        $h->assertSame([], $found($report));
        $h->assertSame([], $did($report, 'refused'));
        $h->assertSame([], $did($report, 'starved'));
        $h->assertContains('by name', implode(' ', $report['unknowns']));
        // One slow answer is no refusal: each is asked a second time.
        $once = 0;
        $slow = static function (string $url, string $agent) use ($inner, &$once): array {
            return str_contains($agent, 'Bingbot') && $once++ === 0 ? ['status' => 503, 'headers' => [], 'body' => '', 'ms' => 1] : $inner($url, $agent);
        };
        $h->assertSame([], $found((new Audit(new SiteReader(SeoSite::HOME, $slow), SeoSite::HOME . '/'))->run('audit', [SeoSite::HOME . '/'], 1)));
        // A short page is too short to compare.
        $short = $run(new SeoSite(['/' => str_replace(str_repeat('We mend boilers in Leeds the same day. ', 20), 'Short.', SeoSite::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', ''))]));
        $h->assertSame([], $did($short, 'starved'));
    });

    $h->run('once a site turns the check away, nothing more is asked of it', function (Harness $h) use ($run): void {
        $pages = [];

        foreach (range(1, 12) as $i) {
            $pages['/p' . $i . '/'] = [403, 'No', []];
        }

        $site = new SeoSite($pages + ['/sitemap.xml' => SeoSite::sitemap(array_keys($pages))]);
        $report = $run($site);
        $h->assertContains('/p3/', (string) end($site->asked));
        $h->assertFalse($report['whole']);
        $h->assertCount(13, $report['planned']);
    });

    $h->run('a report that could not read the whole plan is never what the next one is held against', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $good = Report::save($run(new SeoSite()), $dir);
        $down = new SeoSite();
        $down->pages = array_map(static fn (): array => [503, '', []], $down->pages);
        $bad = Report::save($run($down, 'monitor', Report::load($good)), $dir);
        $h->assertSame($good, Report::latest($dir));
        $h->assertSame($bad, Report::latest($dir, false));
        $h->assertContains('could not be read', $run($down)['verdict']);
    });

    $h->run('put right is said once, only of pages read again, and only when each of them passes', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $bare = static fn (string $path, string $title): string => (string) preg_replace('/<link rel="canonical"[^>]*>/', '', SeoSite::page($title, $title, $path));
        $first = Report::load(Report::save($run(new SeoSite(['/boilers/' => $bare('/boilers/', 'Boiler repair in Leeds')])), $dir));
        // The page now asks not to be listed, so nobody asks it for a canonical link: that mends nothing.
        $hidden = $run(new SeoSite(['/boilers/' => str_replace('</head>', '<meta name="robots" content="noindex"></head>', $bare('/boilers/', 'Boiler repair in Leeds'))]), 'monitor', $first);
        $h->assertSame([], $hidden['gone']);
        $second = $run(new SeoSite(), 'monitor', $first);
        $h->assertCount(1, $second['gone']);
        $third = $run(new SeoSite(), 'monitor', Report::load(Report::save($second, $dir)));
        $h->assertSame([], $third['gone'], 'The next month does not say it again.');
        $fourth = $run(new SeoSite(['/boilers/' => $bare('/boilers/', 'Boiler repair in Leeds')]), 'monitor', Report::load(Report::save($third, $dir)));
        $h->assertSame('regressed', $fourth['findings'][0]->status, 'And it is still known when it comes back.');
    });

    $h->run('a fault nobody could look at again is kept, and known the month after', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $bare = (string) preg_replace('/<meta name="viewport"[^>]*>/', '', SeoSite::page('Boiler repair in Leeds', 'Boiler repair in Leeds', '/boilers/'));
        $next = static fn (array $report): ?array => Report::load(Report::save($report, $dir));
        $second = $run(new SeoSite(['/boilers/' => [500, '', []]]), 'monitor', $next($run(new SeoSite(['/boilers/' => $bare]))));
        $h->assertContains('Whether this was put right', implode(' ', $second['unknowns']));
        $third = $run(new SeoSite(), 'monitor', $next($second));
        $h->assertSame(['answers', 'viewport'], array_map(static fn (Finding $f): string => $f->check, $third['gone']));
    });

    $h->run('a sitemap put up at another address is put right, and one month without robots.txt raises no alarm', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $next = static fn (array $report): ?array => Report::load(Report::save($report, $dir));
        $bots = "User-agent: PerplexityBot\nDisallow: /\n";
        $before = new SeoSite(['/robots.txt' => [200, $bots, []], '/sitemap.xml' => [404, '', []]]);
        $map = SeoSite::sitemap(['/', '/boilers/', '/contact/']);
        $second = $run(new SeoSite(['/robots.txt' => [503, '', []], '/sitemap.xml' => [404, '', []], '/wp-sitemap.xml' => $map]), 'monitor', $next($run($before)));
        $h->assertTrue(in_array('sitemap', array_map(static fn (Finding $f): string => $f->check, $second['gone']), true));
        $h->assertSame([], array_filter($second['changes'], static fn (array $c): bool => str_contains($c['field'], 'robots.txt')));
        $third = $run(new SeoSite(['/robots.txt' => [200, $bots, []], '/sitemap.xml' => [404, '', []], '/wp-sitemap.xml' => $map]), 'monitor', $next($second));
        $h->assertSame([], array_filter($third['changes'], static fn (array $c): bool => $c['alarm']));
    });

    $h->run('keeping a training crawler out is no alarm, keeping a search crawler out is', function (Harness $h) use ($run): void {
        $first = $run(new SeoSite());
        $robots = static fn (string $bot): SeoSite => new SeoSite(['/robots.txt' => [200, 'User-agent: ' . $bot . "\nDisallow: /\n\nSitemap: " . SeoSite::HOME . "/sitemap.xml\n", []]]);
        $training = $run($robots('GPTBot'), 'monitor', $first);
        $h->assertSame([false], array_values(array_unique(array_column($training['changes'], 'alarm'))));
        $h->assertNotContains('out of search', $training['verdict']);
        $h->assertContains('out of search', $run($robots('PerplexityBot'), 'monitor', $first)['verdict']);
    });

    $h->run('the monthly check still looks for pages without a link to them', function (Harness $h) use ($run, $found): void {
        $lost = ['/sitemap.xml' => SeoSite::sitemap(['/', '/boilers/', '/contact/', '/lost/']), '/lost/' => SeoSite::page('A page nobody links to at all', 'Lost', '/lost/')];
        $first = $run(new SeoSite($lost));
        $h->assertSame(['orphan'], $found($first));
        $second = $run(new SeoSite($lost), 'monitor', $first);
        $h->assertSame(['orphan'], $found($second));
        // One page of the sitemap did not open: it may be the one with the link.
        $h->assertSame(['answers'], $found($run(new SeoSite(['/contact/' => [500, '', []]] + $lost))));
    });

    $h->run('a way there that robots.txt shuts is shut, wherever it leads', function (Harness $h) use ($run, $found): void {
        $report = $run(new SeoSite([
            '/robots.txt' => [200, "User-agent: *\nDisallow: /old\n\nSitemap: " . SeoSite::HOME . "/sitemap.xml\n", []],
            '/sitemap.xml' => SeoSite::sitemap(['/', '/boilers/', '/contact/', '/old']), '/old' => [301, '', ['Location: /contact/']],
        ]));
        $h->assertTrue(in_array('robots-blocks', $found($report), true));
    });

    $h->run('new words for more than five pages at once need a yes', function (Harness $h) use ($run): void {
        $pages = [];

        foreach (range(1, 6) as $i) {
            $pages['/news/' . $i . '/'] = (string) preg_replace('/<meta name="description"[^>]*>/', '', SeoSite::page('News item number ' . $i . ' from Acme', 'News ' . $i, '/news/' . $i . '/'));
        }

        $sitemap = static fn (array $of): array => ['/sitemap.xml' => SeoSite::sitemap(array_merge(['/', '/boilers/', '/contact/'], array_keys($of)))];
        $description = static fn (array $report): Finding => array_values(array_filter($report['findings'], static fn (Finding $f): bool => $f->check === 'description'))[0];
        $h->assertTrue($description($run(new SeoSite($pages + $sitemap($pages))))->needsYes);
        $five = array_slice($pages, 0, 5);
        $h->assertFalse($description($run(new SeoSite($five + $sitemap($five))))->needsYes);
    });

    $h->run('main pages and others count together for that, and a site with no sitemap is read by its links', function (Harness $h) use ($run, $found): void {
        $pages = [];

        foreach (['/', '/boilers/', '/contact/', '/a/', '/b/', '/c/'] as $i => $path) {
            $pages[$path] = (string) preg_replace('/<meta name="description"[^>]*>/', '', SeoSite::page('Page number ' . $i . ' of Acme Heating', 'Page ' . $i, $path, '<a href="/a/">A</a> <a href="/b/">B</a> <a href="/c/">C</a>'));
        }

        $report = (new Audit(new SiteReader(SeoSite::HOME, (new SeoSite($pages + ['/robots.txt' => [404, '', []], '/sitemap.xml' => [404, '', []]]))->transport()), SeoSite::HOME . '/'))
            ->run('audit', [SeoSite::HOME . '/', SeoSite::HOME . '/boilers/'], 1);
        $h->assertSame(6, $report['read']);
        $mine = array_filter($report['findings'], static fn (Finding $f): bool => $f->check === 'description');
        $h->assertTrue($mine !== [] && array_filter($mine, static fn (Finding $f): bool => !$f->needsYes) === []);
        // An error page's links are not the site's.
        $h->assertSame(1, count($run(new SeoSite(['/' => [500, '<a href="/boilers/">B</a>', []], '/sitemap.xml' => [404, '', []]]))['planned']));
    });

    $h->run('a certificate that is not accepted is said as that', function (Harness $h): void {
        $h->assertContains('certificate', SiteReader::why('fopen(): SSL operation failed with code 1. OpenSSL Error messages: error:0A000086:SSL routines::certificate verify failed fopen(): Failed to enable crypto fopen(https://acme.test/): Failed to open stream: operation failed '));
        $h->assertSame('the name of the site was not found', SiteReader::why('fopen(): php_network_getaddresses: getaddrinfo for acme.test failed: No such host is known '));
        $h->assertSame('no answer', SiteReader::why('fopen(https://acme.test/): Failed to open stream: HTTP request failed! '));
    });

    $h->run('http that gives no answer is not known to be sent to https', function (Harness $h) use ($did): void {
        foreach ([0, 301] as $status) {
            $answers = static function (string $url) use ($status): array {
                $there = str_starts_with($url, 'http://');

                return ['status' => $there ? $status : 200, 'headers' => $there && $status > 0 ? ['Location: https://acme.example.org/'] : [], 'body' => '<title>Acme</title>', 'ms' => 1];
            };
            $report = (new Audit(new SiteReader('https://acme.example.org', $answers), 'https://acme.example.org/'))->run('page', ['https://acme.example.org/'], 1);
            $h->assertSame($status === 0 ? [] : ['pass'], $did($report, 'http'));
        }
    });

    $h->run('a page is read the way a browser reads it', function (Harness $h) use ($read): void {
        // No </head> and no <body>: both may be left out.
        $open = $read('<head><title>Title</title><h1>Hello</h1><p>Some words here</p>');
        $h->assertSame([['Hello'], 4], [$open['h1'], $open['mainWords']]);
        // A script nobody closed swallows the rest, and </scripture> closes nothing.
        $h->assertSame([], $read('<body><script>var a;<h1>Hidden</h1>')['h1']);
        $h->assertSame([], $read('<body><script>"</scripture><h1>Hidden</h1>"</script>')['h1']);
        // Words are only parted where the page parts them.
        $h->assertSame(['Boilers'], $read('<h1>Boi<b>ler</b>s</h1>')['h1']);
        $h->assertSame(['One two'], $read('<h1>One<br>two</h1>')['h1']);
        // The first base holds, for the canonical link too.
        $based = $read('<head><base href="https://x.example/a/"><base href="https://x.example/b/"><link rel="canonical" href="c"></head>');
        $h->assertSame(['https://x.example/a/c'], $based['canonical']);
        // name and property on one tag are both read.
        $h->assertSame('/a.jpg', $read('<meta name="image" property="og:image" content="/a.jpg">')['og']['image']);
    });

    $h->run('noindex is found wherever it is said', function (Harness $h) use ($read): void {
        $said = static fn (string $html, array $headers = []): bool => PageFacts::noindex($read($html), $headers) !== [];
        $h->assertTrue($said('<meta name="bingbot" content="noindex">'));
        $h->assertTrue($said(str_repeat('<meta name="robots" content="index, follow">', 200) . '<meta name="robots" content="noindex">'));
        $h->assertTrue($said('<meta name="robots" content="otherbot: nofollow"><meta name="robots" content="noindex">'));
        $h->assertTrue($said('', ['unavailable_after: Mon, 25 Jun 2040 15:00:00 GMT, noindex']));
    });

    $h->run('a fact is found on the page however it is written there', function (Harness $h) use ($read): void {
        $seen = static fn (string $key, string $value, string $body): bool => $read('<script type="application/ld+json">' . json_encode([$key => $value]) . '</script><body><p>' . $body . '</p></body>')['claims'][0]['seen'];
        $h->assertTrue($seen('price', '12.99', 'Only £12<span>.99</span> today'));
        $h->assertTrue($seen('telephone', '+45 12 34 56 78', 'Call 12 34 56 78'));
        $h->assertTrue($seen('telephone', '+32 2 555 12 12', 'Call 02 555 12 12'));
        $h->assertTrue($seen('telephone', '0113 496 0000', 'Call +44 113 496 0000'));
        $h->assertFalse($seen('telephone', '+45 12 34 56 79', 'Call 12 34 56 78'));
        $h->assertTrue($seen('postalCode', 'LS1 4DY', 'Acme, Leeds ls14dy'));
        $h->assertFalse($seen('price', '99', 'Only £12.99 today'));
    });

    $h->run('ordinary words in capitals are no placeholder', function (Harness $h): void {
        $h->assertSame('', \Webgentic\Local\Seo\Checks::placeholder('CALL TO CONFIRM AVAILABILITY'));
        $h->assertSame('TO CONFIRM: opening hours', \Webgentic\Local\Seo\Checks::placeholder('Open TO CONFIRM: opening hours'));
    });

    $h->run('nothing a page says can act in a terminal or in the report', function (Harness $h) use ($run): void {
        $title = "Pic ![x](https://elsewhere.test/a.png) \u{1B}[31m&#27;[0m \u{202E}abc and `code` in one long title that is too long";
        $text = Report::markdown($run(new SeoSite(['/' => SeoSite::page($title, 'Plumber', ''), '/robots.txt' => [200, "User-agent: *\nDisallow: /b\x1B[2J\xFF*\n", []]])));
        $h->assertTrue(preg_match('/[\x00-\x09\x0B-\x1F\x7F]|\x{202E}/u', $text) === 0, 'A control character is in the report.');
        $h->assertNotContains('![x](', $text);
        $h->assertContains('\\[x\\](https', $text);
    });

    $h->run('a redirect to an address with letters of its own is followed there', function (Harness $h): void {
        $site = new SeoSite(['/old' => [301, '', ["Location: /caf\u{E9}/"]], '/caf%C3%A9/' => SeoSite::page('Our cafe in the middle of Leeds', 'Cafe', '/caf%C3%A9/')]);
        $read = (new SiteReader(SeoSite::HOME, $site->transport()))->get(SeoSite::HOME . '/old');
        $h->assertSame([200, SeoSite::HOME . '/caf%C3%A9/'], [$read['status'], $read['final']]);
    });

    $h->run('a page read in part is not judged on what may be in the rest', function (Harness $h) use ($run, $found): void {
        $long = str_replace(['<script type="application/ld+json">{"@context":"https://schema.org","@type":"Plumber","name":"Acme"}</script>'], '', SeoSite::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', ''))
            . str_repeat('<!-- filler -->', 140_000);
        $report = $run(new SeoSite(['/' => $long]));
        $h->assertSame([], $found($report));
        $h->assertContains('only the first', implode(' ', $report['unknowns']));
    });

    $h->run('one base address or one list of types cannot make the reading slow', function (Harness $h): void {
        foreach (['<base href="/' . str_repeat('a/', 400_000) . '">' . str_repeat('<a href="b">', 60_000), '<div itemtype="' . str_repeat('a ', 900_000) . '">', '<link rel="' . str_repeat('a ', 900_000) . '">'] as $html) {
            $times = [];

            for ($i = 0; $i < 3; $i++) {
                $began = hrtime(true);
                PageFacts::read($html, 'https://x.example/');
                $times[] = (hrtime(true) - $began) / 1e9;
            }

            $h->assertTrue(min($times) < 2.0, substr($html, 0, 12) . ' took ' . round(min($times), 2) . ' s');
        }
    });
};
