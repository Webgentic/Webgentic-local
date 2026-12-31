<?php

declare(strict_types=1);

use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Http\UploadLimits;
use Webgentic\Local\Tests\AttachFixture;
use Webgentic\Local\Tests\Harness;

/**
 * Attached files: who may touch an upload, what the limits are, what the agent may read and
 * write, and what happens when it asks for a picture to be put into the website.
 *
 * Everything runs against the real daemon code, real files in temporary folders and the real
 * guard process. There is no network and no Claude. The turn itself is covered in
 * tests/Integration/TurnWiringTest.php, which needs a stand-in for the CLI.
 */

return static function (Harness $h): void {
    $count = static fn (\Webgentic\Local\App $app, string $table): int => (int) $app->database()->selectOne('SELECT COUNT(*) AS c FROM ' . $table)['c'];

    // ------------------------------------------------------------------ who owns what --

    $h->run('A PERSON CANNOT SEND PIECES TO, DISCARD OR ATTACH ANOTHER PERSON\'S UPLOAD', function (Harness $h) use ($count): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $ana = $f['ana']['auth'];
        $ben = $f['ben']['auth'];

        $begin = $client->call('upload.begin', $ana + ['name' => 'a.txt', 'size' => 10, 'type' => 'text/plain']);
        $id = (string) $begin['upload_id'];
        $client->call('upload.piece', $ana + ['upload_id' => $id, 'offset' => 0, 'data' => base64_encode('01234')]);

        // Ben names Ana's upload. Every verb answers as if it did not exist.
        $h->assertThrows(
            static fn () => $client->call('upload.piece', $ben + ['upload_id' => $id, 'offset' => 5, 'data' => base64_encode('56789')]),
            'no longer open'
        );
        $h->assertSame(false, $client->call('upload.discard', $ben + ['upload_id' => $id])['discarded'], 'Ben cannot discard it.');
        $h->assertSame(5, AttachFixture::store($f)->find($f['ana']['id'], $id)['received'] ?? null, 'Nothing of Ben\'s reached it.');

        // Ana finishes it. Ben still cannot attach it to his own conversation.
        $done = $client->call('upload.piece', $ana + ['upload_id' => $id, 'offset' => 5, 'data' => base64_encode('56789')]);
        $h->assertTrue($done['complete']);

        $benConversation = AttachFixture::conversation($client, $f['ben']);
        $h->assertThrows(
            static fn () => $client->call('turn.start', $ben + ['conversation_id' => $benConversation, 'phase' => 'plan', 'prompt' => 'use it', 'attachments' => [$id]]),
            'no longer on the server'
        );

        // Nor can Ben start a turn in Ana's conversation, with or without her upload.
        $anaConversation = AttachFixture::conversation($client, $f['ana']);
        $h->assertThrows(
            static fn () => $client->call('turn.start', $ben + ['conversation_id' => $anaConversation, 'phase' => 'plan', 'prompt' => 'x', 'attachments' => [$id]]),
            'No such conversation'
        );

        $h->assertSame(0, $count($f['app'], 'turns'));
        $h->assertSame(0, $count($f['app'], 'attachments'));
        $h->assertNotNull(AttachFixture::store($f)->find($f['ana']['id'], $id), 'Ana\'s upload is still waiting for her.');
    });

    $h->run('an attachment looked up by its reference keeps the name it was given', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'summer-terrace.png', AttachFixture::png(), 'image/png');
        $ref = AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']])['attachments'][0]['ref'];

        $h->assertSame('summer-terrace.png', AttachFixture::conversationFiles($f)->byRef($conversation, $ref)['name'] ?? '');
    });

    $h->run('a person cannot preview another person\'s attachment', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $conversation = AttachFixture::conversation($client, $f['ana']);
        $sent = AttachFixture::send($client, $f['ana']['auth'], 'hero.png', AttachFixture::png(), 'image/png');
        $attached = AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']]);
        $attachmentId = $attached['attachments'][0]['id'];

        $mine = $client->call('attachment.preview', $f['ana']['auth'] + ['attachment_id' => $attachmentId]);
        $h->assertSame('image/png', $mine['type']);
        $h->assertSame(AttachFixture::png(), base64_decode((string) $mine['data'], true));

        // Someone else's attachment answers exactly like one that is gone.
        $theirs = $h->assertThrows(static fn () => $client->call('attachment.preview', $f['ben']['auth'] + ['attachment_id' => $attachmentId]));
        $gone = $h->assertThrows(static fn () => $client->call('attachment.preview', $f['ana']['auth'] + ['attachment_id' => 99999]));
        $h->assertSame('no longer available', $theirs->getMessage());
        $h->assertSame($gone->getMessage(), $theirs->getMessage());

        // And no one sees it in another person's history.
        $h->assertThrows(
            static fn () => $client->call('conversation.show', $f['ben']['auth'] + ['conversation_id' => $conversation]),
            'No such conversation'
        );
    });

    $h->run('an upload id can never name a path', function (Harness $h) use ($count): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $auth = $f['ana']['auth'];

        // A file that is really there, whose name a clumsy lookup might follow.
        $real = AttachFixture::send($client, $auth, 'a.txt', 'hello', 'text/plain');
        $conversation = AttachFixture::conversation($client, $f['ana']);

        foreach (['../../etc/passwd', '..\\..\\x', $real['id'] . '/../x', strtoupper($real['id']), substr($real['id'], 0, 23), $real['id'] . '0', str_repeat('g', 24), '', ' ', "\0"] as $evil) {
            $h->assertThrows(
                static fn () => $client->call('upload.piece', $auth + ['upload_id' => $evil, 'offset' => 0, 'data' => base64_encode('x')]),
                'no longer open',
                json_encode($evil) ?: 'id'
            );
            $h->assertSame(false, $client->call('upload.discard', $auth + ['upload_id' => $evil])['discarded']);
            $h->assertThrows(
                static fn () => $client->call('turn.start', $auth + ['conversation_id' => $conversation, 'phase' => 'plan', 'prompt' => 'x', 'attachments' => [$evil]]),
                'no longer on the server'
            );
        }

        $h->assertSame(0, $count($f['app'], 'turns'));
        $h->assertNotNull(AttachFixture::store($f)->find($f['ana']['id'], $real['id']), 'The real upload was not touched.');
    });

    $h->run('uploads sit in a folder of their own: private files, private folder, nothing in the website', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'a.txt', 'hello', 'text/plain');
        $dir = AttachFixture::store($f)->ownerDir($f['ana']['id']);

        $h->assertTrue(str_starts_with($dir, $f['data'] . '/uploads/'), 'Under the data directory, which turns may not read.');
        $h->assertSame(1, preg_match('#/uploads/[a-f0-9]{32}$#', $dir), 'The folder is named by a hash, not by the person.');
        $h->assertNotSame($dir, AttachFixture::store($f)->ownerDir($f['ben']['id']), 'Each person has their own.');
        $h->assertFalse(str_starts_with($dir, $f['site']), 'Not inside the website.');
        $h->assertTrue(is_file($dir . '/' . $sent['id'] . '.json'));
        $h->assertTrue(is_file($dir . '/' . $sent['id'] . '-1.txt'));
        $h->assertFalse(is_file($dir . '/' . $sent['id'] . '.part'), 'The piece file is gone once the file is judged.');

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0700, fileperms($dir) & 0777);
            $h->assertSame(0600, fileperms($dir . '/' . $sent['id'] . '-1.txt') & 0777);
            $h->assertSame(0600, fileperms($dir . '/' . $sent['id'] . '.json') & 0777);
        }
    });

    // ------------------------------------------------------------------------- limits --

    $h->run('pieces must arrive in order and never add up to more than was declared', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $auth = $f['ana']['auth'];
        $begin = $client->call('upload.begin', $auth + ['name' => 'a.txt', 'size' => 100, 'type' => 'text/plain']);
        $id = (string) $begin['upload_id'];
        $piece = static fn (int $offset, int $length) => $client->call('upload.piece', $auth + [
            'upload_id' => $id,
            'offset' => $offset,
            'data' => base64_encode(str_repeat('a', $length)),
        ]);

        $h->assertSame(2097152, $begin['piece_bytes'], 'The daemon offers 2 MiB pieces.');
        $h->assertSame(1, preg_match('/^[a-f0-9]{24}$/', $id));

        $h->assertThrows(static fn () => $piece(10, 5), 'out of step', 'A gap at the start.');
        $h->assertSame(0, $piece(0, 60)['received'] - 60);
        $h->assertThrows(static fn () => $piece(0, 10), 'out of step', 'The same stretch twice.');
        $h->assertThrows(static fn () => $piece(30, 10), 'out of step', 'An overlap.');
        $h->assertThrows(static fn () => $piece(70, 10), 'out of step', 'A gap.');
        $h->assertThrows(static fn () => $piece(60, 50), 'out of step', 'More than the 100 bytes it said it was.');
        $h->assertThrows(
            static fn () => $client->call('upload.piece', $auth + ['upload_id' => $id, 'offset' => 60, 'data' => '']),
            'was empty'
        );
        $h->assertThrows(
            static fn () => $client->call('upload.piece', $auth + ['upload_id' => $id, 'offset' => 60, 'data' => '***not base64***']),
            'could not be read'
        );

        $h->assertSame(60, AttachFixture::store($f)->find($f['ana']['id'], $id)['received'] ?? null, 'None of the refused pieces was kept.');
        $done = $piece(60, 40);
        $h->assertTrue($done['complete']);
        $h->assertSame(100, $done['received']);
        $h->assertThrows(static fn () => $piece(100, 1), 'no longer open', 'A finished upload takes nothing more.');
    });

    $h->run('a piece may not be larger than 2 MiB', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $auth = $f['ana']['auth'];
        $id = (string) $f['client']->call('upload.begin', $auth + ['name' => 'big.txt', 'size' => 4 * 1024 * 1024, 'type' => 'text/plain'])['upload_id'];

        $h->assertThrows(
            static fn () => $f['client']->call('upload.piece', $auth + ['upload_id' => $id, 'offset' => 0, 'data' => base64_encode(str_repeat('a', 2097153))]),
            'too big'
        );
        $ok = $f['client']->call('upload.piece', $auth + ['upload_id' => $id, 'offset' => 0, 'data' => base64_encode(str_repeat('a', 2097152))]);
        $h->assertSame(2097152, $ok['received'], 'Exactly 2 MiB is fine, and fits in one bridge frame.');
        $h->assertTrue(strlen(base64_encode(str_repeat('a', 2097152))) + 2000 < 4 * 1024 * 1024, 'A full piece fits under the 4 MiB frame limit.');
    });

    $h->run('an empty file, a file over 99 MB and the 61st waiting file are refused at the start', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $auth = $f['ana']['auth'];
        $begin = static fn (int $size) => $client->call('upload.begin', $auth + ['name' => 'a.bin', 'size' => $size, 'type' => 'x/y']);

        $h->assertThrows(static fn () => $begin(0), 'That file is empty.');
        $h->assertThrows(static fn () => $begin(-5), 'That file is empty.');
        $h->assertThrows(static fn () => $begin(101 * 1024 * 1024), 'That file is too large. The limit is 99 MB per file.');
        $h->assertThrows(static fn () => $begin(103809025), 'too large');
        $h->assertSame(2097152, $begin(103809024)['piece_bytes'], 'Exactly 99 MB is allowed.');

        // 59 more, so 60 are waiting. The 61st is refused, and so is anything once 1 GB is waiting.
        for ($i = 0; $i < 59; $i++) {
            $begin(10);
        }

        $h->assertThrows(static fn () => $begin(10), 'Too many files are waiting to be sent. Send or remove some first.');

        // Another person is not affected.
        $h->assertSame(2097152, $client->call('upload.begin', $f['ben']['auth'] + ['name' => 'a.bin', 'size' => 10, 'type' => 'x/y'])['piece_bytes']);
    });

    $h->run('1 GB of waiting files is the other ceiling, and discarding makes room', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $auth = $f['ana']['auth'];
        $ids = [];

        for ($i = 0; $i < 10; $i++) {
            $ids[] = (string) $client->call('upload.begin', $auth + ['name' => 'a.bin', 'size' => 103809024, 'type' => 'x/y'])['upload_id'];
        }

        $h->assertThrows(
            static fn () => $client->call('upload.begin', $auth + ['name' => 'a.bin', 'size' => 103809024, 'type' => 'x/y']),
            'Too many files are waiting'
        );

        $h->assertTrue($client->call('upload.discard', $auth + ['upload_id' => $ids[0]])['discarded']);
        $h->assertSame(2097152, $client->call('upload.begin', $auth + ['name' => 'a.bin', 'size' => 103809024, 'type' => 'x/y'])['piece_bytes']);
    });

    // -------------------------------------------------------- a turn names its files --

    $h->run('A TURN THAT NAMES A FILE THAT IS UNFINISHED, UNKNOWN, REFUSED OR TOO MANY IS REFUSED AND RECORDS NOTHING', function (Harness $h) use ($count): void {
        $f = AttachFixture::make($h);
        $client = $f['client'];
        $auth = $f['ana']['auth'];
        $conversation = AttachFixture::conversation($client, $f['ana']);

        $good = AttachFixture::send($client, $auth, 'good.txt', 'fine', 'text/plain');
        $unfinished = (string) $client->call('upload.begin', $auth + ['name' => 'half.png', 'size' => 50, 'type' => 'image/png'])['upload_id'];
        $client->call('upload.piece', $auth + ['upload_id' => $unfinished, 'offset' => 0, 'data' => base64_encode(AttachFixture::png())]);
        $program = AttachFixture::send($client, $auth, 'tool.png', "\x7FELF" . str_repeat("\0", 60), 'image/png');
        $h->assertCount(1, $program['last']['rejected']);

        $start = static fn (array $ids, string $phase = 'plan') => $client->call('turn.start', $auth + [
            'conversation_id' => $conversation,
            'phase' => $phase,
            'prompt' => 'use these',
            'plan' => 'a plan',
            'files' => ['index.php'],
            'attachments' => $ids,
        ]);

        $h->assertThrows(static fn () => $start([$unfinished]), 'half.png had not finished uploading');
        $h->assertThrows(static fn () => $start([$good['id'], $unfinished]), 'had not finished uploading', 'One bad file refuses the whole turn.');
        $h->assertThrows(static fn () => $start([$program['id']]), 'tool.png could not be used: that file type is not allowed');
        $h->assertThrows(static fn () => $start([str_repeat('a', 24)]), 'no longer on the server');
        $h->assertThrows(static fn () => $start([$unfinished], 'edit'), 'had not finished uploading', 'An editing turn is refused the same way.');
        $h->assertThrows(static fn () => $start(array_fill(0, 11, $good['id'])), 'up to 10 files');
        $h->assertThrows(static fn () => $start(array_map(static fn (int $i): string => sprintf('%024x', $i), range(1, 11))), 'up to 10 files');

        $h->assertSame(0, $count($f['app'], 'turns'), 'No turn was recorded.');
        $h->assertSame(0, $count($f['app'], 'attachments'));
        $h->assertSame(0, $count($f['app'], 'changes'), 'No working copy was made for an editing turn.');
        $h->assertFalse(is_dir($f['files'] . '/c-' . $conversation), 'No folder was made for the conversation.');
        $h->assertSame([], glob($f['data'] . '-stage/*') ?: []);

        // Nothing was lost: the finished upload is still waiting, and the half one can go on.
        $h->assertSame('ready', AttachFixture::store($f)->find($f['ana']['id'], $good['id'])['status'] ?? null);
        $h->assertSame('open', AttachFixture::store($f)->find($f['ana']['id'], $unfinished)['status'] ?? null);
    });

    // ------------------------------------------------------------------ the guard --

    $guardFor = static function (Harness $h, Sandbox $sandbox): callable {
        $files = $sandbox->writeFiles($h->tempDir('guard') . '/turn');

        return static function (string $tool, array $input) use ($files, $sandbox): array {
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([PHP_BINARY, Sandbox::guardPath(), '--rules', $files['rules']], $descriptors, $pipes);
            fwrite($pipes[0], json_encode([
                'hook_event_name' => 'PreToolUse',
                'tool_name' => $tool,
                'tool_input' => $input,
                'cwd' => Sandbox::slashes($sandbox->workDir()),
            ]) . "\n");
            $stderr = (string) stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), $stderr];
        };
    };

    /**
     * A site, a staging copy and a files root holding two conversations' folders.
     *
     * @return array{site: string, stage: string, data: string, root: string, mine: string, other: string}
     */
    $guardLayout = static function (Harness $h): array {
        $site = $h->tempDir('site');
        $root = $h->tempDir('files');
        $h->writeFile($site . '/index.php', "<?php echo 'hi';\n");
        $h->writeFile($root . '/c-7/a1.png', AttachFixture::png());
        $h->writeFile($root . '/c-7/a2.pdf', "%PDF-1.4\n");
        $h->writeFile($root . '/c-9/a1.png', AttachFixture::png());
        $h->writeFile($root . '/stray.txt', 'at the top of the files root');

        return [
            'site' => $site,
            'stage' => $h->tempDir('stage'),
            'data' => $h->tempDir('data'),
            'root' => $root,
            'mine' => $root . '/c-7',
            'other' => $root . '/c-9',
        ];
    };

    $sandboxOf = static fn (string $phase, array $l, ?string $attach): Sandbox => new Sandbox(
        $phase,
        $l['site'],
        $phase === Sandbox::PHASE_EDIT ? $l['stage'] : null,
        [$l['data']],
        [$l['site']],
        ['wp-config.php', '.env'],
        ['.htaccess'],
        $attach
    );

    $h->run('THE GUARD LETS A TURN READ ITS OWN CONVERSATION\'S FILES AND NEVER CHANGE THEM', function (Harness $h) use ($guardFor, $guardLayout, $sandboxOf): void {
        foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
            $l = $guardLayout($h);
            $guard = $guardFor($h, $sandboxOf($phase, $l, $l['mine']));

            $h->assertSame(0, $guard('Read', ['file_path' => $l['mine'] . '/a1.png'])[0], $phase . ': Read');
            $h->assertSame(0, $guard('Glob', ['pattern' => '*', 'path' => $l['mine']])[0], $phase . ': Glob in the folder');
            $h->assertSame(0, $guard('Glob', ['pattern' => Sandbox::slashes($l['mine']) . '/*.pdf'])[0], $phase . ': Glob by absolute pattern');
            $h->assertSame(0, $guard('Grep', ['pattern' => 'PDF', 'path' => $l['mine']])[0], $phase . ': Grep');

            foreach (['Write' => ['file_path' => $l['mine'] . '/a3.png', 'content' => 'x'], 'Edit' => ['file_path' => $l['mine'] . '/a1.png', 'old_string' => 'a', 'new_string' => 'b']] as $tool => $input) {
                [$code, $message] = $guard($tool, $input);

                $h->assertSame(2, $code, $phase . ': ' . $tool . ' is refused.');
                $h->assertContains(
                    $phase === Sandbox::PHASE_EDIT ? 'Refused: attached files cannot be changed.' : 'tool is not available in this phase',
                    $message,
                    'The planning phase has no write tool at all; the editing phase has one, and it still cannot reach these files.'
                );
            }

            [$code] = $guard('Write', ['file_path' => $l['mine'] . '/new/deeper.txt', 'content' => 'x']);
            $h->assertSame(2, $code, $phase . ': not even a new file in a new folder under it.');
            $h->assertFalse(is_file($l['mine'] . '/new/deeper.txt'));

            // Everything the person's other files and the rest of the files root hold is out of
            // reach, because only this conversation's folder is a read root.
            foreach (
                [
                    'another conversation' => $l['other'] . '/a1.png',
                    'the folder above' => $l['root'] . '/stray.txt',
                    'a climb out of the folder' => $l['mine'] . '/../c-9/a1.png',
                    'the same, spelled with a dot first' => $l['mine'] . '/./../c-9/a1.png',
                ] as $label => $path
            ) {
                [$code, $message] = $guard('Read', ['file_path' => $path]);

                $h->assertSame(2, $code, $phase . ': ' . $label);
                $h->assertContains('outside the website', $message, $label);
            }

            $h->assertSame(2, $guard('Grep', ['pattern' => 'x', 'path' => $l['other']])[0], $phase . ': Grep in another conversation');
            $h->assertSame(2, $guard('Glob', ['pattern' => '*', 'path' => $l['root']])[0], $phase . ': Glob over the whole files root');
            $h->assertSame(2, $guard('Glob', ['pattern' => Sandbox::slashes($l['other']) . '/*'])[0], $phase . ': Glob by absolute pattern in another conversation');
        }
    });

    $h->run('the guard reads nothing under the files root when the turn has no attached files', function (Harness $h) use ($guardFor, $guardLayout, $sandboxOf): void {
        $l = $guardLayout($h);
        $guard = $guardFor($h, $sandboxOf(Sandbox::PHASE_EDIT, $l, null));

        $h->assertSame(2, $guard('Read', ['file_path' => $l['mine'] . '/a1.png'])[0], 'Deny by default.');
        $h->assertSame(0, $guard('Read', ['file_path' => $l['site'] . '/index.php'])[0], 'The website is still readable.');
    });

    $h->run('an edit turn may write the list of attached files to place, and no other marker', function (Harness $h) use ($guardFor, $guardLayout, $sandboxOf): void {
        $l = $guardLayout($h);
        $guard = $guardFor($h, $sandboxOf(Sandbox::PHASE_EDIT, $l, $l['mine']));

        $h->assertSame(0, $guard('Write', ['file_path' => $l['stage'] . '/.wgl/attachments', 'content' => "A1 images/hero.png\n"])[0]);
        $h->assertSame(0, $guard('Write', ['file_path' => $l['stage'] . '/.wgl/deletions', 'content' => "old.php\n"])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $l['stage'] . '/.wgl/other', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $l['stage'] . '/.wgl/attachments/x', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $l['stage'] . '/.wgl/attachments.php', 'content' => 'x'])[0]);
    });

    $h->run('a link inside the attached files that points elsewhere is not followed', function (Harness $h) use ($guardFor, $guardLayout, $sandboxOf): void {
        $l = $guardLayout($h);
        $h->writeFile($l['data'] . '/secret.txt', 'the install\'s own data');

        if (!@symlink($l['data'] . '/secret.txt', $l['mine'] . '/a9.txt')) {
            $h->assertTrue(true, 'Links cannot be made here; skipped.');

            return;
        }

        $guard = $guardFor($h, $sandboxOf(Sandbox::PHASE_PLAN, $l, $l['mine']));

        $h->assertSame(2, $guard('Read', ['file_path' => $l['mine'] . '/a9.txt'])[0], 'The link resolves into the data directory, which is refused.');
    });

    // ---------------------------------------------------- asking for a file to be placed --

    /**
     * A WordPress site with a working copy open, and attachments to place.
     *
     * Ana's conversation has A1 a picture, A2 a PDF, A3 a text file, A4 a JPEG. Ben's has five
     * attachments, so his A5 is a reference Ana's conversation does not have.
     */
    $placement = static function (Harness $h): array {
        $f = AttachFixture::make($h, [], 'wordpress');
        $h->writeFile($f['site'] . '/wp-content/themes/demo/style.css', "h1 { color: navy; }\n");
        $h->writeFile($f['site'] . '/wp-includes/version.php', "<?php\n");
        $client = $f['client'];

        $conversation = AttachFixture::conversation($client, $f['ana']);
        $ids = [
            AttachFixture::send($client, $f['ana']['auth'], 'hero.png', AttachFixture::png(), 'image/png')['id'],
            AttachFixture::send($client, $f['ana']['auth'], 'prices.pdf', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n%%EOF\n", 'application/pdf')['id'],
            AttachFixture::send($client, $f['ana']['auth'], 'notes.txt', "just words\n", 'text/plain')['id'],
            AttachFixture::send($client, $f['ana']['auth'], 'photo.jpeg', "\xFF\xD8\xFF\xE0\x00\x10JFIF" . str_repeat("\0", 30), 'image/jpeg')['id'],
        ];
        $attached = AttachFixture::attach($f, $f['ana'], $conversation, $ids);

        $benConversation = AttachFixture::conversation($client, $f['ben']);
        $benIds = [];

        for ($i = 0; $i < 5; $i++) {
            $benIds[] = AttachFixture::send($client, $f['ben']['auth'], 'ben' . $i . '.png', AttachFixture::png('ben' . $i), 'image/png')['id'];
        }

        AttachFixture::attach($f, $f['ben'], $benConversation, $benIds);

        $handler = $f['app']->handler();
        $call = static function (string $method, array $arguments) use ($handler) {
            return (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };

        $changeId = (int) $call('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'Add the pictures.']]);
        $stageDir = (string) $f['app']->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        $stage = new Stage($stageDir, $f['site'], DenyList::forInstall($f['app']->adapter(), $f['site'], []));

        return [
            'f' => $f,
            'conversation' => $conversation,
            'attached' => $attached['attachments'],
            'changeId' => $changeId,
            'stageDir' => $stageDir,
            'stage' => $stage,
            // Write the agent's list and run the step that ends an edit turn.
            'propose' => static function (string $list) use ($call, $changeId, $stageDir): array {
                $h = dirname($stageDir . '/.wgl/attachments');
                @mkdir($h, 0700, true);
                file_put_contents($stageDir . '/.wgl/attachments', $list);

                return $call('finaliseProposal', [$changeId, 'Added the pictures.']);
            },
        ];
    };

    $h->run('an allowed picture, PDF and JPEG are staged and appear in the diff as added binary files', function (Harness $h) use ($placement): void {
        $p = $placement($h);
        $h->assertSame(['A1', 'A2', 'A3', 'A4'], array_column($p['attached'], 'ref'));

        $proposal = $p['propose'](
            "A1 wp-content/themes/demo/images/hero.png\n"
            . "A2 wp-content/themes/demo/files/prices.pdf\n"
            . "A4 wp-content/themes/demo/images/photo.jpeg\n"
        );

        $h->assertNull($proposal['refused'], (string) ($proposal['refused'] ?? ''));
        $h->assertSame(0, $proposal['refused_placements']);

        $byPath = array_column($proposal['files'], null, 'path');
        $h->assertSame(
            ['wp-content/themes/demo/files/prices.pdf', 'wp-content/themes/demo/images/hero.png', 'wp-content/themes/demo/images/photo.jpeg'],
            array_keys($byPath)
        );

        foreach ($byPath as $path => $diff) {
            $h->assertSame('add', $diff['operation'], $path);
            $h->assertTrue($diff['is_binary'], $path . ' is binary by its extension.');
            $h->assertContains('Binary file. Added', $diff['unified'], $path);
        }

        $h->assertSame(AttachFixture::png(), (string) file_get_contents($p['stageDir'] . '/wp-content/themes/demo/images/hero.png'));
        $h->assertFalse(is_file($p['f']['site'] . '/wp-content/themes/demo/images/hero.png'), 'Nothing reaches the live site before approval.');
        $h->assertSame(
            hash('sha256', AttachFixture::png()),
            $byPath['wp-content/themes/demo/images/hero.png']['after_sha'],
            'The diff carries the hash of the picture the owner will approve.'
        );
    });

    $h->run('a placement replaces the empty file the plan staged for a new path', function (Harness $h) use ($placement): void {
        $p = $placement($h);

        // The plan listed the target, so the working copy already holds an empty placeholder.
        $h->assertTrue($p['stage']->add('wp-content/themes/demo/images/hero.png')->allowed);
        $h->assertSame('', (string) file_get_contents($p['stageDir'] . '/wp-content/themes/demo/images/hero.png'));

        $proposal = $p['propose']("A1 wp-content/themes/demo/images/hero.png\n");

        $h->assertNull($proposal['refused']);
        $h->assertSame(AttachFixture::png(), (string) file_get_contents($p['stageDir'] . '/wp-content/themes/demo/images/hero.png'));
    });

    $h->run('EVERY REQUEST THAT IS NOT A CLEAN PICTURE OR PDF OF THIS CONVERSATION AT AN ALLOWED PATH IS REFUSED, AND NOTHING IS STAGED FOR IT', function (Harness $h) use ($placement): void {
        $p = $placement($h);

        $bad = [
            'A1 wp-content/themes/demo/evil.php',              // a script: the extension is not the picture's
            'A1 wp-content/themes/demo/x.jpg',                 // a different picture type
            'A1 wp-content/themes/demo/x',                     // no extension at all
            'A4 wp-content/themes/demo/x.png',                 // a JPEG named as a PNG
            'A1 wp-includes/x.png',                            // WordPress core: not a content path
            'A1 index.png',                                    // the site's root: not a content path
            'A1 wp-content/uploads/x.png',                     // not one of the adapter\'s folders
            'A9 wp-content/themes/demo/x.png',                 // no such attachment
            'A5 wp-content/themes/demo/ben.png',               // a reference only another conversation has
            'A3 wp-content/themes/demo/x.txt',                 // a text attachment: the agent writes text itself
            'A1 ../outside.png',                               // climbs out
            'A1 wp-content/themes/../../outside.png',          // climbs out after going down
            'A1 /etc/x.png',                                   // absolute
            'A1 C:/x.png',                                     // a drive
            'A1 .wgl/x.png',                                   // the working copy\'s own folder
            'A1 .WGL/x.png',
            'A1 .git/x.png',                                   // never a path the agent may write
            'A1 wp-content/themes/demo/.htaccess.png',         // not .htaccess, but protected names stay protected below
            'hero.png',                                        // no reference
            'a1 wp-content/themes/demo/x.png',                 // references are upper case
            'A01 wp-content/themes/demo/x.png',
            'A1',                                              // no path
        ];

        $proposal = $p['propose'](
            "A1 wp-content/themes/demo/images/ok.png\n" . implode("\n", $bad) . "\n"
        );

        $h->assertNull($proposal['refused'], (string) ($proposal['refused'] ?? ''));
        // `.htaccess.png` is only a name and is not protected, so that one line is allowed.
        $h->assertSame(count($bad) - 1, $proposal['refused_placements'], 'Every other line is counted as refused.');
        $h->assertSame(
            ['wp-content/themes/demo/.htaccess.png', 'wp-content/themes/demo/images/ok.png'],
            array_column($proposal['files'], 'path'),
            'Nothing else was staged.'
        );
        $h->assertSame(
            ['wp-content/themes/demo/.htaccess.png', 'wp-content/themes/demo/images/ok.png', 'wp-content/themes/demo/style.css'],
            $p['stage']->files()
        );
        $h->assertFalse(is_file($p['f']['site'] . '/outside.png') || is_file(dirname($p['f']['site']) . '/outside.png'));
    });

    $h->run('a placed file is only ever a copy of the stored file, never anything a link points at', function (Harness $h) use ($placement): void {
        $p = $placement($h);

        // The agent can make links in its working copy. A placement must not write through one.
        $outside = $h->tempDir('outside');
        $h->writeFile($outside . '/victim.png', 'original');

        if (!@symlink($outside, $p['stageDir'] . '/wp-content/themes/demo/linked')) {
            $h->assertTrue(true, 'Links cannot be made here; skipped.');

            return;
        }

        $source = $p['f']['files'] . '/c-' . $p['conversation'] . '/' . basename((string) glob($p['f']['files'] . '/c-' . $p['conversation'] . '/a1.*')[0]);

        $folder = $p['stage']->place('wp-content/themes/demo/linked/victim.png', $source);
        $h->assertFalse($folder->allowed, 'A link in the path refuses the placement.');
        $h->assertSame('original', (string) file_get_contents($outside . '/victim.png'));

        @symlink($outside . '/victim.png', $p['stageDir'] . '/wp-content/themes/demo/swapped.png');
        $target = $p['stage']->place('wp-content/themes/demo/swapped.png', $source);
        $h->assertFalse($target->allowed, 'A link at the target refuses it too.');
        $h->assertSame('original', (string) file_get_contents($outside . '/victim.png'));

        // A link that stays inside the working copy is refused as well: a path with a link in
        // it is not one this code will write to, wherever the link leads.
        @mkdir($p['stageDir'] . '/wp-content/themes/demo/images', 0700, true);
        $h->assertTrue(@symlink($p['stageDir'] . '/wp-content/themes/demo/images', $p['stageDir'] . '/wp-content/themes/demo/inner'));
        $inside = $p['stage']->place('wp-content/themes/demo/inner/x.png', $source);
        $h->assertFalse($inside->allowed, 'A link inside the stage is still a link.');
        $h->assertContains('not an ordinary folder', $inside->reason);
        $h->assertFalse(is_file($p['stageDir'] . '/wp-content/themes/demo/images/x.png'), 'Nothing was written through it.');
    });

    $h->run('a file linked to something outside is replaced, not written through', function (Harness $h) use ($placement): void {
        $p = $placement($h);
        $outside = $h->tempDir('outside');
        $h->writeFile($outside . '/victim.png', 'original');
        @mkdir($p['stageDir'] . '/wp-content/themes/demo/images', 0700, true);

        if (!@link($outside . '/victim.png', $p['stageDir'] . '/wp-content/themes/demo/images/hard.png')) {
            $h->assertTrue(true, 'Hard links cannot be made here; skipped.');

            return;
        }

        $source = (string) glob($p['f']['files'] . '/c-' . $p['conversation'] . '/a1.*')[0];
        $h->assertTrue($p['stage']->place('wp-content/themes/demo/images/hard.png', $source)->allowed);
        $h->assertSame('original', (string) file_get_contents($outside . '/victim.png'), 'The other name for the file is untouched.');
        $h->assertSame(AttachFixture::png(), (string) file_get_contents($p['stageDir'] . '/wp-content/themes/demo/images/hard.png'));
    });

    $h->run('a picture with a credential inside it is refused like any other change', function (Harness $h): void {
        $f = AttachFixture::make($h, [], 'wordpress');
        $h->writeFile($f['site'] . '/wp-content/themes/demo/style.css', "h1 {}\n");
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        // Built from pieces so this file holds no credential-shaped text.
        $key = 'AK' . 'IA' . 'IOSFODNN7EXAMPLE';
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'leak.png', AttachFixture::png($key), 'image/png');
        AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']]);

        $handler = $f['app']->handler();
        $call = static fn (string $method, array $arguments) => (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        $changeId = (int) $call('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'x']]);
        $stageDir = (string) $f['app']->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        @mkdir($stageDir . '/.wgl', 0700, true);
        file_put_contents($stageDir . '/.wgl/attachments', "A1 wp-content/themes/demo/images/leak.png\n");

        $proposal = $call('finaliseProposal', [$changeId, 'Added it.']);

        $h->assertContains('credential', (string) $proposal['refused']);
        $h->assertSame([], $proposal['files']);
        $h->assertSame('refused', $f['app']->database()->selectOne('SELECT status FROM changes WHERE id = ?', [$changeId])['status']);
        $h->assertFalse(is_dir($stageDir), 'The working copy is deleted.');
    });

    // ------------------------------------------------------------------- the web tier --

    $h->run('THE WEB TIER READS ONLY A FILE PHP RECEIVED, FORWARDS IT, AND DELETES ITS COPY AT ONCE', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $kernel = new Kernel($f['app']->config(), $f['client']);
        $auth = $f['ana']['auth'];
        $headers = ['cookie' => 'wgl_session=' . $auth['token'], 'x-wgl-csrf' => $auth['csrf']];

        $begin = $kernel->handle(new Request('POST', '/api/uploads', [], $headers + ['content-type' => 'application/json'], '', ['name' => 'a.txt', 'size' => 5, 'type' => 'text/plain'], '203.0.113.9'));
        $h->assertSame(201, $begin->status, $begin->body);
        /** @var array{upload_id: string, piece_bytes: int} $started */
        $started = json_decode($begin->body, true);
        $h->assertTrue($started['piece_bytes'] >= 262144 && $started['piece_bytes'] <= 2097152, 'The piece size is the daemon\'s, lowered to what this PHP takes.');

        // A temporary file, as PHP would have made. Real uploads cannot be made in a CLI test,
        // so the request carries the same shape that Request::fromGlobals() produces.
        $tmp = $h->tempDir('php-upload') . '/phpABC123';
        file_put_contents($tmp, 'hello');
        $piece = static fn (array $files, string $offset = '0'): \Webgentic\Local\Http\Response => $kernel->handle(new Request(
            'POST',
            '/api/uploads/' . $started['upload_id'] . '/piece',
            ['offset' => $offset],
            $headers,
            '',
            [],
            '203.0.113.9',
            false,
            $files
        ));

        $missing = $piece([]);
        $h->assertSame(400, $missing->status);
        $h->assertContains('Part of the file did not arrive (code 4).', $missing->body);

        $tooBig = $piece(['piece' => ['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'tmp_name' => '']]);
        $h->assertSame(400, $tooBig->status);
        $h->assertContains('(code 1)', $tooBig->body);

        $sent = $piece(['piece' => ['error' => UPLOAD_ERR_OK, 'size' => 5, 'tmp_name' => $tmp]]);
        $h->assertSame(200, $sent->status, $sent->body);
        $h->assertFalse(is_file($tmp), 'The web tier deleted its temporary file as soon as it had read it.');
        $reply = json_decode($sent->body, true);
        $h->assertTrue($reply['complete']);
        $h->assertSame('text', $reply['accepted'][0]['kind']);
        $h->assertSame([], glob($f['site'] . '/*') ?: [], 'Nothing was written under the website.');

        // The offset comes from the query string, and a wrong one is the daemon's refusal.
        $again = $h->tempDir('php-upload') . '/phpDEF456';
        file_put_contents($again, 'x');
        $late = $piece(['piece' => ['error' => UPLOAD_ERR_OK, 'size' => 1, 'tmp_name' => $again]], '5');
        $h->assertSame(400, $late->status);
        $h->assertFalse(is_file($again), 'Even a refused piece\'s temporary file is deleted.');
    });

    $h->run('a path in $_FILES is trusted only when PHP made the file, so a request cannot make it read another file', function (Harness $h): void {
        $victim = $h->tempDir('victim') . '/secret.txt';
        file_put_contents($victim, 'not an upload');

        $request = Request::fromGlobals(
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/uploads/x/piece'],
            '',
            '',
            [
                'piece' => ['name' => 'a.png', 'tmp_name' => $victim, 'error' => UPLOAD_ERR_OK, 'size' => 13],
                'list' => ['name' => ['a'], 'tmp_name' => [$victim], 'error' => [0], 'size' => [1]],
            ]
        );

        // is_uploaded_file() is true only for a file PHP's own upload handling made. Here none
        // was, so the path is dropped and the file counts as missing.
        $h->assertSame('', $request->files['piece']['tmp_name']);
        $h->assertSame(UPLOAD_ERR_NO_FILE, $request->files['piece']['error']);
        $h->assertFalse(isset($request->files['list']), 'A field sent as an array is ignored.');
        $h->assertSame('not an upload', (string) file_get_contents($victim));
    });

    $h->run('a picture is served as one of four image types, never to be sniffed, never to be cached', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $kernel = new Kernel($f['app']->config(), $f['client']);
        $conversation = AttachFixture::conversation($f['client'], $f['ana']);
        $sent = AttachFixture::send($f['client'], $f['ana']['auth'], 'hero.png', AttachFixture::png(), 'image/png');
        $id = AttachFixture::attach($f, $f['ana'], $conversation, [$sent['id']])['attachments'][0]['id'];
        $headers = ['cookie' => 'wgl_session=' . $f['ana']['auth']['token']];

        $response = $kernel->handle(new Request('GET', '/api/attachments/' . $id . '/preview', [], $headers, '', [], '203.0.113.9'));

        $h->assertSame(200, $response->status);
        $h->assertSame(AttachFixture::png(), $response->body);
        $h->assertSame('image/png', $response->headers['Content-Type'] ?? '');
        $h->assertSame('nosniff', $response->headers['X-Content-Type-Options'] ?? '');
        $h->assertSame('inline', $response->headers['Content-Disposition'] ?? '');
        $h->assertSame('private, no-store', $response->headers['Cache-Control'] ?? '');
        $h->assertContains("default-src 'self'", (string) ($response->headers['Content-Security-Policy'] ?? ''), 'The usual security headers are on it too.');
        $h->assertSame('DENY', $response->headers['X-Frame-Options'] ?? '');

        $other = $kernel->handle(new Request('GET', '/api/attachments/' . $id . '/preview', [], ['cookie' => 'wgl_session=' . $f['ben']['auth']['token']], '', [], '203.0.113.9'));
        $h->assertSame(400, $other->status, 'Someone else gets a refusal, not the picture.');
        $h->assertNotContains('PNG', $other->body);
    });

    $h->run('the piece size follows what this PHP will take in one request, and is never below 256 KiB', function (Harness $h): void {
        $h->assertSame(4194304, UploadLimits::iniBytes('4M'));
        $h->assertSame(524288, UploadLimits::iniBytes('512K'));
        $h->assertSame(1073741824, UploadLimits::iniBytes('1G'));
        $h->assertSame(2048, UploadLimits::iniBytes('2048'));
        $h->assertSame(PHP_INT_MAX, UploadLimits::iniBytes('0'), '0 means no limit for post_max_size.');
        $h->assertSame(PHP_INT_MAX, UploadLimits::iniBytes('-1'));
        $h->assertSame(PHP_INT_MAX, UploadLimits::iniBytes(false));
        $h->assertSame(PHP_INT_MAX, UploadLimits::iniBytes('lots'));

        $mib = 1048576;
        $h->assertSame(2 * $mib, UploadLimits::pieceBytes(2 * $mib, 4 * $mib, 6 * $mib), 'The pool the installer writes takes full pieces.');
        $h->assertSame(2 * $mib - 65536, UploadLimits::pieceBytes(2 * $mib, 2 * $mib, 8 * $mib), 'PHP\'s stock 2M limit gives a little under 2 MiB.');
        $h->assertSame(3 * $mib - 65536, UploadLimits::pieceBytes(8 * $mib, 8 * $mib, 3 * $mib));
        $h->assertSame(262144, UploadLimits::pieceBytes(2 * $mib, 100000, 8 * $mib), 'Never below 256 KiB.');
        $h->assertSame(2 * $mib, UploadLimits::pieceBytes(2 * $mib, PHP_INT_MAX, PHP_INT_MAX), 'No limit at all gives the daemon\'s size.');
    });

    $h->run('the bridge knows the four new verbs and one piece limit shared by both tiers', function (Harness $h): void {
        $h->assertSame(2097152, Protocol::MAX_PIECE_BYTES);

        foreach (['upload.begin', 'upload.piece', 'upload.discard', 'attachment.preview'] as $verb) {
            $h->assertTrue(Protocol::isVerb($verb), $verb);
        }
    });
};
