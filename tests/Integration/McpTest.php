<?php

declare(strict_types=1);

use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/*
 * An AI app over MCP (POST /mcp, and `wgl mcp` on standard input and output). A key belongs to
 * one person; "read" looks, "propose" also suggests changes, which wait for review like a patch
 * file. Nothing is ever published from here, and the deny-list and the secret scanner apply.
 */
return static function (Harness $h): void {
    $css = F::CSS;

    /** A claimed install with a kernel, and a key of each kind for the owner. */
    $boot = static function (Harness $h, array $overrides = []): array {
        $f = F::make($h, $overrides + ['base_url' => 'https://agent.example.test']);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        $f['kernel'] = new Kernel($f['app']->config(), $f['client']);
        $f['read'] = $f['verb']('mcp.key_add', $f['owner']['auth'] + ['name' => 'Laptop', 'can' => 'read'])['key'];
        $f['propose'] = $f['verb']('mcp.key_add', $f['owner']['auth'] + ['name' => 'Claude Code', 'can' => 'propose'])['key'];

        return $f;
    };

    /** POST /mcp with a key (or none), from a given address and Origin. */
    $post = static function (array $f, mixed $body, ?string $key, string $ip = '203.0.113.9', string $origin = ''): \Webgentic\Local\Http\Response {
        $headers = ['content-type' => 'application/json'];

        if ($key !== null) {
            $headers['authorization'] = 'Bearer ' . $key;
        }

        if ($origin !== '') {
            $headers['origin'] = $origin;
        }

        $raw = is_string($body) ? $body : (string) json_encode($body);

        return $f['kernel']->handle(new Request('POST', '/mcp', [], $headers, $raw, [], $ip));
    };

    /** One tools/call, answered as [text, isError]. */
    $call = static function (array $f, string $key, string $tool, array $arguments = []) use ($post): array {
        $response = $post($f, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], $key);
        $body = json_decode($response->body, true);

        if (!isset($body['result'])) {
            return ['ERROR ' . ($body['error']['message'] ?? $response->status), true];
        }

        return [(string) $body['result']['content'][0]['text'], (bool) $body['result']['isError']];
    };

    $h->run('KEYS: shown once, kept as a hash, listed by name; the owner removes anyone\'s, a person only their own', function (Harness $h) use ($boot): void {
        $f = $boot($h);
        $made = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => "  Cursor\non my desk  ", 'can' => 'propose']);
        $h->assertTrue(preg_match('/^wgl_[A-Za-z0-9_-]{43}$/', $made['key']) === 1, $made['key']);
        $h->assertSame('Cursor on my desk', $made['name']);
        $h->assertSame('https://agent.example.test/webgentic-local/mcp', $made['endpoint']);
        $h->assertNotContains($made['key'], (string) json_encode($f['db']->select('SELECT * FROM mcp_keys')), 'Only the hash is stored.');

        $mine = $f['verb']('mcp.keys', $f['editor']['auth']);
        $h->assertSame(['Cursor on my desk'], array_column($mine['keys'], 'name'));
        $h->assertNotContains($made['key'], (string) json_encode($mine));
        $h->assertSame(3, count($f['verb']('mcp.keys', $f['owner']['auth'])['keys']), 'The owner sees every key.');

        $ownerKey = (int) $f['db']->selectOne("SELECT id FROM mcp_keys WHERE name = 'Laptop'")['id'];
        $h->assertContains('No such key', F::refusal(fn () => $f['verb']('mcp.key_remove', $f['editor']['auth'] + ['key_id' => $ownerKey])));
        $f['verb']('mcp.key_remove', $f['owner']['auth'] + ['key_id' => $made['id']]);
        $h->assertSame([], $f['verb']('mcp.keys', $f['editor']['auth'])['keys']);

        $h->assertContains('Name the key', F::refusal(fn () => $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => ' ', 'can' => 'read'])));
        $h->assertContains('look only', F::refusal(fn () => $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'x', 'can' => 'publish'])));
        $h->assertContains('session', F::refusal(fn () => $f['verb']('mcp.keys', ['token' => 'nope'])), 'A key list needs a session.');
    });

    $h->run('HTTP: 404 before the claim, 401 without a key or with a wrong one, 403 from a web page, 405 on GET', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        $init = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']];

        $none = $post($f, $init, null);
        $h->assertSame(401, $none->status);
        $h->assertContains('Bearer', $none->headers['WWW-Authenticate'] ?? '');
        $wrong = $post($f, $init, 'wgl_' . str_repeat('A', 43));
        $h->assertSame(401, $wrong->status);
        $h->assertContains('not known here', $wrong->body);
        $h->assertSame(401, $post($f, $init, 'not-even-a-key')->status);

        $h->assertSame(403, $post($f, $init, $f['read'], '203.0.113.9', 'https://evil.example')->status);
        $h->assertSame(200, $post($f, $init, $f['read'], '203.0.113.9', 'https://agent.example.test')->status, 'The interface itself may.');
        $h->assertSame(400, $post($f, '{not json', $f['read'])->status);
        $h->assertSame(413, $post($f, '"' . str_repeat('a', 1600000) . '"', $f['read'])->status);
        $h->assertSame(405, $f['kernel']->handle(new Request('GET', '/mcp', [], [], '', [], '203.0.113.9'))->status);

        $f['db']->execute('UPDATE install SET claimed_at = NULL');
        $h->assertSame(404, $post($f, $init, $f['read'])->status);
    });

    $h->run('HTTP: twenty wrong keys from one address make wrong keys wait; a right key from that address still works', function (Harness $h) use ($boot, $post): void {
        // The key is checked before the address is made to wait. Otherwise twenty bad requests from
        // one office, or through one reverse proxy, would lock every right key out. A key cannot be
        // guessed, so only unknown keys wait.
        $f = $boot($h);
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        for ($i = 0; $i < 20; $i++) {
            $h->assertSame(401, $post($f, $ping, 'wgl_' . str_repeat('B', 43), '198.51.100.7')->status);
        }

        $locked = $post($f, $ping, 'wgl_' . str_repeat('C', 43), '198.51.100.7');
        $h->assertSame(429, $locked->status);
        $h->assertNotSame('', $locked->headers['Retry-After'] ?? '');
        $h->assertSame(200, $post($f, $ping, $f['read'], '198.51.100.7')->status, 'A right key is never made to wait.');
        $h->assertSame(401, $post($f, $ping, 'wgl_' . str_repeat('C', 43), '198.51.100.8')->status);
    });

    $h->run('THE DRAWER: a suggestion from an AI app shows up without a reload', function (Harness $h): void {
        // A suggestion arrives from outside the drawer, so an open drawer has to look for it.
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertContains('window.setInterval(checkForNewChanges, 30000);', $js);
        $h->assertContains("document.addEventListener('visibilitychange', checkForNewChanges);", $js);
        $h->assertContains('changesSignature(data.changes || []) !== changesSignature(allChanges)', $js, 'Redrawn only when something changed.');
        $h->assertContains('Date.now() - lastInput > 20 * 60 * 1000', $js, 'A drawer left alone stops asking.');
    });

    $h->run('THE REVIEW names the AI app that made the suggestion', function (Harness $h): void {
        // The owner has to be able to tell a suggestion from an AI app from one they asked for.
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $php = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bridge/McpTools.php');
        $h->assertContains('\'Suggested by an AI app over MCP (key "\' . $key[\'name\'] . \'").\'', $php, 'The plan the review reads.');
        $h->assertContains('/^Suggested by an AI app over MCP \\(key "(.*)"\\)\\.$/', $js);
        $h->assertContains("el('p', 'review-from st-muted', 'Suggested by ' + fromApp[1] + ', an AI app connected to this site.')", $js, 'Set as text, never as HTML: the name is typed by a person.');
    });

    $h->run('PROTOCOL through the socket bridge: a tool with no arguments keeps {} and ping answers {}', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        // The socket path decodes every reply into PHP arrays, which can turn an empty "properties"
        // object into []. A client such as Claude Code then refuses the whole tool list.
        $f['kernel'] = new Kernel($f['app']->config(), new class ($f['client']) implements \Webgentic\Local\Bridge\Client {
            public function __construct(private \Webgentic\Local\Bridge\Client $inner)
            {
            }

            public function call(string $verb, array $payload = []): array
            {
                return json_decode((string) json_encode($this->inner->call($verb, $payload)), true);
            }

            public function isReachable(): bool
            {
                return true;
            }
        });

        $list = $post($f, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $f['read']);
        $h->assertSame(200, $list->status, $list->body);
        $h->assertContains('"inputSchema":{"type":"object","properties":{}}', $list->body);
        $h->assertNotContains('"properties":[]', $list->body);
        $h->assertContains('application/json', (string) ($list->headers['Content-Type'] ?? ''));
        $h->assertSame('no-store', $list->headers['Cache-Control'] ?? '');

        $ping = $post($f, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], $f['read']);
        $h->assertContains('"result":{}', $ping->body);

        $note = $post($f, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $f['read']);
        $h->assertSame(202, $note->status);
        $h->assertSame('', $note->body);

        $wrong = $post($f, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'], 'wgl_' . str_repeat('A', 43));
        $h->assertSame(401, $wrong->status);
        $h->assertContains('not known here', $wrong->body);
        $h->assertContains('Bearer', (string) ($wrong->headers['WWW-Authenticate'] ?? ''));
    });

    $h->run('PROTOCOL: initialize names the version, a notification gets 202, a read key sees no propose_change', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        $init = json_decode($post($f, ['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $f['read'])->body, true);
        $h->assertSame('2025-03-26', $init['result']['protocolVersion']);
        $h->assertSame('webgentic-local', $init['result']['serverInfo']['name']);
        $h->assertContains('can only look', $init['result']['instructions']);
        $odd = json_decode($post($f, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']], $f['read'])->body, true);
        $h->assertSame('2025-06-18', $odd['result']['protocolVersion']);

        $note = $post($f, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $f['read']);
        $h->assertSame(202, $note->status);
        $h->assertSame('', $note->body);

        $list = static fn (string $key): array => array_column(json_decode($post($f, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $key)->body, true)['result']['tools'], 'name');
        $h->assertSame(['site_overview', 'list_files', 'read_file', 'search_files', 'list_changes', 'show_change'], $list($f['read']));
        $h->assertContains('propose_change', implode(',', $list($f['propose'])));

        $batch = json_decode($post($f, [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/x'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'nope']], $f['read'])->body, true);
        $h->assertSame(2, count($batch));
        $h->assertSame(-32601, $batch[1]['error']['code']);
        $refused = json_decode($post($f, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'propose_change', 'arguments' => ['title' => 'x']]], $f['read'])->body, true);
        $h->assertSame(-32602, $refused['error']['code'], 'A read key cannot call propose_change at all.');
    });

    $h->run('READ: a theme file with line numbers and in parts; wp-config, a path outside, a link out and a file with a key are refused', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-config.php', "<?php define('DB_PASSWORD', 'hunter2');\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/long.php', implode("\n", array_map(static fn (int $n): string => 'line ' . $n, range(1, 30))) . "\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/keys.php', "<?php \$aws = '" . 'AKIA' . 'ABCDEFGHIJKLMNOP' . "';\n");

        [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $css]);
        $h->assertFalse($error, $text);
        $h->assertContains("lines 1 to 1 of 1:\n1\th1 { color: navy; }", $text);
        [$text] = $call($f, $f['read'], 'read_file', ['path' => 'wp-content/themes/demo/long.php', 'from_line' => 10, 'lines' => 3]);
        $h->assertContains("lines 10 to 12 of 30 (read on with from_line 13):\n10\tline 10\n11\tline 11\n12\tline 12", $text);

        foreach (['wp-config.php', '../outside.txt', 'wp-content/themes/demo/keys.php', 'wp-content/themes/demo/missing.css', '/etc/passwd'] as $path) {
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $path]);
            $h->assertTrue($error, $path . ' should be refused: ' . $text);
            $h->assertNotContains('hunter2', $text);
            $h->assertNotContains('AKIA', $text);
        }

        if (DIRECTORY_SEPARATOR === '/') {
            @symlink('/etc', $f['site'] . '/wp-content/themes/demo/etc');
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => 'wp-content/themes/demo/etc/hostname']);
            $h->assertTrue($error, 'A link out of the site is not followed: ' . $text);
        }
    });

    $h->run('LIST and SEARCH: theme files with sizes, uploads skipped, wp-config never listed, a file with a key named, never quoted', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-config.php', "<?php // navy\n");
        $h->writeFile($f['site'] . '/wp-content/uploads/2026/photo-navy.txt', "navy\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/functions.php', "<?php\n// navy blue headings\n\$token = 'ghp_" . str_repeat('a', 36) . "'; // navy\n");

        [$text, $error] = $call($f, $f['read'], 'list_files', []);
        $h->assertFalse($error, $text);
        $h->assertContains($css . '  (20 B)', $text);
        $h->assertNotContains('wp-config.php', $text);
        $h->assertNotContains('photo-navy', $text);
        $h->assertContains('wp-content/uploads', $text, 'It says what it skipped.');
        [$text] = $call($f, $f['read'], 'list_files', ['folder' => 'wp-content/themes', 'match' => '*.css']);
        $h->assertContains('other.css', $text);
        $h->assertNotContains('functions.php', $text);
        [$text] = $call($f, $f['read'], 'list_files', ['folder' => 'wp-content/uploads']);
        $h->assertContains('photo-navy.txt', $text, 'A skipped folder is listed when it is named.');
        [, $error] = $call($f, $f['read'], 'list_files', ['folder' => '../..']);
        $h->assertTrue($error);

        [$text, $error] = $call($f, $f['read'], 'search_files', ['text' => 'NAVY']);
        $h->assertFalse($error, $text);
        $h->assertContains($css . ':1: h1 { color: navy; }', $text);
        // A file with a key in it is named, never quoted, not even its other lines: a key can
        // run over several lines that each look like nothing.
        $h->assertContains('Not searched, as they hold what looks like a password or key: wp-content/themes/demo/functions.php', $text);
        $h->assertNotContains('navy blue headings', $text);
        $h->assertNotContains('ghp_', $text);
        $h->assertNotContains('wp-config', $text);
        [$text] = $call($f, $f['read'], 'search_files', ['text' => 'navy', 'match' => '*.css']);
        $h->assertNotContains('functions.php', $text);
    });

    $h->run('PROPOSE: an edit waits for review, the live file is untouched, and the change is listed and shown with its patch', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        [$text, $error] = $call($f, $f['propose'], 'propose_change', [
            'title' => 'Red headings',
            'why' => 'The owner asked for red headings.',
            'edits' => [['path' => $css, 'old_text' => 'color: navy', 'new_text' => 'color: red']],
            'files' => [['path' => 'wp-content/themes/demo/new.css', 'content' => "p { color: red; }\n"]],
        ]);
        $h->assertFalse($error, $text);
        $h->assertContains('is waiting for owner@example.test to review', $text);
        $h->assertContains('https://agent.example.test/webgentic-local/#change=', $text);
        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Nothing reaches the site before approval.');
        $h->assertFalse(is_file($f['site'] . '/wp-content/themes/demo/new.css'));

        $id = (int) $f['db']->selectOne("SELECT id FROM changes WHERE title = 'Red headings'")['id'];
        $listed = array_column($f['verb']('change.list', $f['owner']['auth'])['changes'], 'status', 'id');
        $h->assertSame('proposed', $listed[$id]);
        [$list] = $call($f, $f['read'], 'list_changes', ['state' => 'waiting']);
        $h->assertContains('#' . $id . '  Waiting for review', $list);
        [$shown] = $call($f, $f['read'], 'show_change', ['number' => $id]);
        $h->assertContains('+h1 { color: red; }', $shown);
        $h->assertContains('Suggested by "Claude Code"', $shown);
        [$other, $error] = $call($f, $f['read'], 'show_change', ['number' => 99999]);
        $h->assertTrue($error, $other);

        $f['verb']('change.approve', $f['owner']['auth'] + ['change_id' => $id]);
        $h->assertSame("h1 { color: red; }\n", (string) file_get_contents($f['site'] . '/' . $css), 'Published by a person, in the interface.');
    });

    $h->run('PROPOSE: refusals leave nothing behind: text not found or found twice, wp-config, outside the site, a key in the new text', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-config.php', "<?php // config\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/twice.css', "a { color: navy; }\nb { color: navy; }\n");
        $count = static fn (): array => [
            (int) $f['db']->selectOne("SELECT COUNT(*) AS n FROM changes WHERE status = 'proposed'")['n'],
            (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM conversations')['n'],
        ];

        foreach (
            [
            'not found' => [['edits' => [['path' => $css, 'old_text' => 'color: green', 'new_text' => 'x']]], 'was not found'],
            'twice' => [['edits' => [['path' => 'wp-content/themes/demo/twice.css', 'old_text' => 'color: navy', 'new_text' => 'color: red']]], 'appears 2 times'],
            'wp-config' => [['edits' => [['path' => 'wp-config.php', 'old_text' => 'config', 'new_text' => 'x']]], 'may not change'],
            'outside' => [['files' => [['path' => '../../evil.php', 'content' => '<?php']]], 'not a path inside'],
            'core' => [['files' => [['path' => 'wp-includes/version.php', 'content' => "<?php\n"]]], 'may not change'],
            'secret' => [['edits' => [['path' => $css, 'old_text' => 'navy', 'new_text' => 'navy; /* ' . 'AKIA' . 'ABCDEFGHIJKLMNOP' . ' */']]], 'credential'],
            'empty' => [[], 'at least one'],
            'no title' => [['title' => '', 'edits' => [['path' => $css, 'old_text' => 'navy', 'new_text' => 'red']]], 'short title'],
            ] as $case => [$arguments, $words]
        ) {
            [$text, $error] = $call($f, $f['propose'], 'propose_change', $arguments + ['title' => 'Try ' . $case]);
            $h->assertTrue($error, $case . ': ' . $text);
            $h->assertContains($words, $text, $case);
            $h->assertSame([0, 0], $count(), $case . ': no waiting change and no conversation are left.');
        }

        $h->assertSame("h1 { color: navy; }\n", (string) file_get_contents($f['site'] . '/' . $css));
    });

    $h->run('A REMOVED KEY stops at once, and a key acts only as its own person', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $editorKey = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'Editor app', 'can' => 'propose']);
        $ownerChange = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        [$text, $error] = $call($f, $editorKey['key'], 'show_change', ['number' => $ownerChange]);
        $h->assertTrue($error, 'Someone else\'s change is not shown: ' . $text);
        [$text] = $call($f, $editorKey['key'], 'propose_change', ['title' => 'Editor idea', 'edits' => [['path' => $css, 'old_text' => 'navy', 'new_text' => 'olive']]]);
        $h->assertContains('waiting for editor@example.test', $text);

        $f['verb']('mcp.key_remove', $f['editor']['auth'] + ['key_id' => $editorKey['id']]);
        [$text, $error] = $call($f, $editorKey['key'], 'site_overview');
        $h->assertTrue($error);
        $h->assertContains('not known here', $text);
    });

    $h->run('OVERVIEW: problems with the server are told to the owner\'s key only', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, NULL, 1)');
        $editorKey = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'Editor app', 'can' => 'read'])['key'];
        $key = static fn (string $email): array => ['id' => 1, 'user_id' => 1, 'name' => 'x', 'can' => 'read', 'email' => $email];
        $overview = new ReflectionMethod($f['handler'], 'mcpOverview');
        $h->assertContains('Problem: Nobody has claimed', $overview->invoke($f['handler'], $key('owner@example.test') + ['is_owner' => 1]));
        $h->assertNotContains('Problem:', $overview->invoke($f['handler'], $key('editor@example.test') + ['is_owner' => 0]));
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        [$text] = $call($f, $editorKey, 'site_overview');
        $h->assertNotContains('AI sign-in', $text);
    });

    $h->run('OVERVIEW: the owner\'s notes, house words, where changes may go, and what waits', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $f['verb']('settings.save', $f['owner']['auth'] + ['notes' => 'Work in the child theme. Never change the checkout.', 'house_words' => "e-mail -> email\n"]);
        F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        [$text, $error] = $call($f, $f['propose'], 'site_overview');
        $h->assertFalse($error, $text);
        $h->assertContains('Website: ', $text);
        $h->assertContains('Waiting for review: 1.', $text);
        $h->assertContains('Never change the checkout.', $text);
        $h->assertContains('e-mail -> email', $text);
        $h->assertContains('Changes are allowed in: wp-content/themes/', $text);
        $h->assertContains('call propose_change', $text);
        $h->assertNotContains($f['site'], $text, 'No server path.');
        $audit = $f['db']->select("SELECT action FROM audit WHERE action LIKE 'mcp.%'");
        $h->assertContains('mcp.site_overview', (string) json_encode($audit), 'Every call is in the audit log.');
    });

    // ---- Harder cases: what an app must not be able to read or do.

    $h->run('APPS: backups of config files, logs and lines that set a password are never handed out', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $pw = 'hunter2' . 'secret';
        $files = [
            'wp-config.php.bak' => "<?php define('DB_PASSWORD', '" . $pw . "');\n",
            'wp-config-old.php' => "<?php define('DB_PASSWORD', '" . $pw . "');\n",
            '.env_old' => 'DB_PASSWORD=' . $pw . "\n",
            'app/etc/local.xml' => '<config><password><![CDATA[' . $pw . "]]></password></config>\n",
            'wp-content/debug.log' => "PHP Notice: order 42 for jo@example.com\n",
            'wp-content/themes/demo/db.php' => "<?php\n// navy\n\$db_pass = '" . $pw . "';\n",
            'wp-content/themes/demo/style.css.bak' => "h1 { color: red; }\n",
        ];

        foreach ($files as $path => $text) {
            $h->writeFile($f['site'] . '/' . $path, $text);
        }

        foreach (array_keys($files) as $path) {
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $path]);
            $h->assertTrue($error, $path . ' should be refused: ' . $text);
            $h->assertNotContains($pw, $text, $path);
            $h->assertNotContains('jo@example.com', $text, $path);
        }

        [$text] = $call($f, $f['read'], 'list_files', []);

        foreach (['wp-config.php.bak', 'wp-config-old.php', '.env_old', 'debug.log', 'style.css.bak'] as $name) {
            $h->assertNotContains($name, $text, 'list_files does not name ' . $name);
        }

        [$text] = $call($f, $f['read'], 'search_files', ['text' => 'navy']);
        $h->assertNotContains($pw, $text);
        $h->assertContains('Not searched, as they hold what looks like a password or key: wp-content/themes/demo/db.php', $text);
    });

    $h->run('APPS: a match pattern full of stars answers at once, and patterns still match', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/' . str_repeat('a', 120) . '.css', "h1 {}\n");
        $started = microtime(true);
        [$text, $error] = $call($f, $f['read'], 'list_files', ['match' => str_repeat('*a', 30) . '*b']);
        $h->assertTrue(microtime(true) - $started < 2.0, 'Took ' . round(microtime(true) - $started, 1) . ' s');
        $h->assertTrue($error || str_starts_with($text, 'No files'), $text);
        [$text] = $call($f, $f['read'], 'search_files', ['text' => 'h1', 'match' => str_repeat('*a', 30) . '*b']);
        $h->assertTrue(microtime(true) - $started < 4.0, 'Search took ' . round(microtime(true) - $started, 1) . ' s');

        [$text] = $call($f, $f['read'], 'list_files', ['match' => '*.css']);
        $h->assertContains('wp-content/themes/demo/style.css', $text);
        [$text] = $call($f, $f['read'], 'list_files', ['match' => 'wp-content/themes/demo/sty?e.*']);
        $h->assertContains('wp-content/themes/demo/style.css', $text);
        [$text] = $call($f, $f['read'], 'list_files', ['match' => '*.PHP']);
        $h->assertNotContains('style.css', $text);
    });

    $h->run('APPS: a batch holds at most 10 messages', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        $ping = static fn (int $id): array => ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'ping'];
        $ten = json_decode($post($f, array_map($ping, range(1, 10)), $f['read'])->body, true);
        $h->assertSame(10, count($ten));
        $eleven = json_decode($post($f, array_map($ping, range(1, 11)), $f['read'])->body, true);
        $h->assertSame(-32600, $eleven['error']['code'] ?? null, json_encode($eleven));
        $h->assertContains('at most 10', $eleven['error']['message'] ?? '');
    });

    $h->run('APPS: search names a file that holds a key, never quotes its other lines; a Latin-1 file does not break it', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/cert.php', "<?php // navy\n\$k = <<<K\n-----BEGIN " . "PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASCnavy\nabcdefghijklmnopqrstuvwxyz0123456789navy\n-----END " . "PRIVATE KEY-----\nK;\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/latin.php', "<?php // navy caf\xE9\n");
        [$text, $error] = $call($f, $f['read'], 'search_files', ['text' => 'navy']);
        $h->assertFalse($error, $text);
        $h->assertNotContains('MIIEv', $text);
        $h->assertNotContains('abcdefghijklmnop', $text);
        $h->assertContains('Not searched, as they hold what looks like a password or key: wp-content/themes/demo/cert.php', $text);
        $h->assertContains('latin.php:1: <?php // navy caf', $text);
        $h->assertTrue(mb_check_encoding($text, 'UTF-8'));
    });

    $h->run('APPS: a search gives a right guess at a password the same answer as a wrong one', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $theme = 'wp-content/themes/demo';
        $h->writeFile($f['site'] . '/' . $theme . '/mail.php', "<?php\n\$smtp_password = 'zx9-kettle-41';\n");
        [$right] = $call($f, $f['read'], 'search_files', ['text' => "password = 'z", 'folder' => $theme]);
        [$wrong] = $call($f, $f['read'], 'search_files', ['text' => "password = 'q", 'folder' => $theme]);
        $h->assertSame(str_replace("= 'z", "= 'q", $right), $wrong);
        $h->assertContains('mail.php', $wrong, 'The person is told where the search did not look.');
        $h->assertContains('Not searched', $wrong);
        $h->assertSame(1, substr_count($wrong, 'Not searched'));
    });

    $h->run('APPS: show_change never prints a key that sits in the patch around the change', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $key = 'sk_live_' . str_repeat('x', 24);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/pay.php', "<?php\n// payments\n\$stripe = '" . $key . "';\n");
        $h->writeFile($f['site'] . '/wp-content/themes/demo/production.env', "DB_PASSWORD=Zq7pL2hunter\n");
        // The owner's own change (made in Webgentic): the patch's context lines hold the key.
        $changeId = F::waiting($f, $f['owner'], ['wp-content/themes/demo/pay.php' => "<?php\n// payment\n\$stripe = '" . $key . "';\n"]);
        [$text] = $call($f, $f['read'], 'show_change', ['number' => $changeId]);
        $h->assertNotContains('sk_live_', $text);
        $h->assertContains('The patch is not shown here', $text);
        // A change that takes a password line out: the line shows as "-DB_PASSWORD=...".
        $changeId = F::waiting($f, $f['owner'], ['wp-content/themes/demo/production.env' => "# moved\n"]);
        [$text] = $call($f, $f['read'], 'show_change', ['number' => $changeId]);
        $h->assertNotContains('Zq7pL2hunter', $text, 'The diff marker must not hide the line from the check.');
        $h->assertContains('The patch is not shown here', $text);
    });

    $h->run('APPS: a key sees only its own person\'s changes, the overview too', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        $editorKey = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'Editor laptop', 'can' => 'read'])['key'];
        [$text] = $call($f, $editorKey, 'site_overview');
        $h->assertContains('Waiting for review: 0.', $text);
        [$text] = $call($f, $f['read'], 'site_overview');
        $h->assertContains('Waiting for review: 1.', $text);
    });

    $h->run('APPS: a suggest key learns nothing about a file it may not read, not even by guessing', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $theme = 'wp-content/themes/demo/';
        $h->writeFile($f['site'] . '/' . $theme . 'mail.php', "<?php\n\$smtp_pass = 'Zq7pL2';\n// mail\n");
        $h->writeFile($f['site'] . '/' . $theme . 'production.env', "DB_PASSWORD=Zq7pL2hunter\n");
        $before = (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'];
        [, $error] = $call($f, $f['read'], 'read_file', ['path' => $theme . 'mail.php']);
        $h->assertTrue($error, 'read_file refuses it.');
        $answers = [];

        foreach (['Z', 'Q'] as $guess) {
            // A right guess must not fail later than a wrong one, here on the second edit: the answers
            // would differ and give the password away one character at a time.
            [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Probe', 'edits' => [
                ['path' => $theme . 'mail.php', 'old_text' => "\$smtp_pass = '" . $guess, 'new_text' => "\$smtp_pass = '" . $guess],
                ['path' => 'wp-config.php', 'old_text' => 'a', 'new_text' => 'b'],
            ]]);
            $h->assertTrue($error, $text);
            $answers[] = $text;
        }

        $h->assertSame($answers[0], $answers[1], 'A right guess and a wrong one get the same answer.');
        $h->assertContains('password or key', $answers[0]);
        [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Move it', 'files' => [['path' => $theme . 'production.env', 'content' => "# moved\n"]]]);
        $h->assertTrue($error, $text);
        $h->assertContains('password or key', $text);
        $h->assertSame($before, (int) $f['db']->selectOne('SELECT COUNT(*) AS n FROM changes')['n'], 'Nothing left behind.');
    });

    $h->run('APPS: passwords in config formats, database addresses and salts are not handed out; an ordinary form is', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $theme = 'wp-content/themes/demo/';
        $files = [
            'config.yml' => "db:\n  password: Zq7pL2yaml\n",
            'db.ini' => "[db]\npassword = Zq7pL2ini\n",
            'my.cnf' => "[client]\npassword=Zq7pL2cnf\n",
            'url.php' => "<?php \$dsn = 'mysql://shop:Zq7pL2url@localhost/shop';\n",
            'drupal.php' => "<?php \$settings['hash_salt'] = 'Zq7pL2saltsaltsalt';\n",
        ];

        foreach ($files as $name => $content) {
            $h->writeFile($f['site'] . '/' . $theme . $name, $content);
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $theme . $name]);
            $h->assertTrue($error, $name . ': ' . $text);
            $h->assertNotContains('Zq7pL2', $text, $name);
        }

        [$text] = $call($f, $f['read'], 'search_files', ['text' => 'Zq7pL2', 'folder' => 'wp-content/themes/demo']);
        foreach (['Zq7pL2yaml', 'Zq7pL2ini', 'Zq7pL2url', 'Zq7pL2salt'] as $secret) {
            $h->assertNotContains($secret, $text);
        }

        $form = "<form><label>Your password</label>\n<input type=\"password\" name=\"pwd\" placeholder=\"Your password\">\n<?php \$label = __('Password', 'demo'); ?>\n</form>\n";
        $h->writeFile($f['site'] . '/' . $theme . 'login-form.php', $form);
        [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $theme . 'login-form.php']);
        $h->assertFalse($error, 'An ordinary login form is not a secret: ' . $text);
    });

    $h->run('APPS: logs and copies by other names are out of reach for an app; the built-in AI keeps its logs', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $files = ['error_log', 'wp-admin/error_log', 'wp-content/debug.log.1', 'wp-content/debug.log.txt', 'php_errorlog', 'old-wp-config.php', 'app/etc/env_old.php'];

        foreach ($files as $path) {
            $h->writeFile($f['site'] . '/' . $path, "<?php // marker-line-for-test\n");
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $path]);
            $h->assertTrue($error, $path . ': ' . $text);
            $h->assertNotContains('marker-line-for-test', $text, $path);
        }

        $h->writeFile($f['site'] . '/wp-content/debug.log', "PHP Notice: something\n");
        $h->writeFile($f['site'] . '/wp-content/plugins/wp-config-file-editor/readme.txt', "A plugin.\n");
        $h->writeFile($f['site'] . '/wp-config.php.bak', "<?php // old\n");
        $deny = new \Webgentic\Local\Change\DenyList([$f['site']], [], $f['site']);
        $h->assertTrue($deny->mayRead($f['site'] . '/wp-content/debug.log')->allowed, 'The built-in AI may still read a log to find a fault.');
        $h->assertFalse($deny->mayReadOverMcp($f['site'] . '/wp-content/debug.log')->allowed, 'An app may not.');
        $h->assertTrue($deny->mayRead($f['site'] . '/wp-content/plugins/wp-config-file-editor/readme.txt')->allowed, 'A plugin named after wp-config is not refused whole.');
        $h->assertFalse($deny->mayRead($f['site'] . '/wp-config.php.bak')->allowed, 'A copy of wp-config.php is refused to both.');
    });

    $h->run('APPS: the overview names only this person\'s failed timed publishes', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);
        $changeId = F::waiting($f, $f['owner'], [$css => "h1 { color: teal; }\n"]);
        $f['db']->execute('UPDATE changes SET schedule_error = ? WHERE id = ?', ['The site did not answer.', $changeId]);
        $editorKey = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'Editor laptop', 'can' => 'read'])['key'];
        [$text] = $call($f, $editorKey, 'site_overview');
        $h->assertNotContains('could not', $text);
        [$text] = $call($f, $f['read'], 'site_overview');
        $h->assertContains('could not', $text);
    });

    $h->run('APPS: the password check is quick on a long line, and an error counts as a password', function (Harness $h): void {
        $like = new \ReflectionMethod(\Webgentic\Local\Bridge\Handler::class, 'mcpPasswordLike');
        $patch = new \ReflectionMethod(\Webgentic\Local\Bridge\Handler::class, 'mcpPatchPasswordLike');
        $long = "define('" . str_repeat('KEY', 80000) . "\n" . str_repeat('KEY', 80000) . "=x\n" . str_repeat('a', 240000) . "password";
        $started = microtime(true);
        $like->invoke(null, $long, true);
        $patch->invoke(null, '+' . $long);
        $h->assertTrue(microtime(true) - $started < 1.5, 'Took ' . round(microtime(true) - $started, 2) . ' s.');
        $h->assertTrue($patch->invoke(null, "-DB_PASSWORD=Zq7pL2hunter\n+# moved\n"));
        $h->assertFalse($patch->invoke(null, "-h1 { color: navy; }\n+h1 { color: teal; }\n"));

        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            // Not a password (the value never closes), so only a pattern that fails can say yes.
            $text = str_repeat('a.', 5000) . " password = 'unfinished\n";
            $h->assertTrue($like->invoke(null, $text, false), 'A regex that fails says "password", never "clean".');
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        $h->assertFalse($like->invoke(null, $text, false), 'With the limits back, the same text is clean.');
    });

    $h->run('APPS: one person\'s apps get a share of the daemon\'s time; another person\'s still work', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        $owner = (int) $f['owner']['id'];
        $spent = new \ReflectionProperty($f['handler'], 'mcpSpent');
        $spent->setValue($f['handler'], [$owner => ['from' => microtime(true), 'seconds' => 25.0]]);
        $response = $post($f, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $f['read']);
        $h->assertSame(429, $response->status, $response->body);
        $h->assertContains('this minute', $response->body);
        $h->assertTrue((int) ($response->headers['Retry-After'] ?? 0) >= 1);
        $editorKey = $f['verb']('mcp.key_add', $f['editor']['auth'] + ['name' => 'Editor laptop', 'can' => 'read'])['key'];
        $h->assertSame(200, $post($f, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $editorKey)->status);
        $spent->setValue($f['handler'], [$owner => ['from' => microtime(true) - 61, 'seconds' => 25.0]]);
        $h->assertSame(200, $post($f, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $f['read'])->status, 'A new minute, a new share.');
    });

    $h->run('APPS: an answer is measured as the bridge sends it, so emoji never overflow the frame', function (Harness $h) use ($boot): void {
        $f = $boot($h);
        $line = str_repeat("\u{1F600}", 60) . "\n";
        $h->writeFile($f['site'] . '/wp-content/themes/demo/a.txt', str_repeat($line, 1050));
        $h->writeFile($f['site'] . '/wp-content/themes/demo/b.txt', str_repeat($line, 700));
        $batch = [];

        foreach (['a', 'a', 'a', 'a', 'a', 'b'] as $i => $name) {
            $batch[] = ['jsonrpc' => '2.0', 'id' => $i + 1, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['path' => 'wp-content/themes/demo/' . $name . '.txt']]];
        }

        $answer = $f['client']->call('mcp.call', ['key' => $f['read'], 'message' => $batch, 'ip' => '203.0.113.9']);
        $h->assertTrue(strlen(\Webgentic\Local\Support\Json::encode($answer)) < 4 * 1024 * 1024 - 65536, 'The frame would be ' . strlen(\Webgentic\Local\Support\Json::encode($answer)) . ' bytes.');
    });

    $h->run('APPS: a Latin-1 file can be read, as it can be searched', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $h->writeFile($f['site'] . '/wp-content/themes/demo/latin.php', "<?php // caf\xE9 navy\n");
        [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => 'wp-content/themes/demo/latin.php']);
        $h->assertFalse($error, $text);
        $h->assertContains('navy', $text);
        $h->assertTrue(mb_check_encoding($text, 'UTF-8'));
    });

    $h->run('APPS: show_change never shows a log, and an app cannot name files for the stage to delete', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $log = 'wp-content/plugins/demo/logs/debug.log';
        $h->writeFile($f['site'] . '/' . $log, "Order 1042 for jane@example.test, 1 High Street\n");
        [, $error] = $call($f, $f['read'], 'read_file', ['path' => $log]);
        $h->assertTrue($error, 'read_file refuses the log.');
        // A change by the person's own AI that empties the log: its patch shows the removed lines.
        $changeId = F::waiting($f, $f['owner'], [$log => "\n"]);
        [$text] = $call($f, $f['read'], 'show_change', ['number' => $changeId]);
        $h->assertNotContains('jane@example.test', $text);
        $h->assertContains('The patch is not shown here', $text);

        // .wgl/deletions is the stage's own list of files to delete; an app must not write it.
        $h->writeFile($f['site'] . '/error_log', "PHP Warning for jane@example.test\n");
        [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Tidy', 'files' => [['path' => '.wgl/deletions', 'content' => "error_log\n"]]]);
        $h->assertTrue($error, $text);
        $h->assertNotContains('jane@example.test', $text);
    });

    $h->run('APPS: a UTF-16 file gives no answer that depends on its text', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $path = 'wp-content/themes/demo/settings.txt';
        $utf16 = static fn (string $ascii): string => implode('', array_map(static fn (string $c): string => $c . "\0", str_split($ascii)));
        $h->writeFile($f['site'] . '/' . $path, $utf16("db_password = Zq7pL2\n"));
        $answers = [];

        foreach (['Z', 'Q'] as $guess) {
            [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Probe', 'edits' => [
                ['path' => $path, 'old_text' => $utf16('db_password = ' . $guess), 'new_text' => $utf16('db_password = ' . $guess)],
                ['path' => 'wp-config.php', 'old_text' => 'a', 'new_text' => 'b'],
            ]]);
            $h->assertTrue($error, $text);
            $answers[] = $text;
        }

        $h->assertSame($answers[0], $answers[1], 'A right guess and a wrong one get the same answer.');
        [$text] = $call($f, $f['read'], 'search_files', ['text' => $utf16('Zq7'), 'folder' => 'wp-content/themes/demo']);
        // The answer repeats the query, so look for the file: it is neither quoted nor named.
        $h->assertNotContains('settings.txt', $text, 'Search shows no line of a file with null bytes.');
    });

    $h->run('APPS: more ways of writing a password are not handed out', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $theme = 'wp-content/themes/demo/';
        $files = [
            'connect.php' => "<?php \$db = mysqli_connect('localhost', 'shop', 'Zq7pL2hunter', 'shop');\n",
            'pdo.php' => "<?php \$db = new PDO('mysql:host=localhost;dbname=shop', 'shop', 'Zq7pL2pdo');\n",
            'spaces.php' => "<?php \$db_password = 'Zq7pL2 correct horse';\n",
            'json.json' => "{\"password\": \"Zq7pL2 a b c\"}\n",
            'dsn.php' => "<?php \$dsn = 'Server=db;Database=shop;User Id=shop;Password=Zq7pL2dsn;';\n",
            'redis.php' => "<?php \$redis = 'redis://:Zq7pL2redis@127.0.0.1:6379';\n",
            'suffix.php' => "<?php \$passwordDb = 'Zq7pL2suffix';\n",
            'secretkey.php' => "<?php return ['secret_key' => 'Zq7pL2secret'];\n",
            'enc.php' => "<?php return ['encryption_key' => 'Zq7pL2enc'];\n",
            'phrase.php' => "<?php \$passphrase = 'Zq7pL2phrase';\n",
            'pw.php' => "<?php \$pw = 'Zq7pL2pw';\n",
            'setter.php' => "<?php \$mailer->setPassword('Zq7pL2setter');\n",
            'web.config.xml' => "<appSettings><add key=\"DbPassword\" value=\"Zq7pL2xml\" /></appSettings>\n",
        ];

        foreach ($files as $name => $content) {
            $h->writeFile($f['site'] . '/' . $theme . $name, $content);
            [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $theme . $name]);
            $h->assertTrue($error, $name . ': ' . $text);
            $h->assertNotContains('Zq7pL2', $text, $name);
        }

        // Still readable: code that passes a password along without holding one.
        $h->writeFile($f['site'] . '/' . $theme . 'ok.php', "<?php \$db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);\n\$user->setPassword(\$new);\n");
        [$text, $error] = $call($f, $f['read'], 'read_file', ['path' => $theme . 'ok.php']);
        $h->assertFalse($error, $text);
    });

    $h->run('APPS: a suggestion that rewrites many files is compared quickly, and so is showing it', function (Harness $h) use ($boot, $call): void {
        $f = $boot($h);
        $files = [];

        for ($i = 1; $i <= 10; $i++) {
            $path = 'wp-content/themes/demo/big' . $i . '.css';
            $h->writeFile($f['site'] . '/' . $path, implode('', array_map(static fn (int $n): string => '.a' . $n . " { color: navy; }\n", range(1, 2000))));
            $files[] = ['path' => $path, 'content' => implode('', array_map(static fn (int $n): string => '.b' . $n . " { color: teal; }\n", range(1, 2000)))];
        }

        $started = microtime(true);
        [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Everything teal', 'files' => $files]);
        $took = microtime(true) - $started;
        $h->assertFalse($error, $text);
        $h->assertTrue($took < 4.0, 'propose_change took ' . round($took, 1) . ' s.');
        preg_match('/Change #(\d+)/', $text, $m);
        $started = microtime(true);
        $call($f, $f['read'], 'show_change', ['number' => (int) $m[1]]);
        $took = microtime(true) - $started;
        $h->assertTrue($took < 4.0, 'show_change took ' . round($took, 1) . ' s.');
    });

    $h->run('APPS: a body that grows past the bridge limit, or nests too deep, is refused in the web tier', function (Harness $h) use ($boot, $post): void {
        $f = $boot($h);
        $wide = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat("\u{e9}", 700000)]];
        $h->assertSame(413, $post($f, json_encode($wide, JSON_UNESCAPED_UNICODE), $f['read'])->status);
        $deep = str_repeat('[', 100) . str_repeat(']', 100);
        $h->assertSame(400, $post($f, $deep, $f['read'])->status);
    });

    $h->run('APPS: suggestions from AI apps stop at 20 waiting for one person', function (Harness $h) use ($boot, $call, $css): void {
        $f = $boot($h);

        for ($i = 1; $i <= 20; $i++) {
            [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'Try ' . $i, 'edits' => [['path' => $css, 'old_text' => 'navy', 'new_text' => 'teal' . $i]]]);
            $h->assertFalse($error, $text);
        }

        [$text, $error] = $call($f, $f['propose'], 'propose_change', ['title' => 'One more', 'edits' => [['path' => $css, 'old_text' => 'navy', 'new_text' => 'red']]]);
        $h->assertTrue($error, $text);
        $h->assertContains('20 suggestions', $text);
    });

    $h->run('SERVER CONFIG: the shipped Apache configs pass the Authorization header on to PHP-FPM', function (Harness $h): void {
        foreach (['apache-ui-vhost.conf', 'apache-path.conf'] as $name) {
            $h->assertContains('CGIPassAuth On', (string) file_get_contents(dirname(__DIR__, 2) . '/server/' . $name), $name);
        }
    });

    $h->run('WGL MCP and WGL MCP:KEY on the command line: a key, the stdio server, and removal', function (Harness $h) use ($css): void {
        $dir = $h->tempDir('wgl-cli-mcp');
        $f = F::make($h, ['database_path' => $dir . '/wgl.sqlite']);
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($f['app']->config()->all(), true) . ';');

        $run = static function (array $args, string $stdin = '', array $env = []) use ($config, $dir): array {
            file_put_contents($dir . '/stdin', $stdin);
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl'], $args, ['--config', $config]),
                [0 => ['file', $dir . '/stdin', 'r'], 1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                $pipes,
                null,
                $env + (getenv() ?: [])
            );

            return [proc_close($process), (string) file_get_contents($dir . '/stdout'), (string) file_get_contents($dir . '/stderr')];
        };

        [$code, $out, $err] = $run(['mcp:key', 'add', '--name', 'Desk', '--can', 'propose']);
        $h->assertSame(0, $code, $err);
        $h->assertTrue(preg_match('/(wgl_[A-Za-z0-9_-]{43})/', $out, $match) === 1, $out);
        $key = $match[1];
        $h->assertContains('Key #1 for owner@example.test, "Desk", can look and suggest changes', $out);

        $messages = implode("\n", [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]),
            json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']),
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['path' => $css]]]),
            'not json',
        ]) . "\n";
        [$code, $out, $err] = $run(['mcp'], $messages, ['WGL_MCP_KEY' => $key]);
        $h->assertSame(0, $code, $err);
        $replies = array_map(static fn (string $line): array => (array) json_decode($line, true), array_values(array_filter(explode("\n", $out))));
        $h->assertSame(3, count($replies), $out);
        $h->assertSame('webgentic-local', $replies[0]['result']['serverInfo']['name']);
        $h->assertContains('color: navy', $replies[1]['result']['content'][0]['text']);
        $h->assertSame(-32700, $replies[2]['error']['code']);

        [$code, , $err] = $run(['mcp'], '', ['WGL_MCP_KEY' => '']);
        $h->assertSame(2, $code);
        $h->assertContains('Usage: WGL_MCP_KEY', $err);

        [$code, $out] = $run(['mcp:key', 'list']);
        $h->assertContains('#1', $out);
        $h->assertContains('look and suggest changes', $out);
        $h->assertNotContains($key, $out);
        [$code, $out] = $run(['mcp:key', 'remove', '1']);
        $h->assertSame(0, $code);
        [$code, $out] = $run(['mcp'], json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping']) . "\n", ['WGL_MCP_KEY' => $key]);
        $h->assertContains('not known here', $out, 'A removed key is refused on stdio too.');
        [$code] = $run(['mcp:key', 'add', '--can', 'publish', '--name', 'x']);
        $h->assertSame(2, $code);
    });
};
