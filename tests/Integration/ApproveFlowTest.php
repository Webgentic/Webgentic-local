<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Bridge\SiteCommands;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * Approval through the daemon, end to end: a staged change is proposed, reviewed and
 * approved through the bridge verb, as the browser would do it. The editing turn itself needs
 * the Claude CLI, so the test writes the staged file the way the agent would and then calls
 * the same proposal step the turn worker calls when a turn ends.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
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
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];

        $call = static function (string $method, array $arguments) use ($handler) {
            $reflection = new ReflectionMethod(Handler::class, $method);

            return $reflection->invokeArgs($handler, $arguments);
        };

        $changeId = (int) $call('prepareStage', [$conversation, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'Make the heading red.']]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];
        file_put_contents($stageDir . '/wp-content/themes/demo/style.css', "h1 { color: red; }\n");
        $proposal = $call('finaliseProposal', [$changeId, 'Made the heading red.']);

        return compact('app', 'handler', 'site', 'client', 'auth', 'changeId', 'stageDir', 'proposal');
    };

    // Commands as the site would run them, without sudo: each runs a line of PHP.
    $commands = static fn (array $s): SiteCommands => new SiteCommands($s['app']->database(), $s['app']->logger(), '', $s['site'], static fn (array $argv): array => $argv);
    $php = static fn (string $code): array => [PHP_BINARY, '-n', '-r', $code];
    $finish = static function (SiteCommands $commands): void {
        for ($until = microtime(true) + 20; $commands->step() && microtime(true) < $until;) {
            usleep(20000);
        }
    };

    $h->run('drafted code that writes orders says so in the draft and is not published', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->writeFile($s['stageDir'] . '/wp-content/mu-plugins/paid.php', "<?php\nadd_action('init', function () { wc_get_order(1)->update_status('completed'); });\n");
        (new ReflectionMethod(Handler::class, 'finaliseProposal'))->invoke($s['handler'], $s['changeId'], 'Marks an order paid.');
        $said = $s['app']->database()->selectOne('SELECT checks FROM changes WHERE id = ?', [$s['changeId']]);
        $h->assertContains('Drafted code may never do that', (string) json_encode($said));

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]),
            'does not pass the check before Publish'
        );
        $h->assertFalse(is_file($s['site'] . '/wp-content/mu-plugins/paid.php'));
    });

    $h->run('the service answers a publish before the site\'s cache is cleared', function (Harness $h) use ($setUp, $commands, $php, $finish): void {
        $s = $setUp($h);
        $slow = $commands($s);
        $slow->queue([$php('usleep(1500000);')]);
        $s['handler']->answerFirst($slow);
        $h->assertTrue($s['handler']->work());

        $from = microtime(true);
        $result = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]);
        $state = $s['client']->call('site.cache_state', $s['auth']);
        $h->assertTrue($result['applied']);
        $h->assertTrue($result['platform_commands'][0]['waiting']);
        $h->assertFalse($result['platform_commands'][0]['ran']);
        $h->assertTrue($state['busy'], 'it is still being cleared');
        $h->assertTrue(microtime(true) - $from < 1.4, 'the answer did not wait for it');
        $h->assertThrows(static fn () => $s['client']->call('site.cache_state', []), 'session');

        // There is no wp command here, so the one the publish asked for fails, by name.
        $finish($slow);
        $state = $s['client']->call('site.cache_state', $s['auth']);
        $h->assertFalse($state['busy']);
        $h->assertSame([$result['platform_commands'][0]['command']], $state['failed']);
    });

    $h->run('site commands run one after the other, once each, and a restart does not lose them', function (Harness $h) use ($setUp, $commands, $php, $finish): void {
        $s = $setUp($h);
        $out = $h->tempDir('wgl-commands') . '/out.txt';
        $say = static fn (string $word): array => $php('usleep(200000); file_put_contents(' . var_export($out, true) . ', "' . $word . ' ", FILE_APPEND);');
        $first = $commands($s);
        $first->queue([$say('a'), $say('b')]);
        $first->queue([$say('a'), $say('b')]);
        $h->assertTrue($first->step());
        // "a" runs now, for files that may have changed since: it is asked for once more. "b" has not started.
        $first->queue([$say('a'), $say('b')]);
        $finish($first);
        $h->assertSame('a b a ', (string) file_get_contents($out));
        $h->assertSame(['busy' => false, 'failed' => []], $first->state());

        $first->queue([$say('c'), $php('exit(3);'), $say('d')]);
        $after = $commands($s);
        $h->assertTrue($after->state()['busy'], 'the list is kept');
        $finish($after);
        $h->assertSame('a b a c d ', (string) file_get_contents($out), 'one that fails does not stop the next');
        $h->assertCount(1, $after->state()['failed']);
        $after->queue([$say('e')]);
        $h->assertSame([], $after->state()['failed'], 'an old failure is not told again');
    });

    $h->run('a site command asked for again is judged by how it went last', function (Harness $h) use ($setUp, $commands, $php, $finish): void {
        $s = $setUp($h);
        $flag = $h->tempDir('wgl-commands') . '/ok';
        $clear = $php('exit(is_file(' . var_export($flag, true) . ') ? 0 : 1);');
        $all = $commands($s);
        $all->queue([$clear, $php('usleep(1500000);')]);

        for ($until = microtime(true) + 20; $all->state()['failed'] === [] && microtime(true) < $until; usleep(20000)) {
            $all->step();
        }

        $h->assertCount(1, $all->state()['failed']);
        $h->assertTrue($all->state()['busy']);
        $h->writeFile($flag, '');
        $all->queue([$clear]);
        $h->assertSame([], $all->state()['failed'], 'an Undo is not told that the Publish before it failed');

        // Asked for again while it runs: the first run fails, the second does not.
        $finish($all);
        $again = $commands($s);
        $out = dirname($flag) . '/runs';
        $once = $php('usleep(300000); file_put_contents(' . var_export($out, true) . ', "x", FILE_APPEND); exit(filesize(' . var_export($out, true) . ') > 1 ? 0 : 1);');
        $again->queue([$once]);

        for ($until = microtime(true) + 20; is_file($out) === false && microtime(true) < $until; usleep(20000)) {
            $again->step();
            $again->queue([$once]);
        }

        $finish($again);
        $h->assertSame('xx', (string) file_get_contents($out));
        $h->assertSame(['busy' => false, 'failed' => []], $again->state());
    });

    $h->run('a site command that takes too long is given up, and nobody waits for it', function (Harness $h) use ($setUp, $php): void {
        $s = $setUp($h);
        $out = $h->tempDir('wgl-commands') . '/out.txt';
        $all = new SiteCommands($s['app']->database(), $s['app']->logger(), '', $s['site'], static fn (array $argv): array => $argv, 1);
        $all->queue([$php('sleep(8);'), $php('file_put_contents(' . var_export($out, true) . ', "next");')]);
        $longest = 0.0;
        $from = microtime(true);

        do {
            $one = microtime(true);
            $more = $all->step();
            $longest = max($longest, microtime(true) - $one);
            usleep(20000);
        } while ($more && microtime(true) - $from < 20);

        $h->assertSame('next', (string) file_get_contents($out));
        $h->assertCount(1, $all->state()['failed']);
        $h->assertTrue($longest < 1.0, 'one look took ' . round($longest, 2) . ' s');
        $h->assertTrue(microtime(true) - $from < 7.0);
    });

    $h->run('a command to be typed has quotes round everything but plain words', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $none = new SiteCommands($s['app']->database(), $s['app']->logger(), '', $s['site']);

        foreach (['cache' => 'cache', 'a b' => escapeshellarg('a b'), "cache\n" => escapeshellarg("cache\n"), "cache\nid" => escapeshellarg("cache\nid")] as $word => $typed) {
            $h->assertSame('no-such-command ' . $typed, $none->queue([['no-such-command', $word]])[0]['command']);
        }
    });

    $h->run('site commands kept from before the site user was taken out are not run', function (Harness $h) use ($setUp, $commands, $php): void {
        $s = $setUp($h);
        $commands($s)->queue([$php('exit(0);')]);
        $none = new SiteCommands($s['app']->database(), $s['app']->logger(), '', $s['site']);
        $h->assertTrue($none->state()['busy']);
        $h->assertFalse($none->step());
        $h->assertCount(1, $none->state()['failed']);
    });

    $h->run('without the service, commands are waited for', function (Harness $h) use ($setUp, $commands, $php): void {
        $s = $setUp($h);
        $report = $commands($s)->run([$php('exit(0);'), $php('exit(4);')]);
        $h->assertSame([[true, 0], [true, 4]], array_map(static fn (array $one): array => [$one['ran'], $one['exit']], $report));
        $none = new SiteCommands($s['app']->database(), $s['app']->logger(), '', $s['site']);
        $h->assertSame([false, false], [$none->queue([['wp', 'cache', 'flush']])[0]['waiting'], $none->step()], 'with no site user nothing runs');
    });

    $h->run('an approved change goes live, is committed, and lists the cache command it did not run', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $h->assertNull($s['proposal']['refused']);
        $result = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]);

        $h->assertTrue($result['applied']);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'));
        $h->assertCount(1, $result['platform_commands'], 'WordPress asks for a cache flush.');
        $h->assertSame(1, preg_match('#^\S*wp cache flush$#', $result['platform_commands'][0]['command']), 'It reads as a person would type it.');
        $h->assertFalse($result['platform_commands'][0]['ran'], 'No site user is configured, so it is shown, not run.');
        $h->assertContains('cache', $result['platform_commands'][0]['command']);
    });

    $h->run('a working copy changed after review is not applied', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        // Something writes to the working copy after the person read the diff.
        file_put_contents($s['stageDir'] . '/wp-content/themes/demo/style.css', "h1 { color: red; } body { display: none; }\n");

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]),
            'different from the one that was reviewed'
        );
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'), 'The live file is untouched.');
    });

    $h->run('a live file edited by someone else after review is not overwritten', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        file_put_contents($s['site'] . '/wp-content/themes/demo/style.css', "h1 { color: green; }\n");

        try {
            $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]);
            $h->assertTrue(false, 'The approval must be refused.');
        } catch (BridgeException) {
            $h->assertTrue(true);
        }

        $h->assertSame("h1 { color: green; }\n", (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'), 'The other person\'s edit survives.');
    });
};
