<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Client;
use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Http\Router;
use Webgentic\Local\Tests\Harness;

/**
 * Checks what a visitor with the URL and no credential can reach.
 *
 * Every route in the table is requested with no cookie, no CMS session and no claim code, on
 * both an unclaimed and a claimed install, and the status of each is checked. The real Router,
 * Kernel, Handler, SessionStore and SQLite schema are used. Only the socket is missing, because
 * the kernel calls the handler directly (see Bridge\DirectClient).
 */

return static function (Harness $h): void {
    /**
     * @return array{kernel: Kernel, app: \Webgentic\Local\App, site: string}
     */
    $boot = static function (Harness $h): array {
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];

        // The claim code must exist so that the unclaimed install behaves as a real one does.
        $app->claim()->issue();

        $kernel = new Kernel($app->config(), new DirectClient($app->handler()));

        return ['kernel' => $kernel, 'app' => $app, 'site' => $made['site']];
    };

    $get = static fn (string $path): Request => new Request('GET', $path, [], [], '', [], '203.0.113.9');
    $post = static fn (string $path, array $json = []): Request => new Request(
        'POST',
        $path,
        [],
        ['content-type' => 'application/json'],
        json_encode($json) ?: '',
        $json,
        '203.0.113.9'
    );

    $h->run('on an UNCLAIMED install a stranger reaches only two routes', function (Harness $h) use ($boot, $get, $post): void {
        $b = $boot($h);

        // The index says the install is not claimed and names the CLI command. A visitor could
        // learn the same by trying to sign in.
        $index = $b['kernel']->handle($get('/'));
        $h->assertSame(200, $index->status);
        $h->assertContains('Make your account', $index->body);

        // The claim route answers, because the owner needs it.
        $claim = $b['kernel']->handle($post('/auth/claim', ['code' => 'WRONG-CODE-HERE']));
        $h->assertTrue(
            in_array($claim->status, [400, 429], true),
            'A wrong code is a 400 or a throttled 429, got ' . $claim->status
        );

        // Everything else is a 404, not a 403 or a 401, because there are no accounts yet.
        foreach (
            [
                '/api/me', '/api/conversations', '/api/changes', '/api/health',
                '/api/turns/1/events', '/api/changes/1', '/api/attachments/1/preview',
            ] as $path
        ) {
            $h->assertSame(404, $b['kernel']->handle($get($path))->status, 'GET ' . $path);
        }

        // The two CMS routes answer while unclaimed but cannot sign anyone in. The callback
        // is a 401 without a valid state and ticket, and the start route says the install has
        // not been claimed. Only the claim code creates the owner.
        $h->assertSame(401, $b['kernel']->handle($get('/auth/cms/callback'))->status);

        $start = $b['kernel']->handle($get('/auth/cms/start'));
        $h->assertSame(400, $start->status);
        // A CMS sign-in never claims an install, so before the claim it is refused.
        $h->assertContains('not been claimed', $start->body);

        foreach (['/auth/login', '/auth/logout', '/api/turns', '/api/changes/1/approve', '/api/uploads', '/api/uploads/abc/piece'] as $path) {
            $h->assertSame(404, $b['kernel']->handle($post($path))->status, 'POST ' . $path);
        }

        $h->assertSame(404, $b['kernel']->handle(new Request('DELETE', '/api/uploads/abc', [], [], '', [], '203.0.113.9'))->status, 'DELETE /api/uploads/abc');

        // Before the install is claimed, only the page, the claim route and the two CMS routes
        // answer with anything other than a 404.
        $h->assertTrue(true);
    });

    $h->run('on a CLAIMED install every API route is 401 with a fixed body', function (Harness $h) use ($boot, $get, $post): void {
        $b = $boot($h);

        // Claim the install. This is the only way to create the first account.
        $code = $b['app']->claim()->issue();
        $claimed = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));
        $h->assertSame(200, $claimed->status, 'The claim must succeed: ' . $claimed->body);

        foreach (
            [
                '/api/me', '/api/conversations', '/api/changes', '/api/health',
                '/api/conversations/1', '/api/changes/1', '/api/turns/1/events',
                '/api/attachments/1/preview',
            ] as $path
        ) {
            $response = $b['kernel']->handle($get($path));

            $h->assertSame(401, $response->status, 'GET ' . $path);
            // The body has no path, no email and no hint about what exists.
            $h->assertSame('{"error":"unauthenticated"}', $response->body, 'GET ' . $path);
        }

        foreach (
            [
                '/api/turns', '/api/conversations', '/api/changes/1/approve',
                '/api/changes/1/reject', '/api/changes/1/revert', '/api/turns/1/interrupt',
                '/auth/logout', '/api/uploads', '/api/uploads/abc/piece',
            ] as $path
        ) {
            $response = $b['kernel']->handle($post($path));

            $h->assertSame(401, $response->status, 'POST ' . $path);
            $h->assertSame('{"error":"unauthenticated"}', $response->body, 'POST ' . $path);
        }

        // A stranger gets the same answer for an upload id that exists and one that does not,
        // because the route refuses before the daemon is asked anything.
        $delete = $b['kernel']->handle(new Request('DELETE', '/api/uploads/abc', [], [], '', [], '203.0.113.9'));
        $h->assertSame(401, $delete->status, 'DELETE /api/uploads/abc');
        $h->assertSame('{"error":"unauthenticated"}', $delete->body);
    });

    $h->run('the upload routes refuse a missing, wrong or foreign CSRF token even with a valid session', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();
        $claimed = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        preg_match('/wgl_session=([^;]+)/', (string) ($claimed->headers['Set-Cookie'] ?? ''), $m);
        $cookie = 'wgl_session=' . ($m[1] ?? '');
        $me = $b['kernel']->handle(new Request('GET', '/api/me', [], ['cookie' => $cookie], '', [], '203.0.113.9'));
        /** @var array{csrf: string} $session */
        $session = json_decode($me->body, true);

        $routes = [
            ['POST', '/api/uploads'],
            ['POST', '/api/uploads/abcdefabcdefabcdefabcdef/piece'],
            ['DELETE', '/api/uploads/abcdefabcdefabcdefabcdef'],
        ];

        foreach ($routes as [$method, $path]) {
            $request = static fn (array $headers): Request => new Request($method, $path, [], ['cookie' => $cookie] + $headers, '', [], '203.0.113.9');

            $none = $b['kernel']->handle($request([]));
            $h->assertSame(403, $none->status, $method . ' ' . $path . ' with no token');
            $h->assertContains('csrf', $none->body);

            $wrong = $b['kernel']->handle($request(['x-wgl-csrf' => 'not-the-token']));
            $h->assertSame(403, $wrong->status, $method . ' ' . $path . ' with a wrong token');

            $foreign = $b['kernel']->handle($request(['x-wgl-csrf' => $session['csrf'], 'origin' => 'https://evil.example']));
            $h->assertSame(403, $foreign->status, $method . ' ' . $path . ' from another origin');
            $h->assertContains('evil.example', $foreign->body);

            // With the right token and origin the route is reached. It is the daemon, not the
            // web tier, that has an opinion about what is sent.
            $reached = $b['kernel']->handle($request(['x-wgl-csrf' => $session['csrf'], 'origin' => 'http://127.0.0.1:8080']));
            $h->assertTrue($reached->status !== 403 && $reached->status !== 401 && $reached->status !== 404, $method . ' ' . $path . ' answered ' . $reached->status);
        }

        // Fetching a picture is a read, so it needs the session and no token.
        $preview = $b['kernel']->handle(new Request('GET', '/api/attachments/1/preview', [], ['cookie' => $cookie], '', [], '203.0.113.9'));
        $h->assertTrue($preview->status !== 403 && $preview->status !== 401, 'GET preview with a session: ' . $preview->status);
    });

    $h->run('the claim route disappears once the install is claimed', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();

        $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        // A 404, not a 403: a 403 would tell a visitor that the route exists.
        $h->assertSame(404, $b['kernel']->handle($post('/auth/claim', ['code' => $code]))->status);
    });

    $h->run('a claim code cannot be used twice', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();

        $first = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));
        $h->assertSame(200, $first->status);

        // Call the handler directly, past the route's pre-claim check.
        $h->assertThrows(
            static fn () => (new DirectClient($b['app']->handler()))->call('auth.claim', [
                'code' => $code,
                'email' => 'second@example.test',
                'password' => 'another long password',
            ]),
            'already been claimed'
        );
    });

    $h->run('a wrong password and an unknown address answer identically', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();
        $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        $wrongPassword = $b['kernel']->handle($post('/auth/login', [
            'email' => 'owner@example.test',
            'password' => 'not the right password',
        ]));
        $unknownAccount = $b['kernel']->handle($post('/auth/login', [
            'email' => 'nobody@example.test',
            'password' => 'not the right password',
        ]));

        // The responses must be byte-identical. Otherwise a visitor could find out which
        // addresses have accounts on this install.
        $h->assertSame(401, $wrongPassword->status);
        $h->assertSame($wrongPassword->status, $unknownAccount->status);
        $h->assertSame($wrongPassword->body, $unknownAccount->body);
    });

    $h->run('repeated failures are throttled', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();
        $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        $statuses = [];

        for ($i = 0; $i < 8; $i++) {
            $statuses[] = $b['kernel']->handle($post('/auth/login', [
                'email' => 'owner@example.test',
                'password' => 'wrong ' . $i,
            ]))->status;
        }

        $h->assertTrue(
            in_array(429, $statuses, true),
            'Eight failures must trip the lockout; got ' . implode(',', $statuses)
        );
    });

    $h->run('a valid session reaches the API and a forged one does not', function (Harness $h) use ($boot, $get, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();

        $claimed = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        $cookie = $claimed->headers['Set-Cookie'] ?? '';
        $h->assertContains('wgl_session=', (string) $cookie, 'The cookie must be set on claim.');

        preg_match('/wgl_session=([^;]+)/', (string) $cookie, $m);
        $token = $m[1] ?? '';
        $h->assertNotSame('', $token);

        $authenticated = $b['kernel']->handle(new Request(
            'GET',
            '/api/me',
            [],
            ['cookie' => 'wgl_session=' . $token],
            '',
            [],
            '203.0.113.9'
        ));
        $h->assertSame(200, $authenticated->status, 'A real session must work.');
        $h->assertContains('owner@example.test', $authenticated->body);

        // A guessed token. Only the HMAC of the real value is stored, so a copy of the
        // database file holds nothing that can be replayed.
        $forged = $b['kernel']->handle(new Request(
            'GET',
            '/api/me',
            [],
            ['cookie' => 'wgl_session=' . str_repeat('A', 43)],
            '',
            [],
            '203.0.113.9'
        ));
        $h->assertSame(401, $forged->status);
    });

    $h->run('a write with a valid session but no CSRF token is refused', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();
        $claimed = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        preg_match('/wgl_session=([^;]+)/', (string) ($claimed->headers['Set-Cookie'] ?? ''), $m);
        $token = $m[1] ?? '';

        // SameSite=Lax alone does not stop this. Another application is often on the same
        // registrable domain, and SameSite treats shop.example.com and agent.example.com as
        // the same site.
        $response = $b['kernel']->handle(new Request(
            'POST',
            '/api/conversations',
            [],
            ['cookie' => 'wgl_session=' . $token, 'content-type' => 'application/json'],
            '{}',
            [],
            '203.0.113.9'
        ));

        $h->assertSame(403, $response->status);
        $h->assertContains('csrf', $response->body);
    });

    $h->run('a write from another origin is refused even with the right token', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();
        $claimed = $b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]));

        preg_match('/wgl_session=([^;]+)/', (string) ($claimed->headers['Set-Cookie'] ?? ''), $m);
        $token = $m[1] ?? '';

        $me = $b['kernel']->handle(new Request(
            'GET',
            '/api/me',
            [],
            ['cookie' => 'wgl_session=' . $token],
            '',
            [],
            '203.0.113.9'
        ));
        /** @var array{csrf: string} $body */
        $body = json_decode($me->body, true);
        $csrf = $body['csrf'];

        $response = $b['kernel']->handle(new Request(
            'POST',
            '/api/conversations',
            [],
            [
                'cookie' => 'wgl_session=' . $token,
                'content-type' => 'application/json',
                'origin' => 'https://evil.example',
                'x-wgl-csrf' => $csrf,
            ],
            '{}',
            [],
            '203.0.113.9'
        ));

        $h->assertSame(403, $response->status);
        $h->assertContains('evil.example', $response->body, 'The message should name the origin.');
    });

    $h->run('an unknown path is a 404 whatever the method', function (Harness $h) use ($boot, $get, $post): void {
        $b = $boot($h);

        foreach (['/admin', '/wp-admin', '/.git/config', '/config.php', '/api', '/api/users'] as $path) {
            $h->assertSame(404, $b['kernel']->handle($get($path))->status, 'GET ' . $path);
            $h->assertSame(404, $b['kernel']->handle($post($path))->status, 'POST ' . $path);
        }
    });

    $h->run('a route that exists under another method is a 404, not a 405', function (Harness $h) use ($boot, $get): void {
        $b = $boot($h);

        // A 405 would confirm that the path exists, as a 403 would.
        $h->assertSame(404, $b['kernel']->handle($get('/auth/claim'))->status);
        $h->assertSame(404, $b['kernel']->handle($get('/auth/login'))->status);
        $h->assertSame(404, $b['kernel']->handle($get('/api/turns'))->status);
    });

    $h->run('THE ROUTE TABLE CONTAINS NO USER-CREATING ROUTE BUT THE CLAIM', function (Harness $h): void {
        // Checks that no public sign-up endpoint exists. Adding one fails this test.
        $creating = [];

        foreach ((new Router())->routes() as $route) {
            if (($route['creates_user'] ?? false) === true) {
                $creating[] = $route['method'] . ' ' . $route['pattern'];
            }
        }

        $h->assertSame(['POST /auth/claim'], $creating);
    });

    $h->run('every non-public route requires authentication', function (Harness $h): void {
        $public = [];

        foreach ((new Router())->routes() as $route) {
            if ($route['auth'] !== Router::AUTH_REQUIRED) {
                $public[] = $route['method'] . ' ' . $route['pattern'];
            }
        }

        // The complete list of routes reachable without a session. Anyone who adds a public
        // route has to add it here as well.
        $h->assertSame([
            'GET /',
            'POST /auth/claim',
            // A share link: the secret in the address is the only permission, it shows a change
            // in words and takes a yes or a comment, and never writes to the site.
            'GET /share/{token}',
            'POST /share/{token}',
            // An AI app over MCP: no session, but a key the daemon checks on every call (401
            // without one, 404 before the install is claimed). See McpTest.
            'POST /mcp',
            'GET /mcp',
            'POST /auth/login',
            'GET /auth/cms/start',
            'GET /auth/cms/callback',
        ], $public);
    });

    $h->run('every state-changing route checks CSRF', function (Harness $h): void {
        $missing = [];

        foreach ((new Router())->routes() as $route) {
            if ($route['auth'] !== Router::AUTH_REQUIRED) {
                continue;
            }
            if (in_array($route['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !$route['csrf']) {
                $missing[] = $route['method'] . ' ' . $route['pattern'];
            }
        }

        $h->assertCount(0, $missing, 'These writes have no CSRF check: ' . implode(', ', $missing));
    });

    $h->run('security headers are on every response, including a 404', function (Harness $h) use ($boot, $get): void {
        $b = $boot($h);

        foreach (['/', '/api/me', '/nothing-here'] as $path) {
            $headers = $b['kernel']->handle($get($path))->headers;

            $h->assertContains("default-src 'self'", (string) ($headers['Content-Security-Policy'] ?? ''), $path);
            $h->assertContains("frame-ancestors 'none'", (string) ($headers['Content-Security-Policy'] ?? ''), $path);
            $h->assertSame('nosniff', $headers['X-Content-Type-Options'] ?? '', $path);
            $h->assertSame('DENY', $headers['X-Frame-Options'] ?? '', $path);
            $h->assertSame('no-store, max-age=0', $headers['Cache-Control'] ?? '', $path);
        }
    });

    $h->run('the CSP forbids inline script', function (Harness $h) use ($boot, $get): void {
        // The UI is one static file from this origin and needs neither inline script nor
        // eval, so the CSP can forbid both.
        $csp = (string) ($boot($h)['kernel']->handle($get('/'))->headers['Content-Security-Policy'] ?? '');

        $h->assertContains("script-src 'self'", $csp);
        $h->assertNotContains("script-src 'self' 'unsafe-inline'", $csp);
        $h->assertNotContains('unsafe-eval', $csp);
    });

    $h->run('the session cookie is scoped and not PHP default', function (Harness $h) use ($boot, $post): void {
        $b = $boot($h);
        $code = $b['app']->claim()->issue();

        $cookie = (string) ($b['kernel']->handle($post('/auth/claim', [
            'code' => $code,
            'email' => 'owner@example.test',
            'password' => 'a long enough password',
        ]))->headers['Set-Cookie'] ?? '');

        // PHP's default session cookie, PHPSESSID, can collide with the host application's own
        // session cookie, so this tool uses its own cookie name.
        $h->assertNotContains('PHPSESSID', $cookie);
        $h->assertContains('wgl_session=', $cookie);
        $h->assertContains('HttpOnly', $cookie);
        $h->assertContains('SameSite=Lax', $cookie);
        // Scoped to this tool's path, so the browser does not send it with every request to
        // the website.
        $h->assertContains('Path=/webgentic-local/', $cookie);
    });

    $owner = ['email' => 'owner@example.test', 'password' => 'a long enough password'];

    $h->run('sign-in and the claim refuse a form another website sent', function (Harness $h) use ($boot, $owner): void {
        $b = $boot($h);
        $send = static fn (string $path, array $input, array $headers) => $b['kernel']->handle(
            new Request('POST', $path, [], ['content-type' => 'application/x-www-form-urlencoded'] + $headers, http_build_query($input), $input, '203.0.113.9')
        );
        $foreign = [['origin' => 'https://evil.example'], ['origin' => 'null'], ['sec-fetch-site' => 'cross-site']];
        $claim = $owner + ['code' => $b['app']->claim()->issue()];

        foreach ($foreign as $headers) {
            $h->assertSame(403, $send('/auth/claim', $claim, $headers)->status, (string) json_encode($headers));
        }

        $h->assertSame(200, $send('/auth/claim', $claim, ['origin' => 'http://127.0.0.1:8080', 'sec-fetch-site' => 'same-origin'])->status);

        foreach ($foreign as $headers) {
            $refused = $send('/auth/login', $owner, $headers);
            $h->assertSame(403, $refused->status, (string) json_encode($headers));
            $h->assertFalse(isset($refused->headers['Set-Cookie']));
        }

        $h->assertSame(200, $send('/auth/login', $owner, ['origin' => 'http://127.0.0.1:8080'])->status);
        $h->assertSame(200, $send('/auth/login', $owner, [])->status, 'A browser that sends no Origin still signs in.');
    });

    $h->run('a cookie that is not text is no session, and nothing escapes the kernel', function (Harness $h) use ($boot): void {
        $b = $boot($h);
        $request = new Request('GET', '/api/me', [], ['cookie' => 'wgl_session=%ff%fe'], '', [], '203.0.113.9');
        $h->assertSame('', $request->cookie('wgl_session'));

        $broken = new class () implements Client {
            public function call(string $verb, array $payload = []): array
            {
                throw new \JsonException('Malformed UTF-8 characters');
            }

            public function isReachable(): bool
            {
                return true;
            }
        };
        $log = (string) ini_set('error_log', $h->tempDir('wgl-log') . '/php.log');
        $response = (new Kernel($b['app']->config(), $broken))->handle($request);
        ini_set('error_log', $log);

        $h->assertSame(500, $response->status);
        $h->assertTrue(isset($response->headers['Content-Security-Policy']), 'With the usual headers.');
        $h->assertNotContains('UTF-8 characters', $response->body);
    });

    $h->run('every route that asks for a CSRF token reaches only verbs the service checks it for', function (Harness $h) use ($boot, $post, $owner): void {
        $b = $boot($h);
        $claimed = $b['kernel']->handle($post('/auth/claim', $owner + ['code' => $b['app']->claim()->issue()]));
        preg_match('/wgl_session=([^;]+)/', (string) ($claimed->headers['Set-Cookie'] ?? ''), $m);
        $token = (string) ($m[1] ?? '');
        $handler = $b['app']->handler();
        $cookie = ['cookie' => 'wgl_session=' . $token];
        $csrf = (string) json_decode((new Kernel($b['app']->config(), new DirectClient($handler)))->handle(
            new Request('GET', '/api/me', [], $cookie, '', [], '203.0.113.9')
        )->body, true)['csrf'];

        // Passes on what the web tier needs to decide, and writes down every other verb.
        $recorder = new class (new DirectClient($handler)) implements Client {
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $seen = [];

            public function __construct(private DirectClient $real)
            {
            }

            public function call(string $verb, array $payload = []): array
            {
                if ($verb === 'auth.claim_state' || $verb === 'session.resolve') {
                    return $this->real->call($verb, $payload);
                }

                $this->seen[] = [$verb, $payload];

                return [];
            }

            public function isReachable(): bool
            {
                return true;
            }
        };
        $kernel = new Kernel($b['app']->config(), $recorder);
        $log = (string) ini_set('error_log', $h->tempDir('wgl-log') . '/php.log');
        $unseen = [];
        $unchecked = [];

        foreach ((new Router())->routes() as $route) {
            if (!$route['csrf']) {
                continue;
            }

            $path = (string) preg_replace('/\{[a-z]+\}/', '1', $route['pattern']);
            $input = ['id' => 1, 'title' => 'a', 'body' => 'a', 'name' => 'a', 'prompt' => 'a', 'code' => 'a', 'path' => 'a', 'text' => 'a'];
            $recorder->seen = [];

            // A plan's one route does four things, each with its own verb: every one is followed.
            foreach ($route['handler'] === 'planAct' ? ['run', 'stop', 'publish', 'undo'] : [''] as $do) {
                $sent = $do === '' ? $input : ['do' => $do] + $input;
                @$kernel->handle(new Request($route['method'], $path, [], $cookie + ['x-wgl-csrf' => $csrf, 'content-type' => 'application/json'], (string) json_encode($sent), $sent, '203.0.113.9'));
            }

            if ($recorder->seen === []) {
                $unseen[] = $route['method'] . ' ' . $route['pattern'];
            }

            foreach ($recorder->seen as [$verb, $payload]) {
                // Sign-out is checked by the web tier alone: it can only end the session it names.
                if ($verb === 'session.destroy') {
                    continue;
                }

                $reply = $handler->handle($verb, ['token' => $token, 'csrf' => 'not-the-token'] + $payload);

                if (($reply['error'] ?? '') !== 'That request was refused.') {
                    $unchecked[] = $verb;
                }
            }
        }

        ini_set('error_log', $log);
        $h->assertSame([], array_values(array_unique($unchecked)), 'Verbs the service would run without the token.');
        // A piece of a file needs a real upload to reach the service, so its verb is named here.
        $h->assertSame(['POST /api/uploads/{id}/piece'], $unseen, 'Routes this test could not follow to a verb.');
        $reply = $handler->handle('upload.piece', ['token' => $token, 'csrf' => 'not-the-token']);
        $h->assertSame('That request was refused.', $reply['error'] ?? '');
    });

    $h->run('with the service stopped, only an owner already checked is told what to type on the server', function (Harness $h) use ($boot): void {
        $b = $boot($h);
        $stopped = static fn (?bool $owner): Client => new class ($owner) implements Client {
            public function __construct(private ?bool $owner)
            {
            }

            public function call(string $verb, array $payload = []): array
            {
                // Null: nothing answers at all. Otherwise it stops after saying who this is.
                if ($this->owner !== null && $verb === 'auth.claim_state') {
                    return ['claimed' => true];
                }

                if ($this->owner !== null && $verb === 'session.resolve') {
                    return ['authenticated' => true, 'csrf' => 'c', 'user' => ['is_owner' => $this->owner]];
                }

                throw new BridgeException(AgentClient::NOT_RUNNING . ' Start it with: systemctl start wgl-agentd');
            }

            public function isReachable(): bool
            {
                return false;
            }
        };
        $log = (string) ini_set('error_log', $h->tempDir('wgl-log') . '/php.log');
        $ask = static fn (?bool $owner, string $path) => (new Kernel($b['app']->config(), $stopped($owner)))
            ->handle(new Request('GET', $path, [], ['cookie' => 'wgl_session=abc'], '', [], '203.0.113.9'));

        foreach ([[null, '/'], [null, '/api/me'], [false, '/api/changes']] as [$owner, $path]) {
            $answer = $ask($owner, $path);
            $h->assertSame(503, $answer->status, $path);
            $h->assertNotContains('systemctl', $answer->body, $path);
            $h->assertContains('is not running', $answer->body, $path);
        }

        $h->assertContains('systemctl start wgl-agentd', $ask(true, '/api/changes')->body);
        ini_set('error_log', $log);
    });
};
