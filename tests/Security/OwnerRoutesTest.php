<?php

declare(strict_types=1);

use Webgentic\Local\App;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/**
 * What only the owner sees in Settings is refused by the server to anyone else, asked over the
 * routes the browser uses. Hiding a part of the page is for tidiness: this is the rule.
 */
return static function (Harness $h): void {
    /** An install with two people, and a way to ask as either: $ask('editor', 'GET', '/api/people'). */
    $boot = static function (Harness $h, array $more = [], string $configPath = ''): array {
        $f = F::make($h, ['notify' => ['url' => 'https://hooks.example.test/a-secret-path']] + $more);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');

        // As the service is when it was started with this config file.
        if ($configPath !== '') {
            (new ReflectionProperty(App::class, 'configPath'))->setValue($f['app'], $configPath);
            $f['client'] = new DirectClient($f['app']->handler());
        }

        $kernel = new Kernel($f['app']->config(), $f['client']);
        $f['ask'] = static function (string $who, string $method, string $path, array $body = []) use ($f, $kernel): object {
            $auth = $f[$who]['auth'];

            return $kernel->handle(new Request($method, $path, [], ['cookie' => 'wgl_session=' . $auth['token'],
                'x-wgl-csrf' => $auth['csrf'], 'content-type' => 'application/json'], '', $body, '203.0.113.9'));
        };

        return $f;
    };

    $h->run('the server refuses what only the owner sees in Settings, and answers the owner', function (Harness $h) use ($boot): void {
        $f = $boot($h);

        foreach (
            [['GET', '/api/people'], ['GET', '/api/site/map'], ['POST', '/api/site/map'], ['GET', '/api/site/health'],
            ['GET', '/api/site/diagnostics'], ['POST', '/api/site/cache'],
            ['POST', '/api/site/path-check', ['path' => F::CSS]]] as $route
        ) {
            $name = $route[0] . ' ' . $route[1];
            $refused = $f['ask']('editor', ...$route);
            $h->assertSame(400, $refused->status, $name . ' answered: ' . $refused->body);
            $h->assertContains('Only the owner of this install can do that.', $refused->body, $name);
            // The same request from the owner works, so it was the person that was refused.
            $answered = $f['ask']('owner', ...$route);
            $h->assertSame(200, $answered->status, $name . ' for the owner: ' . $answered->body);
        }
    });

    $h->run('the page gives the owner the whole command that adds a person, the name of the install in it, and gives nobody else a word of it', function (Harness $h) use ($boot): void {
        // The name comes with the page: a command without it would add the person to another site on the server.
        // No command for a name the installer would not take: no --instance leads to it, and a shell would read it as more.
        foreach (['' => '', 'shop' => '--instance shop ', 'a$&b$1' => null] as $name => $option) {
            $f = $boot($h, ['instance' => $name]);
            $other = $f['ask']('editor', 'GET', '/');
            $h->assertSame(200, $other->status);
            $h->assertContains('id="settings-view"', $other->body, 'Signed in, with Settings.');

            foreach (['user:add', 'Add a person', 'people-add', '--instance'] as $word) {
                $h->assertNotContains($word, $other->body);
            }

            $page = $f['ask']('owner', 'GET', '/');
            $h->assertSame(200, $page->status);
            preg_match_all('#<code class="site-code site-code-line">(sudo php bin/wgl user:add .*?)</code>#', $page->body, $found);
            $h->assertSame(
                $option === null ? [] : ['sudo php bin/wgl user:add ' . $option . '--cms them@example.com', 'sudo php bin/wgl user:add ' . $option . 'them@example.com'],
                array_map(static fn (string $c): string => html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5), $found[1])
            );
        }

        // Where the config file is not the one the name leads to (a demo, an install made with --config),
        // the command names the file, as one word for a shell: the plain command would add the person to
        // the install in /etc. No command where the file cannot be written as one line from any folder,
        // or in letters a page can show. The service of these runs as the person, as a demo's does: no
        // sudo, which would have root read a config file that person can write. (Where PHP cannot say
        // who the service runs as, sudo stays, as it was.)
        $windows = DIRECTORY_SEPARATOR === '\\';
        $asks = !$windows && function_exists('posix_geteuid') && function_exists('posix_getpwuid');
        $me = $asks ? (string) ((posix_getpwuid(posix_geteuid()) ?: [])['name'] ?? '') : '';
        $php = ($windows || $asks ? '' : 'sudo ') . 'php bin/wgl user:add --config ';

        foreach (
            [
            ['', '/etc/webgentic-local/config.php', 'sudo php bin/wgl user:add '], ['shop', '/etc/webgentic-local-shop/config.php', 'sudo php bin/wgl user:add --instance shop '],
            ['', '/home/ann/webgentic-demo/conf/config.php', $php . '/home/ann/webgentic-demo/conf/config.php '],
            ['shop', '/etc/webgentic-local/config.php', $php . '/etc/webgentic-local/config.php '],
            ['', '/etc/webgentic-local-shop/config.php', $php . '/etc/webgentic-local-shop/config.php '],
            ['', 'C:/Users/ann/webgentic-demo/conf/config.php', $php . 'C:/Users/ann/webgentic-demo/conf/config.php '],
            // A backslash parts folders on Windows, where a command prompt reads no single quotes. On Linux
            // it is a letter of a folder's name: the file named is this one, not /srv/a/b.
            ['', 'C:\\Users\\ann\\demo\\config.php', $php . ($windows ? 'C:/Users/ann/demo/config.php ' : '\'C:\\Users\\ann\\demo\\config.php\' ')],
            ['', '/srv/a\\b/config.php', $php . ($windows ? '/srv/a/b/config.php ' : '\'/srv/a\\b/config.php\' ')],
            ['', '/srv/it\'s here/a $(id) & <b>/config.php', $php . '\'/srv/it\'\\\'\'s here/a $(id) & <b>/config.php\' '],
            ['', '/srv/José/config.php', $php . '\'/srv/José/config.php\' '], ['', "/srv/a\u{E000}b/config.php", $php . "'/srv/a\u{E000}b/config.php' "],
            ['a$&b$1', '/srv/x/config.php', $php . '/srv/x/config.php '],
            ['', 'conf/config.php', null], ['', '\\conf\\config.php', null], ['', "/srv/a\nb/config.php", null], ['', "/srv/jos\xE9/config.php", null],
            ['', "/srv/a\u{202E}b/config.php", null], ['', "/srv/a\u{2028}b/config.php", null], ['', "/srv/a\u{85}b/config.php", null],
            // Where the service runs as the install's own account, as an installed one does, the person needs sudo to reach the file.
            ...($me === '' ? [] : [[['instance' => '', 'agent_user' => $me], '/srv/x/config.php', 'sudo php bin/wgl user:add --config /srv/x/config.php ']]),
            ...($asks && $me !== 'wgl-agent' ? [[['instance' => '', 'agent_user' => 'wgl-agent'], '/srv/x/config.php', 'php bin/wgl user:add --config /srv/x/config.php ']] : []),
            ] as [$name, $path, $command]
        ) {
            $f = $boot($h, is_array($name) ? $name : ['instance' => $name], $path);
            $page = $f['ask']('owner', 'GET', '/');
            $h->assertSame(200, $page->status, $path);
            // Every command is marked as one line that scrolls.
            preg_match_all('#<code class="site-code site-code-line">((?:sudo )?php bin/wgl user:add .*?)</code>#s', $page->body, $found);
            $h->assertSame(
                $command === null ? [] : [$command . '--cms them@example.com', $command . 'them@example.com'],
                array_map(static fn (string $c): string => html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5), $found[1]),
                json_encode($name) . ' at ' . bin2hex($path)
            );

            if ($command === null) {
                $h->assertNotContains('user:add', $page->body, bin2hex($path));
            }

            // The answer the page is made from goes over the socket as JSON: it has to be sayable there.
            $answer = $f['client']->call('session.resolve', ['token' => $f['owner']['auth']['token']]);
            $h->assertSame(true, json_encode($answer) !== false && $answer['authenticated'] === true, bin2hex($path));
        }
    });

    $h->run('every setting is refused one by one to a person who is not the owner, and none of them moves', function (Harness $h) use ($boot): void {
        $f = $boot($h);
        $h->assertSame(200, $f['ask']('owner', 'POST', '/api/settings', ['house_words' => 'utilise -> use'])->status);
        $stored = static fn (): array => $f['db']->select('SELECT * FROM settings ORDER BY 1');
        $before = $stored();

        foreach (
            ['house_words' => 'x -> y', 'site_map' => false, 'notes' => 'x', 'model' => 'opus', 'check_paths' => '/x', 'publish_paused' => true,
            'pause_reason' => 'x', 'daily_limit' => 1, 'default_view' => 'detailed', 'watch' => true, 'first_look_seen' => true] as $name => $value
        ) {
            $refused = $f['ask']('editor', 'POST', '/api/settings', [$name => $value]);
            $h->assertSame(400, $refused->status, $name . ' answered: ' . $refused->body);
            $h->assertContains('Only the owner of this install can do that.', $refused->body, $name);
        }

        $h->assertSame($before, $stored(), 'Nothing was saved.');
    });

    $h->run('the settings a person who is not the owner reads leave out where messages go and what the site watch found', function (Harness $h) use ($boot): void {
        $f = $boot($h);
        $f['call']('putSetting', ['watch', '1']);
        $f['call']('putSetting', ['watch_state', '{"failing":[],"checked_at":5,"suspect":{"id":9,"title":"Title of somebody else"}}']);
        $read = static fn (string $who): array => json_decode($f['ask']($who, 'GET', '/api/settings')->body, true);

        $owner = $read('owner');
        $h->assertSame('hooks.example.test', $owner['notify_to']);
        $h->assertSame(9, $owner['watch_state']['suspect']['id']);

        $editor = $read('editor');
        $h->assertFalse($editor['can_edit']);
        $h->assertSame('', $editor['notify_to']);
        $h->assertNull($editor['watch_state']);
        // The house words are for everyone to read: they shape what the AI writes for them too.
        $h->assertTrue(array_key_exists('house_words', $editor));
    });

    $h->run('a person sees, makes and removes keys of their own only, and signs out browsers of their own only', function (Harness $h) use ($boot): void {
        $f = $boot($h);
        $made = json_decode($f['ask']('owner', 'POST', '/api/mcp-keys', ['name' => 'Owner laptop', 'can' => 'read'])->body, true);
        $h->assertTrue((int) ($made['id'] ?? 0) > 0);

        $list = $f['ask']('editor', 'GET', '/api/mcp-keys');
        $h->assertSame(200, $list->status);
        $h->assertSame([], json_decode($list->body, true)['keys'], 'Nobody else\'s key is listed.');
        $h->assertContains('No such key', $f['ask']('editor', 'DELETE', '/api/mcp-keys/' . $made['id'])->body);
        $h->assertSame(['Owner laptop'], array_column(json_decode($f['ask']('owner', 'GET', '/api/mcp-keys')->body, true)['keys'], 'name'));

        $h->assertSame(200, $f['ask']('editor', 'POST', '/api/sessions/others')->status);
        $h->assertSame(200, $f['ask']('owner', 'GET', '/api/me')->status, 'The owner is still signed in.');
    });
};
