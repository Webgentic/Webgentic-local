<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/*
 * An old copyright year is never changed from the files alone: code cannot say which year a visitor
 * reads. Every way it is written answers "unsure" with the reason, and makes no draft.
 */
return static function (Harness $h): void {
    // A site whose template files are given, and a call of the fix as the report makes it.
    $site = static function (Harness $h, array $files, string $cms = 'plainphp', string $theme = 'demo', ?array $kept = []): array {
        $made = $h->makeApp(['site_url' => 'https://site.example'], $cms);
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $root = $made['site'] . ($cms === 'wordpress' ? '/wp-content/themes/' . $theme : '');

        foreach ($files as $path => $bytes) {
            $h->writeFile($root . '/' . $path, $bytes);
        }

        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());
        $handler = $app->handler();
        // What WordPress keeps in its database, or null when it does not answer.
        $handler->useContentTransport(static function (string $url, string $body, array $headers) use ($kept): array {
            $asked = json_decode($body, true);

            return $kept === null ? ['status' => 500, 'body' => ''] : ['status' => 200, 'body' => (string) json_encode(
                $asked['op'] === 'find' ? ['ok' => true, 'items' => $kept] : ['ok' => true, 'item' => $kept[0] ?? null]
            )];
        });
        $client = new DirectClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'year'])['id'];
        $fix = static fn (string $find, string $replace, string $after = 'Harbour View'): array => $client->call('change.text_fix', $auth + [
            'conversation_id' => $conversation, 'find' => $find, 'replace' => $replace, 'after' => $after, 'certain' => true,
        ]);
        $count = static fn (): int => (int) $app->database()->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];

        return compact('app', 'client', 'auth', 'root', 'fix', 'count');
    };
    $theme = ['style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n"];

    $h->run('YEAR FIX: a plain footer is not certain from its file either: no draft, and the file stays', function (Harness $h) use ($site, $theme): void {
        $ways = [
            "<p>\u{00A9} 2025 Harbour View</p>\n" => ["\u{00A9} 2025", "\u{00A9} 2026", "<p>\u{00A9} 2026 Harbour View</p>\n"],
            "<p>&copy; 2025 Harbour View. Winner 2025.</p>\n" => ["\u{00A9} 2025", "\u{00A9} 2026", "<p>&copy; 2026 Harbour View. Winner 2025.</p>\n", 'Harbour View. Winner 2025.'],
            "<p>&#169;&nbsp;2025 <b>Harbour View</b></p>\n" => ["\u{00A9} 2025", "\u{00A9} 2026", "<p>&#169;&nbsp;2026 <b>Harbour View</b></p>\n"],
            "<p>&copy; 2019&ndash;2025 Harbour View. <?php echo \$more; ?></p>\n" => ["\u{00A9} 2019\u{2013}2025", "\u{00A9} 2019\u{2013}2026", "<p>&copy; 2019&ndash;2026 Harbour View. <?php echo \$more; ?></p>\n"],
            "<p>&#xA9; 2025 Harbour View</p>\n" => ["\u{00A9} 2025", "\u{00A9} 2026", "<p>&#xA9; 2026 Harbour View</p>\n"],
            "<p>Copyright 2019-2025 Harbour View</p>\n" => ['Copyright 2019-2025', 'Copyright 2019-2026', "<p>Copyright 2019-2026 Harbour View</p>\n"],
        ];

        foreach ($ways as $before => $way) {
            [$find, $replace, $after] = $way;
            $s = $site($h, $theme + ['footer.php' => $before], 'wordpress');
            $made = $s['fix']($find, $replace, $way[3] ?? 'Harbour View');
            $h->assertSame('unsure', $made['status'], $before);
            $h->assertTrue(($made['message'] ?? '') !== '', 'The reason is given.');
            $h->assertSame(0, $s['count'](), 'No draft is made.');
            $h->assertSame($before, (string) file_get_contents($s['root'] . '/footer.php'));
        }
    });

    $h->run('YEAR FIX: not certain, so nothing is made and the reason is given', function (Harness $h) use ($site, $theme): void {
        $year = ["\u{00A9} 2025", "\u{00A9} 2026"];
        $unsure = [
            'in 2 places' => ['footer.php' => "<p>\u{00A9} 2025 Harbour View</p>\n", 'page.php' => "<p>&copy; 2025 Harbour View</p>\n"],
            'another name' => ['single.php' => "<p>Photo \u{00A9} 2025 Acme Pictures</p>\n"],
            'not written' => ['footer.php' => "<p>&copy; <?php echo date('Y'); ?> Harbour View</p>\n<p>Winner 2025</p>\n"],
        ];

        foreach ($unsure as $words => $files) {
            $s = $site($h, $theme + $files, 'wordpress');
            $result = $s['fix'](...$year);
            $h->assertSame('unsure', $result['status'], $words);
            $h->assertSame(0, $s['count'](), 'No draft is made.');
        }

        // The same letters at the start of a short range elsewhere: no draft, and neither is touched.
        $s = $site($h, $theme + ['footer.php' => "<p>\u{00A9} 2025 Harbour View</p>\n<p>\u{00A9} 2025-26 Harbour View</p>\n"], 'wordpress');
        $h->assertTrue($s['fix'](...$year)['status'] !== 'made');
        $h->assertSame(0, $s['count']());

        // A range, a longer number and a comment are not this year.
        foreach (["<p>\u{00A9} 2025-26 Harbour View</p>\n", "<p>\u{00A9} 20250 Harbour View</p>\n", "<?php /* \u{00A9} 2025 */ ?>\n"] as $other) {
            $s = $site($h, $theme + ['footer.php' => $other], 'wordpress');
            $h->assertSame('unsure', $s['fix'](...$year)['status'], $other);
            $h->assertSame(0, $s['count']());
        }
    });

    $h->run('YEAR FIX: a place no visitor reads is never certain, whatever name is in it', function (Harness $h) use ($site, $theme): void {
        $c = "\u{00A9}";
        $places = [
            'footer.php' => [
                "<!-- $c 2025 Harbour View -->\n<p>Hello</p>\n",
                "<?php /* $c 2025 Harbour View */ ?>\n<p>Hello</p>\n",
                "<?php\n// $c 2025 Harbour View\n",
                "<meta name=\"copyright\" content=\"$c 2025 Harbour View\">\n",
                "<img src=\"a.png\" alt=\"Photo $c 2025 Harbour View\">\n",
                "<a title='a > b' data-x=\"$c 2025 Harbour View\">x</a>\n",
                "<script>var t = '<p>$c 2025 Harbour View</p>';</script>\n",
                "<style>/* $c 2025 Harbour View */</style>\n",
                "<title>$c 2025 Harbour View</title>\n",
                "<template><p>$c 2025 Harbour View</p></template>\n",
                "<?php echo get_theme_mod('footer_text', '$c 2025 Harbour View'); ?>\n",
                "<p>$c <span>2025</span> Harbour View</p>\n",
                "<p>$c 2025 <?php echo \$name; ?></p>\n",
                // A theme's default words, hidden by a saved setting or by the widgets.
                "<?php if (get_theme_mod('footer_text')) { echo get_theme_mod('footer_text'); } else { ?>\n<p>$c 2025 Harbour View</p>\n<?php } ?>\n",
                "<?php if (is_active_sidebar('footer')) : dynamic_sidebar('footer'); else : ?>\n<p>$c 2025 Harbour View</p>\n<?php endif; ?>\n",
                "<?php if (false) { ?><p>$c 2025 Harbour View</p><?php } ?>\n",
                "<?php function unused_footer() { ?><p>$c 2025 Harbour View</p><?php } ?>\n",
                "<?php __halt_compiler(); ?><p>$c 2025 Harbour View</p>\n",
                "<div hidden><p>$c 2025 Harbour View</p></div>\n",
            ],
            'readme.md' => ["$c 2025 Harbour View\n"],
            'readme.html' => ["<p>$c 2025 Harbour View</p>\n"],
            'app.js' => ["/*! $c 2025 Harbour View */\n"],
            'patterns/footer.php' => ["<p>$c 2025 Harbour View</p>\n"],
            'footer.twig' => ["{# <p>$c 2025 Harbour View</p> #}\n", "<p>{{ text|default('$c 2025 Harbour View') }}</p>\n"],
        ];

        foreach ($places as $path => $all) {
            foreach ($all as $bytes) {
                $s = $site($h, $theme + [$path => $bytes], 'wordpress');
                $h->assertSame('unsure', $s['fix']("$c 2025", "$c 2026")['status'], $path . ': ' . $bytes);
                $h->assertSame(0, $s['count'](), 'No draft is made.');
            }
        }
    });

    $h->run('YEAR FIX: what WordPress keeps is counted beside the files', function (Harness $h) use ($site, $theme): void {
        $c = "\u{00A9}";
        $item = static fn (string $value, string $builder = ''): array => ['ref' => 'wp_template_part/30/content', 'type' => 'wp_template_part', 'id' => 30,
            'field' => 'content', 'title' => 'Footer', 'url' => '', 'builder' => $builder, 'value' => $value];
        $file = ['parts/footer.html' => "<p>$c 2025 Harbour View</p>\n"];
        $hello = ['parts/footer.html' => "<p>Hello</p>\n"];
        $cases = [
            'the same footer in both' => [$file, [$item("<p>$c 2025 Harbour View</p>")], 'unsure'],
            'the mark as an entity' => [$file, [$item('<p>&copy; 2025 Harbour View</p>')], 'unsure'],
            'a tag between' => [$file, [$item("<p>$c <strong>2025</strong> Harbour View</p>")], 'unsure'],
            'a page builder' => [$file, [$item("<p>$c 2025 Harbour View</p>", 'Elementor')], 'unsure'],
            'no answer' => [$file, null, 'unsure'],
            'kept, another name' => [$hello, [$item("<p>$c 2025 Acme Pictures</p>")], 'unsure'],
            'kept, a block setting' => [$hello, [$item("<!-- wp:x {\"t\":\"$c 2025 Harbour View\"} -->")], 'unsure'],
            'kept only' => [$hello, [$item("<p>$c 2025 Harbour View</p>")], 'unsure'],
            'the file only' => [$file, [$item('<p>Open since 2025</p>')], 'unsure'],
        ];

        foreach ($cases as $words => [$files, $kept, $status]) {
            $s = $site($h, $theme + $files, 'wordpress', 'demo', $kept);
            $result = $s['fix']("$c 2025", "$c 2026");
            $h->assertSame($status, $result['status'], $words . ' ' . ($result['message'] ?? ''));
            $h->assertSame(0, $s['count'](), $words);
        }

        // A site with no CMS: its file cannot say it either.
        $h->assertSame('unsure', $site($h, ['footer.php' => "<p>$c 2025 Harbour View</p>\n"])['fix']("$c 2025", "$c 2026")['status']);
    });

    $h->run('YEAR FIX: a theme that gets updates is not changed by one press', function (Harness $h) use ($site, $theme): void {
        $s = $site($h, $theme + ['footer.php' => "<p>\u{00A9} 2025 Harbour View</p>\n"], 'wordpress', 'twentytwentyfive');
        $result = $s['fix']("\u{00A9} 2025", "\u{00A9} 2026");
        $h->assertSame('unsure', $result['status']);
        $h->assertSame(0, $s['count']());
    });
};
