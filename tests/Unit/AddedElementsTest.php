<?php

declare(strict_types=1);

use Webgentic\Local\Change\AddedCode;
use Webgentic\Local\Tests\Harness;

/** Which elements a change adds to pages, and when a page a visitor gets has them. */

return static function (Harness $h): void {
    $tag = '<script async src="https://stats.example.test/tag.js" data-site="WG-1"></script>';
    $theme = "<?php\nfunction demo_setup() {}\n";
    $of = static fn (?string $after, ?string $before = null, string $path = 'functions.php'): array => AddedCode::of([['path' => $path, 'before' => $before, 'after' => $after]]);
    $on = static fn (array $code, string $page): bool => $code['elements'] !== []
        && array_filter($code['elements'], static fn (array $e): bool => !AddedCode::on($e, AddedCode::elements($page))) === [];

    $h->run('ADDED ELEMENTS: read from what code prints: a hook, an echo, a heredoc', function (Harness $h) use ($tag, $theme, $of): void {
        $ways = [
            "add_action( 'wp_head', function () {\n    ?>\n    {$tag}\n    <?php\n}, 20 );\n",
            "add_action('wp_footer', static function (): void {\n    echo '{$tag}' . \"\\n\";\n});\n",
            "add_action('wp_head', function () {\n    echo <<<HTML\n{$tag}\nHTML;\n});\n",
        ];

        foreach ($ways as $way) {
            $code = $of($theme . $way, $theme);
            $h->assertSame(1, count($code['elements']), $way);
            $h->assertSame(['async' => '', 'data-site' => 'WG-1', 'src' => 'https://stats.example.test/tag.js'], $code['elements'][0]['attrs']);
            $h->assertFalse($code['unreadable'], $way);
        }

        $h->assertTrue($of($theme . $ways[0], $theme)['alone']);
        $h->assertTrue($of($theme . $ways[1], $theme)['alone']);
    });

    $h->run('ADDED ELEMENTS: what was there before is not added, and a comment adds nothing', function (Harness $h) use ($tag, $of): void {
        $h->assertSame([], $of("<head>\n{$tag}<title>B</title>\n</head>", "<head>\n{$tag}<title>A</title>\n</head>", 'header.php')['elements']);
        $h->assertSame([], $of("<?php\n// echo '{$tag}';\n/* {$tag} */\n?><!-- {$tag} -->", "<?php\n")['elements']);
        $six = implode('', array_map(static fn (int $i): string => "<meta name=\"m{$i}\" content=\"1\">", range(1, 30)));
        $h->assertSame(30, count($of($six, '', 'head.html')['elements']), 'None is left out.');
    });

    $h->run('ADDED ELEMENTS: a script whose own text is wrapped in comment marks is still read', function (Harness $h) use ($of, $on): void {
        $old = "<script>\n<!--\n  counter('G-1');\n//-->\n</script>";
        $code = $of($old, '', 'a.html');
        $h->assertSame(1, count($code['elements']));
        $h->assertTrue($on($code, "<html><body>{$old}</body></html>"));
    });

    $h->run('ADDED ELEMENTS: code that cannot be read whole says so', function (Harness $h) use ($theme, $of): void {
        foreach (
            [
            "echo '<script async src=\"' . \$url . '\"></script>';",
            "?><meta name=\"description\" content=\"<?php echo \$words; ?>\"><?php",
            "echo \"<meta name=\\\"a\\\" content=\\\"{\$words}\\\">\";",
            "?><script>var a = <?php echo 1; ?>;</script><?php",
            "wp_enqueue_script('tag', 'https://stats.example.test/tag.js');",
            ] as $line
        ) {
            $code = $of($theme . $line . "\n", $theme);
            $h->assertTrue($code['unreadable'], $line);
            $h->assertSame([], $code['elements'], $line);
        }
    });

    $h->run('ADDED ELEMENTS: a page has an element only when name, attributes and text are together on a real one', function (Harness $h) use ($tag, $of, $on): void {
        $code = $of($tag, '', 'a.html');
        $h->assertTrue($on($code, "<html><head><script data-site='WG-1' id=\"x\" src = \"https://stats.example.test/tag.js\" async=\"async\"></script></head><body></body></html>"));

        foreach (
            [
            "<!-- {$tag} -->",
            "<template>{$tag}</template>",
            '<p>' . htmlspecialchars($tag) . '</p>',
            '<div data-site="WG-1" src="https://stats.example.test/tag.js"></div>',
            '<script async src="https://stats.example.test/tag.js"></script><script data-site="WG-1"></script>',
            '<script type="text/plain" async src="https://stats.example.test/tag.js" data-site="WG-1"></script>',
            ] as $page
        ) {
            $h->assertFalse($on($code, '<html><body>' . $page . '</body></html>'), $page);
        }

        $meta = $of('<meta name="robots" content="noindex">', '', 'a.html');
        $h->assertFalse($on($meta, '<html><head><meta name="author" content="noindex"></head></html>'));

        $inline = $of("<script>\n  gtag('config',  'G-1');\n</script>", '', 'a.html');
        $h->assertTrue($on($inline, "<html><body><script>gtag('config', 'G-1');</script></body></html>"));
        $h->assertFalse($on($inline, "<html><body><script>gtag('config', 'G-2');</script></body></html>"));

        $none = '<noscript><iframe src="https://stats.example.test/ns" height="0"></iframe></noscript>';
        $frame = $of($none, '', 'a.html');
        $h->assertSame(1, count($frame['elements']));
        $h->assertTrue($on($frame, "<html><head>{$none}<title>A</title></head><body></body></html>"), 'In the head.');
        $h->assertTrue($on($frame, "<html><body>{$none}</body></html>"), 'In the body.');
        $h->assertFalse($on($frame, '<html><body><noscript><iframe src="https://stats.example.test/other" height="0"></iframe></noscript></body></html>'));
    });

    $h->run('ADDED ELEMENTS: anything beside the elements and what prints them is more than adding them', function (Harness $h) use ($tag, $theme, $of): void {
        $hook = "add_action('wp_head', function () { echo '{$tag}'; });\n";
        $h->assertTrue($of($theme . $hook, $theme)['alone']);
        $h->assertFalse($of($theme . $hook . "remove_action('wp_head', 'wp_generator');\n", $theme)['alone']);
        $h->assertFalse($of($theme . $hook . "add_action('init', function () { die(); });\n", $theme)['alone']);
        $h->assertFalse($of("<?php\n" . $hook, $theme)['alone'], 'A line was taken away.');
        $h->assertFalse($of("<p>Hello</p>\n{$tag}\n", "\n", 'a.html')['alone']);
        $h->assertFalse(AddedCode::of([
            ['path' => 'a.html', 'before' => '', 'after' => $tag],
            ['path' => 'style.css', 'before' => '', 'after' => 'h1{color:teal}'],
        ])['alone']);
    });

    $h->run('ADDED ELEMENTS: a very long page is read in a time that grows with its length, not with its square', function (Harness $h): void {
        $page = '<html><body>' . str_repeat('<p><b>x</b></p>', 10000) . '<meta name="a" content="b"></body></html>';
        $from = microtime(true);
        $found = AddedCode::elements($page);
        $h->assertSame(1, count($found));
        $h->assertTrue(microtime(true) - $from < 1.5, 'Read in ' . round(microtime(true) - $from, 1) . ' s.');
    });
};
