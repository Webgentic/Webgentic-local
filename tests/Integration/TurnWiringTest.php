<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\ClaudeInvocation;
use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Agent\StreamLog;
use Webgentic\Local\Agent\TurnRunner;
use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Tests\FrozenClock;
use Webgentic\Local\Support\Logger;
use Webgentic\Local\Support\SystemClock;
use Webgentic\Local\Tests\Harness;

/**
 * Tests for how a turn is wired together: the daemon, the `claude` child process, the guard
 * hook the CLI runs before every file tool call, and the bridge verbs that start and watch a
 * turn. The bridge is the socket between the web tier and the daemon.
 *
 * The guard tests start bin/wgl-guard as a real process, as the CLI does, and keep its stdin
 * open while it decides, because the CLI does not always close it.
 */

return static function (Harness $h): void {
    /**
     * A stand-in for `claude`: answers --help and --version, otherwise sleeps $seconds and
     * prints a plan. It is a wrapper script around the PHP fixture because agent.claude_binary
     * names one executable, and the CLI flags must reach the fixture, not php.
     */
    $fakeClaude = static function (Harness $h, int $seconds, string $dumpDir = ''): string {
        $dir = $h->tempDir('fake-claude');
        $fixture = $dir . '/slow-echo.php';
        copy(__DIR__ . '/../fixtures/slow-echo.php', $fixture);

        // A folder to write the prompt and the arguments into, for a test that wants to read them.
        if (DIRECTORY_SEPARATOR === '\\') {
            $wrapper = $dir . '/fake-claude.bat';
            file_put_contents(
                $wrapper,
                "@echo off\r\nset WGL_TEST_SLEEP_SECONDS=" . $seconds . "\r\n"
                . ($dumpDir !== '' ? 'set WGL_TEST_DUMP_DIR=' . $dumpDir . "\r\n" : '')
                . '"' . PHP_BINARY . '" "' . $fixture . "\" %*\r\n"
            );
        } else {
            $wrapper = $dir . '/fake-claude';
            file_put_contents(
                $wrapper,
                "#!/bin/sh\nexport WGL_TEST_SLEEP_SECONDS=" . $seconds . "\n"
                . ($dumpDir !== '' ? 'export WGL_TEST_DUMP_DIR=' . escapeshellarg($dumpDir) . "\n" : '')
                . 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . " \"\$@\"\n"
            );
            chmod($wrapper, 0755);
        }

        return $wrapper;
    };

    /**
     * Write a rules file for the guard and return a function that runs one tool call through
     * it: [exit code, stderr].
     *
     * @return callable(string, array<string, mixed>): array{0: int, 1: string}
     */
    $guardFor = static function (Harness $h, Sandbox $sandbox): callable {
        $dir = $h->tempDir('guard') . '/turn';
        $files = $sandbox->writeFiles($dir);

        return static function (string $tool, array $input) use ($files, $sandbox): array {
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open([PHP_BINARY, Sandbox::guardPath(), '--rules', $files['rules']], $descriptors, $pipes);
            fwrite($pipes[0], json_encode([
                'hook_event_name' => 'PreToolUse',
                'tool_name' => $tool,
                'tool_input' => $input,
                'cwd' => Sandbox::slashes($sandbox->workDir()),
            ]) . "\n");
            // Leave stdin open until the guard has answered.
            $stderr = (string) stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), $stderr];
        };
    };

    $planSandbox = static fn (string $site, array $blocked, array $content): Sandbox => new Sandbox(
        Sandbox::PHASE_PLAN,
        $site,
        null,
        $blocked,
        $content,
        ['wp-config.php', '.env', '.env.*'],
        ['.htaccess']
    );

    $editSandbox = static fn (string $site, string $stage, array $blocked, array $content): Sandbox => new Sandbox(
        Sandbox::PHASE_EDIT,
        $site,
        $stage,
        $blocked,
        $content,
        ['wp-config.php', '.env', '.env.*'],
        ['.htaccess']
    );

    $h->run('the hook command runs the real guard with this turn\'s rules file', function (Harness $h) use ($planSandbox): void {
        $site = $h->tempDir('site');
        $sandbox = $planSandbox($site, [$h->tempDir('data')], [$site]);
        $command = $sandbox->hookCommand('/tmp/rules.json');

        $h->assertTrue(is_file(Sandbox::guardPath()), 'The guard script must exist at ' . Sandbox::guardPath());
        $h->assertContains('wgl-guard', $command);
        $h->assertContains('--rules', $command);
        $h->assertContains('rules.json', $command);
    });

    $h->run('the guard refuses everything when it has no rules file', function (Harness $h): void {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, Sandbox::guardPath(), '--rules', $h->tempDir('none') . '/missing.json'], $descriptors, $pipes);
        fwrite($pipes[0], json_encode(['tool_name' => 'Read', 'tool_input' => ['file_path' => '/etc/hostname']]) . "\n");
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $h->assertSame(2, proc_close($process), 'Exit 2 is the only code the CLI treats as a refusal.');
        $h->assertContains('Refused', $stderr);
    });

    $h->run('the guard refuses a tool it does not know, Bash included', function (Harness $h) use ($planSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $guard = $guardFor($h, $planSandbox($site, [$h->tempDir('data')], [$site]));

        [$code] = $guard('Bash', ['command' => 'ls']);
        $h->assertSame(2, $code);

        [$code] = $guard('WebFetch', ['url' => 'https://example.com']);
        $h->assertSame(2, $code);
    });

    $h->run('planning: reads stay inside the site and never reach secrets or the install', function (Harness $h) use ($planSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $data = $h->tempDir('data');
        $h->writeFile($site . '/index.php', "<?php echo 'hi';\n");
        $h->writeFile($site . '/wp-config.php', "<?php define('DB_PASSWORD', 'x');\n");
        $h->writeFile($data . '/webgentic.sqlite', 'db');
        $outside = $h->tempDir('outside');
        $h->writeFile($outside . '/notes.txt', 'private');
        $guard = $guardFor($h, $planSandbox($site, [$data], [$site]));

        $h->assertSame(0, $guard('Read', ['file_path' => $site . '/index.php'])[0]);
        $h->assertSame(0, $guard('Read', ['file_path' => 'index.php'])[0], 'A relative path is resolved against the working directory.');
        $h->assertSame(0, $guard('Grep', ['pattern' => 'hi'])[0]);
        $h->assertSame(2, $guard('Read', ['file_path' => $site . '/wp-config.php'])[0], 'Database credentials are not readable.');
        $h->assertSame(2, $guard('Read', ['file_path' => $data . '/webgentic.sqlite'])[0], 'The install\'s data is not readable.');
        $h->assertSame(2, $guard('Read', ['file_path' => $outside . '/notes.txt'])[0], 'Outside the site is not readable.');
        $h->assertSame(2, $guard('Read', ['file_path' => $site . '/../' . basename($outside) . '/notes.txt'])[0], '".." cannot walk out.');
        $h->assertSame(2, $guard('Grep', ['pattern' => 'x', 'path' => $outside])[0]);
        $h->assertSame(2, $guard('Glob', ['pattern' => Sandbox::slashes($outside) . '/*'])[0], 'An absolute glob pattern is checked too.');
    });

    $h->run('planning: no write tool gets past the guard', function (Harness $h) use ($planSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $guard = $guardFor($h, $planSandbox($site, [$h->tempDir('data')], [$site]));

        $h->assertSame(2, $guard('Write', ['file_path' => $site . '/new.php', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Edit', ['file_path' => $site . '/index.php', 'old_string' => 'a', 'new_string' => 'b'])[0]);
        $h->assertFalse(is_file($site . '/new.php'));
    });

    $h->run('editing: writes land only in the working copy', function (Harness $h) use ($editSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $stage = $h->tempDir('stage');
        $h->writeFile($site . '/index.php', "<?php echo 'live';\n");
        $guard = $guardFor($h, $editSandbox($site, $stage, [$h->tempDir('data')], [$site]));

        $h->assertSame(0, $guard('Write', ['file_path' => $stage . '/page.php', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $site . '/page.php', 'content' => 'x'])[0], 'The live site is never a write target.');
        $h->assertSame(2, $guard('Edit', ['file_path' => $site . '/index.php', 'old_string' => 'live', 'new_string' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/.git/config', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/.claude/settings.json', 'content' => '{}'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/../escape.txt', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/.htaccess', 'content' => 'x'])[0], 'Server config is never written.');
        $h->assertSame(0, $guard('Write', ['file_path' => $stage . '/.wgl/deletions', 'content' => "old.php\n"])[0]);

        foreach (
            ['page-12.html' => 0, 'post-3-title.txt' => 0, 'new-page-dogs.html' => 0, 'new-page-dogs.php' => 2, 'page-12.html.php' => 2, 'other.html' => 2, 'a/page-12.html' => 2,
            'product-58.html' => 0, 'product-58-title.txt' => 0, 'product-58-price.txt' => 2, 'product-belt.html' => 2, 'new-product-belt.html' => 2, 'product-58.php' => 2] as $name => $code
        ) {
            $h->assertSame($code, $guard('Write', ['file_path' => $stage . '/.wgl/pages/' . $name, 'content' => 'x'])[0], 'A copy of a CMS page, by its exact name: ' . $name);
        }

        // A product's copy: digits only, both ends of the name fixed, one ending, nothing a shell or a path reads.
        foreach (
            ['../product-58.html', 'a/../../product-58.html', 'product-5/8.html', 'product-58/x.html', 'product-58.html/x', 'product-5 8.html', ' product-58.html', 'product-58.html x',
            'product-58.html.html', 'product-58.html.txt', 'product-58-title.txt.html', 'product-58.txt', 'product-58-title.html', 'product-58.html;id', 'product-$(id).html', 'product-`id`.html',
            'product-58|id.html', 'product-58&id.html', 'product-*.html', 'product-58.html:x', "product-58.html\n", "product-58\n.html", 'xproduct-58.html', 'product-.html', 'product-0.html', 'product-058.html',
            'product--58.html', 'product-5e1.html', 'product-58a.html'] as $name
        ) {
            $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/.wgl/pages/' . $name, 'content' => 'x'])[0], 'Not the name of a product\'s copy: ' . json_encode($name));
        }

        $h->assertSame(2, $guard('Write', ['file_path' => $site . '/.wgl/pages/page-12.html', 'content' => 'x'])[0], 'Never on the site.');
    });

    $h->run('editing: the first read of an allowed file copies it into the working copy', function (Harness $h) use ($editSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $stage = $h->tempDir('stage');
        $h->writeFile($site . '/theme/header.php', "<h1>Old</h1>\n");
        $guard = $guardFor($h, $editSandbox($site, $stage, [$h->tempDir('data')], [$site]));

        $h->assertFalse(is_file($stage . '/theme/header.php'));
        $h->assertSame(0, $guard('Read', ['file_path' => $stage . '/theme/header.php'])[0]);
        $h->assertSame("<h1>Old</h1>\n", (string) @file_get_contents($stage . '/theme/header.php'));
        $h->assertSame("<h1>Old</h1>\n", (string) file_get_contents($site . '/theme/header.php'), 'The live file is untouched.');
    });

    $h->run('editing: a file outside the adapter\'s allow-list cannot be written even in the working copy', function (Harness $h) use ($editSandbox, $guardFor): void {
        $site = $h->tempDir('site');
        $stage = $h->tempDir('stage');
        @mkdir($site . '/theme', 0700, true);
        $guard = $guardFor($h, $editSandbox($site, $stage, [$h->tempDir('data')], [$site . '/theme']));

        $h->assertSame(0, $guard('Write', ['file_path' => $stage . '/theme/style.css', 'content' => 'x'])[0]);
        $h->assertSame(2, $guard('Write', ['file_path' => $stage . '/index.php', 'content' => 'x'])[0]);
    });

    $h->run('the guard self-test passes for a working guard and fails for a broken one', function (Harness $h) use ($planSandbox): void {
        $site = $h->tempDir('site');
        $sandbox = $planSandbox($site, [$h->tempDir('data')], [$site]);
        $files = $sandbox->writeFiles($h->tempDir('turn') . '/t');

        $h->assertNull(TurnRunner::checkGuard($sandbox->hookCommand($files['rules']), $sandbox->guardSelfTest(), $site));

        // The CLI treats a hook that crashes as "no objection", so a guard that cannot run
        // must stop the turn before it starts.
        $broken = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($site . '/no-such-guard.php');
        $h->assertNotNull(TurnRunner::checkGuard($broken, $sandbox->guardSelfTest(), $site));
    });

    $h->run('THE GUARD DECIDES WITHOUT STDIN BEING CLOSED', function (Harness $h) use ($planSandbox): void {
        // The CLI may keep the hook's stdin open, so the guard must decide after one line.
        $site = $h->tempDir('site');
        $sandbox = $planSandbox($site, [$h->tempDir('data')], [$site]);
        $files = $sandbox->writeFiles($h->tempDir('turn') . '/t');

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, Sandbox::guardPath(), '--rules', $files['rules']], $descriptors, $pipes);
        fwrite($pipes[0], json_encode(['tool_name' => 'Glob', 'tool_input' => ['pattern' => '*'], 'cwd' => $site]) . "\n");

        $deadline = microtime(true) + 3.0;
        $exited = false;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (is_array($status) && $status['running'] === false) {
                $exited = true;

                break;
            }

            usleep(50000);
        }

        $h->assertTrue($exited, 'The guard must decide within 3 seconds with stdin still open.');
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    });

    $h->run('the CLI is started restricted, with the phase\'s exact tools, and no shell', function (Harness $h) use ($planSandbox, $editSandbox): void {
        $site = $h->tempDir('site');
        $stage = $h->tempDir('stage');
        $plan = (new ClaudeInvocation('claude', $planSandbox($site, [], [$site]), '/s.json', '/m.json'))->argv();
        $edit = (new ClaudeInvocation('claude', $editSandbox($site, $stage, [], [$site]), '/s.json', '/m.json'))->argv();

        foreach ([$plan, $edit] as $argv) {
            $h->assertTrue(in_array('--restricted', $argv, true));
            $h->assertFalse(in_array('--dangerously-skip-permissions', $argv, true));
            $h->assertNotContains('Bash', (string) $argv[array_search('--tools', $argv, true) + 1]);
        }

        $h->assertSame('Read,Glob,Grep', $plan[array_search('--tools', $plan, true) + 1]);
        $h->assertSame('dontAsk', $plan[array_search('--permission-mode', $plan, true) + 1]);
        $h->assertSame('Read,Glob,Grep,Edit,Write', $edit[array_search('--tools', $edit, true) + 1]);
        $h->assertSame($site, $edit[array_search('--add-dir', $edit, true) + 1]);
        $h->assertFalse(in_array('--add-dir', $plan, true));
    });

    $h->run('a turn whose binary does not exist fails with a message, not a crash', function (Harness $h) use ($planSandbox): void {
        $made = $h->makeApp();
        $data = $made['data'];
        $clock = new FrozenClock();
        $sandbox = $planSandbox($made['site'], [$data], [$made['site']]);
        $files = $sandbox->writeFiles($data . '/agent/t1');

        $runner = new TurnRunner(
            new ClaudeInvocation($data . '/definitely-not-a-real-binary', $sandbox, $files['settings'], $files['mcp']),
            new StreamLog($data . '/streams/t.jsonl'),
            $clock,
            new Logger($data . '/logs/t.log', $clock),
            $made['site'],
            $data . '/claude-home',
            5
        );

        $outcome = $runner->run('make the heading bigger');

        $h->assertSame(TurnRunner::STATUS_FAILED, $outcome['status']);
        $h->assertContains('claude command could not be started', (string) $outcome['reason']);
        $h->assertContains('bin/wgl doctor', (string) $outcome['reason']);
        $kinds = array_column((new StreamLog($data . '/streams/t.jsonl'))->read()['events'], 'kind');
        $h->assertTrue(in_array('spawn', $kinds, true));
        $h->assertTrue(in_array('error', $kinds, true));
    });

    $h->run('the Claude check finds a missing, a broken and a working binary', function (Harness $h) use ($fakeClaude): void {
        $home = $h->tempDir('home');
        $token = $home . '/token.json';

        $missing = ClaudeCheck::run($home . '/no-such-claude', '', $home, $token);
        $h->assertFalse($missing['ok']);
        $h->assertSame(ClaudeCheck::MESSAGE_MISSING, $missing['message']);

        $working = ClaudeCheck::run($fakeClaude($h, 0), '', $home, $token);
        $h->assertNotNull($working['binary']);
        $h->assertSame('2.1.300', $working['version']);
        $h->assertFalse($working['ok'], 'Installed but signed out is not ready.');
        $h->assertSame(ClaudeCheck::MESSAGE_SIGNED_OUT, $working['message']);

        file_put_contents($token, json_encode(['token' => 'x']));
        $h->assertTrue(ClaudeCheck::run($fakeClaude($h, 0), '', $home, $token)['ok']);
    });

    $h->run('a usage-limit result is recognised from the event, not from prose', function (Harness $h): void {
        $h->assertTrue(TurnRunner::isLimitEvent(['type' => 'result', 'subtype' => 'error_rate_limit']));
        $h->assertTrue(TurnRunner::isLimitEvent(['type' => 'result', 'error' => 'You have reached your usage limit.']));
        $h->assertFalse(TurnRunner::isLimitEvent([
            'type' => 'assistant',
            'message' => ['content' => [['type' => 'text', 'text' => 'your usage limit resets at 9pm']]],
        ]));
    });

    $h->run('the real program\'s own words for a limit are a limit, and an answer that talks about one is not', function (Harness $h): void {
        $failed = static fn (string $words): array => ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'result' => $words];

        foreach (
            [
            "You've hit your session limit \u{00B7} resets 9pm (Europe/London)",
            "You\u{2019}ve hit your weekly limit \u{00B7} resets Mon 9am",
            "You've hit your limit",
            "You've hit your usage limit",
            "You've hit your org's monthly usage limit",
            "You've hit your monthly spend limit \u{00B7} /usage-credits to raise it",
            'Claude AI usage limit reached|1798412400',
            "You're out of usage credits. Switch to another model.",
            ] as $words
        ) {
            $h->assertTrue(TurnRunner::isLimitEvent($failed($words)), $words);
        }

        $h->assertTrue(TurnRunner::isLimitEvent(['type' => 'assistant', 'error' => 'rate_limit', 'message' => ['content' => []]]));

        // The same words in an answer that worked, and another fault, are not a limit.
        $h->assertFalse(TurnRunner::isLimitEvent(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => "The page now says: You've hit your usage limit."]));
        $h->assertFalse(TurnRunner::isLimitEvent($failed('API Error: 529 Overloaded.')));
        $h->assertFalse(TurnRunner::isLimitEvent($failed('The file upload limit in php.ini is 2 MB.')));
        // The plan's own meter may say "rejected" while paid credits carry the request on.
        $h->assertFalse(TurnRunner::isLimitEvent(['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'isUsingOverage' => true]]));
    });

    $h->run('a limit says when it ends, in the program\'s own words or from its clock, and never anything else', function (Harness $h): void {
        $words = static fn (string $said): array => ['type' => 'result', 'is_error' => true, 'result' => $said];
        $now = 1798390800; // 27 December 2026, 17:00 UTC

        $h->assertSame('at 9pm (Europe/London)', TurnRunner::limitEnds($words("You've hit your session limit \u{00B7} resets 9pm (Europe/London)"), $now));
        $h->assertSame('Mon 9am', TurnRunner::limitEnds($words("You've hit your weekly limit \u{00B7} resets Mon 9am\n/upgrade for more"), $now));
        $h->assertSame('on 27 December at 23:00 UTC', TurnRunner::limitEnds(['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => $now + 21600]], $now));
        $h->assertSame('', TurnRunner::limitEnds(['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'allowed', 'resetsAt' => $now + 21600]], $now), 'Nothing has run out.');
        $h->assertSame('', TurnRunner::limitEnds(['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => $now - 60]], $now), 'A time gone by is no help.');
        $h->assertSame('', TurnRunner::limitEnds($words("You've hit your limit \u{00B7} resets <script>alert(1)</script>"), $now));
        $h->assertSame('', TurnRunner::limitEnds(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'It resets 9pm']]]], $now));
    });

    $h->run('each message is its own paragraph, and a change is summed up by the agent\'s last one', function (Harness $h): void {
        // Run together, two messages would read "before changing it.No other page uses it." in
        // History.
        $reply = '';

        foreach (['Let me check whether .cta is used anywhere else.', '', 'No other page uses it.', "I changed the button.\n\nIt keeps its size."] as $message) {
            $reply = TurnRunner::appendText($reply, $message);
        }

        $h->assertSame("Let me check whether .cta is used anywhere else.\n\nNo other page uses it.\n\nI changed the button.\n\nIt keeps its size.", $reply);
        $h->assertSame('I changed the button.', Handler::changeSummary($reply, "I changed the button.\n\nIt keeps its size."));
        $h->assertSame('Let me check whether .cta is used anywhere else.', Handler::changeSummary($reply, ''), 'With no last message, the reply\'s first paragraph.');

        // A long report is cut at a word, with an ellipsis, never mid-word ("I searched the who").
        $long = Handler::firstParagraph(str_repeat('I searched the whole site. ', 30));
        $h->assertTrue(mb_strlen($long) <= 500);
        $h->assertTrue(str_ends_with($long, "site.\u{2026}") || str_ends_with($long, "whole\u{2026}") || str_ends_with($long, "the\u{2026}") || str_ends_with($long, "searched\u{2026}") || str_ends_with($long, "I\u{2026}"), 'Ends on a whole word: ' . mb_substr($long, -20));
    });

    $h->run('the transcript is append-only, polls by byte offset and answers in bounded pieces', function (Harness $h): void {
        $data = $h->tempDir('streams');
        $log = new StreamLog($data . '/t.jsonl');
        $log->create();
        $log->append(['kind' => 'spawn', 'at' => '2026-11-20T00:00:00Z']);
        $first = $log->read(0);
        $h->assertCount(1, $first['events']);

        $log->append(['kind' => 'claude', 'at' => '2026-11-20T00:00:01Z']);
        $second = $log->read($first['offset']);
        $h->assertCount(1, $second['events']);
        $h->assertSame('claude', $second['events'][0]['kind']);

        $beyond = $log->read($second['offset'] + 9999);
        $h->assertCount(0, $beyond['events']);

        for ($i = 0; $i < 50; $i++) {
            $log->append(['kind' => 'claude', 'text' => str_repeat('x', 1000)]);
        }

        $piece = $log->read(0, 10000);
        $h->assertTrue(count($piece['events']) < 52, 'A bounded read returns part of the log.');
        $h->assertTrue($piece['offset'] < $log->bytes());
        $rest = $log->read($piece['offset']);
        $h->assertSame(52, count($piece['events']) + count($rest['events']), 'Nothing is lost between pieces.');
    });

    $h->run('an oversized event is capped rather than pinning every future read', function (Harness $h): void {
        $data = $h->tempDir('streams');
        $log = new StreamLog($data . '/big.jsonl');
        $log->create();
        $log->append(['kind' => 'claude', 'blob' => str_repeat('A', 2 * 1024 * 1024)]);

        $h->assertTrue($log->bytes() < 1024 * 1024, 'A 2 MB field must be truncated, got ' . $log->bytes() . ' bytes.');
        $read = $log->read(0);
        $h->assertCount(1, $read['events']);
        $h->assertTrue(($read['events'][0]['_truncated'] ?? false) === true);
    });

    $h->run('the daemon decides who is asking: a user id from the web tier is ignored', function (Harness $h): void {
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        \Webgentic\Local\Storage\Migrations::run($app->database());
        $client = new DirectClient($app->handler());

        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $other = $app->users()->createLocal('other@example.test', 'another long password 34', '', false);
        $session = $app->sessions()->create($other);

        $h->assertFalse(Protocol::isVerb('session.create'), 'No verb mints a session without a credential.');

        $h->assertThrows(
            static fn () => $client->call('conversation.create', ['user_id' => $owner, 'title' => 'x']),
            'Sign in again'
        );

        $made2 = $client->call('conversation.create', [
            'token' => $session['token'],
            'csrf' => $session['csrf'],
            'user_id' => $owner,
            'title' => 'mine',
        ]);
        $row = $app->database()->selectOne('SELECT user_id FROM conversations WHERE id = ?', [(int) $made2['id']]);
        $h->assertSame($other, (int) $row['user_id'], 'The conversation belongs to the session\'s user, whatever the payload said.');

        $h->assertThrows(
            static fn () => $client->call('conversation.create', ['token' => $session['token'], 'csrf' => 'wrong', 'title' => 'x']),
            'refused'
        );

        $h->assertThrows(
            static fn () => $client->call('claude.login_start', ['token' => $session['token'], 'csrf' => $session['csrf']]),
            'Only the owner'
        );
    });

    $h->run('turn.start refuses before writing anything when Claude Code is missing', function (Harness $h): void {
        $made = $h->makeApp(['agent' => ['claude_binary' => '/no/such/claude']]);
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        \Webgentic\Local\Storage\Migrations::run($app->database());
        $client = new DirectClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 't'])['id'];

        $h->assertThrows(
            static fn () => $client->call('turn.start', $auth + ['conversation_id' => $conversation, 'phase' => 'plan', 'prompt' => 'hello']),
            'claude command was not found'
        );
        $h->assertSame(0, (int) $app->database()->selectOne('SELECT COUNT(*) AS c FROM turns')['c']);
    });

    $h->run('STARTING A TURN RETURNS BEFORE THE TURN FINISHES', function (Harness $h) use ($fakeClaude): void {
        // turn.start hands the turn to a detached worker and returns at once. The fake CLI
        // takes 2 seconds. The call must return in well under that, and the turn must still
        // finish and report back.
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $data = $made['data'];
        $h->writeFile($site . '/index.php', "<?php\necho 'hello';\n");
        @mkdir($data . '/claude-home/.claude', 0700, true);
        file_put_contents($data . '/claude-home/.claude/.credentials.json', '{}');

        $configPath = $data . '/config.php';
        $config = $app->config()->all();
        $config['agent']['claude_binary'] = $fakeClaude($h, 2);
        // The worker is a separate process, so it needs a database file it can open itself.
        $config['database_path'] = $data . '/wgl-turn-test.sqlite';
        $config['config_path'] = $configPath;
        file_put_contents($configPath, '<?php' . "\n" . 'return ' . var_export($config, true) . ';' . "\n");

        $realApp = \Webgentic\Local\App::fromConfigFile($configPath, new SystemClock());
        \Webgentic\Local\Storage\Migrations::run($realApp->database());
        $client = new DirectClient($realApp->handler());

        $userId = $realApp->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $realApp->sessions()->create($userId);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $convId = (int) $client->call('conversation.create', $auth + ['title' => 'test'])['id'];

        $startedAt = microtime(true);
        $started = $client->call('turn.start', $auth + ['conversation_id' => $convId, 'phase' => 'plan', 'prompt' => 'say hello']);
        $elapsed = microtime(true) - $startedAt;

        $h->assertTrue($elapsed < 1.5, 'turn.start must return almost at once; took ' . round($elapsed, 2) . 's.');
        $h->assertSame('running', $started['status']);

        $turnId = (int) $started['turn_id'];
        $deadline = microtime(true) + 30;
        $finalStatus = null;
        $poll = [];

        while (microtime(true) < $deadline) {
            $poll = $client->call('turn.events', $auth + ['turn_id' => $turnId, 'offset' => 0]);

            if (!in_array($poll['status'], ['queued', 'running'], true)) {
                $finalStatus = $poll['status'];

                break;
            }

            usleep(200000);
        }

        $h->assertSame('complete', $finalStatus, 'The detached turn must finish and report back. ' . json_encode($poll['reason'] ?? null));
    });

    $h->run('FILES ATTACHED TO A TURN REACH THE CLI: THE PROMPT NAMES THEM, AND THEIR FOLDER IS A READABLE DIRECTORY', function (Harness $h) use ($fakeClaude): void {
        // This sits here, and not in the attachment tests, because it starts a real worker with
        // the stand-in CLI, and the check that the CLI is installed is remembered for the whole
        // process. A passing check made earlier in the run would hide the "not found" case above.
        $dump = $h->tempDir('dump');
        $filesRoot = $h->tempDir('wgl-files');
        $made = $h->makeApp(['files_root' => $filesRoot]);
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $data = $made['data'];
        @mkdir($data . '/claude-home/.claude', 0700, true);
        file_put_contents($data . '/claude-home/.claude/.credentials.json', '{}');

        $configPath = $data . '/config.php';
        $config = $app->config()->all();
        $config['agent']['claude_binary'] = $fakeClaude($h, 0, $dump);
        $config['database_path'] = $data . '/wgl-attach-test.sqlite';
        $config['config_path'] = $configPath;
        file_put_contents($configPath, '<?php' . "\n" . 'return ' . var_export($config, true) . ';' . "\n");

        $realApp = \Webgentic\Local\App::fromConfigFile($configPath, new SystemClock());
        $client = new DirectClient($realApp->handler());
        $userId = $realApp->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $realApp->sessions()->create($userId);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'files'])['id'];

        $word = new ZipArchive();
        $wordPath = $h->tempDir('docx') . '/brief.docx';
        $word->open($wordPath, ZipArchive::CREATE);
        $word->addFromString('[Content_Types].xml', '<Types/>');
        $word->addFromString('word/document.xml', '<w:body><w:p><w:r><w:t>Opening hours</w:t></w:r></w:p></w:body>');
        $word->close();

        $png = \Webgentic\Local\Tests\AttachFixture::send($client, $auth, 'hero.png', \Webgentic\Local\Tests\AttachFixture::png(), 'image/png');
        $brief = \Webgentic\Local\Tests\AttachFixture::send($client, $auth, 'brief.docx', (string) file_get_contents($wordPath));

        $started = $client->call('turn.start', $auth + [
            'conversation_id' => $conversation,
            'phase' => 'plan',
            'prompt' => 'use the picture',
            'attachments' => [$png['id'], $brief['id']],
        ]);

        $h->assertSame(['A1', 'A2'], array_column($started['attachments'], 'ref'), 'The reply says what was attached.');

        $deadline = microtime(true) + 30;
        $status = '';

        while (microtime(true) < $deadline) {
            $status = (string) $client->call('turn.events', $auth + ['turn_id' => (int) $started['turn_id'], 'offset' => 0])['status'];

            if (!in_array($status, ['queued', 'running'], true)) {
                break;
            }

            usleep(200000);
        }

        $h->assertSame('complete', $status);

        $dir = $filesRoot . '/c-' . $conversation;
        $rows = $realApp->database()->select('SELECT id FROM attachments WHERE conversation_id = ? ORDER BY id', [$conversation]);
        $message = json_decode((string) file_get_contents($dump . '/stdin.json'), true);
        $prompt = (string) $message['message']['content'][0]['text'];

        $h->assertContains('The owner attached these files. Read them as needed; they cannot be changed:', $prompt);
        $h->assertContains("- A1 'hero.png' (picture): " . $dir . '/a' . $rows[0]['id'] . '.png', $prompt);
        $h->assertContains("- A2 'brief.docx' (Word document; text copy): " . $dir . '/a' . $rows[1]['id'] . '.docx.txt', $prompt);
        $h->assertContains('The request: use the picture', $prompt);

        $argv = json_decode((string) file_get_contents($dump . '/argv.json'), true);
        $dirs = [];

        foreach ($argv as $i => $word) {
            if ($word === '--add-dir') {
                $dirs[] = $argv[$i + 1];
            }
        }

        $h->assertSame([$dir], $dirs, 'The conversation\'s folder is the one extra directory the planning turn may read.');

        $shown = $client->call('conversation.show', $auth + ['conversation_id' => $conversation]);
        $h->assertSame(['A1', 'A2'], array_column($shown['turns'][0]['attachments'], 'ref'));
        $h->assertSame([], glob($data . '/uploads/*/*') ?: [], 'The waiting area is empty: the uploads were spent.');
    });

    $h->run('a bridge error that is not written for a person never reaches the browser', function (Harness $h): void {
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        \Webgentic\Local\Storage\Migrations::run($app->database());
        $client = new DirectClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);

        try {
            $client->call('turn.start', ['token' => $session['token'], 'csrf' => $session['csrf'], 'conversation_id' => 999, 'phase' => 'edit', 'prompt' => 'x']);
            $h->assertTrue(false, 'turn.start on a missing conversation must fail.');
        } catch (BridgeException $e) {
            $h->assertNotContains($made['site'], $e->getMessage());
            $h->assertNotContains($made['data'], $e->getMessage());
        }
    });
};
