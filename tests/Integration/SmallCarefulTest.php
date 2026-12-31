<?php

declare(strict_types=1);

use Webgentic\Local\Auth\PasswordHasher;
use Webgentic\Local\Http\Csrf;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

return static function (Harness $h): void {
    $h->run('AUDIT: a stopped request is put down to the person who stopped it', function (Harness $h): void {
        $f = F::make($h);
        $conversation = $f['verb']('conversation.create', $f['owner']['auth'] + ['title' => 'Headings'])['id'];
        // No process has this number, so nothing on the machine is stopped.
        $f['db']->execute("INSERT INTO turns (conversation_id, phase, prompt, status, child_pid, started_at) VALUES (?, 'plan', 'x', 'running', 2147483000, 1)", [$conversation]);
        $turn = (int) $f['db']->selectOne('SELECT id FROM turns')['id'];
        $f['verb']('turn.interrupt', $f['owner']['auth'] + ['turn_id' => $turn]);
        $h->assertSame('user:' . $f['owner']['id'], $f['db']->selectOne("SELECT actor FROM audit WHERE action = 'turn.interrupted'")['actor']);
    });

    $h->run('SIGN-IN: a flood of the site sign-in callback stops adding rows', function (Harness $h): void {
        $f = F::make($h);
        $f['db']->execute('INSERT OR REPLACE INTO install (id, claimed_at, created_at) VALUES (1, 1, 1)');
        $rows = static fn (): int => (int) $f['db']->selectOne('SELECT (SELECT COUNT(*) FROM audit WHERE action = \'cms_signin.refused\') + (SELECT COUNT(*) FROM login_attempts) AS n')['n'];

        for ($i = 0; $i < 300; $i++) {
            $f['verb']('cms.complete', ['query' => [], 'binding' => '', 'ip' => '203.0.113.5']);
        }

        $h->assertSame(0, $rows(), 'No ticket and no cookie: nothing is written.');

        for ($i = 0; $i < 300; $i++) {
            $f['verb']('cms.complete', ['query' => ['ticket' => 'x'], 'binding' => 'y', 'ip' => '203.0.113.5']);
        }

        $h->assertTrue($rows() > 0 && $rows() <= 100, $rows() . ' rows');
        $h->assertContains('Too many refused sign-ins', F::refusal(fn () => $f['verb']('cms.start', ['ip' => '203.0.113.5'])));
    });

    $h->run('MCP: a body up to the limit is read whole', function (Harness $h): void {
        $h->assertSame(1572865, Kernel::bodyLimit('/webgentic-local/mcp?x=1'));
        $h->assertSame(1048576, Kernel::bodyLimit('/webgentic-local/api/turns'));
    });

    $h->run('CSRF: a token in the address is not taken', function (Harness $h): void {
        $token = str_repeat('t', 64);
        $h->assertContains('expired', (string) Csrf::check(new Request('POST', '/x', ['csrf_token' => $token], [], '', [], '203.0.113.9'), $token, []));
    });

    $h->run('PASSWORD: with bcrypt, what would be silently cut off is refused', function (Harness $h): void {
        $h->assertContains('too long for this server', (string) PasswordHasher::reject(str_repeat('a long one ', 7), 'bcrypt'));
        $h->assertSame(null, PasswordHasher::reject(str_repeat('a long one ', 7), 'argon2id'));
        $h->assertSame(null, PasswordHasher::reject(str_repeat('p', 72), 'bcrypt'));
    });

    $h->run('CONFIG: HTTPS is pinned for as long in the shipped Apache file as by the application', function (Harness $h): void {
        $h->assertContains('max-age=604800"', (string) file_get_contents(dirname(__DIR__, 2) . '/server/apache-ui-vhost.conf'));
    });

    $h->run('WATCH: a redirect to another website is not followed', function (Harness $h): void {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $router = $h->tempDir() . '/router.php';
        $h->writeFile($router, '<?php if ($_SERVER["REQUEST_URI"] === "/away") { http_response_code(500); exit; } header("Location: http://localhost:' . $port . '/away", true, 302);');
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100000);
        }

        try {
            $f = F::make($h, ['site_url' => 'http://127.0.0.1:' . $port]);
            $page = (new ReflectionMethod($f['handler'], 'watchFetch'))->invoke($f['handler'], 'http://127.0.0.1:' . $port . '/');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $h->assertSame(302, $page['status']);
    });
};
