<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * An Undo takes a function, a class, a constant or a CSS variable away. Another file that has come
 * to use it since would stop working, so the Undo reads what each of them really uses.
 */
return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';
    [$one, $two] = [$theme . 'one.php', $theme . 'two.php'];
    $brings = "<?php\necho 1;\nfunction demo_vat() { return 2; }\nconst DEMO_RATE = 2;\nclass Demo { function add() {} }\n";
    $make = static function (Harness $h): array {
        $f = F::make($h);

        return [
            $f['site'] . '/',
            static function (array $files) use ($f): int {
                $id = F::waiting($f, $f['owner'], $files);
                $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id, 'files' => []]);

                return $id;
            },
            static fn (int $id): array => $f['verb']('change.undo_check', $f['owner']['auth'] + ['change_id' => $id]),
            static fn (int $id): string => F::refusalOf(fn () => $f['verb']('change.revert', $f['owner']['auth'] + ['change_id' => $id])),
        ];
    };

    $h->run('A FILE OF THE CHANGE ITSELF, edited since: Undo stops when that edit uses what would go, and keeps the edit when it does not', function (Harness $h) use ($make, $one, $two): void {
        [$site, $publish, $check, $undo] = $make($h);
        $gap = str_repeat("// nothing\n", 6);

        // The change touched both files, and the later edit is on other lines of the second one.
        $start = [$one => "<?php\necho 1;\n", $two => "<?php\necho 2;\n" . $gap . "echo 3;\n"];
        $both = [$one => "<?php\necho 1;\nfunction demo_vat() { return 2; }\n", $two => "<?php\necho 20;\n" . $gap . "echo 3;\n"];
        $publish($start);
        $first = $publish($both);
        $h->writeFile($site . $two, $uses = "<?php\necho 20;\n" . $gap . "echo demo_vat();\n");
        $h->assertSame([false, 'used'], [$check($first)['can_undo'], array_column($check($first)['files'], 'state', 'path')[$one]]);
        $h->assertContains('two.php uses demo_vat', $undo($first));
        $h->assertSame([$both[$one], $uses], [file_get_contents($site . $one), file_get_contents($site . $two)], 'Nothing is written.');

        // An edit there that does not use it stays, and the change goes back.
        $h->writeFile($site . $two, "<?php\necho 20;\n" . $gap . "echo 30;\n");
        $h->assertSame('', $undo($first));
        $h->assertSame("<?php\necho 2;\n" . $gap . "echo 30;\n", file_get_contents($site . $two));
    });

    $h->run('A USE IS A USE: not a comment, a sentence or a method of that name; also one after a minus, or whose guard was taken away', function (Harness $h) use ($make, $one, $two, $brings): void {
        [$site, $publish, $check, $undo] = $make($h);

        // What the file held when the change went in, what it holds now, and whether Undo stops.
        foreach (
            [
            'a comment is no use' => ["<?php\n// demo_vat comes later\necho 2;\n", "<?php\n// demo_vat comes later\necho demo_vat();\n", true],
            'only a comment' => ["<?php\necho 2;\n", "<?php\n// demo_vat, DEMO_RATE\necho 2;\n", false],
            'words a visitor reads' => ["<?php\necho 2;\n", "<?php\necho 'The Demo shop';\n?>\n<p>Demo</p>\n", false],
            'a method of that name' => ["<?php\necho 2;\n", "<?php\n\$a->demo_vat();\nShop::demo_vat();\n", false],
            'a guard taken away' => ["<?php\nif (function_exists('demo_vat')) {\necho demo_vat();\n}\n", "<?php\necho demo_vat();\n", true],
            'after a minus' => ["<?php\necho 2;\n", "<?php\necho \$total-demo_vat();\n", true],
            'a constant after a minus' => ["<?php\necho 2;\n", "<?php\necho \$x-DEMO_RATE;\n", true],
            'a constant before a minus' => ["<?php\necho 2;\n", "<?php\necho DEMO_RATE-1;\n", true],
            'a class by its full name' => ["<?php\necho 2;\n", "<?php\nnew \\Demo();\n", true],
            'by another name' => ["<?php\necho 2;\n", "<?php\nuse function demo_vat as vat;\necho vat();\n", true],
            'a function of its own with that name' => ["<?php\necho 2;\n", "<?php\nclass Other { function demo_vat() {} }\n", false],
            'a call that stood in a comment' => ["<?php\n/*\necho demo_vat();\n*/\n", "<?php\necho demo_vat();\n", true],
            'the old line endings of a Mac' => ["<?php\recho 2;\r", "<?php\recho 2;\recho demo_vat();\r", true],
            'a class in quotes' => ["<?php\necho 2;\n", "<?php\nadd_action('init', 'Demo::add');\n", true],
            ] as $what => [$had, $now, $stops]
        ) {
            $publish([$one => "<?php\necho 1; // " . $what . "\n", $two => $had . '// ' . $what . "\n"]);
            $first = $publish([$one => $brings]);
            $h->writeFile($site . $two, $now);
            $h->assertSame(!$stops, $check($first)['can_undo'], $what);
            $h->assertSame($stops, $undo($first) !== '', $what);
        }
    });

    $h->run('A style sheet and a page without PHP cannot use what PHP brings; a page with PHP can', function (Harness $h) use ($make, $theme, $one, $brings): void {
        [$site, $publish, $check, $undo] = $make($h);
        [$sheet, $page] = [$theme . 'three.css', $theme . 'three.html'];
        $publish([$one => "<?php\necho 1;\n", $sheet => "a { top: 0; }\n", $page => "<p>Hi</p>\n"]);
        $first = $publish([$one => $brings]);
        $h->writeFile($site . $sheet, ".demo { top: 1px; }\n");
        $h->writeFile($site . $page, "<p class=\"demo\">Demo</p>\n");
        $h->assertTrue($check($first)['can_undo']);
        $h->writeFile($site . $page, "<p><?php echo demo_vat(); ?></p>\n");
        $h->assertContains('three.html uses demo_vat', $undo($first));
    });

    $h->run('NO FILE IS TOO BIG AND NONE COMES TOO LATE in the list to be looked at', function (Harness $h) use ($make, $theme, $one, $brings): void {
        [$site, $publish, $check, $undo] = $make($h);
        $publish([$one => "<?php\necho 1;\n"]);
        $first = $publish([$one => $brings]);
        $big = static fn (string $end): string => "<?php\n" . str_repeat('// ' . str_repeat('x', 200) . "\n", 11000) . $end;
        $h->writeFile($site . $theme . 'big.php', $big("echo demo_vat();\n"));
        $h->assertContains('big.php uses demo_vat', $undo($first));
        unlink($site . $theme . 'big.php');

        // One that cannot be read may use it too.
        $h->writeFile($site . $theme . 'closed.php', "<?php\necho 1;\n");
        $windows = PHP_OS_FAMILY === 'Windows';
        $closed = escapeshellarg($site . $theme . 'closed.php');
        exec($windows ? 'icacls ' . $closed . ' /deny *S-1-1-0:(R)' : 'chmod 000 ' . $closed);

        if (@file_get_contents($site . $theme . 'closed.php') === false) {
            $h->assertContains('closed.php cannot be read', $undo($first));
        }

        exec($windows ? 'icacls ' . $closed . ' /remove:d *S-1-1-0' : 'chmod 644 ' . $closed);
        unlink($site . $theme . 'closed.php');

        for ($i = 0; $i < 3100; $i++) {
            $h->writeFile($site . $theme . 'many/a' . $i . '.php', "<?php\n");
        }

        $h->writeFile($site . $theme . 'many/z.php', "<?php\necho demo_vat();\n");
        $h->assertContains('z.php uses demo_vat', $undo($first));
        unlink($site . $theme . 'many/z.php');
        $h->assertSame('', $undo($first));
    });
};
