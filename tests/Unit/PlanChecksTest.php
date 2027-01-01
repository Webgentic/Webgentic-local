<?php

declare(strict_types=1);

use Webgentic\Local\Plan\Checks;
use Webgentic\Local\Tests\Harness;

/** What code alone finds wrong, over rows of the shape the website gives, made by hand. */

return static function (Harness $h): void {
    $item = static fn (int $id, array $more = [], string $type = 'product'): array => $more + [
        'ref' => "$type/$id", 'type' => $type, 'id' => $id, 'title' => "Thing $id", 'url' => "https://site.example/$type-$id/",
        'words' => str_repeat("Words about thing $id. ", 8), 'length' => 200, 'excerpt' => 'Short.', 'search_title' => 'T', 'search_description' => 'D',
        'categories' => ['Tables'], 'uncategorised' => false, 'picture' => 7, 'builder' => '', 'links' => [], 'headings' => [2, 3],
    ];

    $h->run('CHECKS: EACH FAULT IS FOUND, WITH THE REFERENCE THAT PUTS IT RIGHT', function (Harness $h) use ($item): void {
        $found = Checks::run(['more' => 0, 'others' => [], 'items' => [
            $item(1, ['words' => '', 'length' => 0, 'excerpt' => '', 'search_description' => '', 'search_title' => '', 'uncategorised' => true, 'picture' => 0]),
            $item(2, ['title' => 'OAK TABLE', 'words' => 'Small.', 'length' => 6]),
            $item(3, ['title' => 'Same name', 'words' => str_repeat('Twice. ', 30), 'headings' => [2, 4]]),
            $item(4, ['title' => 'same  name', 'words' => str_repeat('Twice. ', 30), 'links' => ['#', '/product-1/', '/nowhere/', 'https://other.example/x/']]),
            $item(5, ['words' => 'Lorem ipsum dolor sit amet. ' . str_repeat('x ', 100), 'links' => ['https://site.example/gone.php', '/img/a.jpg', '/product-category/tables/', 'mailto:a@site.example', '#top', '/']]),
            $item(6, ['words' => '', 'length' => 0, 'builder' => 'Elementor', 'headings' => [4], 'links' => ['#']]),
            $item(7, ['words' => '', 'length' => 0, 'url' => 'https://site.example/checkout/'], 'page'),
        ], 'pictures' => [
            ['ref' => 'attachment/44', 'url' => 'https://site.example/a.jpg', 'alt' => '', 'bytes' => 2000000],
            ['ref' => 'attachment/45', 'url' => 'https://site.example/b.jpg', 'alt' => 'A table', 'bytes' => 900],
        ]]);
        $refs = array_map(static fn (array $c): array => $c['refs'], $found);

        $h->assertSame(['product/1/content'], $refs['no_words'], 'Not a builder page and not the checkout.');
        $h->assertSame(['product/1/excerpt'], $refs['no_short_description']);
        $h->assertSame(['product/1/search_description'], $refs['no_search_description']);
        $h->assertSame(['product/1/category'], $refs['no_category']);
        $h->assertSame(['product/1'], $refs['no_picture']);
        $h->assertSame(['product/2/title'], $refs['capitals_title']);
        $h->assertSame(['product/2/content'], $refs['thin_words']);
        $h->assertSame(['product/3/title', 'product/4/title'], $refs['same_title']);
        $h->assertSame(['product/3/content', 'product/4/content'], $refs['same_words']);
        $h->assertSame(['product/3/content'], $refs['heading_skips']);
        $h->assertSame(['product/4/content'], $refs['empty_links']);
        $h->assertSame(['product/4/content', 'product/5/content'], $refs['broken_links']);
        $h->assertSame(['product/5/content'], $refs['placeholder_words']);
        $h->assertSame(['attachment/44/alt'], $refs['no_alt']);
        $h->assertSame(['attachment/44/weight'], $refs['heavy_picture']);
        $h->assertFalse($found['no_picture']['mine']);
        $h->assertTrue($found['heavy_picture']['mine']);
    });

    $h->run('CHECKS: WHAT CANNOT BE TOLD IS NOT CALLED BROKEN, AND A SITE WITHOUT SEARCH FIELDS LACKS NONE', function (Harness $h) use ($item): void {
        $row = $item(1, ['links' => ['/nowhere/']]);
        unset($row['search_title'], $row['search_description']);
        $found = Checks::run(['more' => 3, 'items' => [$row], 'pictures' => []]);

        $h->assertSame([], $found['broken_links']['refs'], 'Some of the site is not listed.');
        $h->assertSame([], $found['no_search_description']['refs']);
        $other = Checks::run(['search' => false, 'items' => [$item(2, ['search_title' => '', 'search_description' => ''])]]);
        $h->assertSame([], [...$other['no_search_description']['refs'], ...$other['no_search_title']['refs']], 'Another plugin writes those.');
    });
    $h->run('CHECKS: ONLY A LINK THAT IS SURELY DEAD IS CALLED BROKEN', function (Harness $h) use ($item): void {
        $links = ['/news/', '/portfolio/barn/', '/?p=12', 'sibling', '../up/', '/product-1'];
        $run = static fn (array $links, ?array $others): array => Checks::run(['others' => $others, 'items' => [$item(1), $item(2, ['links' => $links])]])['broken_links']['refs'];

        $h->assertSame([], $run($links, ['https://site.example/news/']), 'The posts page, another kind of content, a short link and a relative one.');
        $h->assertSame(['product/2/content'], $run(['/nowhere/'], []));
        $h->assertSame([], $run(['/nowhere/'], null), 'The site did not say what else it answers.');
    });
    $h->run('CHECKS: A BLANK LEFT TO FILL IN IS PLACEHOLDER WORDS, A SHORTCODE IS NOT', function (Harness $h) use ($item): void {
        $found = Checks::run(['others' => [], 'items' => [
            $item(1, ['words' => 'The bench. [Write something about the finish here] (bench) ' . str_repeat('x ', 80)]),
            $item(2, ['words' => '[add_to_cart id="4"] [contact-form-7 id="5"] ' . str_repeat('y ', 80)]),
        ]]);
        $h->assertSame(['product/1/content'], $found['placeholder_words']['refs']);
    });
    $h->run('CHECKS: BLOCKS ARE NOT NOTHING, AN ORDINARY SPANISH WORD IS NO PLACEHOLDER', function (Harness $h) use ($item): void {
        $found = Checks::run(['others' => [], 'items' => [
            $item(1, ['words' => '', 'length' => 0, 'shows' => true]),
            $item(2, ['words' => 'Abierto todo el día. ' . str_repeat('x ', 80)]),
            $item(3, ['words' => 'TODO: the sizes. ' . str_repeat('y ', 80)]),
        ]]);
        $h->assertSame([], $found['no_words']['refs']);
        $h->assertSame(['product/3/content'], $found['placeholder_words']['refs']);
    });
    $h->run('CHECKS: A PAGE CALLED SHOP IS A PAGE, AND WHAT IS OUTSIDE THE SITE\'S FOLDER IS NOT CALLED DEAD', function (Harness $h) use ($item): void {
        $found = Checks::run(['others' => [], 'left_out' => true, 'home' => 'https://site.example/wp/', 'items' => [
            $item(1, ['words' => '', 'length' => 0, 'url' => 'https://site.example/wp/about/shop/'], 'page'),
            $item(2, ['links' => ['/contact', '/wp/nowhere/'], 'url' => 'https://site.example/wp/two/']),
            $item(3, ['links' => ['/contact'], 'url' => 'https://site.example/wp/three/']),
        ]]);
        $h->assertSame(['page/1/content'], $found['no_words']['refs']);
        $h->assertSame(['product/2/content'], $found['broken_links']['refs']);
    });
};
