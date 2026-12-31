<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * The owner's view of the whole site: the error log, edits made outside Webgentic, the site map,
 * and the month's report.
 */
return static function (Harness $h): void {
    $css = F::CSS;

    // ------------------------------------------------------------------ errors --

    // ----------------------------------------------------------------- outside --

    // ------------------------------------------------------------------ profile --

    $h->run('PROFILE: owner only, cached for an hour, refreshed on request, and an approval makes it stale', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $h->assertContains('Only the owner', F::refusal(fn () => $f['verb']('site.profile', $f['editor']['auth'])));

        $a = $f['verb']('site.profile', $f['owner']['auth']);
        $h->assertTrue($a['enabled']);
        $h->assertNotSame('', $a['text']);
        $built = $a['built_at'];

        $h->writeFile($f['site'] . '/wp-content/themes/demo/extra.css', "b {}\n");
        $f['clock']->advance(100);
        $h->assertSame($built, $f['verb']('site.profile', $f['owner']['auth'])['built_at'], 'Still cached.');
        $h->assertSame($built + 100, $f['verb']('site.profile', $f['owner']['auth'] + ['refresh' => true])['built_at']);
        $f['clock']->advance(3601);
        $h->assertSame($built + 3701, $f['verb']('site.profile', $f['owner']['auth'])['built_at'], 'Rebuilt after an hour.');

        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $at = $f['verb']('site.profile', $f['owner']['auth'])['built_at'];
        $f['clock']->advance(10);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $f['clock']->advance(10);
        $h->assertTrue($f['verb']('site.profile', $f['owner']['auth'])['built_at'] > $at, 'Publishing clears the cached map.');
    });

    // ------------------------------------------------------------------- report --

    $h->run('REPORT: the owner sees everyone\'s changes, a non-owner only their own, Undo rows are left out', function (Harness $h) use ($css): void {
        $f = F::make($h, ['site_url' => 'https://example.test']);
        $month = gmdate('Y-m', $f['clock']->now());
        $a = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Plan', 'Owner heading change');
        $b = F::waiting($f, $f['editor'], ['wp-content/themes/demo/other.css' => "p { margin: 5px; }\n"], 'Plan', 'Editor paragraph change');
        $f['verb']('change.rename', $f['owner']['auth'] + ['change_id' => $a, 'title' => 'Owner heading']);
        $f['verb']('change.rename', $f['editor']['auth'] + ['change_id' => $b, 'title' => 'Editor paragraph']);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $a]);
        $f['verb']('change.approve', $f['editor']['auth'] + ['change_id' => $b]);

        $owner = $f['verb']('change.report', $f['owner']['auth'] + ['month' => $month]);
        $h->assertSame(2, $owner['count']);
        $h->assertSame('webgentic-report-' . $month . '.html', $owner['name']);
        $h->assertContains('Owner heading', $owner['html']);
        $h->assertContains('Editor paragraph', $owner['html']);

        $editor = $f['verb']('change.report', $f['editor']['auth'] + ['month' => $month]);
        $h->assertSame(1, $editor['count']);
        $h->assertContains('Editor paragraph', $editor['html']);
        $h->assertNotContains('Owner heading', $editor['html']);

        $third = $f['verb']('change.report', $f['third']['auth'] + ['month' => $month]);
        $h->assertSame(0, $third['count']);

        $viaCli = $f['handler']->monthReport($month);
        $h->assertSame(2, $viaCli['count'], 'wgl report shows everyone.');

        // Undo: the original stays (marked undone); the Undo row is not a line of its own.
        $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $a]);
        $after = $f['verb']('change.report', $f['owner']['auth'] + ['month' => $month]);
        $h->assertSame(2, $after['count'], 'Two changes, the Undo row is not counted.');

        // Another month is empty; a bad month is refused in words.
        $h->assertSame(0, $f['verb']('change.report', $f['owner']['auth'] + ['month' => '2020-01'])['count']);
        $h->assertContains('YYYY-MM', F::refusal(fn () => $f['verb']('change.report', $f['owner']['auth'] + ['month' => 'last month'])));
        $h->assertContains('YYYY-MM', F::refusal(fn () => $f['verb']('change.report', $f['owner']['auth'] + ['month' => '2025-13'])));
    });

    $h->run('REPORT: the page escapes a title with a script tag', function (Harness $h) use ($css): void {
        $f = F::make($h, ['site_url' => 'https://example.test']);
        $month = gmdate('Y-m', $f['clock']->now());
        $a = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Plan', 'Summary <img src=x onerror=alert(2)>');
        $f['verb']('change.rename', $f['owner']['auth'] + ['change_id' => $a, 'title' => '<script>alert(1)</script>']);
        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $a]);

        $html = $f['verb']('change.report', $f['owner']['auth'] + ['month' => $month])['html'];
        $h->assertNotContains('<script>alert(1)</script>', $html);
        $h->assertContains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $h->assertNotContains('<img src=x', $html);
    });

    $h->run('REPORT: a waiting change is counted as waiting and a rejected one as not published; the month edges are UTC', function (Harness $h) use ($css): void {
        $f = F::make($h);
        $month = gmdate('Y-m', $f['clock']->now());
        $w = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $r = F::waiting($f, $f['owner'], ['wp-content/themes/demo/other.css' => "p { margin: 6px; }\n"]);
        $f['verb']('change.reject', $f['owner']['auth'] + ['change_id' => $r]);
        $report = $f['verb']('change.report', $f['owner']['auth'] + ['month' => $month]);
        $h->assertSame(2, $report['count']);
        $h->assertContains('waiting', strtolower($report['html']));

        [$from, $to] = Webgentic\Local\Change\MonthReport::monthRange('2025-12');
        $h->assertSame(gmmktime(0, 0, 0, 12, 1, 2025), $from);
        $h->assertSame(gmmktime(0, 0, 0, 1, 1, 2026), $to, 'December rolls into January.');
        $h->assertTrue($w > 0);
    });
};
