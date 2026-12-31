<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * `wgl changes` filters by state, file, words and end day, lists as CSV, shows the request and
 * note in its JSON, prints one change as a patch file, and lists its own options.
 */

return static function (Harness $h): void {
    $runWith = static function (string $config): callable {
        return static function (array $args) use ($config): array {
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', 'changes', '--config', $config], $args),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out, $err];
        };
    };

    $setUp = static function (Harness $h) use ($runWith): array {
        $dir = $h->tempDir('wgl-cli-18');
        $made = $h->makeApp(['database_path' => $dir . '/wgl.sqlite', 'base_url' => 'https://agent.example.test'], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        Migrations::run($app->database());

        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $db = $app->database();
        $now = time();
        $today = intdiv($now, 86400) * 86400;

        $conversation = static function (int $user, string $title) use ($db, $now): int {
            $db->execute('INSERT INTO conversations (user_id, title, created_at, updated_at) VALUES (?, ?, ?, ?)', [$user, $title, $now, $now]);

            return (int) $db->selectOne('SELECT MAX(id) AS id FROM conversations')['id'];
        };
        $mine = $conversation((int) $owner, 'Mine');
        $theirs = $conversation((int) $other, 'Theirs');

        $turn = static function (int $conversationId, string $prompt) use ($db, $now): int {
            $db->execute('INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, ?, ?, ?, ?)', [$conversationId, 'plan', $prompt, 'complete', $now]);

            return (int) $db->selectOne('SELECT MAX(id) AS id FROM turns')['id'];
        };
        $add = static function (int $conversationId, string $status, string $title, int $at, ?string $note = null, ?int $turnId = null) use ($db): int {
            $db->execute(
                'INSERT INTO changes (conversation_id, status, title, note, turn_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$conversationId, $status, $title, $note, $turnId, $at]
            );

            return (int) $db->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        };
        $files = static function (int $change, array $paths) use ($db): void {
            foreach ($paths as $path) {
                $db->execute('INSERT INTO change_files (change_id, path, operation, lines_added, lines_removed) VALUES (?, ?, ?, ?, ?)', [$change, $path, 'modify', 1, 1]);
            }
        };

        $a = $add($mine, 'applied', 'Fix the footer year', $today - 10 * 86400, 'Year now reads 2026');
        $files($a, ['wp-content/themes/demo/footer.php']);
        $b = $add($theirs, 'rejected', 'Make the logo bigger', $today - 86400 + 60, null, $turn($theirs, 'Please make our LOGO much larger on the home page'));
        $files($b, ['images/logo_100%.svg']);
        $c = $add($mine, 'proposed', 'Make the prices bold', $today + 60);
        $files($c, ['wp-content/themes/demo/style.css', 'wp-content/themes/demo/new.css']);
        $d = $add($mine, 'reverted', '=HYPERLINK("x"),bold', $today - 3 * 86400);
        $e = $add($mine, 'revert_conflict', 'Menu, "quoted"', $today - 5 * 86400);

        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($app->config()->all(), true) . ';');

        return ['run' => $runWith($config), 'a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'e' => $e];
    };

    $titles = static fn (string $json): array => array_column((array) json_decode($json, true), 'title');

    $h->run('WGL CHANGES --STATE TAKES A LIST OF STATES AND REFUSES AN UNKNOWN WORD', function (Harness $h) use ($setUp, $titles): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out] = $run(['--state', 'waiting', '--json']);
        $h->assertSame(0, $code);
        $h->assertSame(['Make the prices bold'], $titles($out));

        [, $out] = $run(['--state', 'Published, rejected', '--json']);
        $h->assertSame(['Make the logo bigger', 'Fix the footer year'], $titles($out), 'Two states, any case, spaces allowed.');

        [, $out] = $run(['--state', 'undone,blocked', '--json']);
        $h->assertSame(2, count(json_decode($out, true)));

        [, $out] = $run(['--waiting', '--json']);
        [, $same] = $run(['--state', 'waiting', '--json']);
        $h->assertSame($same, $out, '--waiting is a synonym.');

        [, $out] = $run(['--count', '--state', 'waiting,published', '--json']);
        $h->assertSame(['waiting' => 1, 'published' => 1], json_decode($out, true));

        [, $out] = $run(['--state', 'waiting,published', '--by', 'OWNER@example.test', '--since', '30d', '--json']);
        $h->assertSame(2, count(json_decode($out, true)));

        [, $out] = $run(['--state', 'rejected', '--by', 'owner@example.test']);
        $h->assertContains('No changes match.', $out);

        [$code, $out, $err] = $run(['--state', 'finished']);
        $h->assertSame(2, $code);
        $h->assertSame('', $out);
        $h->assertContains('waiting, published, rejected, undone, blocked', $err);

        [$code] = $run(['--state']);
        $h->assertSame(2, $code, 'No value is an error.');
    });

    $h->run('WGL CHANGES --FILE MATCHES A FILE OR EVERYTHING UNDER A FOLDER', function (Harness $h) use ($setUp, $titles): void {
        $s = $setUp($h);
        $run = $s['run'];

        [, $out] = $run(['--file', 'wp-content/themes/demo/style.css', '--json']);
        $h->assertSame(['Make the prices bold'], $titles($out));

        [, $out] = $run(['--file', '.\\wp-content\\themes\\demo\\footer.php', '--json']);
        $h->assertSame(['Fix the footer year'], $titles($out), 'Backslashes and a leading ./ are tidied.');

        [, $out] = $run(['--file', '/wp-content/themes/demo/footer.php', '--json']);
        $h->assertSame(['Fix the footer year'], $titles($out), 'A leading slash goes.');

        [, $out] = $run(['--file', 'wp-content/themes/', '--json']);
        $h->assertSame(['Make the prices bold', 'Fix the footer year'], $titles($out), 'A folder matches everything under it.');

        [, $out] = $run(['--file', 'wp-content/themes/demo', '--json']);
        $h->assertSame([], json_decode($out, true), 'Without the slash it is an exact file.');

        [, $out] = $run(['--file', 'images/logo_100%.svg', '--json']);
        $h->assertSame(['Make the logo bigger'], $titles($out), 'A % in a name is plain text.');

        [, $out] = $run(['--file', 'images/logo_1%', '--json']);
        $h->assertSame([], json_decode($out, true), 'An exact path is not a pattern.');

        [, $out] = $run(['--file', 'images/%', '--json']);
        $h->assertSame([], json_decode($out, true), 'The wildcard is escaped in a folder prefix too.');

        [, $out] = $run(['--file', 'images/', '--count', '--json']);
        $h->assertSame(['rejected' => 1], json_decode($out, true));

        [$code] = $run(['--file', '/']);
        $h->assertSame(2, $code);
        [$code] = $run(['--file']);
        $h->assertSame(2, $code);
    });

    $h->run('WGL CHANGES --SEARCH LOOKS IN THE TITLE, THE NOTE AND THE WORDS IT WAS ASKED WITH', function (Harness $h) use ($setUp, $titles): void {
        $s = $setUp($h);
        $run = $s['run'];

        [, $out] = $run(['--search', 'PRICES', '--json']);
        $h->assertSame(['Make the prices bold'], $titles($out), 'Title, any case.');

        [, $out] = $run(['--search', 'reads 2026', '--json']);
        $h->assertSame(['Fix the footer year'], $titles($out), 'Note.');

        [, $out] = $run(['--search', 'much larger', '--json']);
        $h->assertSame(['Make the logo bigger'], $titles($out), 'The request.');
        $h->assertSame('Please make our LOGO much larger on the home page', json_decode($out, true)[0]['request']);

        [, $out] = $run(['--search', '100%', '--json']);
        $h->assertSame([], json_decode($out, true), 'A % is text, not a wildcard.');

        [, $out] = $run(['--search', 'make_the', '--json']);
        $h->assertSame([], json_decode($out, true), 'An _ is text, not a wildcard.');

        [, $out] = $run(['--search', 'logo', '--state', 'rejected', '--count', '--json']);
        $h->assertSame(['rejected' => 1], json_decode($out, true));

        [$code, , $err] = $run(['--search', '  ']);
        $h->assertSame(2, $code);
        $h->assertContains('--search takes some words', $err);
        [$code] = $run(['--search']);
        $h->assertSame(2, $code);
    });

    $h->run('WGL CHANGES --UNTIL KEEPS CHANGES ASKED BEFORE THE END OF THAT DAY', function (Harness $h) use ($setUp, $titles): void {
        $s = $setUp($h);
        $run = $s['run'];

        [, $out] = $run(['--until', 'yesterday', '--json']);
        $h->assertSame(4, count($titles($out)), 'Everything but today.');
        $h->assertFalse(in_array('Make the prices bold', $titles($out), true));

        [, $out] = $run(['--until', gmdate('Y-m-d', time() - 86400), '--json']);
        $h->assertTrue(in_array('Make the logo bigger', $titles($out), true), 'The whole of that day counts.');

        [, $out] = $run(['--since', '5d', '--until', '2d', '--json']);
        $h->assertSame(['Menu, "quoted"', '=HYPERLINK("x"),bold'], $titles($out), 'A window of days.');

        [, $out] = $run(['--since', 'today', '--until', 'today', '--json']);
        $h->assertSame(['Make the prices bold'], $titles($out));

        [$code, $out, $err] = $run(['--since', 'today', '--until', 'yesterday']);
        $h->assertSame(2, $code);
        $h->assertSame('', $out);
        $h->assertContains('--since is after --until', $err);

        [$code, , $err] = $run(['--until', 'someday']);
        $h->assertSame(2, $code);
        $h->assertContains('--until takes a day', $err);
    });

    $h->run('WGL CHANGES --CSV GIVES A SAFE SPREADSHEET LIST', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out] = $run(['--csv']);
        $h->assertSame(0, $code);
        $lines = explode("\r\n", rtrim($out, "\r\n"));
        $h->assertSame('id,state,asked_utc,asked_by,files,title', $lines[0]);
        $h->assertSame(6, count($lines), 'A header and five changes.');
        $h->assertTrue(in_array($s['c'] . ',waiting,' . gmdate('Y-m-d H:i', intdiv(time(), 86400) * 86400 + 60) . ',owner@example.test,2,Make the prices bold', $lines, true), $out);
        $h->assertContains('"\'=HYPERLINK(""x""),bold"', $out, 'A formula is made text, and the quotes are doubled.');
        $h->assertContains('"Menu, ""quoted"""', $out, 'RFC 4180 quoting.');

        $parsed = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice($lines, 1));
        $titlesRead = array_column($parsed, 5);
        $h->assertTrue(in_array('\'=HYPERLINK("x"),bold', $titlesRead, true));
        $h->assertTrue(in_array('Menu, "quoted"', $titlesRead, true));

        [, $out] = $run(['--csv', '--state', 'waiting']);
        $h->assertSame(2, count(explode("\r\n", rtrim($out, "\r\n"))));

        [, $out] = $run(['--csv', '--state', 'rejected', '--by', 'owner@example.test']);
        $h->assertSame("id,state,asked_utc,asked_by,files,title\r\n", $out, 'No rows still gives the header.');

        [$code, $out, $err] = $run(['--csv', '--json']);
        $h->assertSame(2, $code);
        $h->assertSame('', $out);
        $h->assertContains('--csv and --json', $err);
    });

    $h->run('WGL CHANGES --JSON ROWS CARRY THE REQUEST AND THE NOTE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $rows = json_decode($s['run'](['--json'])[1], true);
        $byTitle = array_column($rows, null, 'title');

        $h->assertSame('Year now reads 2026', $byTitle['Fix the footer year']['note']);
        $h->assertNull($byTitle['Fix the footer year']['request']);
        $h->assertNull($byTitle['Make the logo bigger']['note']);
        $h->assertSame('Please make our LOGO much larger on the home page', $byTitle['Make the logo bigger']['request']);
        $h->assertSame(['id', 'state', 'title', 'asked_by', 'files', 'created_at', 'decided_at', 'commit', 'request', 'note'], array_keys($rows[0]));
    });

    $h->run('WGL CHANGES --HELP LISTS EVERY OPTION AND AN UNKNOWN OPTION NAMES THEM', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];
        $options = ['--waiting', '--state', '--file', '--search', '--since', '--until', '--by', '--limit', '--count', '--json', '--csv', '--id', '--patch', '--help'];

        foreach ([['--help'], ['-h']] as $args) {
            [$code, $out, $err] = $run($args);
            $h->assertSame(0, $code, implode(' ', $args));
            $h->assertSame('', $err);

            foreach ($options as $option) {
                $h->assertContains($option, $out, $option);
            }
        }

        [$code, , $err] = $run(['--wating']);
        $h->assertSame(2, $code);

        foreach (['--state <list>', '--file <path>', '--search <words>', '--until', '--csv', '--patch'] as $option) {
            $h->assertContains($option, $err, $option);
        }

        $help = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/wgl') . ' help');
        $h->assertContains('--state', $help);
        $h->assertContains('--csv', $help);
    });

    $h->run('WGL CHANGES N --PATCH PRINTS THE PATCH THE INTERFACE DOWNLOADS', function (Harness $h) use ($runWith): void {
        $made = $h->makeApp(['database_path' => $h->tempDir('wgl-cli-18p') . '/wgl.sqlite'], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "h1 { color: navy; }\n");
        $h->writeFile($site . '/wp-includes/version.php', "<?php\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $call = static function (string $method, array $arguments) use ($handler) {
            return (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };
        $config = $h->tempDir('wgl-cli-18c') . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($app->config()->all(), true) . ';');
        $run = $runWith($config);

        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];
        $changeId = (int) $call('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'Red.']]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        file_put_contents($stageDir . '/wp-content/themes/demo/style.css', "h1 { color: red; }\n");
        $call('finaliseProposal', [$changeId, 'Made the heading red.']);

        // Waiting: the same text the interface gives.
        $interface = $client->call('change.patch', $auth + ['change_id' => $changeId]);
        [$code, $out, $err] = $run([(string) $changeId, '--patch']);
        $h->assertSame(0, $code, $err);
        $h->assertSame($interface['patch'], $out, 'One code path for both.');
        $h->assertContains('+h1 { color: red; }', $out);

        [$code, $viaId] = $run(['--id', '#' . $changeId, '--patch']);
        $h->assertSame(0, $code);
        $h->assertSame($out, $viaId);

        // Published: the commit, which git can reverse out of the site.
        $client->call('change.approve', $auth + ['change_id' => $changeId]);
        [$code, $out, $err] = $run([(string) $changeId, '--patch']);
        $h->assertSame(0, $code, $err);
        $h->assertTrue(str_starts_with($out, 'diff --git'), substr($out, 0, 80));
        $h->assertSame($client->call('change.patch', $auth + ['change_id' => $changeId])['patch'], $out);
        file_put_contents($site . '/../wgl18.patch', $out);
        $process = proc_open(['git', 'apply', '--check', '-R', realpath($site . '/../wgl18.patch')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site);
        $gitErr = (string) stream_get_contents($pipes[2]);
        $h->assertSame(0, proc_close($process), 'git apply --check -R: ' . $gitErr);
        @unlink($site . '/../wgl18.patch');

        // A change with no file changes, a missing one, and no number at all.
        $app->database()->execute('INSERT INTO changes (conversation_id, status, title, created_at) VALUES (?, ?, ?, ?)', [$conversation, 'rejected', 'Nothing here', time()]);
        $empty = (int) $app->database()->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        [$code, $out, $err] = $run([(string) $empty, '--patch']);
        $h->assertSame(1, $code);
        $h->assertSame('', $out);
        $h->assertContains('This change has no file changes to download.', $err);

        [$code, , $err] = $run(['999', '--patch']);
        $h->assertSame(1, $code);
        $h->assertContains('There is no change 999', $err);

        [$code, $out, $err] = $run(['--patch']);
        $h->assertSame(2, $code);
        $h->assertSame('', $out);
        $h->assertContains('--patch needs a change number', $err);

        [$code] = $run([(string) $changeId, '--patch', '--json']);
        $h->assertSame(2, $code);
    });
};
