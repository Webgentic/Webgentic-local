<?php

declare(strict_types=1);

use Webgentic\Local\Change\MonthReport;
use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    $base = 1796083200; // 2026-12-01 00:00 UTC
    $nov = gmmktime(12, 0, 0, 11, 10, 2026);

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    $row = static function (array $over = []) use ($nov): array {
        return array_replace([
            'id' => 1, 'title' => 'Fix the phone number', 'status' => 'applied',
            'created_at' => $nov, 'decided_at' => $nov + 60, 'decided_by' => 'amy@example.com',
            'asked_by' => 'bob@example.com', 'note' => '', 'summary' => 'Changed the number.',
            'page' => '', 'files' => [], 'ai' => true, 'undone_at' => null,
        ], $over);
    };

    $render = static function (array $rows) use ($base): string {
        return MonthReport::html('Example Shop', 'https://example.com', '2026-11', $rows, $base + 86400);
    };

    $h->run('the summary counts published, undone and waiting changes', function (Harness $h) use ($row, $render): void {
        $rows = [$row(['id' => 1]), $row(['id' => 2]), $row(['id' => 3, 'status' => 'reverted', 'undone_at' => 1])];
        $rows[] = $row(['id' => 4, 'status' => 'proposed']);
        $rows[] = $row(['id' => 5, 'status' => 'proposed']);
        $html = $render($rows);

        $h->assertContains('Changes to Example Shop in November 2026', $html);
        $h->assertContains('3 changes were published and 1 was undone. 2 are waiting for review.', $html);
    });

    $h->run('one change reads as a singular sentence', function (Harness $h) use ($row, $render): void {
        $h->assertContains('1 change was published.', $render([$row()]));
    });

    $h->run('an undone change is marked with its date', function (Harness $h) use ($row, $render, $nov): void {
        $html = $render([$row(['status' => 'reverted', 'undone_at' => $nov + 86400])]);

        $h->assertContains('Undone on 11 Nov 2026', $html);
    });

    $h->run('a title with a script tag is escaped everywhere', function (Harness $h) use ($row, $render): void {
        $evil = '<script>alert("x")</script>';
        $html = $render([$row(['title' => $evil, 'note' => $evil, 'decided_by' => $evil, 'files' => [$evil]])]);

        $h->assertNotContains('<script', $html);
        $h->assertContains('&lt;script&gt;', $html);
    });

    $h->run('an empty month says nothing was changed', function (Harness $h) use ($render): void {
        $h->assertContains('Nothing was changed on Example Shop in November 2026.', $render([]));
    });

    $h->run('a page path is joined to the site address and a full address is kept', function (Harness $h) use ($row, $render): void {
        $html = $render([
            $row(['id' => 1, 'page' => '/about']),
            $row(['id' => 2, 'page' => 'https://example.com/shop']),
        ]);

        $h->assertContains('<a href="https://example.com/about">/about</a>', $html);
        $h->assertContains('<a href="https://example.com/shop">https://example.com/shop</a>', $html);
        $h->assertContains('On the page', $html);
    });

    $h->run('a javascript address is shown as text, never as a link', function (Harness $h) use ($row, $render): void {
        $html = $render([$row(['page' => 'javascript:alert(1)'])]);

        $h->assertNotContains('href="javascript', $html);
        $h->assertContains('javascript:alert(1)', $html);
    });

    $h->run('files are capped at eight with an and N more line', function (Harness $h) use ($row, $render): void {
        $files = [];

        for ($i = 1; $i <= 11; $i++) {
            $files[] = 'file' . $i . '.php';
        }

        $html = $render([$row(['files' => $files])]);

        $h->assertContains('file8.php', $html);
        $h->assertNotContains('file9.php', $html);
        $h->assertContains('and 3 more', $html);
    });

    $h->run('a change made without AI says so', function (Harness $h) use ($row, $render): void {
        $h->assertContains('Made without AI', $render([$row(['ai' => false])]));
        $h->assertNotContains('Made without AI', $render([$row(['ai' => true])]));
    });

    $h->run('rejected changes are listed by title only under Not published', function (Harness $h) use ($row, $render): void {
        $html = $render([$row(['id' => 9, 'status' => 'rejected', 'title' => 'Bad idea', 'summary' => 'secret detail'])]);

        $h->assertContains('Not published', $html);
        $h->assertContains('Bad idea', $html);
        $h->assertNotContains('secret detail', $html);
    });

    $h->run('newest published change comes first', function (Harness $h) use ($row, $render, $nov): void {
        $html = $render([
            $row(['id' => 1, 'title' => 'Older', 'decided_at' => $nov]),
            $row(['id' => 2, 'title' => 'Newer', 'decided_at' => $nov + 86400 * 3]),
        ]);

        $h->assertTrue(strpos($html, 'Newer') < strpos($html, 'Older'));
    });

    $h->run('monthRange covers a month, December into January, and refuses bad input', function (Harness $h): void {
        $h->assertSame([gmmktime(0, 0, 0, 11, 1, 2026), gmmktime(0, 0, 0, 12, 1, 2026)], MonthReport::monthRange('2026-11'));
        $h->assertSame([gmmktime(0, 0, 0, 12, 1, 2026), gmmktime(0, 0, 0, 1, 1, 2027)], MonthReport::monthRange('2026-12'));

        foreach (['2026-00', '2026-13', '1999-12', '2026-1', '2026/11', '', 'november'] as $bad) {
            $h->assertThrows(
                static fn () => MonthReport::monthRange($bad),
                'Give the month as YYYY-MM, for example 2026-11.',
                $bad
            );
        }
    });

    $h->run('the page is self contained: no script, no outside address, noindex', function (Harness $h) use ($row, $render): void {
        $html = $render([$row(['page' => '/a']), $row(['id' => 2, 'status' => 'reverted'])]);

        $h->assertNotContains('<script', $html);
        $h->assertNotContains('<link', $html);
        $h->assertNotContains('<img', $html);
        $h->assertNotContains('src=', $html);
        $h->assertContains('<meta name="robots" content="noindex">', $html);
        $h->assertContains('@media print', $html);

        preg_match_all('#https?://[^"\'<\s]+#', $html, $found);
        foreach ($found[0] as $address) {
            $h->assertContains('https://example.com', $address, 'Only the site address may appear.');
        }

        $h->assertNotContains('http', $render([]), 'An empty report carries no address at all.');
    });
};
