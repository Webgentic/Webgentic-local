<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * The preview through the daemon's own verbs: a change's title, the checks before Approve, and
 * the preview of a waiting change. The editing turn needs the Claude CLI, so the test writes the
 * staged files the way the agent would and then calls the step a turn ends with.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, array $staged, string $title = 'Darker header', array $live = []): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $previewRoot = $made['data'] . '-preview';
        @mkdir($previewRoot, 0750, true);

        $theme = $site . '/wp-content/themes/demo';
        $h->writeFile($theme . '/style.css', "/* Theme Name: Demo */\nh1 { color: navy; }\n");
        $h->writeFile($theme . '/header.php', "<header><h1>Welcome</h1><?php get_search_form(); ?></header>\n");
        $h->writeFile($theme . '/functions.php', "<?php\nadd_theme_support('title-tag');\n");
        $h->writeFile($theme . '/parts/footer.html', "<!-- wp:paragraph --><p>Old footer</p><!-- /wp:paragraph -->\n");
        $h->writeFile($site . '/wp-includes/version.php', "<?php\n");

        foreach ($live as $path => $content) {
            $h->writeFile($site . '/' . $path, $content);
        }

        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $handler = $app->handler();
        $client = new \Webgentic\Local\Tests\ScreenClient($handler);
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', '', true);
        $session = $app->sessions()->create($owner);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'header'])['id'];

        $call = static function (string $method, array $arguments) use ($handler) {
            return (new ReflectionMethod(Handler::class, $method))->invokeArgs($handler, $arguments);
        };

        $changeId = (int) $call('prepareStage', [$conversation, [
            'files' => array_keys($staged),
            'plan' => 'Make the header darker.',
            'title' => $title,
            'prompt' => 'Make the header darker please. It is too pale.',
        ]]);
        $stageDir = (string) $app->database()->selectOne('SELECT stage_dir FROM changes WHERE id = ?', [$changeId])['stage_dir'];

        foreach ($staged as $path => $content) {
            $h->writeFile($stageDir . '/' . $path, $content);
        }

        $proposal = $call('finaliseProposal', [$changeId, "Made the header darker.\n\nMore detail."]);

        return compact('app', 'site', 'client', 'auth', 'changeId', 'stageDir', 'proposal', 'previewRoot', 'theme', 'call');
    };

    $h->run('a change keeps the title from its plan, shows it, and commits with it as the first line', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['wp-content/themes/demo/style.css' => "h1 { color: black; }\n"], "Darker  header\u{200B} background");

        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $s['changeId']]);
        $h->assertSame('Darker header background', $shown['change']['title'], 'Spaces collapsed, an invisible character removed.');

        $list = $s['client']->call('change.list', $s['auth']);
        $h->assertSame('Darker header background', $list['changes'][0]['title']);

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]);
        $subject = trim((string) shell_exec('git -C ' . escapeshellarg($s['site']) . ' log -1 --format=%s'));
        $h->assertSame('Darker header background', $subject);
    });

    $h->run('an edit turn records its proposal (fingerprint, checks) before it is marked finished', function (Harness $h): void {
        // The browser opens the review the moment it sees the turn end, so the checks and the
        // fingerprint must be written first: without them no check shows and Approve is refused.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bridge/TurnRunTools.php');
        $runTurn = substr($source, (int) strpos($source, 'private function runTurn('));
        $finalise = strpos($runTurn, '$this->finaliseProposal(');
        $finished = strpos($runTurn, 'UPDATE turns SET status = CASE');

        $h->assertTrue($finalise !== false && $finished !== false && $finalise < $finished);
    });

    $h->run('a stylesheet\'s address is worked out from the document root, for the browser to find or add it', function (Harness $h): void {
        $app = '/srv/site';
        $stage = new \Webgentic\Local\Change\Stage('/tmp/wgl-none', $app, \Webgentic\Local\Change\DenyList::forInstall(new \Webgentic\Local\Cms\PlainPhp(), $app, []));
        $drupal = new \Webgentic\Local\Change\Preview('/tmp/wgl-none-preview', $stage, new \Webgentic\Local\Cms\PlainPhp(), '/srv/site/web', '');
        $blog = new \Webgentic\Local\Change\Preview('/tmp/wgl-none-preview', $stage, new \Webgentic\Local\Cms\PlainPhp(), '/srv/site', '/blog');

        $h->assertSame('/modules/custom/brand/css/brand.css', $drupal->addressOf('web/modules/custom/brand/css/brand.css'));
        $h->assertNull($drupal->addressOf('app/design/frontend/x/web/css/source/_extend.less'), 'Not under the document root: compiled, not served.');
        $h->assertSame('/blog/wp-content/themes/demo/style.css', $blog->addressOf('wp-content/themes/demo/style.css'));
    });

    $h->run('with no title from the agent, the start of the request is the title', function (Harness $h): void {
        $h->assertSame('Make the header darker please', Handler::changeTitle('', 'make the header darker please. It is too pale.'));
        $long = Handler::changeTitle(str_repeat('word ', 40), '');
        $h->assertTrue(mb_strlen($long) <= 80, 'At most 80 characters: ' . mb_strlen($long));
        $h->assertSame('Change', Handler::changeTitle('', ''));
    });

    $h->run('a PHP file that does not parse is shown with its line and cannot be approved', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['wp-content/themes/demo/functions.php' => "<?php\nadd_theme_support('title-tag'\n"]);

        $checks = $s['proposal']['checks'];
        $h->assertSame('failed', $checks[0]['status']);
        $h->assertSame('wp-content/themes/demo/functions.php', $checks[0]['path']);

        $shown = $s['client']->call('change.show', $s['auth'] + ['change_id' => $s['changeId']]);
        $h->assertSame('failed', $shown['change']['checks'][0]['status'], 'The review shows the result.');

        $h->assertThrows(
            static fn () => $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]),
            'does not pass the check before Publish'
        );
        $h->assertSame("<?php\nadd_theme_support('title-tag');\n", (string) file_get_contents($s['theme'] . '/functions.php'), 'The live file is untouched.');
    });

    $h->run('a preview copies the theme with the waiting template in it, and goes when the change is approved', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'wp-content/themes/demo/header.php' => "<header class=\"dark\"><h1>Hello there</h1><?php get_search_form(); ?></header>\n",
            'wp-content/themes/demo/style.css' => "/* Theme Name: Demo */\nh1 { color: black; }\n",
        ]);

        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);

        $h->assertTrue($plan['server'], 'WordPress renders a copy of the theme.');
        $h->assertSame(1, preg_match('/^[0-9a-f]{64}$/', (string) $plan['token']));
        $shown = array_column($plan['files'], 'shown', 'path');
        $h->assertSame('page', $shown['wp-content/themes/demo/header.php']);
        $h->assertSame('page', $shown['wp-content/themes/demo/style.css']);
        $h->assertCount(1, $plan['css'], 'The stylesheet is swapped in the browser too.');
        $h->assertSame([['before' => 'Welcome', 'after' => 'Hello there', 'in' => 'h1']], $plan['server_text'], 'Fallback wording, if the site does not render the copy.');
        $h->assertSame(['Hello there'], $plan['highlight']);

        $folder = $s['previewRoot'] . '/' . hash('sha256', (string) $plan['token']);
        $manifest = json_decode((string) file_get_contents($folder . '/manifest.json'), true);
        $h->assertSame($s['changeId'], $manifest['change']);
        $h->assertSame(['demo'], $manifest['themes']);
        $h->assertContains('Hello there', (string) file_get_contents($folder . '/themes/demo/header.php'));
        $h->assertContains("add_theme_support('title-tag')", (string) file_get_contents($folder . '/themes/demo/functions.php'), 'Untouched files are there too.');
        // WordPress 7.1 refuses a block template whose real path is outside the theme folder,
        // so untouched .html and .json files are real copies, never links to the live files.
        $part = $folder . '/themes/demo/parts/footer.html';
        $h->assertFalse(is_link($part));
        $h->assertTrue(str_starts_with(str_replace('\\', '/', (string) realpath($part)), str_replace('\\', '/', (string) realpath($folder))));
        $h->assertSame("<header><h1>Welcome</h1><?php get_search_form(); ?></header>\n", (string) file_get_contents($s['theme'] . '/header.php'), 'The live site is untouched.');

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $s['changeId']]);
        $h->assertFalse(is_dir($folder), 'Approving removes the copy, so the cookie no longer shows anything.');
    });

    $h->run('a waiting PHP code change is not copied for preview, and says why', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['wp-content/themes/demo/header.php' => "<header><h1>Welcome</h1><?php get_search_form(); echo file_get_contents('/etc/passwd'); ?></header>\n"]);

        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);

        $h->assertFalse($plan['server']);
        $h->assertNull($plan['token']);
        $h->assertSame('no', $plan['files'][0]['shown']);
        $h->assertContains('PHP code', $plan['files'][0]['reason']);
        $h->assertSame([], array_values(array_diff(scandir($s['previewRoot']) ?: [], ['.', '..'])), 'No copy was made.');
    });

    $h->run('a value changed in a plugin file is shown as wording only, with the reason', function (Harness $h) use ($setUp): void {
        $s = $setUp(
            $h,
            ['wp-content/mu-plugins/site.php' => "<?php\n\$hours = 'Monday to Saturday, 9am to 6pm';\n"],
            'Longer opening hours',
            ['wp-content/mu-plugins/site.php' => "<?php\n\$hours = 'Monday to Friday, 9am to 5.30pm';\n"]
        );

        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);
        $h->assertSame('partly', $plan['files'][0]['shown']);
        $h->assertContains('value inside PHP code', $plan['files'][0]['reason']);
        $h->assertSame([['before' => 'Monday to Friday, 9am to 5.30pm', 'after' => 'Monday to Saturday, 9am to 6pm']], $plan['text']);
        $h->assertFalse($plan['server'], 'Nothing outside the theme is copied for the site to run.');
    });

    $h->run('a preview is refused when the working copy changed after review, and is gone after a reject', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['wp-content/themes/demo/parts/footer.html' => "<!-- wp:paragraph --><p>New footer</p><!-- /wp:paragraph -->\n"]);

        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);
        $folder = $s['previewRoot'] . '/' . hash('sha256', (string) $plan['token']);
        $h->assertTrue(is_dir($folder));

        $s['client']->call('change.reject', $s['auth'] + ['change_id' => $s['changeId']]);
        $h->assertFalse(is_dir($folder), 'Rejecting removes the copy.');

        $t = $setUp($h, ['wp-content/themes/demo/parts/footer.html' => "<p>New footer</p>\n"]);
        file_put_contents($t['stageDir'] . '/wp-content/themes/demo/parts/footer.html', "<p>New footer</p><script>x()</script>\n");
        $h->assertThrows(
            static fn () => $t['client']->call('change.preview', $t['auth'] + ['change_id' => $t['changeId']]),
            'different from the one that was reviewed'
        );
    });

    $h->run('expired copies are cleared by housekeeping; folders that are not ours are left alone', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, ['wp-content/themes/demo/parts/footer.html' => "<p>New footer</p>\n"]);
        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);
        $folder = $s['previewRoot'] . '/' . hash('sha256', (string) $plan['token']);
        @mkdir($s['previewRoot'] . '/keep-me', 0750);

        $s['app']->clock()->advance(1801);
        $s['app']->handler()->housekeeping();

        $h->assertFalse(is_dir($folder));
        $h->assertTrue(is_dir($s['previewRoot'] . '/keep-me'));
    });

    $h->run('without a preview folder the page still gets stylesheets, and is told why templates are not shown', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'wp-content/themes/demo/style.css' => "h1 { color: black; }\n",
            'wp-content/themes/demo/parts/footer.html' => "<p>New footer</p>\n",
        ]);
        @rmdir($s['previewRoot']);

        $plan = $s['client']->call('change.preview', $s['auth'] + ['change_id' => $s['changeId']]);
        $shown = array_column($plan['files'], null, 'path');

        $h->assertFalse($plan['server']);
        $h->assertSame('browser', $shown['wp-content/themes/demo/style.css']['shown']);
        $h->assertSame('partly', $shown['wp-content/themes/demo/parts/footer.html']['shown'], 'Without the copy, the wording is still swapped in the browser.');
    });
};
