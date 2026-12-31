<?php

declare(strict_types=1);

use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Tests\Harness;

/**
 * What may be attached, judged from real files in temporary folders: no network, no Claude and
 * no browser. Each sample is built from bytes here, so the verdict does not depend on which
 * libmagic a server has.
 */

return static function (Harness $h): void {
    $png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 40);
    $jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat("\0", 40);
    $gif = 'GIF89a' . str_repeat("\0", 40);
    $webp = "RIFF\x20\x00\x00\x00WEBPVP8 " . str_repeat("\0", 40);
    $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";

    /**
     * Judge $bytes as the first upload of a fresh folder.
     *
     * @return array{accepted: list<array<string, mixed>>, refused: list<array{display_name: string, reason: string}>, out: string, source: string}
     */
    $judge = static function (Harness $h, string $bytes, string $type, string $name, bool $consume = false): array {
        $dir = $h->tempDir('attach');
        $source = $dir . '/in.bin';
        $out = $dir . '/out';
        mkdir($out, 0700);
        file_put_contents($source, $bytes);

        return (new FilePolicy())->judge($source, $type, $name, $out, 'f-', $consume) + ['out' => $out, 'source' => $source];
    };

    /** The bytes of a zip with these members (name => content). */
    $zipOf = static function (Harness $h, array $members, array $folders = []): string {
        $path = $h->tempDir('zip') . '/in.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);

        foreach ($folders as $folder) {
            $zip->addEmptyDir($folder);
        }

        foreach ($members as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }

        $zip->close();

        return (string) file_get_contents($path);
    };

    $docx = static function (Harness $h, string $body, array $extra = []): string {
        $path = $h->tempDir('docx') . '/in.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<w:document><w:body>' . $body . '</w:body></w:document>');

        foreach ($extra as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }

        $zip->close();

        return (string) file_get_contents($path);
    };

    $h->run('every kept picture, PDF and text type is stored with the extension from the table', function (Harness $h) use ($judge, $png, $jpeg, $gif, $webp, $pdf): void {
        $cases = [
            [$png, 'image/png', 'a.png', 'png', 'image'],
            [$jpeg, 'image/jpeg', 'a.jpeg', 'jpg', 'image'],
            [$gif, 'image/gif', 'a.gif', 'gif', 'image'],
            [$webp, 'image/webp', 'a.webp', 'webp', 'image'],
            [$pdf, 'application/pdf', 'a.pdf', 'pdf', 'pdf'],
            ["a,b\n1,2\n", 'text/csv', 'a.csv', 'csv', 'text'],
            ["# Title\n", 'text/markdown', 'a.md', 'md', 'text'],
            ["<p>hi</p>\n", 'text/html', 'a.html', 'html', 'text'],
            ["body { margin: 0 }\n", 'text/css', 'a.css', 'css', 'text'],
            ["<?xml version=\"1.0\"?><a/>\n", 'text/xml', 'a.xml', 'xml', 'text'],
            ["<a/>\n", 'application/xml', 'a.xml', 'xml', 'text'],
            ["{\"a\":1}\n", 'application/json', 'a.json', 'json', 'text'],
            ["var a = 1;\n", 'application/javascript', 'a.js', 'js', 'text'],
            ["var a = 1;\n", 'text/javascript', 'a.js', 'js', 'text'],
            ["From: a@example.test\nSubject: hi\n\nBody\n", 'message/rfc822', 'a.eml', 'eml', 'text'],
            ["plain words\n", 'text/plain', 'a.txt', 'txt', 'text'],
        ];

        foreach ($cases as [$bytes, $type, $name, $ext, $kind]) {
            $r = $judge($h, $bytes, $type, $name);

            $h->assertCount(1, $r['accepted'], $name . ' must be kept: ' . json_encode($r['refused']));
            $h->assertSame($ext, $r['accepted'][0]['ext'], $name);
            $h->assertSame($kind, $r['accepted'][0]['kind'], $name);
            $h->assertTrue(str_ends_with((string) $r['accepted'][0]['path'], '.' . $ext), 'The stored name ends in .' . $ext);
            $h->assertTrue(str_starts_with(basename((string) $r['accepted'][0]['path']), 'f-'), 'The stored name is generated.');
            $h->assertSame($bytes, (string) file_get_contents((string) $r['accepted'][0]['path']), 'Not resized, not re-encoded.');
            $h->assertSame(hash('sha256', $bytes), $r['accepted'][0]['sha256']);
            $h->assertSame(strlen($bytes), $r['accepted'][0]['bytes']);
        }
    });

    $h->run('a text file is told apart by its name when the type is not helpful, and defaults to .txt', function (Harness $h) use ($judge): void {
        $byName = $judge($h, "# notes\n", 'application/octet-stream', 'notes.md');
        $h->assertSame('md', $byName['accepted'][0]['ext']);

        $python = $judge($h, "print('hi')\n", 'text/x-python', 'script.py');
        $h->assertSame('txt', $python['accepted'][0]['ext'], 'A type outside the table gives .txt.');

        $none = $judge($h, "words\n", '', 'README');
        $h->assertSame('txt', $none['accepted'][0]['ext']);

        $bom = $judge($h, "\xEF\xBB\xBFcaf\xC3\xA9 \xE2\x82\xAC\n", 'text/plain', 'a.txt');
        $h->assertCount(1, $bom['accepted'], 'A UTF-8 byte-order mark and non-ASCII text are fine.');
    });

    $h->run('THE DECLARED TYPE NEVER MAKES TEXT A PICTURE OR PDF, AND NEVER MAKES BYTES A WORD FILE', function (Harness $h) use ($judge): void {
        foreach (['image/png', 'image/jpeg', 'application/pdf'] as $type) {
            $r = $judge($h, "just some text\n", $type, 'photo.png');
            $h->assertCount(1, $r['accepted']);
            $h->assertSame('txt', $r['accepted'][0]['ext'], 'Text declared ' . $type . ' is stored as .txt.');
            $h->assertSame('text', $r['accepted'][0]['kind']);
        }

        $docxType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $asText = $judge($h, "not a word file\n", $docxType, 'x.docx');
        $h->assertSame('txt', $asText['accepted'][0]['ext']);

        // Fixed bytes that look like no known file. Random bytes can begin like a DOS program (0xB8,
        // 0xEB, 0x8C), which the type library calls an executable: rightly refused, and no use here.
        $random = $judge($h, "\x01\x02\x03\x04" . str_repeat("\x10\x9f\x7f\xc3\x00\x11", 333) . "\0", $docxType, 'x.docx');
        $h->assertCount(0, $random['accepted']);
        $h->assertContains('not supported yet', $random['refused'][0]['reason']);

        $zipAsDocx = $judge($h, "PK\x03\x04" . random_bytes(100), $docxType, 'x.docx');
        $h->assertCount(0, $zipAsDocx['accepted'], 'Bytes that start like a zip but are not one are refused.');
    });

    $h->run('pictures that are not on the list are refused with the right sentence', function (Harness $h) use ($judge): void {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $cases = [
            ['svg', $svg, 'image/svg+xml', 'not supported yet'],
            ['svg with a prolog', "<?xml version=\"1.0\"?>\n<!-- c -->\n" . $svg, 'text/plain', 'not supported yet'],
            ['svg declared as svg', 'plain words', 'image/svg+xml', 'not supported yet'],
            ['heic', "\0\0\0\x18ftypheic\0\0\0\0mif1heic", 'image/heic', 'Save it as JPEG first.'],
            ['avif', "\0\0\0\x1Cftypavif\0\0\0\0avifmif1", 'image/avif', 'Save it as JPEG first.'],
            ['bmp', "BM" . pack('V', 66) . "\0\0\0\0" . str_repeat("\0", 50), 'image/bmp', 'not supported yet'],
            ['tiff', "II*\0" . str_repeat("\0", 50), 'image/tiff', 'not supported yet'],
            ['legacy doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 50), 'application/msword', 'Save it as .docx or PDF.'],
            ['mp3', "ID3\x03\0\0\0\0\0\0" . str_repeat("\0", 50), 'audio/mpeg', 'not supported yet'],
            ['mp4', "\0\0\0\x18ftypisom\0\0\0\0isomiso2", 'video/mp4', 'not supported yet'],
            ['gzip', "\x1F\x8B\x08\0\0\0\0\0\0\x03" . random_bytes(40), 'application/gzip', 'not supported yet'],
            ['7z', "7z\xBC\xAF\x27\x1C\0\x04" . random_bytes(40), 'application/x-7z-compressed', 'not supported yet'],
            ['rar', "Rar!\x1A\x07\0" . random_bytes(40), 'application/vnd.rar', 'not supported yet'],
            ['tar', str_repeat("\0", 257) . 'ustar' . str_repeat("\0", 300), 'application/x-tar', 'not supported yet'],
            ['an empty file', '', 'text/plain', 'empty'],
        ];

        foreach ($cases as [$label, $bytes, $type, $expected]) {
            $r = $judge($h, $bytes, $type, 'file.bin');

            $h->assertCount(0, $r['accepted'], $label . ' must be refused.');
            $h->assertCount(1, $r['refused'], $label);
            $h->assertContains($expected, $r['refused'][0]['reason'], $label);
        }
    });

    $h->run('programs and scripts are refused as not allowed, whatever they are called', function (Harness $h) use ($judge): void {
        $cases = [
            'ELF' => "\x7FELF\x02\x01\x01" . str_repeat("\0", 60),
            'Windows program' => "MZ\x90\0\x03\0\0\0" . str_repeat("\0", 60),
            'Mach-O' => "\xCF\xFA\xED\xFE\x07\0\0\x01" . str_repeat("\0", 60),
            'Java class' => "\xCA\xFE\xBA\xBE\0\0\0\x34" . str_repeat("\0", 60),
            'PHP' => "<?php echo 'hi';\n",
            'PHP after blank lines' => "\n\n  <?php system(\$_GET['c']);\n",
            'PHP with a byte-order mark' => "\xEF\xBB\xBF<?php echo 1;\n",
            'PHP short echo tag' => "<?= 1 ?>\n",
            'PHP upper case' => "<?PHP echo 1;\n",
            'shell script' => "#!/bin/sh\nrm -rf /\n",
            'shebang after a blank line' => "\n#!/usr/bin/env python\nprint(1)\n",
        ];

        foreach ($cases as $label => $bytes) {
            foreach (['text/plain', 'image/png', 'application/pdf'] as $type) {
                $r = $judge($h, $bytes, $type, 'harmless.png');

                $h->assertCount(0, $r['accepted'], $label . ' declared ' . $type . ' must be refused.');
                $h->assertSame('that file type is not allowed', $r['refused'][0]['reason'], $label);
            }
        }
    });

    $h->run('text that merely begins with MZ, or has PHP further down, is only text', function (Harness $h) use ($judge): void {
        $company = $judge($h, "MZ Ltd invoice 2026\nTotal: 10\n", 'text/plain', 'invoice.txt');
        $h->assertCount(1, $company['accepted'], 'Two letters are not a program: ' . json_encode($company['refused']));

        // Stored as .txt, outside the website, and read only by the agent through the guard.
        $later = $judge($h, "Notes\n<?php echo 1;\n", 'text/plain', 'notes.txt');
        $h->assertCount(1, $later['accepted']);
        $h->assertSame('txt', $later['accepted'][0]['ext']);
    });

    $h->run('text must be UTF-8 with no zero byte, whatever its length', function (Harness $h) use ($judge): void {
        $h->assertCount(0, $judge($h, "caf\xE9\n", 'text/plain', 'a.txt')['accepted'], 'Latin-1 is not UTF-8.');
        $h->assertCount(0, $judge($h, "\xFF\xFEa\0b\0", 'text/plain', 'a.txt')['accepted'], 'UTF-16 has zero bytes.');
        $h->assertCount(0, $judge($h, "text\0more\n", 'text/plain', 'a.txt')['accepted']);
        $h->assertCount(0, $judge($h, "\xED\xA0\x80", 'text/plain', 'a.txt')['accepted'], 'A surrogate is not valid UTF-8.');
        $h->assertCount(0, $judge($h, "abc\xE2\x82", 'text/plain', 'a.txt')['accepted'], 'A character cut off at the end is not valid.');

        // A 3-byte character that straddles the point where the file is read in pieces.
        $straddle = str_repeat('a', 65535) . "\xE2\x82\xAC" . str_repeat('b', 70000);
        $h->assertCount(1, $judge($h, $straddle, 'text/plain', 'big.txt')['accepted'], 'A character split across two reads is whole.');

        $late = str_repeat('a', 70000) . "\0";
        $h->assertCount(0, $judge($h, $late, 'text/plain', 'big.txt')['accepted'], 'A zero byte late in the file still counts.');
    });

    $h->run('a real Word file is kept, with a plain-text copy of its paragraphs', function (Harness $h) use ($judge, $docx): void {
        $body = '<w:p><w:pPr><w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs></w:pPr><w:r><w:t>Hello &amp; welcome</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Second</w:t></w:r><w:r><w:tab/><w:t xml:space="preserve">tabbed &lt;b&gt; &#233;</w:t></w:r><w:r><w:br/><w:t>after break</w:t></w:r></w:p>';

        $r = $judge($h, $docx($h, $body), 'application/octet-stream', 'brief.docx');

        $h->assertCount(1, $r['accepted'], json_encode($r['refused']));
        $file = $r['accepted'][0];
        $h->assertSame('docx', $file['kind']);
        $h->assertSame('docx', $file['ext']);
        $h->assertNotNull($file['text_path']);
        $h->assertTrue(str_ends_with((string) $file['text_path'], '.docx.txt'));
        $h->assertSame("Hello & welcome\nSecond\ttabbed <b> \xC3\xA9\nafter break\n", (string) file_get_contents((string) $file['text_path']));
    });

    $h->run('Office files that are not Word are refused, and so is a Word file too large to read', function (Harness $h) use ($judge, $zipOf): void {
        $xlsx = $zipOf($h, ['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>']);
        $pptx = $zipOf($h, ['[Content_Types].xml' => '<Types/>', 'ppt/presentation.xml' => '<p/>']);
        $odt = $zipOf($h, ['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<office/>']);

        foreach (['xlsx' => $xlsx, 'pptx' => $pptx, 'odt' => $odt] as $label => $bytes) {
            $r = $judge($h, $bytes, 'application/zip', 'file.' . $label);

            $h->assertCount(0, $r['accepted'], $label);
            $h->assertSame('that file type is not supported yet. Save it as PDF or CSV.', $r['refused'][0]['reason'], $label);
        }

        $huge = $zipOf($h, ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:t>' . str_repeat('a', 21 * 1024 * 1024) . '</w:t>']);
        $r = $judge($h, $huge, 'application/octet-stream', 'huge.docx');
        $h->assertCount(0, $r['accepted']);
        $h->assertContains('too large to read', $r['refused'][0]['reason']);
    });

    $h->run('a zip is expanded, each file judged on its own bytes', function (Harness $h) use ($judge, $zipOf, $png, $pdf): void {
        $zip = $zipOf($h, [
            'photos/hero.png' => $png,
            'docs/brief.pdf' => $pdf,
            'notes.md' => "# notes\n",
            'run.sh' => "#!/bin/sh\necho hi\n",
            'logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ]);

        $r = $judge($h, $zip, 'application/zip', 'bundle.zip');
        $names = array_column($r['accepted'], 'display_name');

        $h->assertSame(['bundle.zip/hero.png', 'bundle.zip/brief.pdf', 'bundle.zip/notes.md'], $names);
        $h->assertSame(['image', 'pdf', 'text'], array_column($r['accepted'], 'kind'));
        $h->assertSame(['png', 'pdf', 'md'], array_column($r['accepted'], 'ext'));

        $reasons = array_column($r['refused'], 'reason', 'display_name');
        $h->assertSame('that file type is not allowed', $reasons['bundle.zip/run.sh']);
        $h->assertContains('not supported yet', $reasons['bundle.zip/logo.svg']);

        $h->assertSame(3, count(glob($r['out'] . '/*') ?: []), 'Only the three kept files are on disk, with generated names.');
        $h->assertSame(1, preg_match('/^f-\d+\.png$/', basename((string) $r['accepted'][0]['path'])));
    });

    $h->run('A ZIP IS NEVER A WORD FILE BECAUSE OF WHAT IT IS CALLED', function (Harness $h) use ($judge, $zipOf): void {
        $zip = $zipOf($h, ['a.txt' => 'one', 'b.txt' => 'two']);

        $r = $judge($h, $zip, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'a.docx');

        $h->assertCount(2, $r['accepted'], 'It is expanded like any other zip.');
        $h->assertSame(['text', 'text'], array_column($r['accepted'], 'kind'));
    });

    $h->run('a zip keeps at most 25 files, and refused entries do not use up a place', function (Harness $h) use ($judge, $zipOf): void {
        $members = [];

        for ($i = 1; $i <= 26; $i++) {
            $members['f' . $i . '.txt'] = 'file ' . $i;
        }

        $r = $judge($h, $zipOf($h, $members), 'application/zip', 'many.zip');
        $h->assertCount(25, $r['accepted'], '26 members give 25.');
        $h->assertContains('only the first 25', $r['refused'][0]['reason']);

        // Ten entries that are refused come first. They must not take places from the 25 good ones.
        $members = [];

        for ($i = 1; $i <= 10; $i++) {
            $members['bad' . $i . '.bin'] = "\x7FELF" . str_repeat("\0", 20);
        }

        for ($i = 1; $i <= 25; $i++) {
            $members['good' . $i . '.txt'] = 'file ' . $i;
        }

        $r = $judge($h, $zipOf($h, $members), 'application/zip', 'mixed.zip');
        $h->assertCount(25, $r['accepted'], 'Refused members use no place.');
        $h->assertCount(10, $r['refused'], 'Each refusal is reported and nothing else is.');
    });

    $h->run('a zip entry cannot name a place outside, and nothing is ever written by name', function (Harness $h) use ($judge, $zipOf): void {
        $zip = $zipOf($h, [
            '../../evil.txt' => 'climbs',
            '/abs/evil.txt' => 'absolute',
            'C:\\win\\evil.txt' => 'drive',
            'a/../../evil2.txt' => 'climbs after going down',
            'ok/../fine.txt' => 'goes down and comes back, never above the top',
            'good.txt' => 'good',
        ]);

        $r = $judge($h, $zip, 'application/zip', 'slip.zip');
        $names = array_column($r['accepted'], 'display_name');
        sort($names);

        $h->assertSame(['slip.zip/fine.txt', 'slip.zip/good.txt'], $names);
        $h->assertCount(2, glob($r['out'] . '/*') ?: [], 'Only generated names exist in the output folder.');
        $h->assertFalse(is_file(dirname($r['out'], 2) . '/evil.txt'));
    });

    $h->run('clutter a Mac adds is skipped at any depth, and so are folders', function (Harness $h) use ($judge, $zipOf): void {
        $zip = $zipOf($h, [
            '__MACOSX/._a.txt' => 'junk',
            'foo/__MACOSX/x.txt' => 'junk deeper',
            'foo/__macosx/y.txt' => 'junk in another case',
            '.DS_Store' => 'junk',
            'foo/Thumbs.db' => 'junk',
            'foo/real.txt' => 'real',
        ], ['empty-folder']);

        $r = $judge($h, $zip, 'application/zip', 'mac.zip');

        $h->assertSame(['mac.zip/real.txt'], array_column($r['accepted'], 'display_name'));
        $h->assertCount(0, $r['refused'], 'Skipped entries are not reported: ' . json_encode($r['refused']));
    });

    $h->run('a zip inside a zip is refused, so archives never unpack into more archives', function (Harness $h) use ($judge, $zipOf, $docx): void {
        $inner = $zipOf($h, ['deep.txt' => 'deep']);
        $word = $docx($h, '<w:p><w:r><w:t>in a zip</w:t></w:r></w:p>');

        $r = $judge($h, $zipOf($h, ['inner.zip' => $inner, 'brief.docx' => $word, 'a.txt' => 'a']), 'application/zip', 'outer.zip');

        $h->assertSame(['outer.zip/brief.docx', 'outer.zip/a.txt'], array_column($r['accepted'], 'display_name'), 'A Word file inside is kept; a zip inside is not.');
        $reasons = array_column($r['refused'], 'reason', 'display_name');
        $h->assertSame('that file type is not supported yet', $reasons['outer.zip/inner.zip']);
    });

    $h->run('a zip member over 20 MB is skipped, never cut short', function (Harness $h) use ($judge, $zipOf): void {
        $zip = $zipOf($h, ['big.txt' => str_repeat('a', 21 * 1024 * 1024), 'small.txt' => 'small']);

        $r = $judge($h, $zip, 'application/zip', 'size.zip');

        $h->assertSame(['size.zip/small.txt'], array_column($r['accepted'], 'display_name'));
        $reasons = array_column($r['refused'], 'reason', 'display_name');
        $h->assertContains('too large', $reasons['size.zip/big.txt']);
        $h->assertCount(1, glob($r['out'] . '/*') ?: [], 'Nothing of the big member was kept.');
    });

    $h->run('an empty zip, and a zip with nothing usable, are refused with a sentence that says so', function (Harness $h) use ($judge, $zipOf): void {
        $empty = $judge($h, "PK\x05\x06" . str_repeat("\0", 18), 'application/zip', 'empty.zip');
        $h->assertCount(0, $empty['accepted']);
        $h->assertContains('the zip contained no supported files', $empty['refused'][0]['reason']);

        $onlyClutter = $judge($h, $zipOf($h, ['__MACOSX/a' => 'x', '.DS_Store' => 'x']), 'application/zip', 'clutter.zip');
        $h->assertCount(0, $onlyClutter['accepted']);
        $h->assertContains('Send the files one by one', $onlyClutter['refused'][0]['reason']);
        $h->assertSame('clutter.zip', $onlyClutter['refused'][0]['display_name']);
    });

    $h->run('a source file is moved only when asked, and a refused one is left alone', function (Harness $h) use ($judge, $png): void {
        $kept = $judge($h, $png, 'image/png', 'a.png', true);
        $h->assertFalse(is_file($kept['source']), 'The caller asked for it to be moved.');
        $h->assertTrue(is_file((string) $kept['accepted'][0]['path']));

        $copied = $judge($h, $png, 'image/png', 'a.png', false);
        $h->assertTrue(is_file($copied['source']), 'By default the source stays.');

        $refused = $judge($h, "<?php echo 1;\n", 'text/plain', 'a.txt', true);
        $h->assertTrue(is_file($refused['source']), 'A refused file is never moved.');
    });

    $h->run('display names are cleaned: no path, no quote, no control byte, no more than 80 characters', function (Harness $h): void {
        $cases = [
            ["it's \"quoted\".png", 'it_s _quoted_.png'],
            ['a/b/c.png', 'c.png'],
            ['..\\..\\evil.png', 'evil.png'],
            ['C:\\Users\\me\\photo.jpg', 'photo.jpg'],
            ['../../etc/passwd', 'passwd'],
            ['.htaccess', 'htaccess'],
            ['...hidden', 'hidden'],
            ["tab\tand\nnewline\0nul.txt", 'tabandnewlinenul.txt'],
            ["caf\xC3\xA9 menu.pdf", 'caf_ menu.pdf'],
            ["\xFF\xFEbroken.txt", '__broken.txt'],
            ['', 'file'],
            ['   ', 'file'],
            ['..', 'file'],
            ['/', 'file'],
            ['<script>alert(1)</script>.txt', 'script_.txt'],
            ['<img onerror=alert(1)>.txt', '_img onerror_alert_1__.txt'],
        ];

        foreach ($cases as [$given, $expected]) {
            $h->assertSame($expected, FilePolicy::cleanName($given), json_encode($given) ?: 'name');
        }

        $long = FilePolicy::cleanName(str_repeat('x', 200) . '.png');
        $h->assertSame(80, strlen($long));

        foreach (["a'b", 'a"b', "a\\b", 'a`b', 'a$b', 'a;b', 'a&b', 'a|b', 'a<b', 'a>b', 'a(b)', 'a{b}', 'a:b', 'a*b', 'a?b', 'a%b', 'a#b', 'a!b', 'a~b'] as $risky) {
            $clean = FilePolicy::cleanName($risky);
            $h->assertSame(1, preg_match('/^[A-Za-z0-9 ._-]+$/', $clean), $risky . ' became ' . $clean);
        }
    });

    $h->run('a declared type is used only when it looks like one, and pictures are told apart by their bytes', function (Harness $h) use ($png, $jpeg, $gif, $webp): void {
        $h->assertSame('image/png', FilePolicy::cleanType('IMAGE/PNG'));
        $h->assertSame('application/octet-stream', FilePolicy::cleanType("text/plain\"; evil"));
        $h->assertSame('application/octet-stream', FilePolicy::cleanType(''));
        $h->assertSame('application/octet-stream', FilePolicy::cleanType(str_repeat('a', 101)));

        $h->assertSame('image/png', FilePolicy::imageType($png));
        $h->assertSame('image/jpeg', FilePolicy::imageType($jpeg));
        $h->assertSame('image/gif', FilePolicy::imageType($gif));
        $h->assertSame('image/webp', FilePolicy::imageType($webp));
        $h->assertNull(FilePolicy::imageType('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        $h->assertNull(FilePolicy::imageType("%PDF-1.4\n"));
        $h->assertNull(FilePolicy::imageType(''));
    });
};
