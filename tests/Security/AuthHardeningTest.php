<?php

declare(strict_types=1);

use Webgentic\Local\Auth\Claim;
use Webgentic\Local\Auth\CmsHandshake;
use Webgentic\Local\Auth\LoginThrottle;
use Webgentic\Local\Auth\PasswordHasher;
use Webgentic\Local\Auth\SessionStore;
use Webgentic\Local\Auth\UserStore;
use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Cms\Identity;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Tests\Harness;

/**
 * Sign-in hardening: the ways a sign-in could be borrowed, replayed or guessed, or could lock
 * out another user.
 */

return static function (Harness $h): void {
    $secret = str_repeat('c', 64);

    $ticketFor = static function (string $state, int $now, string $email = 'admin@example.test', string $uid = '1') use ($secret): string {
        return WordPress::mintTicket([
            'state' => $state,
            'uid' => $uid,
            'email' => $email,
            'name' => 'Admin',
            'exp' => $now + 120,
        ], $secret);
    };

    /** @return array{0: CmsHandshake, 1: \Webgentic\Local\Tests\FrozenClock, 2: \Webgentic\Local\App} */
    $handshakeApp = static function (Harness $h) use ($secret): array {
        $made = $h->makeApp();

        return [
            new CmsHandshake($made['app']->database(), $made['clock'], $secret, 120),
            $made['clock'],
            $made['app'],
        ];
    };

    $stateOf = static function (?string $url): string {
        preg_match('/state=([^&]+)/', (string) $url, $m);

        return urldecode($m[1] ?? '');
    };

    $h->group('CMS handshake');

    $h->run('a captured ticket cannot be replayed under a fresh state', function (Harness $h) use ($handshakeApp, $ticketFor, $stateOf): void {
        [$handshake, $clock] = $handshakeApp($h);
        $adapter = new WordPress();

        // The attacker holds a validly signed ticket for a different, already used state, and
        // starts a sign-in of their own to get a pending state they control.
        $url = $handshake->start($adapter, 'https://site.example', $binding);
        $fresh = $stateOf($url);
        $captured = $ticketFor('an-old-state-from-a-browser-history', $clock->now());

        $h->assertNull($handshake->complete(
            $adapter,
            ['ticket' => $captured, 'state' => $fresh],
            (string) $binding
        ), 'The state must come from the signed ticket and match the query.');

        // The failed attempt did not use up the pending state.
        $h->assertNotNull($handshake->complete(
            $adapter,
            ['ticket' => $ticketFor($fresh, $clock->now()), 'state' => $fresh],
            (string) $binding
        ));
    });

    $h->run('a ticket with no state in its signed payload is refused', function (Harness $h) use ($handshakeApp, $ticketFor, $stateOf): void {
        [$handshake, $clock] = $handshakeApp($h);
        $adapter = new WordPress();
        $fresh = $stateOf($handshake->start($adapter, 'https://site.example', $binding));

        $h->assertNull($handshake->complete(
            $adapter,
            ['ticket' => $ticketFor('', $clock->now()), 'state' => $fresh],
            (string) $binding
        ));
    });

    $h->run('a sign-in only completes in the browser that started it', function (Harness $h) use ($handshakeApp, $ticketFor, $stateOf): void {
        [$handshake, $clock] = $handshakeApp($h);
        $adapter = new WordPress();

        $url = $handshake->start($adapter, 'https://site.example', $binding);
        $h->assertNotNull($binding);
        $h->assertTrue(strlen((string) $binding) >= 32, 'The binding must be a long random value.');
        $state = $stateOf($url);
        $query = ['ticket' => $ticketFor($state, $clock->now()), 'state' => $state];

        // The attacker's browser: no cookie, or a cookie from their own sign-in.
        $h->assertNull($handshake->complete($adapter, $query, ''));
        $h->assertNull($handshake->complete($adapter, $query, 'a-binding-from-some-other-browser'));

        // The real browser can still finish, because the wrong attempts did not use the state.
        $h->assertNotNull($handshake->complete($adapter, $query, (string) $binding));
    });

    $h->run('the state table holds neither the state nor the binding', function (Harness $h) use ($handshakeApp, $stateOf): void {
        [$handshake, , $app] = $handshakeApp($h);
        $url = $handshake->start(new WordPress(), 'https://site.example', $binding);
        $row = $app->database()->selectOne('SELECT state FROM cms_states');

        $h->assertNotNull($row);
        $h->assertNotSame($stateOf($url), $row['state']);
        $h->assertNotSame((string) $binding, $row['state']);
    });

    $h->group('Accounts');

    $identity = static fn (string $email = 'dev@example.test', string $uid = '5'): Identity => new Identity($uid, $email, 'Dev');

    $h->run('a CMS sign-in is refused for an address that was not approved', function (Harness $h) use ($identity): void {
        $made = $h->makeApp();
        $users = $made['app']->users();

        $h->assertNull($users->resolveCmsUser($identity()));
        $h->assertCount(0, $users->all());
        $h->assertThrows(static fn () => $users->upsertFromCms($identity()));
    });

    $h->run('a CMS identity never joins a local account', function (Harness $h) use ($identity): void {
        $made = $h->makeApp();
        $users = $made['app']->users();
        $users->createLocal('dev@example.test', 'a long enough passphrase', 'Dev', true);

        $h->assertNull($users->resolveCmsUser($identity()));

        $row = $users->findByEmail('dev@example.test');
        $h->assertSame('local', $row['source']);
        $h->assertNull($row['cms_user_id']);
    });

    $h->run('an invited address binds on first sign-in and is then pinned to that id', function (Harness $h) use ($identity): void {
        $made = $h->makeApp();
        $users = $made['app']->users();
        $invited = $users->inviteCms('Dev@Example.test');

        $h->assertSame($invited, $users->resolveCmsUser($identity('dev@example.test', '5')));
        $h->assertSame('5', $users->findById($invited)['cms_user_id']);
        $h->assertSame($invited, $users->resolveCmsUser($identity('dev@example.test', '5')));

        // Another user on the site with the same address but a different user id.
        $h->assertNull($users->resolveCmsUser($identity('dev@example.test', '99')));
        $h->assertNotNull($users->findById($invited)['last_login_at']);
    });

    $h->run('a CMS sign-in never creates an owner', function (Harness $h) use ($identity): void {
        $made = $h->makeApp();
        $hasher = new PasswordHasher();

        // Even with auto-creation on and an empty users table.
        $open = new UserStore($made['app']->database(), $hasher, $made['clock'], true);
        $id = $open->resolveCmsUser($identity());
        $h->assertNotNull($id);
        $h->assertSame(0, (int) $open->findById((int) $id)['is_owner']);

        $invitedFirst = $made['app']->users();
        $h->assertSame(0, (int) $invitedFirst->findById($invitedFirst->inviteCms('other@example.test'))['is_owner']);
    });

    $h->run('auto-creation is off unless asked for', function (Harness $h) use ($identity): void {
        $made = $h->makeApp();
        $h->assertNull($made['app']->users()->resolveCmsUser($identity()));
    });

    $h->group('Throttle');

    $fail = static function (LoginThrottle $t, string $email, string $ip, int $times): void {
        for ($i = 0; $i < $times; $i++) {
            $t->recordFailure($email, $ip);
        }
    };

    $h->run('five failures lock the email and address pair, not the account', function (Harness $h) use ($fail): void {
        $made = $h->makeApp();
        $users = $made['app']->users();
        $users->createLocal('owner@example.test', 'a long enough passphrase', 'Owner', true);
        $users->verifyPassword('owner@example.test', 'a long enough passphrase');
        $t = $made['app']->throttle();

        $fail($t, 'owner@example.test', '203.0.113.9', 5);

        $h->assertTrue($t->retryAfter('owner@example.test', '203.0.113.9') > 0);
        $h->assertSame(0, $t->retryAfter('owner@example.test', '198.51.100.4'), 'The owner at home is not locked out.');
        $h->assertSame(0, $t->retryAfter('someone@example.test', '203.0.113.9'));
    });

    $h->run('the pair lock ends after the window', function (Harness $h) use ($fail): void {
        $made = $h->makeApp();
        $t = $made['app']->throttle();
        $fail($t, 'a@example.test', '203.0.113.9', 5);
        $made['clock']->advance(901);

        $h->assertSame(0, $t->retryAfter('a@example.test', '203.0.113.9'));
    });

    $h->run('IPv6 addresses count by their /64', function (Harness $h) use ($fail): void {
        $made = $h->makeApp();
        $t = $made['app']->throttle();
        $fail($t, 'a@example.test', '2001:db8:1:2:aaaa::1', 3);
        $fail($t, 'a@example.test', '2001:db8:1:2:bbbb::2', 2);

        $h->assertTrue($t->retryAfter('a@example.test', '2001:db8:1:2:cccc::3') > 0);
        $h->assertSame(0, $t->retryAfter('a@example.test', '2001:db8:1:3::1'), 'A different /64 is a different key.');
        $h->assertSame('203.0.113.9', LoginThrottle::normaliseIp('::ffff:203.0.113.9'));
    });

    $h->run('the per-email ceiling locks only an account nobody has signed in to', function (Harness $h): void {
        $made = $h->makeApp();
        $users = $made['app']->users();
        $users->createLocal('used@example.test', 'a long enough passphrase', 'Used', true);
        $users->verifyPassword('used@example.test', 'a long enough passphrase');
        $users->createLocal('fresh@example.test', 'a long enough passphrase', 'Fresh');
        $t = $made['app']->throttle();

        // 100 failures from 100 different addresses, so no single pair reaches its limit.
        for ($i = 0; $i < 100; $i++) {
            $ip = '198.51.' . intdiv($i, 250) . '.' . ($i % 250 + 1);
            $t->recordFailure('fresh@example.test', $ip);
            $t->recordFailure('used@example.test', $ip);
        }

        $h->assertTrue($t->retryAfter('fresh@example.test', '192.0.2.1') > 0, 'An unused account locks.');
        $h->assertSame(0, $t->retryAfter('used@example.test', '192.0.2.1'), 'A used account is never locked from afar.');
    });

    $h->group('Sign-in ceilings');

    $pass = 'a long enough passphrase';

    /** @return array{0: array<string, mixed>, 1: \Closure} the app, and a sign-in request from an address */
    $claimed = static function (Harness $h) use ($pass): array {
        $made = $h->makeApp();
        $app = $made['app'];
        $kernel = new Kernel($app->config(), new DirectClient($app->handler()));
        $post = static function (string $path, array $json, string $ip = '203.0.113.9', array $headers = []) use ($kernel) {
            return $kernel->handle(new Request('POST', $path, [], ['content-type' => 'application/json'] + $headers, (string) json_encode($json), $json, $ip));
        };
        $code = $app->claim()->issue();
        $h->assertSame(200, $post('/auth/claim', ['code' => $code, 'email' => 'owner@example.test', 'password' => $pass])->status);

        return [$made, static fn (string $email, string $password, string $ip = '203.0.113.9') => $post('/auth/login', ['email' => $email, 'password' => $password], $ip)];
    };

    $h->run('one address is stopped after 30 wrong tries over any emails, before the password is looked at', function (Harness $h) use ($claimed, $pass): void {
        [$made, $signIn] = $claimed($h);

        for ($i = 0; $i < 29; $i++) {
            $h->assertSame(401, $signIn('guess' . $i . '@example.test', 'wrong')->status);
        }

        // A sign-in that works is not counted, and does not wipe the count either.
        $h->assertSame(200, $signIn('owner@example.test', $pass)->status);
        $h->assertSame(401, $signIn('guess29@example.test', 'wrong')->status);

        $stopped = $signIn('guess30@example.test', 'wrong');
        $h->assertSame(429, $stopped->status);
        $h->assertContains('Too many attempts. Try again in 15 minutes.', $stopped->body);
        $h->assertSame(429, $signIn('owner@example.test', $pass)->status, 'The password is not even checked.');
        $h->assertSame(200, $signIn('owner@example.test', $pass, '198.51.100.4')->status, 'The account is not locked: another address signs in.');

        $made['clock']->advance(901);
        $h->assertSame(200, $signIn('owner@example.test', $pass)->status);
    });

    $h->run('over the account ceiling, a used address and an unused one answer alike', function (Harness $h) use ($claimed, $pass): void {
        [$made, $signIn] = $claimed($h);
        $made['app']->users()->createLocal('fresh@example.test', $pass, 'Fresh');
        $throttle = $made['app']->throttle();

        for ($i = 0; $i < 100; $i++) {
            foreach (['owner@example.test', 'fresh@example.test', 'nobody@example.test'] as $email) {
                $throttle->recordFailure($email, '198.51.100.' . ($i + 1));
            }
        }

        foreach (['owner@example.test', 'fresh@example.test', 'nobody@example.test'] as $n => $email) {
            $h->assertSame(429, $signIn($email, 'wrong', '192.0.2.' . ($n + 1))->status, $email);
        }

        // The person who claimed the install has signed in: strangers cannot shut them out.
        $h->assertSame(200, $signIn('owner@example.test', $pass, '192.0.2.50')->status);
        $h->assertSame(429, $signIn('fresh@example.test', $pass, '192.0.2.51')->status, 'An unused account stays shut.');
    });

    $h->group('Claim');

    $h->run('wrong claim codes are counted per address', function (Harness $h): void {
        $made = $h->makeApp();
        $claim = $made['app']->claim();
        $claim->issue();

        for ($i = 0; $i < 5; $i++) {
            $h->assertFalse($claim->verify('WRONG-CODE', '203.0.113.9'));
        }

        $h->assertTrue($claim->lockedFor('203.0.113.9') > 0);
        $h->assertThrows(static fn () => $claim->verify('WRONG-CODE', '203.0.113.9'));

        // Another address is not shut out by the first one's failures.
        $h->assertSame(0, $claim->lockedFor('198.51.100.4'));
        $h->assertFalse($claim->verify('WRONG-CODE', '198.51.100.4'));
        $h->assertSame(0, $claim->lockedFor(), 'The global lock is not tripped by five wrong codes.');
    });

    $h->run('the right code works from an unlocked address and the global ceiling still holds', function (Harness $h): void {
        $made = $h->makeApp();
        $claim = $made['app']->claim();
        $code = $claim->issue();

        $h->assertTrue($claim->verify($code, '198.51.100.4'));

        $claim->issue();
        for ($i = 0; $i < Claim::MAX_ATTEMPTS_TOTAL; $i++) {
            // All within the day a code lives.
            $made['clock']->advance(800);
            $claim->verify('WRONG-CODE', '10.0.' . intdiv($i, 250) . '.' . ($i % 250 + 1));
        }

        $h->assertTrue($claim->lockedFor() > 0, 'After the global ceiling a new code is required.');
    });

    $h->run('a claim code works for a day and no longer, even the right one', function (Harness $h): void {
        $made = $h->makeApp();
        $claim = $made['app']->claim();
        $code = $claim->issue();
        $made['clock']->advance(Claim::LIFE_SECONDS);
        $h->assertTrue($claim->verify($code, '198.51.100.4'), 'To the last second.');
        $made['clock']->advance(1);
        $h->assertThrows(static fn () => $claim->verify($code, '198.51.100.4'), 'more than a day old');
        $h->assertTrue($claim->verify($claim->issue(), '198.51.100.4'), 'A fresh one works.');
    });

    $h->group('Password hashing and cookies');

    $h->run('clearing out old sessions removes the expired and the idle and keeps everyone else', function (Harness $h): void {
        $made = $h->makeApp();
        $app = $made['app'];
        $clock = $made['clock'];
        $store = new SessionStore($app->database(), $clock, str_repeat('b', 64), 3600, 86400);
        $person = static fn (string $email): int => $app->users()->createLocal($email, 'a long enough password 12', '', false);

        $idle = $store->create($person('idle@example.test'));
        $clock->advance(1800);
        $active = $store->create($person('active@example.test'));
        $clock->advance(1800 + 60);

        // An hour and a minute on: the first was last seen over an hour ago, the second half an
        // hour ago. Neither has reached the day-long absolute limit.
        $app->database()->execute('UPDATE sessions SET last_seen_at = ? WHERE id = (SELECT MAX(id) FROM sessions)', [$clock->now() - 1800]);

        $h->assertSame(1, $store->prune(), 'Only the idle one goes.');
        $h->assertNull($store->resolve($idle['token']));
        $h->assertNotNull($store->resolve($active['token']), 'A session in use survives a clear-out.');

        $clock->advance(86400);
        $h->assertSame(1, $store->prune(), 'And one past its absolute limit goes.');
    });

    $h->run('the dummy hash uses the same algorithm and options as a real hash', function (Harness $h): void {
        $hasher = new PasswordHasher();
        $hasher->verifyDummy('anything');

        $property = new ReflectionProperty(PasswordHasher::class, 'dummyHash');
        $dummy = (string) $property->getValue();

        $h->assertNotSame('', $dummy);
        $h->assertFalse($hasher->needsRehash($dummy), 'A real hash and the dummy must cost the same.');
        $h->assertSame(
            password_get_info($hasher->hash('x'))['algoName'],
            password_get_info($dummy)['algoName']
        );
    });

    $h->run('the Secure flag follows the argument, never the server variables', function (Harness $h): void {
        $store = (new \ReflectionClass(SessionStore::class))->newInstanceWithoutConstructor();

        foreach (['on', 'off', ''] as $https) {
            $_SERVER['HTTPS'] = $https;
            $h->assertContains('; Secure', $store->cookieHeader('c', 't', '/ui', true, 2000000000));
            $h->assertNotContains('Secure', $store->cookieHeader('c', 't', '/ui', false, 2000000000));
        }

        unset($_SERVER['HTTPS']);
    });

    $h->group('WordPress mu-plugin');

    $runPlugin = static function (Harness $h, ?string $secretFile, string $abspath): string {
        $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
        $dir = $h->tempDir('wgl-mu');
        $script = $dir . '/run.php';
        $define = $secretFile === null
            ? ''
            : "define('WEBGENTIC_LOCAL_SECRET_FILE', " . var_export($secretFile, true) . ');';
        file_put_contents($script, '<?php '
            . "define('ABSPATH', " . var_export($abspath . '/', true) . ');' . $define
            . 'function add_action() {}'
            . 'function add_filter() {}'
            . 'function home_url() { return "https://site.example"; }'
            . 'function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }'
            . 'require ' . var_export($plugin, true) . ';'
            . '$c = wgl_bridge_config(); echo $c === null ? "REFUSED" : "OK:" . $c["secret"];');

        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
    };

    $secretBody = "<?php return ['secret' => '" . str_repeat('s', 40) . "', 'return_url' => 'https://site.example/ui/auth/cms/callback'];";

    $h->run('the plugin reads a secret kept outside the site and refuses one inside it', function (Harness $h) use ($runPlugin, $secretBody): void {
        $site = $h->tempDir('wgl-wp');
        $outside = $h->tempDir('wgl-etc');
        file_put_contents($outside . '/cms-secret.php', $secretBody);
        file_put_contents($site . '/webgentic-local-secret.php', $secretBody);

        $h->assertSame('OK:' . str_repeat('s', 40), $runPlugin($h, $outside . '/cms-secret.php', $site));
        $h->assertSame('REFUSED', $runPlugin($h, $site . '/webgentic-local-secret.php', $site), 'Inside ABSPATH.');
        $h->assertSame('REFUSED', $runPlugin($h, $site . '/../' . basename($site) . '/webgentic-local-secret.php', $site), 'Dot-dot does not escape the check.');
        $h->assertSame('REFUSED', $runPlugin($h, $outside . '/missing.php', $site), 'Missing file.');
    });

    $h->run('the plugin does not look for the secret next to itself', function (Harness $h): void {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php');

        $h->assertNotContains("__DIR__ . '/webgentic-local-secret.php'", $plugin);
        $h->assertContains('WEBGENTIC_LOCAL_SECRET_FILE', $plugin);
        $h->assertContains('/etc/webgentic-local/cms-secret.php', $plugin);
        $h->assertSame(0, preg_match('/\bmatch\s*\(|\?->|function\s*\([^)]*\)\s*:\s*static|private\s+(?:readonly\s+)?(?:string|int|array|bool)\s+\$/', $plugin), 'PHP 7.4 syntax only.');
    });

    $h->group('Browser rendering');

    $h->run('app.js shows invisible and bidirectional characters as visible tokens', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');

        $h->assertSame(1, preg_match('#// BEGIN visibleText(.*?)// END visibleText#s', $js, $m), 'The helper is marked.');
        $h->assertContains('bdi', $js);
        $h->assertContains("setAttribute('dir', 'ltr')", $js);
        $h->assertSame(0, preg_match('/\.innerHTML|insertAdjacentHTML|document\.write/', $js), 'Text only.');

        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        $h->assertContains('white-space: pre-wrap; overflow-wrap: anywhere;', $css);

        // Run the helper when Node is installed. The string checks above run without it.
        $probe = @shell_exec('node --version 2>&1');

        if (!is_string($probe) || !str_starts_with(trim($probe), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-js');
        file_put_contents($dir . '/t.js', $m[1] . "\n"
            . 'var input = "a\\u202Eb\\u200Bc\\u0007d\\u0085e\\tf\\ng\\u2066h\\uFEFFi\\u200Ej\\u2060k";'
            . 'process.stdout.write(visibleText(input));');
        $out = (string) shell_exec('node ' . escapeshellarg($dir . '/t.js'));

        $h->assertSame(
            "a\u{2039}U+202E\u{203A}b\u{2039}U+200B\u{203A}c\u{2039}U+0007\u{203A}d\u{2039}U+0085\u{203A}e\tf\ng"
            . "\u{2039}U+2066\u{203A}h\u{2039}U+FEFF\u{203A}i\u{2039}U+200E\u{203A}j\u{2039}U+2060\u{203A}k",
            $out
        );
    });
};
