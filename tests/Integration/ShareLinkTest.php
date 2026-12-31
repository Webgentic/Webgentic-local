<?php

declare(strict_types=1);

use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Http\SharePage;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * Share links: a secret address that shows a waiting change in words, without an account.
 */
return static function (Harness $h): void {
    $css = F::CSS;

    /** Make a fixture with a waiting change and one open share link; return its pieces. */
    $setUp = static function (Harness $h, array $overrides = []) use ($css): array {
        $f = F::make($h, $overrides);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"], 'Make the heading red.', 'Made the heading red.');
        $made = $f['verb']('share.create', $f['owner']['auth'] + ['change_id' => $id]);
        $token = basename((string) $made['url']);

        return $f + ['id' => $id, 'token' => $token, 'made' => $made];
    };

    $form = static function (string $path, string $body): Request {
        return Request::fromGlobals([
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $path,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'REMOTE_ADDR' => '203.0.113.9',
        ], $body, '/webgentic-local');
    };
    $get = static fn (string $path): Request => Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '203.0.113.9'], '', '/webgentic-local');

    $h->run('SHARE: it needs a waiting change and a base_url', function (Harness $h) use ($css): void {
        $f = F::make($h, ['base_url' => '']);
        $id = F::waiting($f, $f['owner'], [$css => "h1 { color: red; }\n"]);
        $h->assertContains('does not know its own address', F::refusal(fn () => $f['verb']('share.create', $f['owner']['auth'] + ['change_id' => $id])));

        $g = F::make($h);
        $a = F::waiting($g, $g['owner'], [$css => "h1 { color: red; }\n"]);
        $g['verb']('change.approve', $g['owner']['auth'] + ['change_id' => $a]);
        $h->assertContains('Only a change waiting', F::refusal(fn () => $g['verb']('share.create', $g['owner']['auth'] + ['change_id' => $a])));
        $h->assertContains('No such change', F::refusal(fn () => $g['verb']('share.create', $g['third']['auth'] + ['change_id' => $a])));
    });

    $h->run('SHARE: at most five open links, a stopped one frees a place, and the token is stored only as a hash', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertContains('http://127.0.0.1:8080/webgentic-local/share/', $s['made']['url'], 'The link carries the install path (base_path).');

        $row = $s['db']->selectOne('SELECT * FROM shares WHERE id = ?', [$s['made']['share_id']]);
        $h->assertSame(hash('sha256', $s['token']), $row['token_hash']);
        $dump = json_encode($s['db']->select('SELECT * FROM shares'));
        $h->assertNotContains($s['token'], (string) $dump, 'The secret is not in the table.');
        $h->assertNotContains($s['token'], (string) json_encode($s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']])), 'Nor in the list.');

        for ($i = 0; $i < 4; $i++) {
            $s['verb']('share.create', $s['owner']['auth'] + ['change_id' => $s['id']]);
        }

        $h->assertContains('already has 5 open links', F::refusal(fn () => $s['verb']('share.create', $s['owner']['auth'] + ['change_id' => $s['id']])));
        $s['verb']('share.revoke', $s['owner']['auth'] + ['change_id' => $s['id'], 'share_id' => $s['made']['share_id']]);
        $again = $s['verb']('share.create', $s['owner']['auth'] + ['change_id' => $s['id']]);
        $h->assertCount(6, $again['links']);
        $h->assertContains('already stopped', F::refusal(fn () => $s['verb']('share.revoke', $s['owner']['auth'] + ['change_id' => $s['id'], 'share_id' => $s['made']['share_id']])));
    });

    $h->run('SHARE: no file name reaches the page, whatever the title, the list or the summary says', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $name = basename($css);
        $summary = 'Changed "Red" to "Blue" in ' . $css . ' (line 1), header.php, inc/menu.inc and .htaccess. Version 2.5 is on example.com.';

        foreach ([[['text' => 'Edit ' . $name . ' and ' . dirname($css) . '/']], []] as $items) {
            $s['db']->execute('UPDATE changes SET title = ?, summary = ?, items = ? WHERE id = ?', ['Patch: ' . $css, $summary, json_encode($items), $s['id']]);
            $html = SharePage::html($s['handler']->shareView(['token' => $s['token']]), '/share/x');

            foreach ([$name, 'wp-content', 'header.php', 'menu.inc', '.htaccess'] as $file) {
                $h->assertNotContains($file, $html);
            }
        }

        $h->assertContains('Version 2.5 is on example.com.', $html, 'Only file names are taken out.');
    });

    $h->run('SHARE: the view shows words only, no file paths, and counts views', function (Harness $h) use ($setUp, $css): void {
        $s = $setUp($h);
        $view = $s['handler']->shareView(['token' => $s['token']]);
        $h->assertTrue($view['found']);
        $h->assertTrue($view['can_answer']);
        $json = (string) json_encode($view, JSON_UNESCAPED_SLASHES);
        $h->assertNotContains($css, $json);
        $h->assertNotContains('style.css', $json);
        $h->assertNotContains('wp-content', $json);
        $h->assertNotContains('color: red', $json, 'No code either.');
        $h->assertNotContains('example.test', $json, 'No person\'s address.');

        $s['handler']->shareView(['token' => $s['token']]);
        $s['handler']->shareView(['token' => $s['token'], 'count_view' => false]);
        $links = $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']])['links'];
        $h->assertSame(2, $links[0]['views'], 'Two counted views, one not counted.');

        $h->assertFalse($s['handler']->shareView(['token' => 'x'])['found']);
        $h->assertFalse($s['handler']->shareView(['token' => str_repeat('a', 30)])['found']);
        $h->assertFalse($s['handler']->shareView([])['found']);
    });

    $h->run('SHARE: answers: yes, no needs a comment, text is capped, twenty at most, the list marks them seen', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $answer = static fn (array $p) => $s['handler']->shareAnswer(['token' => $s['token']] + $p);

        $h->assertContains('Choose "Looks good"', F::refusalOf(fn () => $answer(['verdict' => 'maybe'])));
        $h->assertContains('Say what needs changing', F::refusalOf(fn () => $answer(['verdict' => 'no', 'comment' => '  '])));
        $h->assertContains('stopped working', F::refusalOf(fn () => $s['handler']->shareAnswer(['token' => 'nope', 'verdict' => 'yes'])));

        $yes = $answer(['verdict' => 'yes', 'name' => str_repeat('N', 200), 'comment' => str_repeat('c', 3000) . "\x07"]);
        $h->assertSame('yes', $yes['verdict']);
        $no = $answer(['verdict' => 'no', 'name' => 'Dana', 'comment' => 'Too red.']);
        $h->assertSame('no', $no['verdict']);

        $attention = $s['verb']('site.attention', $s['owner']['auth'])['items'];
        $kinds = array_column($attention, 'kind');
        $h->assertTrue(in_array('share_answer', $kinds, true), json_encode($kinds));
        $h->assertFalse(in_array('share_answer', array_column($s['verb']('site.attention', $s['editor']['auth'])['items'], 'kind'), true));

        $list = $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']]);
        $h->assertCount(2, $list['answers']);
        $h->assertSame('Dana', $list['answers'][0]['name'], 'Newest first.');
        $h->assertTrue($list['answers'][0]['new']);
        $h->assertSame(80, mb_strlen($list['answers'][1]['name']), 'Name capped at 80.');
        $h->assertSame(1000, mb_strlen($list['answers'][1]['comment']), 'Comment capped at 1000.');
        $h->assertNotContains("\x07", $list['answers'][1]['comment']);

        $again = $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']]);
        $h->assertFalse($again['answers'][0]['new'], 'Reading marked them seen.');
        $h->assertFalse(in_array('share_answer', array_column($s['verb']('site.attention', $s['owner']['auth'])['items'], 'kind'), true));

        for ($i = 0; $i < 18; $i++) {
            $answer(['verdict' => 'yes']);
        }

        $h->assertContains('as many answers', F::refusalOf(fn () => $answer(['verdict' => 'yes'])));
        $h->assertFalse($s['handler']->shareView(['token' => $s['token']])['can_answer']);
        $h->assertCount(20, $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']])['answers']);
    });

    $h->run('SHARE: a decided change takes no more answers; a stopped or old link answers found=false', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertTrue($s['handler']->shareView(['token' => $s['token']])['found']);

        $s['clock']->advance(14 * 86400 - 1);
        $h->assertTrue($s['handler']->shareView(['token' => $s['token']])['found'], 'Still open a second before it ends.');
        $s['clock']->advance(1);
        $h->assertFalse($s['handler']->shareView(['token' => $s['token']])['found'], 'Expired exactly at expires_at.');
        $h->assertContains('stopped working', F::refusalOf(fn () => $s['handler']->shareAnswer(['token' => $s['token'], 'verdict' => 'yes'])));
        $fresh = $s['app']->sessions()->create($s['owner']['id']);
        $h->assertFalse($s['verb']('share.list', ['token' => $fresh['token'], 'csrf' => $fresh['csrf'], 'change_id' => $s['id']])['links'][0]['open']);

        $t = $setUp($h);
        $t['verb']('share.revoke', $t['owner']['auth'] + ['change_id' => $t['id'], 'share_id' => $t['made']['share_id']]);
        $h->assertFalse($t['handler']->shareView(['token' => $t['token']])['found']);

        $u = $setUp($h);
        $u['verb']('change.reject', $u['owner']['auth'] + ['change_id' => $u['id']]);
        $view = $u['handler']->shareView(['token' => $u['token']]);
        $h->assertTrue($view['found']);
        $h->assertFalse($view['can_answer']);
        $h->assertSame('rejected', $view['status']);
        $h->assertContains('already been decided', F::refusalOf(fn () => $u['handler']->shareAnswer(['token' => $u['token'], 'verdict' => 'yes'])));
    });

    $h->run('SHARE: days is clamped between 1 and 30', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $now = $s['clock']->now();
        $a = $s['verb']('share.create', $s['owner']['auth'] + ['change_id' => $s['id'], 'days' => 400]);
        $h->assertSame($now + 30 * 86400, $a['expires_at']);
        $b = $s['verb']('share.create', $s['owner']['auth'] + ['change_id' => $s['id'], 'days' => -3]);
        $h->assertSame($now + 86400, $b['expires_at']);
    });

    $h->run('SHARE through the kernel: a bad token is a 404 page with no-referrer; a good one is a 200 with a form', function (Harness $h) use ($setUp, $get): void {
        $s = $setUp($h);
        $kernel = new Kernel($s['app']->config(), new DirectClient($s['handler']));

        $bad = $kernel->handle($get('/webgentic-local/share/' . str_repeat('z', 30)));
        $h->assertSame(404, $bad->status);
        $h->assertContains('This link has stopped working', $bad->body);
        $h->assertSame('no-referrer', $bad->headers['Referrer-Policy'] ?? '');

        $short = $kernel->handle($get('/webgentic-local/share/abc'));
        $h->assertSame(404, $short->status);
        $h->assertContains('This link has stopped working', $short->body);

        $good = $kernel->handle($get('/webgentic-local/share/' . $s['token']));
        $h->assertSame(200, $good->status);
        $h->assertContains('<form', $good->body);
        $h->assertSame('no-referrer', $good->headers['Referrer-Policy'] ?? '');
        $h->assertNotContains(F::CSS, $good->body);
        $h->assertNotContains($s['token'] . '"><', $good->body);
    });

    $h->run('SHARE through the kernel: yes redirects 303; no without a comment shows the refusal; a stopped link answers 404', function (Harness $h) use ($setUp, $form, $get): void {
        $s = $setUp($h);
        $kernel = new Kernel($s['app']->config(), new DirectClient($s['handler']));
        $path = '/webgentic-local/share/' . $s['token'];

        $yes = $kernel->handle($form($path, 'verdict=yes&name=Dana&comment='));
        $h->assertSame(303, $yes->status);
        $h->assertSame('/webgentic-local/share/' . $s['token'] . '?answered=yes', $yes->headers['Location'] ?? '');

        $thanks = $kernel->handle($get($path . '?answered=yes'));
        $h->assertSame(200, $thanks->status);
        $h->assertContains('Looks good', $thanks->body);

        $no = $kernel->handle($form($path, 'verdict=no&name=Dana&comment='));
        $h->assertSame(200, $no->status, 'A refusal re-renders the page (status ' . $no->status . ').');
        $h->assertContains('Say what needs changing', $no->body);
        $h->assertContains('<form', $no->body, 'The form is still there to try again.');

        $withComment = $kernel->handle($form($path, 'verdict=no&comment=' . rawurlencode('Make it <b>bluer</b>')));
        $h->assertSame(303, $withComment->status);
        $h->assertSame('/webgentic-local/share/' . $s['token'] . '?answered=no', $withComment->headers['Location'] ?? '');

        // A long comment in accented letters, cut at the web tier's limit, still arrives: the
        // cut never splits a letter in two (which would empty the comment and refuse the no).
        $long = 'a' . str_repeat('é', 3000);
        $accented = $kernel->handle($form($path, 'verdict=no&name=' . rawurlencode(str_repeat('Zoë ', 120)) . '&comment=' . rawurlencode($long)));
        $h->assertSame(303, $accented->status, 'Status ' . $accented->status . ': ' . mb_substr($accented->body, 0, 200));

        $list = $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']]);
        $h->assertCount(3, $list['answers']);
        $h->assertSame('a' . str_repeat('é', 999), $list['answers'][0]['comment'], 'Capped at 1000 whole letters.');

        $s['verb']('share.revoke', $s['owner']['auth'] + ['change_id' => $s['id'], 'share_id' => $s['made']['share_id']]);
        $gone = $kernel->handle($form($path, 'verdict=yes'));
        $h->assertTrue(in_array($gone->status, [404, 200], true), 'Status ' . $gone->status);
        $h->assertContains('stopped working', $gone->body);
        $h->assertSame(303 === $gone->status ? 0 : 1, 1, 'A stopped link never redirects as if it had worked.');
    });

    $h->run('SHARE: an answer to a shared change is queued as a notification and the page escapes markup', function (Harness $h) use ($setUp, $form): void {
        $s = $setUp($h);
        $s['handler']->setNotifyAddress('https://hooks.slack.com/services/T/B/x');
        $kernel = new Kernel($s['app']->config(), new DirectClient($s['handler']));
        $kernel->handle($form('/webgentic-local/share/' . $s['token'], 'verdict=yes&name=' . rawurlencode('<script>x</script>')));
        $body = (string) $s['db']->selectOne("SELECT body FROM outbox WHERE event = 'share.answered'")['body'];
        $h->assertContains('said \\"Looks good\\"', $body);

        $list = $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']]);
        $h->assertSame('<script>x</script>', $list['answers'][0]['name'], 'Stored as plain text, escaped on output.');
    });

    $h->run('RESET AND SIGN-OUT: they end that person\'s AI app keys and share links too, and say so', function (Harness $h) use ($css): void {
        $dir = $h->tempDir('wgl-cli-reset');
        $f = F::make($h, ['database_path' => $dir . '/wgl.sqlite']);
        $db = $f['db'];
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($f['app']->config()->all(), true) . ';');
        $run = static function (array $args, string $typed = '') use ($config): string {
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl'], $args, ['--config', $config]),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            fwrite($pipes[0], $typed);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            proc_close($process);

            return $out;
        };
        $hold = static function (string $who) use ($f, $db, $css): void {
            $db->execute(
                "INSERT INTO mcp_keys (user_id, name, key_hash, hint, can, created_at) VALUES (?, 'app', ?, 'abcd', 'read', 1)",
                [$f[$who]['id'], bin2hex(random_bytes(32))]
            );
            $id = F::waiting($f, $f[$who], [$css => "h1 { color: red; }\n"]);
            $f['verb']('share.create', $f[$who]['auth'] + ['change_id' => $id]);
            // The fixture's clock stands in the past; the command line reads the real one.
            $db->execute('UPDATE shares SET expires_at = ? WHERE created_by = ?', [time() + 86400, $f[$who]['id']]);
        };
        $held = static fn (string $who): array => [
            (int) $db->selectOne('SELECT COUNT(*) AS n FROM mcp_keys WHERE user_id = ?', [$f[$who]['id']])['n'],
            (int) $db->selectOne('SELECT COUNT(*) AS n FROM shares WHERE created_by = ? AND revoked_at IS NULL', [$f[$who]['id']])['n'],
        ];
        $hold('owner');
        $hold('editor');
        $hold('third');

        $said = $run(['user:reset', 'editor@example.test'], "another long passphrase\nanother long passphrase\n");
        $h->assertContains('1 AI app key(s) removed and 1 share link(s) stopped', $said);
        $h->assertSame([0, 0], $held('editor'));
        $h->assertSame([1, 1], $held('third'), 'Nobody else is touched.');

        // What moving the interface runs: everybody signs in again, and keys and links stay.
        $said = $run(['user:signout-all', '--sessions-only']);
        $h->assertNotContains('AI app key', $said);
        $h->assertSame([1, 1], $held('third'));

        $said = $run(['user:signout-all', 'third@example.test']);
        $h->assertContains('1 AI app key(s) removed and 1 share link(s) stopped', $said);
        $h->assertSame([0, 0], $held('third'));
        $h->assertSame([1, 1], $held('owner'));

        $said = $run(['user:signout-all']);
        $h->assertContains('every account', $said);
        $h->assertSame([0, 0], $held('owner'));
        $h->assertContains("'user:signout-all', '--sessions-only'", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Cli/commands/address.php'), 'The address move keeps keys and links.');
    });

    $h->run('NOTIFY: a stranger\'s name and comment reach the team channel as plain words', function (Harness $h) use ($setUp, $form): void {
        $s = $setUp($h);
        $s['handler']->setNotifyAddress('https://discord.com/api/webhooks/1/x');
        $kernel = new Kernel($s['app']->config(), new DirectClient($s['handler']));
        $comment = '@everyone <!channel> see [your bank](https://evil.example) <https://evil.example|here>';
        $kernel->handle($form('/webgentic-local/share/' . $s['token'], 'verdict=no&name=' . rawurlencode('<@U123>') . '&comment=' . rawurlencode($comment)));
        $body = json_decode((string) $s['db']->selectOne("SELECT body FROM outbox WHERE event = 'share.answered'")['body'], true);

        foreach ([$body['text'], $body['content']] as $sent) {
            $h->assertContains('your bank', $sent);

            foreach (['<', '>', '@everyone', '@U123', ']('] as $bad) {
                $h->assertNotContains($bad, $sent, $bad);
            }
        }

        $h->assertSame(['parse' => []], $body['allowed_mentions'] ?? null, 'Discord pings nobody.');
        $h->assertSame($comment, $s['verb']('share.list', $s['owner']['auth'] + ['change_id' => $s['id']])['answers'][0]['comment'], 'Stored as written.');
    });

    $h->run('CLAUDE STATUS: a waiting sign-in address is shown to the owner alone', function (Harness $h): void {
        $f = F::make($h, ['agent' => ['browser_sign_in' => true]]);
        $dir = rtrim((string) $f['app']->config()->get('data_dir'), '/') . '/claude-login';
        @mkdir($dir, 0700, true);
        // A sign-in that has just started and printed its address.
        file_put_contents($dir . '/started', '1');
        file_put_contents($dir . '/url', 'https://claude.example.test/oauth/authorize?code=1');

        $owner = $f['verb']('claude.status', $f['owner']['auth']);
        $h->assertTrue($owner['pending']);
        $h->assertSame('https://claude.example.test/oauth/authorize?code=1', $owner['url']);

        $editor = $f['verb']('claude.status', $f['editor']['auth']);
        $h->assertSame([false, null, null], [$editor['pending'], $editor['url'], $editor['last_error']]);
    });
};
