<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\UnifiedDiff;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    /** Number the lines "line 1" to "line N" so offsets are easy to read. */
    $lines = static function (int $count, string $eol = "\n"): string {
        $out = '';
        for ($i = 1; $i <= $count; $i++) {
            $out .= 'line ' . $i . $eol;
        }

        return $out;
    };

    $h->run('a git patch with two hunks changes both places', function (Harness $h) use ($lines): void {
        $patch = "diff --git a/a.txt b/a.txt\nindex 111..222 100644\n--- a/a.txt\n+++ b/a.txt\n"
            . "@@ -1,3 +1,3 @@\n line 1\n-line 2\n+LINE TWO\n line 3\n"
            . "@@ -18,3 +18,4 @@\n line 18\n line 19\n+extra\n line 20\n";

        $files = UnifiedDiff::parse($patch);

        $h->assertCount(1, $files);
        $h->assertSame('a.txt', $files[0]['path']);
        $h->assertSame('modify', $files[0]['operation']);
        $h->assertCount(2, $files[0]['hunks']);
        $h->assertSame([' ', 'line 1'], $files[0]['hunks'][0]['lines'][0]);

        $expected = str_replace(["line 2\n"], ["LINE TWO\n"], $lines(20));
        $expected = str_replace("line 19\n", "line 19\nextra\n", $expected);
        $h->assertSame($expected, UnifiedDiff::apply($lines(20), $files[0]));
    });

    $h->run('a new file is created from its plus lines', function (Harness $h): void {
        $patch = "diff --git a/new.txt b/new.txt\nnew file mode 100644\nindex 0000000..abc1234\n--- /dev/null\n+++ b/new.txt\n@@ -0,0 +1,2 @@\n+one\n+two\n";

        $files = UnifiedDiff::parse($patch);

        $h->assertSame('add', $files[0]['operation']);
        $h->assertSame('new.txt', $files[0]['path']);
        $h->assertSame("one\ntwo\n", UnifiedDiff::apply(null, $files[0]));
        $h->assertThrows(fn() => UnifiedDiff::apply('x', $files[0]), 'new.txt already exists');
    });

    $h->run('a file is deleted when its lines match the whole original', function (Harness $h): void {
        $patch = "diff --git a/old.txt b/old.txt\ndeleted file mode 100644\n--- a/old.txt\n+++ /dev/null\n@@ -1,2 +0,0 @@\n-one\n-two\n";

        $files = UnifiedDiff::parse($patch);

        $h->assertSame('delete', $files[0]['operation']);
        $h->assertSame(null, UnifiedDiff::apply("one\ntwo\n", $files[0]));
        $h->assertThrows(fn() => UnifiedDiff::apply("one\ntwo\nthree\n", $files[0]), 'old.txt');
        $h->assertThrows(fn() => UnifiedDiff::apply("one\nTWO\n", $files[0]), 'old.txt');
    });

    $h->run('plain diff -u with timestamps is read and the paths are kept whole', function (Harness $h): void {
        $patch = "--- src/a.txt\t2026-01-01 10:00:00.000000000 +0000\n+++ src/a.txt\t2026-01-02 10:00:00.000000000 +0000\n"
            . "@@ -1,2 +1,2 @@\n one\n-two\n+TWO\n";

        $files = UnifiedDiff::parse($patch);

        $h->assertSame('src/a.txt', $files[0]['path']);
        $h->assertSame("one\nTWO\n", UnifiedDiff::apply("one\ntwo\n", $files[0]));
    });

    $h->run('a hunk is found when the file has five extra lines above it', function (Harness $h) use ($lines): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -2,3 +2,3 @@\n line 2\n-line 3\n+THREE\n line 4\n";
        $files = UnifiedDiff::parse($patch);

        $original = "x1\nx2\nx3\nx4\nx5\n" . $lines(6);
        $expected = "x1\nx2\nx3\nx4\nx5\n" . str_replace("line 3\n", "THREE\n", $lines(6));

        $h->assertSame($expected, UnifiedDiff::apply($original, $files[0]));
    });

    $h->run('a hunk more than 100 lines away is refused, and the message names the line', function (Harness $h) use ($lines): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -1,3 +1,3 @@\n line 1\n-line 2\n+TWO\n line 3\n";
        $files = UnifiedDiff::parse($patch);

        $original = str_repeat("pad\n", 150) . $lines(3);

        $e = $h->assertThrows(fn() => UnifiedDiff::apply($original, $files[0]), 'a.txt: the part at line 1 does not match');
        $h->assertTrue($e instanceof \RuntimeException);
    });

    $h->run('later hunks keep the offset found for earlier ones', function (Harness $h) use ($lines): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -2,3 +2,3 @@\n line 2\n-line 3\n+THREE\n line 4\n"
            . "@@ -10,3 +10,3 @@\n line 10\n-line 11\n+ELEVEN\n line 12\n";
        $files = UnifiedDiff::parse($patch);

        $original = "a\nb\nc\n" . $lines(14);
        $result = (string) UnifiedDiff::apply($original, $files[0]);

        $h->assertContains("line 2\nTHREE\nline 4\n", $result);
        $h->assertContains("line 10\nELEVEN\nline 12\n", $result);
    });

    $h->run('a CRLF original stays CRLF, and added lines get CRLF too', function (Harness $h) use ($lines): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -1,3 +1,4 @@\n line 1\n-line 2\n+TWO\n+TWO AND A HALF\n line 3\n";
        $files = UnifiedDiff::parse($patch);

        $result = UnifiedDiff::apply($lines(3, "\r\n"), $files[0]);

        $h->assertSame("line 1\r\nTWO\r\nTWO AND A HALF\r\nline 3\r\n", $result);
    });

    $h->run('a patch that itself has CRLF line endings is accepted', function (Harness $h): void {
        $patch = "diff --git a/a.txt b/a.txt\r\n--- a/a.txt\r\n+++ b/a.txt\r\n@@ -1,2 +1,2 @@\r\n one\r\n-two\r\n+TWO\r\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertSame('a.txt', $files[0]['path']);
        $h->assertSame([' ', 'one'], $files[0]['hunks'][0]['lines'][0]);
        $h->assertSame("one\nTWO\n", UnifiedDiff::apply("one\ntwo\n", $files[0]));
    });

    $h->run('no newline at the end of the old side is matched and kept off the new side', function (Harness $h): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -1,2 +1,2 @@\n one\n-two\n\\ No newline at end of file\n+TWO\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertFalse($files[0]['old_eof_newline']);
        $h->assertTrue($files[0]['new_eof_newline']);
        $h->assertSame("one\nTWO\n", UnifiedDiff::apply("one\ntwo", $files[0]));
        $h->assertThrows(fn() => UnifiedDiff::apply("one\ntwo\n", $files[0]), 'a.txt');
    });

    $h->run('no newline at the end of the new side is written out', function (Harness $h): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -1,2 +1,2 @@\n one\n-two\n+TWO\n\\ No newline at end of file\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertTrue($files[0]['old_eof_newline']);
        $h->assertFalse($files[0]['new_eof_newline']);
        $h->assertSame("one\nTWO", UnifiedDiff::apply("one\ntwo\n", $files[0]));
    });

    $h->run('a context line that is also unchanged but has no newline on both sides', function (Harness $h): void {
        $patch = "--- a/a.txt\n+++ b/a.txt\n@@ -1,2 +1,2 @@\n-one\n+ONE\n two\n\\ No newline at end of file\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertFalse($files[0]['old_eof_newline']);
        $h->assertFalse($files[0]['new_eof_newline']);
        $h->assertSame("ONE\ntwo", UnifiedDiff::apply("one\ntwo", $files[0]));
    });

    $h->run('text before and between sections is ignored', function (Harness $h): void {
        $patch = "From: someone@example.com\nSubject: [PATCH] tweak\n\nA note about the change.\n---\n a.txt | 2 +-\n\n"
            . "diff --git a/a.txt b/a.txt\nindex 1..2 100644\n--- a/a.txt\n+++ b/a.txt\n@@ -1 +1 @@\n-one\n+ONE\n"
            . "some words between files\n"
            . "diff --git a/b.txt b/b.txt\n--- a/b.txt\n+++ b/b.txt\n@@ -1 +1 @@\n-two\n+TWO\n-- \n2.40.0\n";

        $files = UnifiedDiff::parse($patch);

        $h->assertCount(2, $files);
        $h->assertSame('b.txt', $files[1]['path']);
        $h->assertSame("ONE\n", UnifiedDiff::apply("one\n", $files[0]));
        $h->assertSame("TWO\n", UnifiedDiff::apply("two\n", $files[1]));
    });

    $h->run('a removed line that starts with two dashes is not mistaken for a header', function (Harness $h): void {
        $patch = "--- a/a.sql\n+++ b/a.sql\n@@ -1,2 +1,2 @@\n--- a comment\n+-- a new comment\n select 1;\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertCount(1, $files);
        $h->assertSame("-- a new comment\nselect 1;\n", UnifiedDiff::apply("-- a comment\nselect 1;\n", $files[0]));
    });

    $h->run('binary, rename, copy and permission-only patches are refused', function (Harness $h): void {
        $h->assertThrows(
            fn() => UnifiedDiff::parse("diff --git a/i.png b/i.png\nindex 1..2 100644\nBinary files a/i.png and b/i.png differ\n"),
            'binary file (i.png)'
        );
        $h->assertThrows(
            fn() => UnifiedDiff::parse("diff --git a/i.png b/i.png\nnew file mode 100644\nindex 0..2\nGIT binary patch\nliteral 3\n"),
            'binary'
        );
        $h->assertThrows(
            fn() => UnifiedDiff::parse("diff --git a/a b/b\nsimilarity index 100%\nrename from a\nrename to b\n"),
            'renames or copies'
        );
        $h->assertThrows(
            fn() => UnifiedDiff::parse("diff --git a/a b/b\ncopy from a\ncopy to b\n"),
            'renames or copies'
        );
        $h->assertThrows(
            fn() => UnifiedDiff::parse("diff --git a/run.sh b/run.sh\nold mode 100644\nnew mode 100755\n"),
            'permissions of run.sh'
        );
    });

    $h->run('unsafe paths are refused', function (Harness $h): void {
        $make = static fn(string $p): string => "--- a/{$p}\n+++ b/{$p}\n@@ -1 +1 @@\n-x\n+y\n";

        $h->assertThrows(fn() => UnifiedDiff::parse("--- /etc/passwd\n+++ /etc/passwd\n@@ -1 +1 @@\n-x\n+y\n"), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make('../x')), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make('a/../../x')), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make('dir\\x.txt')), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make('~/x')), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make('C:/x')), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse($make("x\x01y")), 'not allowed');
        $h->assertThrows(fn() => UnifiedDiff::parse("--- a/\n+++ b/\n@@ -1 +1 @@\n-x\n+y\n"), 'no name');
    });

    $h->run('a hunk that does not match the file is refused and names the path and line', function (Harness $h): void {
        $files = UnifiedDiff::parse("--- a/a.txt\n+++ b/a.txt\n@@ -4,2 +4,2 @@\n one\n-two\n+TWO\n");

        $h->assertThrows(
            fn() => UnifiedDiff::apply("alpha\nbeta\ngamma\ndelta\nepsilon\n", $files[0]),
            'a.txt: the part at line 4 does not match the file on the site.'
        );
        // A changed context line is a mismatch too: there is no fuzz.
        $h->assertThrows(fn() => UnifiedDiff::apply("ONE\ntwo\n", UnifiedDiff::parse("--- a/a.txt\n+++ b/a.txt\n@@ -1,2 +1,2 @@\n one\n-two\n+TWO\n")[0]), 'does not match');
    });

    $h->run('header counts that do not add up are refused', function (Harness $h): void {
        $tooMany = "--- a/a.txt\n+++ b/a.txt\n@@ -1,5 +1,5 @@\n one\n-two\n+TWO\n";
        $tooFew = "--- a/a.txt\n+++ b/a.txt\n@@ -1,1 +1,1 @@\n-one\n+ONE\n+extra\n";
        $badHeader = "--- a/a.txt\n+++ b/a.txt\n@@ -1,x +1 @@\n-one\n+ONE\n";

        $h->assertThrows(fn() => UnifiedDiff::parse($tooMany), 'a.txt: the patch is damaged');
        $h->assertThrows(fn() => UnifiedDiff::parse($tooFew), 'a.txt: the patch is damaged');
        $h->assertThrows(fn() => UnifiedDiff::parse($badHeader), 'damaged @@ header');
    });

    $h->run('the same path twice is refused', function (Harness $h): void {
        $one = "--- a/a.txt\n+++ b/a.txt\n@@ -1 +1 @@\n-x\n+y\n";

        $h->assertThrows(fn() => UnifiedDiff::parse($one . $one), 'a.txt appears twice');
    });

    $h->run('empty and non-patch input is refused', function (Harness $h): void {
        $h->assertThrows(fn() => UnifiedDiff::parse(''), 'This is not a patch: no file changes were found.');
        $h->assertThrows(fn() => UnifiedDiff::parse("just some words\nand more\n"), 'This is not a patch');
    });

    $h->run('more than 200 files, or more than 2 MB, is refused', function (Harness $h): void {
        $many = '';
        for ($i = 0; $i < 201; $i++) {
            $many .= "--- a/f{$i}.txt\n+++ b/f{$i}.txt\n@@ -1 +1 @@\n-x\n+y\n";
        }

        $h->assertThrows(fn() => UnifiedDiff::parse($many), 'more than 200 files');

        $exactly = substr($many, 0, strpos($many, "--- a/f200.txt") ?: 0);
        $h->assertCount(200, UnifiedDiff::parse($exactly));

        $h->assertThrows(fn() => UnifiedDiff::parse(str_repeat('x', 2 * 1024 * 1024 + 1)), 'over 2 MB');
    });

    $h->run('add and modify refuse the wrong state of the site', function (Harness $h): void {
        $modify = UnifiedDiff::parse("--- a/a.txt\n+++ b/a.txt\n@@ -1 +1 @@\n-x\n+y\n")[0];

        $h->assertThrows(fn() => UnifiedDiff::apply(null, $modify), 'a.txt is not on the site');
    });

    $h->run('an empty new file and an empty deleted file in git format are understood', function (Harness $h): void {
        $files = UnifiedDiff::parse(
            "diff --git a/e.txt b/e.txt\nnew file mode 100644\nindex 0000000..e69de29\n"
            . "diff --git a/f.txt b/f.txt\ndeleted file mode 100644\nindex e69de29..0000000\n"
        );

        $h->assertCount(2, $files);
        $h->assertSame('', UnifiedDiff::apply(null, $files[0]));
        $h->assertSame(null, UnifiedDiff::apply('', $files[1]));
    });

    $h->run('round trip: the product patch output imports back to the staged text', function (Harness $h): void {
        $site = $h->tempDir('site');
        $dir = $h->tempDir('stage');
        $stage = new Stage($dir, $site, DenyList::forInstall(new PlainPhp(), $site, []));
        $stage->create();

        $before = "<header>\n  <h1>Old headline</h1>\n  <p>Tagline</p>\n</header>\n<main>\n  <p>Body</p>\n</main>\n";
        $after = "<header>\n  <h1>New headline</h1>\n  <p>Tagline</p>\n</header>\n<main>\n  <p>Body</p>\n  <p>More</p>\n</main>\n";
        $h->writeFile($site . '/header.php', $before);
        $stage->add('header.php');
        file_put_contents($dir . '/header.php', $after);

        $diffs = (new Differ())->compare($stage);
        $h->assertCount(1, $diffs);

        $skipped = [];
        $patch = '# Not included (binary or too long to apply): big.bin' . "\n\n"
            . Handler::patchSection($diffs[0]->toArray(), $skipped);

        $files = UnifiedDiff::parse($patch);

        $h->assertCount(1, $files);
        $h->assertSame('header.php', $files[0]['path']);
        $h->assertSame($after, UnifiedDiff::apply($before, $files[0]));
    });

    $h->run('round trip: a patchSection add and delete in the product format', function (Harness $h): void {
        $skipped = [];
        $add = Handler::patchSection(
            ['path' => 'sub/new.php', 'operation' => 'add', 'unified' => "@@ -0,0 +1,2 @@\n+<?php\n+echo 1;\n"],
            $skipped
        );
        $delete = Handler::patchSection(
            ['path' => 'old.php', 'operation' => 'delete', 'unified' => "@@ -1,2 +0,0 @@\n-<?php\n-echo 2;\n"],
            $skipped
        );

        $files = UnifiedDiff::parse($add . $delete);

        $h->assertSame('add', $files[0]['operation']);
        $h->assertSame("<?php\necho 1;\n", UnifiedDiff::apply(null, $files[0]));
        $h->assertSame('delete', $files[1]['operation']);
        $h->assertSame(null, UnifiedDiff::apply("<?php\necho 2;\n", $files[1]));
    });

    $h->run('hunks that share context lines apply once each', function (Harness $h): void {
        // The product's own Differ writes hunks like this when two edits are four lines apart.
        $patch = "--- a/a.txt
+++ b/a.txt
@@ -1,5 +1,5 @@
 1
-2
+two
 3
 4
 5
@@ -4,4 +4,5 @@
 4
 5
 6
-7
+seven
+extra
";
        $files = UnifiedDiff::parse($patch);

        $h->assertSame("1
two
3
4
5
6
seven
extra
", UnifiedDiff::apply("1
2
3
4
5
6
7
", $files[0]));
    });

    $h->run('a git show style header with index lines imports', function (Harness $h): void {
        $patch = "diff --git a/x.css b/x.css\nindex 3b18e51..a1c2d3e 100644\n--- a/x.css\n+++ b/x.css\n@@ -1,3 +1,3 @@\n a {\n-  color: red;\n+  color: blue;\n }\n";
        $files = UnifiedDiff::parse($patch);

        $h->assertSame("a {\n  color: blue;\n}\n", UnifiedDiff::apply("a {\n  color: red;\n}\n", $files[0]));
    });
};
