<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Cms\Magento2;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * Review tools: asking for a change to a waiting version, publishing some of its files,
 * cautions for files an update would overwrite, clearing the cache and the path checker.
 * Through the bridge verbs the browser uses.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/themes/demo/footer.php', "<footer>Hi</footer>\n");
        $h->writeFile($site . '/wp-includes/version.php', "<?php\n");
        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $other = $app->users()->createLocal('editor@example.test', 'a long enough password 12', '', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];

        $call = static function (string $method, array $arguments) use ($handler) {
            $reflection = new ReflectionMethod(Handler::class, $method);

            return $reflection->invokeArgs($handler, $arguments);
        };

        $db = $app->database();
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'colours'])['id'];

        // A proposal as a turn leaves it: files written into the working copy, then finalised.
        $propose = static function (array $files, array $payload = []) use ($call, $db, $conversation): int {
            $id = (int) $call('prepareStage', [$conversation, $payload + ['files' => array_keys($files), 'plan' => 'Colours.']]);
            $stageDir = (string) $db->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$id])['stage_dir'];

            foreach ($files as $path => $bytes) {
                if ($bytes !== null) {
                    file_put_contents($stageDir . '/' . $path, $bytes);
                }
            }

            $call('finaliseProposal', [$id, 'Done.']);

            return $id;
        };

        return compact('app', 'site', 'handler', 'client', 'auth', 'otherAuth', 'call', 'db', 'conversation', 'propose');
    };

    $status = static fn (array $s, int $id): string => (string) $s['db']->selectOne('SELECT status FROM changes WHERE id = ?', [$id])['status'];

    $h->run('asking for a change starts from the waiting version, which stays until the new one is ready', function (Harness $h) use ($setUp, $status): void {
        $s = $setUp($h);
        $first = $s['propose'](['wp-content/themes/demo/style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: red; }\n"]);

        // The revision's working copy holds the first version's bytes before Claude does anything.
        $second = (int) $s['call']('prepareStage', [$s['conversation'], [
            'files' => ['wp-content/themes/demo/style.css'],
            'plan' => 'Darker.',
            'revise_of' => $first,
        ]]);
        $stageDir = (string) $s['db']->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$second])['stage_dir'];
        $h->assertContains('h1 { color: red; }', (string) file_get_contents($stageDir . '/wp-content/themes/demo/style.css'));
        $h->assertSame('proposed', $status($s, $first), 'The first version still waits while the revision runs.');

        file_put_contents($stageDir . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: darkred; }\n");
        $s['call']('finaliseProposal', [$second, 'Darker.']);

        $h->assertSame('rejected', $status($s, $first), 'The replaced version stops waiting.');
        $h->assertSame('proposed', $status($s, $second));
        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $second]);
        $unified = implode("\n", array_column($shown['diffs'], 'unified'));
        $h->assertContains('-h1 { color: navy; }', $unified, 'The new diff is against the live file.');
        $h->assertContains('+h1 { color: darkred; }', $unified);
        $h->assertNotNull($s['db']->selectOne("SELECT id FROM audit WHERE action = 'change.replaced' AND subject = ?", [(string) $first]));
    });

    $h->run('a revision of a change that is no longer waiting is refused before anything is made', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $first = $s['propose'](['wp-content/themes/demo/style.css' => "h1 { color: red; }\n"]);
        $s['client']->call('change.reject', $s['auth'] + ['change_id' => $first]);
        $before = (int) $s['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];

        $h->assertThrows(
            static fn () => $s['call']('prepareStage', [$s['conversation'], ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'x', 'revise_of' => $first]]),
            'no longer waiting'
        );
        $h->assertSame($before, (int) $s['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n']);
    });

    $h->run('a revision cannot build on another conversation\'s change', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $first = $s['propose'](['wp-content/themes/demo/style.css' => "h1 { color: red; }\n"]);
        $elsewhere = (int) $s['client']->call('conversation.create', $s['auth'] + ['title' => 'other'])['id'];

        $h->assertThrows(
            static fn () => $s['call']('prepareStage', [$elsewhere, ['files' => ['wp-content/themes/demo/style.css'], 'plan' => 'x', 'revise_of' => $first]]),
            'no longer waiting'
        );
    });

    $h->run('publishing some files leaves the others out of the site and out of History', function (Harness $h) use ($setUp, $status): void {
        $s = $setUp($h);
        $id = $s['propose']([
            'wp-content/themes/demo/style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: red; }\n",
            'wp-content/themes/demo/footer.php' => "<footer>Bye</footer>\n",
        ]);

        $result = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id, 'files' => ['wp-content/themes/demo/footer.php']]);

        $h->assertSame(['wp-content/themes/demo/footer.php'], $result['files']);
        $h->assertSame(['wp-content/themes/demo/style.css'], $result['skipped']);
        $h->assertContains('Bye', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'));
        $h->assertContains('navy', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'), 'The file left out is unchanged.');
        $h->assertSame('applied', $status($s, $id));
        $paths = array_column($s['db']->select('SELECT path FROM change_files WHERE change_id = ?', [$id]), 'path');
        $h->assertSame(['wp-content/themes/demo/footer.php'], $paths);
        $audit = $s['db']->selectOne("SELECT detail FROM audit WHERE action = 'change.applied'");
        $h->assertContains('1 left out', (string) $audit['detail']);
    });

    $h->run('choosing only paths that are not in the change publishes nothing', function (Harness $h) use ($setUp, $status): void {
        $s = $setUp($h);
        $id = $s['propose'](['wp-content/themes/demo/style.css' => "h1 { color: red; }\n"]);

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id, 'files' => ['wp-config.php']]),
            'Choose at least one file'
        );
        $h->assertSame('proposed', $status($s, $id));
        $h->assertContains('navy', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/style.css'));
    });

    $h->run('a file that fails its check blocks only when it is chosen', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $id = $s['propose']([
            'wp-content/themes/demo/footer.php' => "<?php echo 'unclosed;\n",
            'wp-content/themes/demo/style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: red; }\n",
        ]);

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]),
            'Not published'
        );
        $result = $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id, 'files' => ['wp-content/themes/demo/style.css']]);
        $h->assertSame(['wp-content/themes/demo/style.css'], $result['files']);
        $h->assertContains('<footer>Hi</footer>', (string) file_get_contents($s['site'] . '/wp-content/themes/demo/footer.php'));
    });

    $h->run('editing a distributed theme, or the parent of a child theme, carries a caution that does not block', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->writeFile($s['site'] . '/wp-content/themes/demo/readme.txt', "=== Demo ===\n");
        $id = $s['propose'](['wp-content/themes/demo/style.css' => "/*\nTheme Name: Demo\n*/\nh1 { color: red; }\n"]);
        $checks = $s['client']->call('change.show', $s['auth'] + ['change_id' => $id])['change']['checks'];
        $cautions = array_values(array_filter($checks, static fn (array $c): bool => $c['status'] === 'caution' && $c['kind'] === 'update'));

        $h->assertCount(1, $cautions);
        $h->assertContains('next update replaces this file', $cautions[0]['message']);
        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $id]);

        $site = $s['site'];
        $h->writeFile($site . '/wp-content/themes/demo-child/style.css', "/*\nTheme Name: Demo Child\nTemplate: demo\n*/\n");
        $h->assertContains('parent of the child theme "demo-child"', (string) Handler::updateCaution('wordpress', $site, 'wp-content/themes/demo/footer.php'));
        $h->assertNull(Handler::updateCaution('wordpress', $site, 'wp-content/themes/demo-child/style.css'), 'A child theme is the safe place.');
        $h->assertContains('drupal.org', (string) Handler::updateCaution('drupal', $site, 'web/themes/contrib/olivero_x/css/a.css'));
        $h->assertNull(Handler::updateCaution('drupal', $site, 'web/themes/custom/mine/css/a.css'));
        $h->assertNull(Handler::updateCaution('plainphp', $site, 'wp-content/themes/demo/style.css'));
    });

    $h->run('clearing the cache runs only the adapter\'s commands, never the static deploy, and only for the owner', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $magento = Handler::cacheCommands(new Magento2(), '/srv/shop');

        foreach ($magento as $argv) {
            $h->assertFalse(in_array('setup:static-content:deploy', $argv, true), 'The slow static deploy is left out.');
            $h->assertTrue(in_array('cache:flush', $argv, true));
        }

        $result = $s['client']->call('site.clear_cache', $s['auth']);
        $h->assertTrue(is_array($result['commands']));

        foreach ($result['commands'] as $command) {
            $h->assertFalse($command['ran'] && DIRECTORY_SEPARATOR === '\\', 'Nothing runs on Windows.');
            $h->assertContains('cache', $command['command']);
        }

        $h->assertNotNull($s['db']->selectOne("SELECT id FROM audit WHERE action = 'site.clear_cache'"));
        $h->assertThrows(static fn () => $s['client']->call('site.clear_cache', $s['otherAuth']), 'Only the owner');
        $h->assertThrows(
            static fn () => $s['client']->call('site.clear_cache', ['token' => $s['auth']['token'], 'csrf' => 'wrong']),
            'refused'
        );
    });

    $h->run('the path checker answers with the agent\'s own rules, inside the site only, for the owner', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);

        $theme = $s['client']->call('site.path_check', $s['auth'] + ['path' => 'wp-content/themes/demo/style.css']);
        $h->assertTrue($theme['read']);
        $h->assertTrue($theme['write']);
        $h->assertTrue($theme['exists']);

        $config = $s['client']->call('site.path_check', $s['auth'] + ['path' => '/wp-config.php']);
        $h->assertFalse($config['write'], 'wp-config.php is never changed.');
        $h->assertNotContains($s['site'], $config['reason'], 'The reason does not print the server path.');

        $core = $s['client']->call('site.path_check', $s['auth'] + ['path' => 'wp-includes\\version.php']);
        $h->assertFalse($core['write'], 'WordPress core is outside the content folders.');

        $h->assertThrows(static fn () => $s['client']->call('site.path_check', $s['auth'] + ['path' => '../../etc/passwd']), 'inside the website');
        $h->assertThrows(static fn () => $s['client']->call('site.path_check', $s['auth'] + ['path' => '']), 'inside the website');
        $h->assertThrows(static fn () => $s['client']->call('site.path_check', $s['otherAuth'] + ['path' => 'wp-content/themes/demo/style.css']), 'Only the owner');
    });

    $h->run('the new verbs are in the protocol, and the routes need a session', function (Harness $h): void {
        $h->assertTrue(in_array('site.clear_cache', \Webgentic\Local\Bridge\Protocol::VERBS, true));
        $h->assertTrue(in_array('site.path_check', \Webgentic\Local\Bridge\Protocol::VERBS, true));
        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Router.php');
        $h->assertContains("self::route('POST', '/api/site/cache', 'clearCache', self::AUTH_REQUIRED, true)", $router);
        $h->assertContains("self::route('POST', '/api/site/path-check', 'pathCheck', self::AUTH_REQUIRED, true)", $router);
        $h->assertTrue(class_exists(WordPress::class));
    });

    $h->run('with cache commands on, the service unit leaves out every option that would block sudo', function (Harness $h): void {
        $made = $h->makeApp([], 'plainphp');
        $base = [
            'data_dir' => '/var/lib/wgl', 'stage_root' => '/var/lib/wgl-stage', 'files_root' => '/var/lib/wgl-files',
            'preview_root' => '/var/lib/wgl-preview', 'site_app_root' => $made['site'],
        ];
        $withSudo = \Webgentic\Local\Cli\Installer::systemdUnit($base + ['site_user' => 'www-data'], '/opt/wgl', '/etc/wgl/config.php');
        $without = \Webgentic\Local\Cli\Installer::systemdUnit($base, '/opt/wgl', '/etc/wgl/config.php');
        // A checkout with CRLF line ends writes the heredoc with them.
        $withSudo = str_replace("\r\n", "\n", $withSudo);
        $without = str_replace("\r\n", "\n", $without);

        // systemd implies NoNewPrivileges=yes for a non-root unit with any of these, and then
        // sudo refuses: "The no new privileges flag is set".
        foreach (['ProtectKernelTunables=', 'ProtectKernelModules=', 'RestrictRealtime=', 'LockPersonality=', 'SystemCallFilter=', 'PrivateDevices=', 'RestrictSUIDSGID=', 'MemoryDenyWriteExecute=', 'RestrictNamespaces=', 'RestrictAddressFamilies='] as $option) {
            $h->assertNotContains("\n" . $option, $withSudo, $option . ' would switch NoNewPrivileges back on.');
        }

        $h->assertContains("\nNoNewPrivileges=no\n", $withSudo);
        $h->assertContains("\nProtectSystem=strict\n", $withSudo, 'The rest of the hardening stays.');
        $h->assertContains("\nNoNewPrivileges=yes\n", $without);
        $h->assertContains("\nLockPersonality=yes\n", $without, 'Without sudo the full set stays.');
    });
};
