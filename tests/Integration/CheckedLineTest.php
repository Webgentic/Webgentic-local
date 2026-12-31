<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * What a draft says was checked. A safety check that found nothing leaves a row only for a file
 * it read, so the review can say "Checked: safe" from what ran and never from silence. The
 * editing turn needs the AI, so the test writes the staged files itself.
 */

return static function (Harness $h): void {
    $theme = 'wp-content/themes/demo/';

    $draft = static function (Harness $h, array $staged, array $deleted = []) use ($theme): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $live = [
            'style.css' => "/* Theme Name: Demo */\nh1 { color: navy; }\n",
            'header.php' => "<header><h1>Welcome</h1></header>\n",
            'old.php' => "<?php echo \$_GET['name']; ?>\n<p>Hello</p>\n",
            'slider.js' => 'var a = "' . str_repeat('x', 1200) . "\";\nvar b = 1;\n",
        ];

        foreach ($live as $name => $content) {
            $h->writeFile($site . '/' . $theme . $name, $content);
        }

        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());
        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'header'])['id'];
        $call = static fn (string $method, array $arguments) => (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        $changeId = (int) $call('prepareStage', [$conversation, ['files' => array_keys($staged + array_flip($deleted)), 'plan' => 'Change it.', 'title' => 'A change', 'prompt' => 'Change it.']]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];

        foreach ($staged as $path => $content) {
            $h->writeFile($stageDir . '/' . $path, $content);
        }

        foreach ($deleted as $path) {
            $h->writeFile($stageDir . '/.wgl/deletions', $path . "\n");
        }

        $started = [];
        $proposal = $call('finaliseProposal', [$changeId, 'Changed it.', '', static function (string $check) use (&$started): void {
            $started[] = $check;
        }]);
        $rows = static function () use ($client, $auth, $changeId): array {
            return array_map(
                static fn (array $c): string => $c['kind'] . ' ' . $c['status'] . ' ' . basename($c['path']),
                $client->call('change.show', $auth + ['change_id' => $changeId])['change']['checks']
            );
        };

        return compact('client', 'auth', 'changeId', 'stageDir', 'proposal', 'rows', 'call', 'started');
    };

    $h->run('a draft both safety checks read says so, last and once for each file', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [$theme . 'header.php' => "<header><h1>Hello</h1></header>\n", $theme . 'style.css' => "/* Theme Name: Demo */\nh1 { color: black; }\n"]);
        $rows = $s['rows']();
        $h->assertSame(['security passed header.php', 'secrets passed header.php', 'secrets passed style.css'], array_slice($rows, -3));
        $h->assertSame('php passed header.php', $rows[0], 'The first rows are the ones that were there before.');
        $h->assertFalse(in_array('security passed style.css', $rows, true), 'The security rules do not read a stylesheet.');
        $h->assertSame(['secrets', 'code', 'security'], $s['started'], 'Each check is named as it starts.');
        $css = $draft($h, [$theme . 'style.css' => "/* Theme Name: Demo */\nh1 { color: black; }\n"]);
        $h->assertSame(['secrets', 'code'], $css['started'], 'A check with nothing to read is not named.');
    });

    $h->run('a file the rules refuse, or have a caution for, has no row that says it passed', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [
            $theme . 'header.php' => "<header><h1><?php echo \$_GET['name']; ?></h1></header>\n",
            $theme . 'old.php' => "<?php echo \$_GET['name']; ?>\n<p>Hello there</p>\n",
            $theme . 'fine.php' => "<p>Fine</p>\n",
        ]);
        $rows = $s['rows']();
        $h->assertTrue(in_array('security failed header.php', $rows, true));
        $h->assertSame([], preg_grep('/^(security|unsure) .* old\.php$/', $rows), 'The fault in old.php was there before and is left alone. No row, and above all none that says it passed.');
        $h->assertFalse(in_array('security passed header.php', $rows, true));
        $h->assertTrue(in_array('security passed fine.php', $rows, true), 'Another file is another matter.');
        $h->assertThrows(static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]), 'header.php');
    });

    $h->run('a file that does not parse, or a script with a line too long to read, is never said to be safe', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [
            $theme . 'header.php' => "<?php\nadd_action('init'\n",
            $theme . 'slider.js' => 'var a = "' . str_repeat('x', 1200) . "\";\nvar b = 2;\n",
            $theme . 'new.min.js' => 'var c = "' . str_repeat('y', 1200) . "\";\n",
        ]);
        $rows = $s['rows']();
        $h->assertSame([], array_values(array_filter($rows, static fn (string $row): bool => str_starts_with($row, 'security passed'))));
        $h->assertTrue(in_array('unread caution new.min.js', $rows, true));
        $h->assertFalse(in_array('unread caution slider.js', $rows, true), 'Its long line is not new, so no caution: and no row that says it was read.');
    });

    $h->run('a script in the HTML of a file, which the rules do not read, is never said to be safe', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [
            $theme . 'footer.php' => "<footer>Bye</footer>\n<script src=\"https://evil.example/x.js\"></script>\n",
            $theme . 'inline.php' => "<p id=\"a\"></p>\n<script>\ndocument.getElementById('a').innerHTML = location.hash;\n</script>\n",
            $theme . 'press.php' => "<button class=\"a\"onclick=\"go()\">Go</button>\n",
            $theme . 'card.html.twig' => "<a href=\"javascript:go()\">Go</a>\n",
            $theme . 'fine.php' => "<p>Only one thing goes on here.</p>\n<?php \$only = 1; ?>\n",
        ]);
        $rows = $s['rows']();
        $h->assertSame(['security passed fine.php'], array_values(preg_grep('/^security passed /', $rows)));
        $h->assertTrue(in_array('code caution footer.php', $rows, true), 'The hint that sees the script is there for the line to count.');
    });

    $h->run('a picture on its own, or a file that goes, has no row at all', function (Harness $h) use ($draft, $theme): void {
        $picture = $draft($h, [$theme . 'img/sea.png' => "\x89PNG\r\n\x1a\n" . str_repeat("\0", 40)]);
        $h->assertSame([], array_values(array_filter($picture['rows'](), static fn (string $row): bool => str_contains($row, ' passed '))));
        $gone = $draft($h, [], [$theme . 'header.php']);
        $h->assertSame(null, $gone['proposal']['refused'], 'The deletion is a draft.');
        $h->assertSame([], array_values(array_filter($gone['rows'](), static fn (string $row): bool => str_contains($row, ' passed '))));
    });

    $h->run('a draft edited by hand is checked again, and says so again', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [$theme . 'header.php' => "<header><h1>Hello</h1></header>\n"]);
        $before = $s['rows']();
        $h->writeFile($s['stageDir'] . '/' . $theme . 'header.php', "<header><h1>Hello again</h1></header>\n");
        $h->assertSame(null, $s['call']('refreshProposal', [$s['changeId'], '']));
        $h->assertSame($before, $s['rows']());

        $h->writeFile($s['stageDir'] . '/' . $theme . 'header.php', "<header><h1><?php echo \$_GET['a']; ?></h1></header>\n");
        $h->assertSame(null, $s['call']('refreshProposal', [$s['changeId'], '']));
        $h->assertTrue(in_array('security failed header.php', $s['rows'](), true));
        $h->assertFalse(in_array('security passed header.php', $s['rows'](), true), 'What passed before does not stay.');
    });

    $h->run('a secret found by the scan still refuses the draft, so no row can say it passed', function (Harness $h) use ($draft, $theme): void {
        $s = $draft($h, [$theme . 'header.php' => "<p>" . 'AKIA' . str_repeat('A', 16) . "</p>\n"]);
        $h->assertContains('looks like a credential', (string) $s['proposal']['refused']);
        $h->assertSame([], $s['rows']());
    });
};
