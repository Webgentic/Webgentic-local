<?php

declare(strict_types=1);

use Webgentic\Local\Seo\Audit;
use Webgentic\Local\Seo\Checks;
use Webgentic\Local\Seo\Finding;
use Webgentic\Local\Seo\Report;
use Webgentic\Local\Seo\SiteReader;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\SeoSite;

require_once __DIR__ . '/../SeoSite.php';

/** The audit of a site made by hand: what it finds, what it never says, and what it writes down. */
return static function (Harness $h): void {
    $now = 1_798_545_600; // 29 December 2026
    $run = static function (SeoSite $site, string $mode = 'audit', ?array $before = null, array $main = ['/']) use ($now): array {
        return (new Audit(new SiteReader(SeoSite::HOME, $site->transport()), SeoSite::HOME . '/'))
            ->run($mode, array_map(static fn (string $p): string => SeoSite::HOME . $p, $main), $now, $before);
    };
    $found = static fn (array $report): array => array_map(static fn (Finding $f): string => $f->check . ' ' . $f->tier, $report['findings']);

    $h->run('a site with nothing wrong has no finding, and the report says what was not measured', function (Harness $h) use ($run, $found): void {
        $report = $run(new SeoSite());
        $h->assertSame([], $found($report));
        $h->assertSame(3, $report['read']);
        $h->assertSame('strong', $report['score']['band']);
        $h->assertSame(['Authority and local presence'], $report['score']['left_out']);
        $h->assertContains('Search Console', implode(' ', $report['unknowns']));
        $h->assertSame('Nothing was found that holds the pages read back.', $report['verdict']);
    });

    $h->run('a finding cannot be made without its evidence', function (Harness $h): void {
        foreach (['', '  '] as $evidence) {
            $why = '';

            try {
                new Finding('title', 'relevance', 'high', 'confirmed', ['https://acme.test/'], 'No title', $evidence, 'Why', 'Fix', 'Verify', false);
            } catch (\InvalidArgumentException $e) {
                $why = $e->getMessage();
            }

            $h->assertContains('needs its evidence', $why);
        }

        $why = '';

        try {
            new Finding('title', 'relevance', 'urgent', 'confirmed', ['https://acme.test/'], 'No title', 'Seen', 'Why', 'Fix', 'Verify', false);
        } catch (\InvalidArgumentException $e) {
            $why = $e->getMessage();
        }

        $h->assertContains('"urgent" is not one of', $why);
    });

    $h->run('each fault put into a page is found, with what was seen and on which page', function (Harness $h) use ($run): void {
        $good = SeoSite::page('Boiler repair in Leeds | Acme Heating', 'Boiler repair in Leeds', '/boilers/');
        $faults = [
            'indexable' => str_replace('</head>', '<meta name="robots" content="noindex">', $good),
            'canonical' => preg_replace('/<link rel="canonical"[^>]*>/', '', $good),
            'canonicals' => str_replace('</head>', '<link rel="canonical" href="/other/">', $good),
            'canonical-away' => str_replace(SeoSite::HOME . '/boilers/', SeoSite::HOME . '/', $good),
            'content' => str_replace(str_repeat('We mend boilers in Leeds the same day. ', 20), 'Short.', $good),
            'shell' => '<html lang="en"><head><title>Boiler repair in Leeds</title></head><body><div id="root"></div></body></html>',
            'title' => preg_replace('#<title>.*?</title>#', '', $good),
            'titles' => str_replace('</head>', '<title>Another title</title></head>', $good),
            'title-length' => str_replace('Boiler repair in Leeds | Acme Heating</title>', 'Boilers</title>', $good),
            'description' => preg_replace('/<meta name="description"[^>]*>/', '', $good),
            'h1' => preg_replace('#<h1>.*?</h1>#', '', $good),
            'h1-many' => str_replace('</main>', '<h1>Second</h1></main>', $good),
            'placeholder' => str_replace('</main>', '<p>We have mended TO CONFIRM: how many boilers.</p></main>', $good),
            'language' => str_replace(' lang="en-GB"', '', $good),
            'alt' => str_replace('</main>', '<img src="b.jpg" width="1" height="1"></main>', $good),
            'sizes' => str_replace('</main>', '<img src="b.jpg" alt="A boiler"></main>', $good),
            'viewport' => preg_replace('/<meta name="viewport"[^>]*>/', '', $good),
            'schema-broken' => str_replace('{"@context"', '{"@context', $good),
            'schema' => preg_replace('#<script type="application/ld\+json">.*?</script>#', '', $good),
            'schema-claims' => str_replace('"name":"Acme"', '"name":"Acme","aggregateRating":{"ratingValue":"4.9","reviewCount":"212"}', $good),
            'share' => preg_replace('/<meta property="og:image"[^>]*>/', '', $good),
            'links' => str_replace(['<a href="/">Home</a>', '<a href="/contact/">Contact</a>'], '', $good),
            'hreflang' => str_replace('</head>', '<link rel="alternate" hreflang="fr" href="/fr/"></head>', $good),
            'title-twice' => str_replace('Boiler repair in Leeds | Acme Heating</title>', 'Contact Acme Heating in Leeds</title>', $good),
            'description-twice' => str_replace('Boiler repair in Leeds: what', 'Contact us: what', $good),
            'answers' => [500, 'Broken', []],
            'left' => [302, '', ['Location: https://elsewhere.test/']],
            'temporary' => [302, '', ['Location: /contact/']],
        ];

        foreach ($faults as $check => $page) {
            $report = $run(new SeoSite(['/boilers/' => $page]));
            $mine = array_values(array_filter($report['findings'], static fn (Finding $f): bool => $f->check === $check));
            $h->assertCount(1, $mine, $check . ' was not found once. Found: ' . implode(', ', array_map(static fn (Finding $f): string => $f->check, $report['findings'])));
            $h->assertTrue(preg_match('#^(?:/[a-z-]*/?, )*/boilers/(?:, /[a-z-]*/?)*: #', $mine[0]->evidence) === 1, $check . ': ' . $mine[0]->evidence);
            $h->assertTrue($mine[0]->toArray()['url'] !== '' && $mine[0]->fix !== '', $check);
        }
    });

    $h->run('each fault of the site as a whole is found', function (Harness $h) use ($run, $found): void {
        $robots = static fn (string $txt): array => ['/robots.txt' => [200, $txt . "\nSitemap: " . SeoSite::HOME . "/sitemap.xml\n", []]];
        $h->assertSame(['robots-blocks blocker', 'ai-blocked high'], array_slice($found($run(new SeoSite($robots("User-agent: *\nDisallow: /")))), 0, 2));
        $h->assertSame(['ai-blocked high'], $found($run(new SeoSite($robots("User-agent: OAI-SearchBot\nDisallow: /")))));
        // Keeping training crawlers out is the owner's decision, and never a fault.
        $training = $run(new SeoSite($robots("User-agent: GPTBot\nUser-agent: CCBot\nDisallow: /")));
        $h->assertSame([], $found($training));
        $h->assertContains('GPTBot, CCBot', implode(' ', $training['notes']));
        $h->assertSame(['robots blocker'], array_slice($found($run(new SeoSite(['/robots.txt' => [503, '', []]]))), 0, 1));
        $h->assertSame(['sitemap-named low'], $found($run(new SeoSite(['/robots.txt' => [404, '', []]]))));
        $h->assertSame(['sitemap medium'], $found($run(new SeoSite(['/sitemap.xml' => [404, '', []]]))));
        $h->assertSame(['orphan medium'], $found($run(new SeoSite(['/sitemap.xml' => SeoSite::sitemap(['/', '/boilers/', '/contact/', '/lost/']), '/lost/' => SeoSite::page('A page nobody links to at all', 'Lost', '/lost/')]))));
        $h->assertSame(['sitemap-lists medium'], $found($run(new SeoSite(['/sitemap.xml' => SeoSite::sitemap(['/boilers/', '/contact/'])]))));

        $site = new SeoSite();
        $site->refuses = ['PerplexityBot' => 403];
        $report = $run($site);
        $h->assertSame(['refused high'], $found($report));
        $h->assertSame('likely', $report['findings'][0]->confidence);
        $h->assertContains('PerplexityBot 403', $report['findings'][0]->evidence);

        $soft = new SeoSite();
        $soft->pages['/no-such-page-' . substr(md5(SeoSite::HOME), 0, 8)] = SeoSite::page('Page not found at Acme Heating', 'Not found', '/');
        $report = $run($soft);
        $h->assertSame(['missing high'], $found($report));
        $h->assertSame(60, $report['score']['total']);
        $h->assertContains('do not exist', $report['score']['cap']);
    });

    $h->run('a blocker on the main page leads the report, holds the score down and asks for a yes', function (Harness $h) use ($run): void {
        $report = $run(new SeoSite(['/' => SeoSite::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', '', '', '<meta name="robots" content="noindex">')]));
        $first = $report['findings'][0];
        $h->assertSame(['B1', 'indexable', 'blocker', true], [$first->id, $first->check, $first->tier, $first->needsYes]);
        $h->assertSame(20, $report['score']['total']);
        $h->assertSame('blocked', $report['score']['band']);
        $h->assertContains('not to list it (/)', $report['verdict']);
        $text = Report::markdown($report);
        $h->assertTrue(strpos($text, '**Verdict:**') < strpos($text, '## Scorecard'));
        $h->assertContains("## Needs a decision\n\n- B1: ", $text);
        $h->assertContains('- **Evidence:** /: meta robots: noindex.', $text);
    });

    $h->run('one fault on many pages is one finding that names them all', function (Harness $h) use ($run): void {
        $pages = [];

        foreach (range(1, 9) as $i) {
            $pages['/news/' . $i . '/'] = str_replace('<html lang="en-GB">', '<html>', SeoSite::page('News item number ' . $i . ' from Acme', 'News ' . $i, '/news/' . $i . '/'));
        }

        $pages['/sitemap.xml'] = SeoSite::sitemap(array_merge(['/', '/boilers/', '/contact/'], array_keys($pages)));
        $findings = array_values(array_filter($run(new SeoSite($pages))['findings'], static fn (Finding $f): bool => $f->check === 'language'));
        $h->assertCount(1, $findings);
        $h->assertCount(9, $findings[0]->urls);
        $h->assertContains('and 4 more', $findings[0]->evidence);
    });

    $h->run('a fact in the structured data that the page does not show is asked about, never corrected', function (Harness $h) use ($run): void {
        $report = $run(new SeoSite(['/' => SeoSite::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', '', '', '<script type="application/ld+json">{"@type":"Product","aggregateRating":{"ratingValue":"4.9"}}</script>')]));
        $h->assertCount(1, $report['confirm']);
        $h->assertContains('TO CONFIRM: /: the structured data says ratingValue "4.9"', Report::markdown($report));
    });

    $h->run('the sample takes pages from every part of the site, the same ones each time', function (Harness $h): void {
        $urls = [];

        foreach (['shop' => 50, 'blog' => 50, 'help' => 2] as $folder => $n) {
            foreach (range(1, $n) as $i) {
                $urls[] = 'https://acme.test/' . $folder . '/p' . $i;
            }
        }

        $urls[] = 'https://acme.test/about';
        $urls[] = 'https://acme.test/price-list.pdf';
        $sample = Audit::sample($urls, ['https://acme.test/about/'], 10);
        $h->assertCount(10, $sample);
        $h->assertCount(4, preg_grep('#/shop/#', $sample));
        $h->assertCount(2, preg_grep('#/help/#', $sample));
        $h->assertCount(0, preg_grep('#about|pdf#', $sample));
        $h->assertSame($sample, Audit::sample($urls, ['https://acme.test/about/'], 10));
    });

    $h->run('only the site itself is asked, whatever a page, a sitemap or a redirect says', function (Harness $h) use ($run): void {
        $site = new SeoSite([
            '/sitemap.xml' => [200, '<urlset><loc>https://elsewhere.test/a</loc><loc>https://user:pw@acme.test/b</loc><loc>file:///etc/passwd</loc><loc>https://acme.test/away/</loc></urlset>', []],
            '/away/' => [301, '', ['Location: https://elsewhere.test/']],
        ]);
        $run($site);
        $h->assertTrue($site->asked !== []);

        foreach ($site->asked as $asked) {
            $h->assertTrue(preg_match('#^https?://acme\.test(?:/|$)#', $asked) === 1, $asked);
        }
    });

    $h->run('a site that turns the check away is left alone after three pages, and that is said', function (Harness $h) use ($run): void {
        $pages = [];

        foreach (range(1, 12) as $i) {
            $pages['/p' . $i . '/'] = [429, 'Slow down', []];
        }

        $site = new SeoSite($pages + ['/sitemap.xml' => SeoSite::sitemap(array_keys($pages))]);
        $report = $run($site);
        $h->assertCount(3, preg_grep('#/p\d+/$#', $site->asked));
        $h->assertContains('9 pages not read', implode(' ', $report['unknowns']));
    });

    $h->run('redirects: a long chain, a circle, and one that leaves', function (Harness $h): void {
        $site = new SeoSite([
            '/a' => [301, '', ['Location: /b']], '/b' => [301, '', ['Location: /contact/']],
            '/x' => [302, '', ['Location: /y']], '/y' => [302, '', ['Location: /x']],
        ]);
        $reader = new SiteReader(SeoSite::HOME, $site->transport());
        $h->assertSame([200, 3], [$reader->get(SeoSite::HOME . '/a')['status'], count($reader->get(SeoSite::HOME . '/a')['chain'])]);
        $h->assertContains('circle', $reader->get(SeoSite::HOME . '/x')['error']);
        $h->assertTrue($reader->get('https://elsewhere.test/')['left']);
    });

    $h->run('the page check reads one page, and the site\'s files with it', function (Harness $h) use ($run): void {
        $report = $run(new SeoSite(), 'page', null, ['/boilers/']);
        $h->assertSame(1, $report['read']);
        $h->assertSame([], $report['findings']);
        $checks = array_unique(array_column($report['results'], 'check'));

        foreach (['indexable', 'robots-blocks', 'ai-blocked', 'sitemap-lists', 'missing', 'refused'] as $check) {
            $h->assertTrue(in_array($check, $checks, true), $check);
        }
    });

    $h->run('the monthly check says what changed, what was put right and what came back', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $flawed = str_replace(' lang="en-GB"', '', SeoSite::page('Boiler repair in Leeds | Acme Heating', 'Boiler repair in Leeds', '/boilers/'));
        $first = Report::load(Report::save($run(new SeoSite(['/boilers/' => $flawed])), $dir));
        $h->assertTrue($first !== null);

        // Put right, and the contact page lost its place meanwhile.
        $second = $run(new SeoSite(['/contact/' => str_replace('</head>', '<meta name="robots" content="noindex">', SeoSite::page('Contact Acme Heating in Leeds', 'Contact us', '/contact/'))]), 'monitor', $first);
        $h->assertCount(3, $second['pages']);
        $h->assertSame(['language'], array_map(static fn (Finding $f): string => $f->check, $second['gone']));
        $h->assertSame('fixed', $second['gone'][0]->status);
        $h->assertCount(1, $second['changes']);
        $h->assertSame(['asks not to be listed', 'none', 'meta robots: noindex', true], [$second['changes'][0]['field'], $second['changes'][0]['before'], $second['changes'][0]['after'], $second['changes'][0]['alarm']]);
        $h->assertContains('can take a page out of search', $second['verdict']);

        // The first fault again: it was fixed, so now it has come back.
        $third = $run(new SeoSite(['/boilers/' => $flawed]), 'monitor', Report::load(Report::save($second, $dir)));
        $h->assertSame(['language regressed'], array_map(static fn (Finding $f): string => $f->check . ' ' . $f->status, $third['findings']));
        $h->assertSame(['indexable'], array_map(static fn (Finding $f): string => $f->check, $third['gone']));
    });

    $h->run('nothing is called put right when its page could not be read', function (Harness $h) use ($run): void {
        $dir = $h->tempDir();
        $flawed = str_replace(' lang="en-GB"', '', SeoSite::page('Boiler repair in Leeds | Acme Heating', 'Boiler repair in Leeds', '/boilers/'));
        $first = Report::load(Report::save($run(new SeoSite(['/boilers/' => $flawed])), $dir));
        $second = $run(new SeoSite(['/boilers/' => [500, '', []]]), 'monitor', $first);
        $h->assertSame([], $second['gone']);
        $h->assertTrue($second['changes'][0]['alarm']);
    });

    $h->run('a report is a folder of its own, and a second one the same day is another', function (Harness $h) use ($run, $now): void {
        $dir = $h->tempDir() . '/seo';
        $report = $run(new SeoSite(['/' => [200, '<h1>Hi</h1>', []]]));
        $one = Report::save($report, $dir);
        $two = Report::save($report, $dir);
        $h->assertSame('2026-12-29-audit-site', basename($one));
        $h->assertSame('2026-12-29-audit-site-2', basename($two));

        foreach (['report.md', 'findings.json', 'evidence/report.json', 'evidence/pages.json', 'evidence/checks.json', 'evidence/robots.txt'] as $file) {
            $h->assertTrue(is_file($one . '/' . $file), $file);
        }

        $fields = ['id', 'gate', 'tier', 'confidence', 'url', 'issue', 'evidence', 'why', 'fix', 'verify', 'needs_yes', 'status'];

        foreach (json_decode((string) file_get_contents($one . '/findings.json'), true) as $finding) {
            foreach ($fields as $field) {
                $h->assertTrue(array_key_exists($field, $finding) && $finding[$field] !== '', $field);
            }
        }

        $h->assertSame($two, Report::latest($dir));
        $h->assertNotContains('We mend boilers', (string) file_get_contents($one . '/evidence/pages.json'));
        $h->assertSame('2026-12-29-page-boilers', basename(Report::save($run(new SeoSite(), 'page', null, ['/boilers/']), $dir)));
        // A page check is no baseline for the site.
        $h->assertSame($two, Report::latest($dir));
    });

    $h->run('every fault has all its words, and no fix that needs a yes is called one Webgentic just makes', function (Harness $h): void {
        foreach (Checks::names() as $check) {
            $words = Checks::words($check);
            $h->assertTrue(!in_array('', [$words['issue'], $words['why'], $words['fix'], $words['verify']], true), $check);
            $h->assertTrue(in_array($words['gate'], Finding::GATES, true), $check);
        }

        foreach (['indexable', 'canonical', 'canonicals', 'canonical-away', 'hreflang', 'chain', 'temporary', 'https', 'robots-blocks', 'ai-blocked', 'refused'] as $check) {
            $h->assertTrue(Checks::words($check)['needs_yes'], $check);
        }
    });

    $h->run('the same thing seen on several pages is said once, with their names before it', function (Harness $h) use ($run): void {
        $bare = static fn (string $h1): string => (string) preg_replace('/<link rel="canonical"[^>]*>/', '', SeoSite::page($h1 . ' in Leeds | Acme', $h1, '/x/'));
        $r = $run(new SeoSite(['/' => $bare('Home'), '/boilers/' => $bare('Boilers')]));
        $mine = array_values(array_filter($r['findings'], static fn (Finding $f): bool => $f->check === 'canonical'));
        $h->assertSame('/, /boilers/: No canonical link in the page\'s HTML.', $mine[0]->evidence);
    });
};
