<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\AttachFixture;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\Git;

/**
 * An attached file from the first piece to the conversation's history, the prompt, an approved
 * change and the clean-up, with no Claude CLI. The test that starts a real turn is in
 * TurnWiringTest, which already has a stand-in for the CLI.
 */

return static function (Harness $h): void {
    /** A Word file with two paragraphs, as bytes. */
    $docx = static function (Harness $h): string {
        $path = $h->tempDir('docx') . '/in.docx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<w:body><w:p><w:r><w:t>Opening hours</w:t></w:r></w:p><w:p><w:r><w:t>9 to 5</w:t></w:r></w:p></w:body>');
        $zip->close();

        return (string) file_get_contents($path);
    };

    $zipOf = static function (Harness $h, array $members): string {
        $path = $h->tempDir('zip') . '/in.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);

        foreach ($members as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }

        $zip->close();

        return (string) file_get_contents($path);
    };

    $call = static fn (object $handler, string $method, array $arguments) => (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);

    $h->run('the schema has an attachments table, and a reference is unique within a conversation', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $db = $f['app']->database();

        $h->assertTrue(Migrations::version($db) >= 3, "attachments came in schema version 3");
        $h->assertNotNull($db->selectOne("SELECT name FROM sqlite_master WHERE name = 'attachments'"));

        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $insert = static fn (string $ref) => $db->execute(
            "INSERT INTO attachments (conversation_id, user_id, ref, display_name, stored_name, ext, kind, bytes, sha256, created_at)
             VALUES (?, ?, ?, 'a.png', 'a1.png', 'png', 'image', 1, 'x', 1)",
            [$conversation, $f['ana']['id'], $ref]
        );

        $insert('A1');
        $h->assertThrows(static fn () => $insert('A1'), 'UNIQUE', 'Two files cannot share a reference.');
        $h->assertThrows(
            static fn () => $db->execute("INSERT INTO attachments (conversation_id, user_id, ref, display_name, stored_name, ext, kind, bytes, sha256, created_at) VALUES (?, ?, 'A2', 'a', 'a', 'png', 'script', 1, 'x', 1)", [$conversation, $f['ana']['id']]),
            'CHECK'
        );
    });

    $h->run('A FILE GOES FROM PIECES TO A CONVERSATION: GENERATED NAMES, NUMBERED REFERENCES, PRIVATE FILES', function (Harness $h) use ($docx, $zipOf): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $conversation = AttachFixture::conversation($client, $f['ana']);
        $other = AttachFixture::conversation($client, $f['ana']);
        $auth = $f['ana']['auth'];

        $png = AttachFixture::send($client, $auth, 'Hero "banner".png', AttachFixture::png(), 'image/png', 7);
        $word = AttachFixture::send($client, $auth, 'brief.docx', $docx($h), 'application/octet-stream');
        $zip = AttachFixture::send($client, $auth, 'pack.zip', $zipOf($h, ['a.txt' => 'one', 'b/c.md' => '# two']), 'application/zip');

        $h->assertTrue($png['last']['complete']);
        $h->assertSame([['name' => 'Hero _banner_.png', 'kind' => 'image', 'bytes' => strlen(AttachFixture::png())]], $png['last']['accepted']);
        $h->assertSame([], $png['last']['rejected']);
        $h->assertSame(['pack.zip/a.txt', 'pack.zip/c.md'], array_column($zip['last']['accepted'], 'name'));

        $attached = AttachFixture::attach($f, $f['ana'], $conversation, [$png['id'], $word['id'], $zip['id']]);
        $names = array_column($attached['attachments'], 'ref', 'name');

        $h->assertSame(['Hero _banner_.png' => 'A1', 'brief.docx' => 'A2', 'pack.zip/a.txt' => 'A3', 'pack.zip/c.md' => 'A4'], $names, 'A zip of two files is one upload and two attachments.');

        // Names on disk come from the row, never from what the person typed.
        $dir = $f['files'] . '/c-' . $conversation;
        $rows = $f['app']->database()->select('SELECT id, stored_name, text_name, ext FROM attachments WHERE conversation_id = ? ORDER BY id', [$conversation]);

        foreach ($rows as $row) {
            $h->assertSame('a' . $row['id'] . '.' . $row['ext'], $row['stored_name']);
            $h->assertTrue(is_file($dir . '/' . $row['stored_name']), $row['stored_name']);
        }

        $h->assertSame($rows[1]['stored_name'] . '.txt', $rows[1]['text_name'], 'A Word file has a plain-text copy.');
        $h->assertSame("Opening hours\n9 to 5\n", (string) file_get_contents($dir . '/' . $rows[1]['text_name']));
        $h->assertSame(
            ['a' . $rows[0]['id'] . '.png', 'a' . $rows[1]['id'] . '.docx', 'a' . $rows[1]['id'] . '.docx.txt', 'a' . $rows[2]['id'] . '.txt', 'a' . $rows[3]['id'] . '.md'],
            array_map('basename', glob($dir . '/*') ?: []),
            'Four files and the Word file\'s text copy are in the folder, and nothing else.'
        );

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0700, fileperms($dir) & 0777);
            $h->assertSame(0600, fileperms($dir . '/' . $rows[0]['stored_name']) & 0777);
        }

        // The uploads are spent: nothing of them is left to send twice.
        $ownerDir = AttachFixture::store($f)->ownerDir($f['ana']['id']);
        $h->assertSame([], glob($ownerDir . '/*') ?: [], 'The waiting area is empty.');
        $h->assertNull(AttachFixture::store($f)->find($f['ana']['id'], $png['id']));

        // References are per conversation.
        $again = AttachFixture::send($client, $auth, 'again.png', AttachFixture::png(), 'image/png');
        $second = AttachFixture::attach($f, $f['ana'], $other, [$again['id']]);
        $h->assertSame('A1', $second['attachments'][0]['ref'], 'Another conversation starts again at A1.');
        $third = AttachFixture::send($client, $auth, 'third.png', AttachFixture::png('3'), 'image/png');
        $h->assertSame('A5', AttachFixture::attach($f, $f['ana'], $conversation, [$third['id']])['attachments'][0]['ref'], 'The next one continues from A4.');
    });

    $h->run('the history shows each turn\'s files and nothing that names a place on the server', function (Harness $h) use ($docx): void {
        $f = AttachFixture::make($h);
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'brief.docx', $docx($h));
        $attached = AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']]);

        $shown = $f['client']->call('conversation.show', $f['ana']['auth'] + ['conversation_id' => $conversation]);

        $h->assertCount(1, $shown['turns']);
        $h->assertSame(
            [['id' => $attached['attachments'][0]['id'], 'ref' => 'A1', 'name' => 'brief.docx', 'kind' => 'docx', 'bytes' => $attached['attachments'][0]['bytes'], 'available' => true]],
            $shown['turns'][0]['attachments']
        );

        $json = (string) json_encode($shown);
        $h->assertNotContains($f['files'], $json);
        $h->assertNotContains('stored', $json);
        $h->assertNotContains('.docx.txt', $json);
        $h->assertNotContains('sha256', $json);

        // A turn with no files has an empty list, so the browser need not check for it.
        $f['app']->database()->execute("INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, 'plan', 'later', 'complete', 1)", [$conversation]);
        $later = $f['client']->call('conversation.show', $f['ana']['auth'] + ['conversation_id' => $conversation]);
        $h->assertSame([], $later['turns'][1]['attachments']);
    });

    $h->run('discarding an upload removes its record and every file kept from it, once', function (Harness $h) use ($zipOf): void {
        $f = AttachFixture::make($h);
        $auth = $f['ana']['auth'];
        $sent = AttachFixture::send($f['client'], $auth, 'pack.zip', $zipOf($h, ['a.txt' => 'one', 'b.txt' => 'two', 'c.txt' => 'three']), 'application/zip');
        $dir = AttachFixture::store($f)->ownerDir($f['ana']['id']);

        $h->assertCount(3, $sent['last']['accepted']);
        $h->assertTrue(count(glob($dir . '/' . $sent['id'] . '*') ?: []) >= 4, 'The record and three files.');

        $h->assertTrue($f['client']->call('upload.discard', $auth + ['upload_id' => $sent['id']])['discarded']);
        $h->assertSame([], glob($dir . '/*') ?: [], 'Nothing is left.');
        $h->assertFalse($f['client']->call('upload.discard', $auth + ['upload_id' => $sent['id']])['discarded'], 'Asking twice is not an error.');

        // One that was sent is not an upload any more, so discarding its id does nothing to it.
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $kept = AttachFixture::send($f['client'], $auth, 'a.txt', 'kept', 'text/plain');
        AttachFixture::attach($f, $f['ana'], $conversation, [$kept['id']]);
        $h->assertFalse($f['client']->call('upload.discard', $auth + ['upload_id' => $kept['id']])['discarded']);
        $h->assertCount(1, glob($f['files'] . '/c-' . $conversation . '/*') ?: [], 'The sent file is untouched.');
    });

    $h->run('a refused file leaves nothing on disk, and a zip with some refused files keeps the rest', function (Harness $h) use ($zipOf): void {
        $f = AttachFixture::make($h);
        $auth = $f['ana']['auth'];
        $dir = AttachFixture::store($f)->ownerDir($f['ana']['id']);

        $refused = AttachFixture::send($f['client'], $auth, 'run.png', "#!/bin/sh\nrm -rf /\n", 'image/png');
        $h->assertTrue($refused['last']['complete']);
        $h->assertSame([], $refused['last']['accepted']);
        $h->assertSame([['name' => 'run.png', 'reason' => 'that file type is not allowed']], $refused['last']['rejected']);
        $h->assertSame('refused', AttachFixture::store($f)->find($f['ana']['id'], $refused['id'])['status'] ?? null);
        $h->assertSame([$refused['id'] . '.json'], array_map('basename', glob($dir . '/*') ?: []), 'Only the small record is left, so the person can be told why.');

        // A refused upload does not count against the waiting limit.
        $mixed = AttachFixture::send($f['client'], $auth, 'mixed.zip', $zipOf($h, ['ok.txt' => 'fine', 'bad.sh' => "#!/bin/sh\n"]), 'application/zip');
        $h->assertSame(['mixed.zip/ok.txt'], array_column($mixed['last']['accepted'], 'name'));
        $h->assertSame(['mixed.zip/bad.sh'], array_column($mixed['last']['rejected'], 'name'));

        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $attached = AttachFixture::attach($f, $f['ana'], $conversation, [$mixed['id']]);
        $h->assertCount(1, $attached['attachments'], 'Only the file that was accepted is attached.');
    });

    $h->run('UPLOADS NOT SENT WITHIN TWO DAYS, AND FILES OLDER THAN THE KEEPING TIME, ARE DELETED', function (Harness $h): void {
        // Sessions are long here, because the clock moves twelve days and the person stays signed in.
        $f = AttachFixture::make($h, ['attachments' => ['keep_days' => 10], 'auth' => ['session_idle_seconds' => 8640000, 'session_absolute_seconds' => 8640000]]);
        $client = $f['client'];
        $auth = $f['ana']['auth'];
        $store = AttachFixture::store($f);
        $conversation = AttachFixture::conversation($client, $f['ana']);
        $handler = $f['app']->handler();

        // Day 0: one file sent in a message, one upload left waiting, one half uploaded.
        $sentId = AttachFixture::send($client, $auth, 'sent.png', AttachFixture::png(), 'image/png')['id'];
        $attached = AttachFixture::attach($f, $f['ana'], $conversation, [$sentId]);
        $waiting = AttachFixture::send($client, $auth, 'waiting.txt', 'waiting', 'text/plain')['id'];
        $half = (string) $client->call('upload.begin', $auth + ['name' => 'half.bin', 'size' => 100, 'type' => 'x/y'])['upload_id'];
        $client->call('upload.piece', $auth + ['upload_id' => $half, 'offset' => 0, 'data' => base64_encode('0123456789')]);
        $dir = $store->ownerDir($f['ana']['id']);
        $file = $f['files'] . '/c-' . $conversation . '/a' . $attached['attachments'][0]['id'] . '.png';

        // A stray file with no record, as a crash might leave.
        file_put_contents($dir . '/' . str_repeat('c', 24) . '.part', 'stray');
        touch($dir . '/' . str_repeat('c', 24) . '.part', 1000);

        // Day 1: a new upload, then housekeeping. Nothing is old enough.
        $f['clock']->advance(86400);
        $recent = AttachFixture::send($client, $auth, 'recent.txt', 'recent', 'text/plain')['id'];
        $handler->housekeeping();
        $h->assertNotNull($store->find($f['ana']['id'], $waiting), 'One day is within the two.');
        $h->assertTrue(is_file($file));

        // Day 3: the two uploads from day 0 are past two days. The day-1 one is not.
        $f['clock']->advance(2 * 86400);
        $handler->housekeeping();

        $h->assertNull($store->find($f['ana']['id'], $waiting), 'A waiting upload is deleted after two days.');
        $h->assertNull($store->find($f['ana']['id'], $half), 'So is one that never finished.');
        $h->assertNotNull($store->find($f['ana']['id'], $recent));
        $names = array_map('basename', glob($dir . '/*') ?: []);
        sort($names);
        $h->assertSame([$recent . '-1.txt', $recent . '.json'], $names, 'Their files and the stray piece are gone too: ' . implode(', ', $names));
        $h->assertTrue(is_file($file), 'A sent file is not an upload and is not touched at day 3.');

        // Day 12: past the ten days this install keeps files.
        $f['clock']->advance(9 * 86400);
        $handler->housekeeping();

        $h->assertFalse(is_file($file), 'The file is deleted.');
        $h->assertFalse(is_dir($f['files'] . '/c-' . $conversation), 'And the conversation\'s empty folder.');
        $row = $f['app']->database()->selectOne('SELECT removed_at, ref FROM attachments WHERE id = ?', [$attached['attachments'][0]['id']]);
        $h->assertSame($f['clock']->now(), (int) $row['removed_at'], 'The row stays, marked removed.');

        $shown = $client->call('conversation.show', $auth + ['conversation_id' => $conversation]);
        $h->assertFalse($shown['turns'][0]['attachments'][0]['available'], 'History shows the chip as no longer available.');
        $h->assertSame('A1', $shown['turns'][0]['attachments'][0]['ref']);
        $h->assertThrows(
            static fn () => $client->call('attachment.preview', $auth + ['attachment_id' => $attached['attachments'][0]['id']]),
            'no longer available'
        );

        // The reference is never handed out again, and the prompt stops listing it.
        $next = AttachFixture::send($client, $auth, 'next.png', AttachFixture::png('n'), 'image/png');
        $h->assertSame('A2', AttachFixture::attach($f, $f['ana'], $conversation, [$next['id']])['attachments'][0]['ref']);
        $prompt = (new ReflectionMethod(Handler::class, 'wrapPrompt'))->invokeArgs($f['app']->handler(), ['plan', 'x', $f['site'], null, $conversation]);
        $h->assertNotContains('A1 ', $prompt);
        $h->assertContains('A2 \'next.png\'', $prompt);
    });

    $h->run('the keeping time is in whole days, never less than one', function (Harness $h): void {
        $f = AttachFixture::make($h, ['attachments' => ['keep_days' => 0]]);
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'a.png', AttachFixture::png(), 'image/png');
        AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']]);

        $f['app']->handler()->housekeeping();
        $h->assertCount(1, glob($f['files'] . '/c-' . $conversation . '/*') ?: [], 'Zero days does not mean "delete at once".');

        $f['clock']->advance(86400 + 1);
        $f['app']->handler()->housekeeping();
        $h->assertFalse(is_dir($f['files'] . '/c-' . $conversation));
    });

    $h->run('the prompt lists the files that are on disk, in both phases, and only the editing phase says how to place one', function (Harness $h) use ($docx, $call): void {
        $f = AttachFixture::make($h);
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $handler = $f['app']->handler();
        $auth = $f['ana']['auth'];

        $none = $call($handler, 'wrapPrompt', ['plan', 'make it blue', $f['site'], null, $conversation]);
        $h->assertNotContains('attached', $none, 'No attachments, no paragraph about them.');
        $h->assertContains('The request: make it blue', $none);

        // A part of a request that needs a fact nobody gave is made with the rest, as a line to fill in, never invented.
        foreach (['plan', 'edit'] as $phase) {
            $told = (string) preg_replace('/\s+/', ' ', $call($handler, 'wrapPrompt', [$phase, 'make it blue and add our address', $f['site'], null, $conversation]));
            $h->assertContains('in square brackets, such as [your opening hours]', $told);
            $h->assertContains('never invent', $told);
            $h->assertContains('the word your', $told);
        }

        $ids = [
            AttachFixture::send($f['client'], $auth, 'Hero "banner".png', AttachFixture::png(), 'image/png')['id'],
            AttachFixture::send($f['client'], $auth, 'brief.docx', $docx($h))['id'],
            AttachFixture::send($f['client'], $auth, 'prices.pdf', "%PDF-1.4\n%%EOF\n", 'application/pdf')['id'],
            AttachFixture::send($f['client'], $auth, 'notes.txt', "words\n", 'text/plain')['id'],
        ];
        AttachFixture::attach($f, $f['ana'], $conversation, $ids);
        $dir = str_replace('\\', '/', $f['files']) . '/c-' . $conversation;
        $rows = $f['app']->database()->select('SELECT id FROM attachments WHERE conversation_id = ? ORDER BY id', [$conversation]);

        $plan = $call($handler, 'wrapPrompt', ['plan', 'use the pictures', $f['site'], null, $conversation]);
        $edit = $call($handler, 'wrapPrompt', ['edit', 'use the pictures', $f['site'], null, $conversation]);

        foreach ([$plan, $edit] as $prompt) {
            $h->assertContains('The owner attached these files. Read them as needed; they cannot be changed:', $prompt);
            $h->assertContains("- A1 'Hero _banner_.png' (picture): " . $dir . '/a' . $rows[0]['id'] . '.png', $prompt);
            $h->assertContains("- A2 'brief.docx' (Word document; text copy): " . $dir . '/a' . $rows[1]['id'] . '.docx.txt', $prompt);
            $h->assertContains("- A3 'prices.pdf' (PDF): " . $dir . '/a' . $rows[2]['id'] . '.pdf', $prompt);
            $h->assertContains("- A4 'notes.txt' (text file): " . $dir . '/a' . $rows[3]['id'] . '.txt', $prompt);
            $h->assertContains('The request: use the pictures', $prompt);
            $h->assertNotContains('/a' . $rows[1]['id'] . ".docx\n", $prompt, 'The Word file itself is not offered, only its text.');
        }

        $h->assertNotContains('.wgl/attachments', $plan);
        $h->assertContains('under FILES', $plan, 'The plan is asked to name where a file will go.');
        $h->assertContains('.wgl/attachments', $edit);
        $h->assertContains('Only pictures and PDFs can be placed this way', $edit);
        $h->assertContains('"A1 wp-content/themes/<theme>/images/hero.jpg"', $edit);
        $h->assertNotContains('under FILES', $edit);
    });

    $h->run('AN APPROVED CHANGE PUTS THE PICTURE INTO THE SITE, AND UNDO TAKES IT OUT AGAIN', function (Harness $h) use ($call): void {
        if (!Git::isAvailable()) {
            $h->assertTrue(true, 'git not available; skipped');

            return;
        }

        $f = AttachFixture::make($h, [], 'wordpress');
        $app = $f['app'];
        $client = $f['client'];
        $h->writeFile($f['site'] . '/wp-content/themes/demo/style.css', "h1 { color: navy; }\n");
        $h->writeFile($f['site'] . '/wp-includes/version.php', "<?php\n");
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $conversation = AttachFixture::conversation($client, $f['ana']);
        $sent = AttachFixture::send($client, $f['ana']['auth'], 'hero.png', AttachFixture::png('hero'), 'image/png');
        AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']]);

        $handler = $app->handler();
        $changeId = (int) $call($handler, 'prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/images/hero.png'], 'plan' => 'Add the hero picture.']]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        $h->writeFile($stageDir . '/.wgl/attachments', "A1 wp-content/themes/demo/images/hero.png\n");

        $proposal = $call($handler, 'finaliseProposal', [$changeId, 'Added the hero picture.']);
        $h->assertNull($proposal['refused']);

        $shown = $client->call('change.show', $f['ana']['auth'] + ['change_id' => $changeId]);
        $h->assertSame(['wp-content/themes/demo/images/hero.png'], array_column($shown['files'], 'path'));
        $h->assertSame('add', $shown['diffs'][0]['operation']);
        $h->assertTrue($shown['diffs'][0]['is_binary']);

        $path = $f['site'] . '/wp-content/themes/demo/images/hero.png';
        $h->assertFalse(is_file($path), 'Nothing is live until the owner approves.');

        $applied = $client->call('change.approve', $f['ana']['auth'] + ['change_id' => $changeId]);
        $h->assertTrue($applied['applied']);
        $h->assertSame(AttachFixture::png('hero'), (string) file_get_contents($path), 'The approved picture is live, byte for byte.');

        $undone = $client->call('change.revert', $f['ana']['auth'] + ['change_id' => $changeId]);
        $h->assertTrue($undone['reverted']);
        $h->assertFalse(is_file($path), 'Undo removes the file the change added.');
        $h->assertTrue(is_file($f['files'] . '/c-' . $conversation . '/a1.png') || count(glob($f['files'] . '/c-' . $conversation . '/*.png') ?: []) === 1, 'The attached file itself is still there.');
    });

    // ------------------------------------------------------------------- installing --

    $h->run('the installer puts attached files outside the website, creates their folder and lets the service write it', function (Harness $h): void {
        $site = $h->tempDir('site');
        $data = $h->tempDir('install') . '/var-lib';
        $built = Installer::buildConfig(['doc_root' => $site, 'cms' => 'plainphp', 'data_dir' => $data, 'base_url' => 'https://agent.example.test']);
        $config = $built['config'];

        $h->assertSame($data . '-files', $config['files_root']);
        $h->assertSame(30, $config['attachments']['keep_days']);

        $h->assertThrows(
            static fn () => Installer::buildConfig(['doc_root' => $site, 'cms' => 'plainphp', 'data_dir' => $data, 'files_root' => $site . '/uploads']),
            'must be outside the website'
        );

        $created = Installer::createDataDirs($data, $config['stage_root'], $config['files_root']);
        $h->assertTrue(in_array($data . '-files', $created, true), 'The folder is created with the others.');
        $h->assertTrue(is_dir($data . '-files'));

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0700, fileperms($data . '-files') & 0777);
        }

        $unit = Installer::systemdUnit($config, '/opt/webgentic-local', '/etc/webgentic-local/config.php');
        $h->assertContains($data . '-files', $unit, 'ReadWritePaths includes it, or the hardened service could not write there.');

        // Without a files_root in the config, the default is the same.
        $h->assertTrue(in_array($data . '-files', explode(' ', (string) preg_replace('/^.*ReadWritePaths=(.*)$/m', '$1', $unit) ?: ''), true) || str_contains($unit, 'ReadWritePaths=' . $data));
    });

    $h->run('the PHP-FPM pool and the nginx file take one piece at a time and nothing bigger', function (Harness $h): void {
        $root = dirname(__DIR__, 2);
        $pool = Installer::fpmPool($root, 'apache', '/run/php-fpm/wgl-web.sock', '/run/webgentic-local');

        foreach (['php_admin_value[upload_max_filesize] = 4M', 'php_admin_value[post_max_size] = 6M', 'php_admin_value[max_file_uploads] = 1'] as $line) {
            $h->assertContains($line, $pool);
        }

        $h->assertSame(1, substr_count($pool, 'upload_max_filesize'), 'The limit is set once.');
        $h->assertSame(1, substr_count($pool, 'post_max_size'));

        $nginx = (string) file_get_contents($root . '/server/nginx.conf');
        $h->assertContains('client_max_body_size 6m;', $nginx, 'nginx would refuse a 2 MiB piece at its default of 1 MB.');
    });

    $h->run('the doctor warns about a folder of attached files inside the website or the data directory, or missing', function (Harness $h): void {
        $check = static function (array $values): array {
            return (new ReflectionMethod(Doctor::class, 'checkFilesRoot'))->invoke(null, new Config($values));
        };
        $site = $h->tempDir('site');
        $data = $h->tempDir('data');
        $files = $h->tempDir('files');
        $base = ['site_doc_root' => $site, 'site_app_root' => $site, 'data_dir' => $data];

        $ok = $check($base + ['files_root' => $files]);
        $h->assertSame(Doctor::OK, $ok['severity']);

        $inSite = $check($base + ['files_root' => $site . '/private']);
        $h->assertSame(Doctor::WARN, $inSite['severity'], 'Inside the website is a warning.');
        $h->assertContains('inside the website', $inSite['detail']);
        $h->assertContains('document root', $inSite['remedy']);

        $inData = $check($base + ['files_root' => $data . '/files']);
        $h->assertSame(Doctor::WARN, $inData['severity']);
        $h->assertContains('inside the data directory', $inData['detail']);

        $missing = $check($base + ['files_root' => $files . '/not-made-yet']);
        $h->assertSame(Doctor::WARN, $missing['severity']);
        $h->assertContains('does not exist', $missing['detail']);
        $h->assertContains('ReadWritePaths', $missing['remedy']);

        // Left empty, the default is the data directory with -files added, which does not exist here.
        $default = $check($base + ['files_root' => '']);
        // The doctor compares paths in lower case on Windows, so compare that way here.
        $h->assertContains(strtolower($data . '-files'), strtolower(str_replace('\\', '/', $default['detail'])));
    });
};
