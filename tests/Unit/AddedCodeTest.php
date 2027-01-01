<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * A draft whose new code no preview can run shows the lines it adds, as text, and where. The
 * drawer's own function is cut out of app.js and run with Node, when this computer has it.
 */

return static function (Harness $h): void {
    $h->run('ADDED CODE: THE CARD SHOWS THE LINES A DRAFT WILL ADD, AS TEXT, AND WHERE', function (Harness $h): void {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/app.js');

        if (preg_match('~^    function addedCode\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
            throw new RuntimeException('app.js has no function addedCode');
        }

        $diff = static fn (string $path, string $unified): array => ['path' => $path, 'operation' => 'modify', 'is_binary' => false, 'unified' => $unified];
        $tag = '<script async src="https://stats.example.test/tag.js"></script>';
        $cases = [
            // One line added to a file every page uses, beside lines that stay and one that goes, and a stylesheet.
            [[$diff('wp-content/themes/x/functions.php', "--- a/f\n+++ b/f\n@@ -1,2 +1,3 @@\n <?php\n-old();\n+\n+echo '{$tag}';\n+"), $diff('style.css', "@@ -1 +1,2 @@\n a{}\n+b{}")],
                [['kind' => 'impact', 'path' => 'wp-content/themes/x/functions.php']]],
            // A long addition to one page is cut short, and the rest is named.
            [[$diff('contact.php', "@@ -1 +1,21 @@\n" . implode("\n", array_map(static fn (int $n): string => "+line$n", range(1, 20))))], []],
            // Nothing added to any file that runs: no block.
            [[$diff('style.css', "@@ -1 +1,2 @@\n+b{}")], []],
            // A second file is named though its lines no longer fit.
            [[$diff('contact.php', "@@ -1 +1,13 @@\n" . implode("\n", array_fill(0, 12, '+x'))), $diff('inc/footer.php', "@@ -1 +1,2 @@\n+y")], [['kind' => 'impact', 'path' => 'inc/footer.php']]],
        ];
        // Text is all that is ever put in: the stand-in has no other way in.
        $code = 'function el(tag, cls, text) { return { tag: tag, words: text || "", kids: [], appendChild: function (k) { this.kids.push(k); } }; }'
            . "\n" . $found[0]
            . "\nfunction read(n, out) { if (n.words) { out.push(n.words); } n.kids.forEach(function (k) { read(k, out); }); return out; }"
            . 'process.stdout.write(JSON.stringify(' . json_encode($cases) . '.map(function (c) { var box = addedCode(c[0], c[1]); return box ? read(box, []) : null; })));';
        if (!Harness::hasNode()) {
            return;
        }

        $process = @proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return;
        }

        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('node: ' . $error);
        }

        $said = (array) json_decode($out, true);
        $h->assertSame(['What will be added', 'Every page, in functions.php', "echo '{$tag}';"], $said[0]);
        $h->assertSame(['What will be added', 'In contact.php', implode("\n", array_map(static fn (int $n): string => "line$n", range(1, 12))), '8 more lines are under “The code” below.'], $said[1]);
        $h->assertSame(null, $said[2]);
        $h->assertSame(['In contact.php', implode("\n", array_fill(0, 12, 'x')), 'Every page, in footer.php', '1 more line is under “The code” below.'], array_slice($said[3], 1));
    });
};
