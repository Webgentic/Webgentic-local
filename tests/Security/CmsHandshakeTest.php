<?php

declare(strict_types=1);

use Webgentic\Local\Auth\CmsHandshake;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Support\Random;

/**
 * Tests for CMS sign-in, where the site's own admin session vouches for a user. The owner must
 * approve the address first (see AuthHardeningTest.php).
 *
 * The tests run offline. The WordPress side is cms/wordpress-mu-plugin/, and these tests mint
 * tickets with the same algorithm it uses. That covers verification, expiry, replay and the
 * signature without a WordPress install. A live round trip needs a real site.
 */

return static function (Harness $h): void {
    $secret = str_repeat('c', 64);
    $now = 1763640000;

    /** @param array<string, mixed> $overrides */
    $mintTicket = static function (array $overrides, string $secret, int $now): string {
        return WordPress::mintTicket(array_replace([
            'state' => 'a-state-value-long-enough-to-pass',
            'uid' => '1',
            'login' => 'admin',
            'email' => 'admin@example.test',
            'name' => 'Site Administrator',
            'exp' => $now + 120,
            'iss' => 'wordpress',
        ], $overrides), $secret);
    };

    $h->run('a correctly signed ticket verifies', function (Harness $h) use ($mintTicket, $secret, $now): void {
        $ticket = $mintTicket([], $secret, $now);
        $identity = (new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120);

        $h->assertNotNull($identity);
        $h->assertSame('admin@example.test', $identity->email);
        $h->assertSame('1', $identity->cmsUserId);
        $h->assertSame('Site Administrator', $identity->displayName);
    });

    $h->run('a ticket signed with another secret is refused', function (Harness $h) use ($mintTicket, $secret, $now): void {
        $ticket = $mintTicket([], str_repeat('x', 64), $now);

        $h->assertNull((new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120));
    });

    $h->run('a tampered payload is refused', function (Harness $h) use ($mintTicket, $secret, $now): void {
        // Take a valid ticket for an editor and change the email to the owner's. The
        // signature covers the payload, so it no longer matches.
        $ticket = $mintTicket([], $secret, $now);
        [$payload, $signature] = explode('.', $ticket);

        $claims = json_decode(Random::base64UrlDecode($payload), true);
        $claims['email'] = 'attacker@example.test';
        $tampered = Random::base64Url((string) json_encode($claims)) . '.' . $signature;

        $h->assertNull((new WordPress())->verifyTicket(['ticket' => $tampered], $secret, $now, 120));
    });

    $h->run('an expired ticket is refused against OUR clock', function (Harness $h) use ($mintTicket, $secret, $now): void {
        // Expiry is checked against this server's clock, not the sender's. A WordPress site
        // whose clock is an hour fast would otherwise mint tickets that last an hour.
        $ticket = $mintTicket(['exp' => $now - 1], $secret, $now);

        $h->assertNull((new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120));
    });

    $h->run('a ticket claiming a long life is refused', function (Harness $h) use ($mintTicket, $secret, $now): void {
        // Without a maximum lifetime, someone holding the secret could mint a ticket that is
        // valid until 2099.
        $ticket = $mintTicket(['exp' => $now + 86400 * 365], $secret, $now);

        $h->assertNull((new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120));
    });

    $h->run('a ticket with no email or a bad one is refused', function (Harness $h) use ($mintTicket, $secret, $now): void {
        foreach (['', 'not-an-email', 'a@', '@b.c'] as $email) {
            $ticket = $mintTicket(['email' => $email], $secret, $now);
            $h->assertNull(
                (new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120),
                'Must refuse email: ' . $email
            );
        }
    });

    $h->run('a malformed ticket is refused rather than throwing', function (Harness $h) use ($secret, $now): void {
        // This field holds untrusted input, so any malformed value must give a plain null and
        // not an exception for the HTTP layer to catch.
        foreach (
            [
                '',
                'no-dot',
                'too.many.dots',
                '.',
                'notbase64!!.notbase64!!',
                Random::base64Url('not json') . '.' . Random::base64Url('sig'),
            ] as $ticket
        ) {
            $h->assertNull(
                (new WordPress())->verifyTicket(['ticket' => $ticket], $secret, $now, 120),
                'Must refuse: ' . $ticket
            );
        }
    });

    $h->run('an empty secret refuses everything', function (Harness $h) use ($mintTicket, $now): void {
        // A config with no shared secret means the CMS route is off. It must not accept a
        // ticket signed with an empty string.
        $ticket = $mintTicket([], '', $now);

        $h->assertNull((new WordPress())->verifyTicket(['ticket' => $ticket], '', $now, 120));
    });

    $h->run('the state is single use', function (Harness $h) use ($mintTicket, $secret): void {
        // A state works once. A second use of the same ticket is a replay.
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        /** @var \Webgentic\Local\Tests\FrozenClock $clock */
        $clock = $made['clock'];

        $handshake = new CmsHandshake($app->database(), $clock, $secret, 120);
        $adapter = new WordPress();

        $url = $handshake->start($adapter, 'https://site.example', $binding);
        $h->assertNotNull($url);
        $h->assertContains('admin-post.php?action=wgl_signin&state=', (string) $url);

        preg_match('/state=([^&]+)/', (string) $url, $m);
        $state = urldecode($m[1]);

        $ticket = $mintTicket(['state' => $state, 'exp' => $clock->now() + 120], $secret, $clock->now());
        $query = ['ticket' => $ticket, 'state' => $state];

        $first = $handshake->complete($adapter, $query, (string) $binding);
        $h->assertNotNull($first, 'The first use must succeed.');

        $second = $handshake->complete($adapter, $query, (string) $binding);
        $h->assertNull($second, 'THE REPLAY must be refused.');
    });

    $h->run('a ticket with a state we never issued is refused', function (Harness $h) use ($mintTicket, $secret): void {
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        /** @var \Webgentic\Local\Tests\FrozenClock $clock */
        $clock = $made['clock'];

        $handshake = new CmsHandshake($app->database(), $clock, $secret, 120);
        $ticket = $mintTicket(
            ['state' => 'a-state-we-never-created-at-all', 'exp' => $clock->now() + 120],
            $secret,
            $clock->now()
        );

        $h->assertNull($handshake->complete(new WordPress(), [
            'ticket' => $ticket,
            'state' => 'a-state-we-never-created-at-all',
        ], 'any-binding'));
    });

    $h->run('a state that has gone stale is refused', function (Harness $h) use ($mintTicket, $secret): void {
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        /** @var \Webgentic\Local\Tests\FrozenClock $clock */
        $clock = $made['clock'];

        $handshake = new CmsHandshake($app->database(), $clock, $secret, 120);
        $adapter = new WordPress();
        $url = (string) $handshake->start($adapter, 'https://site.example', $binding);
        preg_match('/state=([^&]+)/', $url, $m);
        $state = urldecode($m[1]);

        // Ten minutes later. A sign-in that was started and left alone cannot be finished
        // later.
        $clock->advance(600);
        $ticket = $mintTicket(['state' => $state, 'exp' => $clock->now() + 120], $secret, $clock->now());

        $h->assertNull($handshake->complete($adapter, ['ticket' => $ticket, 'state' => $state], (string) $binding));
    });

    $h->run('the signature is checked BEFORE the state is consumed', function (Harness $h) use ($mintTicket, $secret): void {
        // Order matters. If the state were consumed first, an unsigned request naming
        // another user's pending state would stop that user finishing their sign-in.
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        /** @var \Webgentic\Local\Tests\FrozenClock $clock */
        $clock = $made['clock'];

        $handshake = new CmsHandshake($app->database(), $clock, $secret, 120);
        $adapter = new WordPress();
        $url = (string) $handshake->start($adapter, 'https://site.example', $binding);
        preg_match('/state=([^&]+)/', $url, $m);
        $state = urldecode($m[1]);

        // An attacker's attempt with a bad signature.
        $bad = $mintTicket(['state' => $state, 'exp' => $clock->now() + 120], str_repeat('z', 64), $clock->now());
        $h->assertNull($handshake->complete($adapter, ['ticket' => $bad, 'state' => $state], (string) $binding));

        // The real sign-in still completes.
        $good = $mintTicket(['state' => $state, 'exp' => $clock->now() + 120], $secret, $clock->now());
        $h->assertNotNull(
            $handshake->complete($adapter, ['ticket' => $good, 'state' => $state], (string) $binding),
            'A failed attempt must not consume the state.'
        );
    });

    $h->run('the mu-plugin signs nothing without a session and reads no redirect from the query', function (Harness $h): void {
        // Read the plugin as text, because both problems are things it must not contain. A
        // nopriv handler that signs would make a ticket with no session, and a return URL
        // taken from the query string would be an open redirect.
        $plugin = (string) file_get_contents(
            dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php'
        );

        // Match the registration call, not the bare word, because the plugin's comments mention
        // nopriv too. Nothing is signed without a session: WordPress's own authentication is the
        // gate. Three nopriv actions exist. One leads a signed-out person to the WordPress login
        // and does nothing else (checked below). One is the page-content endpoint, which the service
        // calls with no WordPress session; its gate is the shared secret, checked before anything
        // else (ContentPluginTest runs it). And one is the contact form, which any visitor may send:
        // it only mails the administrator, within its limits (ContactFormPluginTest runs it).
        preg_match_all('/add_action\s*\(\s*[\'"]admin_post_nopriv_([a-z_]+)/', $plugin, $nopriv);
        $h->assertSame(['wgl_signin', 'wgl_content', 'wgl_contact'], $nopriv[1], 'Only these are reachable with no session.');
        $h->assertContains("add_action('admin_post_nopriv_wgl_signin', 'wgl_bridge_signin_first')", $plugin);
        $first = substr($plugin, (int) strpos($plugin, 'function wgl_bridge_signin_first('));
        $first = substr($first, 0, (int) strpos($first, 'add_action('));
        preg_match_all('/\b([a-z_0-9]+)\s*\(/', substr($first, (int) strpos($first, '{')), $calls);
        $h->assertSame(
            [],
            array_values(array_diff($calls[1], ['if', 'isset', 'is_string', 'wp_unslash', 'admin_url', 'preg_match', 'add_query_arg', 'wp_safe_redirect', 'wp_login_url'])),
            'The signed-out handler only redirects to the WordPress login.'
        );
        $handler = substr($plugin, (int) strpos($plugin, 'function wgl_bridge_content_answer('));
        $signature = (int) strpos($handler, "hash_equals('sha256=' . hash_hmac('sha256', \$body, \$config['secret']), \$signature)");
        $h->assertTrue($signature > 0, 'The endpoint checks the signature with hash_equals.');
        $h->assertTrue($signature < (int) strpos($handler, 'json_decode('), 'The signature is checked before the body is even read.');
        $h->assertContains(
            "add_action('admin_post_wgl_signin'",
            $plugin,
            'The handler for somebody who is signed in is registered.'
        );
        $h->assertContains("current_user_can('manage_options')", $plugin);
        $h->assertContains('wp_safe_redirect', $plugin);

        // The redirect target comes from the config file, never from the request. A
        // `redirect_uri` parameter would be an open redirect, and it would send the
        // administrator's identity to whoever asked. The test lists every superglobal the
        // plugin reads, because the word `redirect_uri` also appears in its own comments.
        preg_match_all('/\$_(?:GET|POST|REQUEST|SERVER|COOKIE)\s*\[\s*[\'"]([^\'"]+)[\'"]/', $plugin, $m);
        $reads = array_values(array_unique(array_map(
            static fn (string $r): string => rtrim($r, ' '),
            $m[0]
        )));
        sort($reads);

        // Besides the sign-in's state and address, the plugin reads: the preview's token cookie
        // (hashed to find a folder, never used as a path) and the request method (a preview is for GET
        // only); the content endpoint's signature header; the number of a waiting picture, for somebody
        // signed in who may add pictures; whether the address asks for the REST API, so a preview leaves
        // it alone; the pass of our own browser, a time and a signature only the
        // service can make; the contact form's "sent" marker and the visitor's address, kept as a
        // salted hash for its limit; and the headers a proxy adds, only to see whether they name
        // somebody else, in which case visitors are counted together.
        $h->assertSame(
            ["\$_COOKIE['wgl_look'", "\$_COOKIE['wgl_preview'", "\$_GET['rest_route'", "\$_GET['state'", "\$_GET['wgl_contact'", "\$_GET['wgl_picture'", "\$_SERVER['HTTP_CF_CONNECTING_IP'", "\$_SERVER['HTTP_FORWARDED'", "\$_SERVER['HTTP_TRUE_CLIENT_IP'", "\$_SERVER['HTTP_X_FORWARDED_FOR'", "\$_SERVER['HTTP_X_REAL_IP'", "\$_SERVER['HTTP_X_WEBGENTIC_SIGNATURE'", "\$_SERVER['REMOTE_ADDR'", "\$_SERVER['REQUEST_METHOD'", "\$_SERVER['REQUEST_URI'"],
            $reads,
            'The plugin may read the state, the current URI and method, whether the REST API is asked for, the preview cookie, the pass of our own browser, a waiting picture\'s number, and the form\'s marker and sender address, and nothing else it names.'
        );
        // Only its presence matters: what it names is never used.
        $h->assertSame(substr_count($plugin, "\$_GET['rest_route']"), substr_count($plugin, "isset(\$_GET['rest_route'])"));
        // Handed on whole, a superglobal would be read where the list above cannot see it.
        // One is, on purpose: the contact form's own reader takes what a visitor sent.
        $h->assertSame(1, substr_count($plugin, "(\$_SERVER['REQUEST_METHOD'] ?? ''), \$_POST, \$from)"));
        $h->assertSame(0, preg_match('/\$_(?:GET|POST|FILES|REQUEST|SERVER|COOKIE)\b(?!\s*\[\s*[\'"])/', str_replace(', $_POST, $from)', '', $plugin)), 'Each read names what it reads.');
        // The return URL is compared with this site's own host, so a wrong value in the
        // config cannot send the identity to another server.
        $h->assertContains('strcasecmp($siteHost, $returnHost)', $plugin);
    });

    $h->run('an approved CMS identity signs in to an account with no password', function (Harness $h) use ($mintTicket, $secret): void {
        // A CMS-sourced row has no password hash, so a password sign-in against it must fail
        // in the same way as for an address that does not exist.
        $made = $h->makeApp();
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];

        $app->users()->inviteCms('admin@example.test');
        $id = $app->users()->upsertFromCms(
            new \Webgentic\Local\Cms\Identity('7', 'admin@example.test', 'Admin')
        );
        $user = $app->users()->findById($id);

        $h->assertNotNull($user);
        $h->assertSame('cms', $user['source']);
        $h->assertNull($user['password_hash']);
        $h->assertNull(
            $app->users()->verifyPassword('admin@example.test', 'anything at all'),
            'There is no local password to match.'
        );
    });

    $h->run('Magento offers no sign-in and says so by returning null', function (Harness $h): void {
        // Magento's admin is a separate application with its own session and permissions, so this
        // adapter offers no sign-in from it and returns null.
        $magento = new \Webgentic\Local\Cms\Magento2();

        $h->assertNull($magento->identityUrl('state', 'https://shop.example'));
        $h->assertNull($magento->verifyTicket(['ticket' => 'x'], 'secret', 1, 120));
    });

    $h->run('a person not signed in to WordPress is led to its login and back, and nothing else happens', function (Harness $h): void {
        // The plugin is run for real against a small stand-in, as in PreviewPluginTest.
        $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
        $stub = <<<'PHP'
        <?php
        define('ABSPATH', '/');
        $GLOBALS['hooks'] = [];
        function add_filter($n, $c, $p = 10, $a = 1) {}
        function add_action($n, $c, $p = 10, $a = 1) { $GLOBALS['hooks'][$n][] = $c; }
        function wp_unslash($v) { return $v; }
        function sanitize_text_field($v) { return trim(strip_tags($v)); }
        function admin_url($path = '') { return 'https://site.example.test/wp-admin/' . $path; }
        function wp_login_url($back = '') { return 'https://site.example.test/wp-login.php?redirect_to=' . rawurlencode($back); }
        function add_query_arg($key, $value, $url) { return $url . '&' . $key . '=' . $value; }
        function wp_safe_redirect($to) { echo $to; }
        require $argv[1];
        $_GET = json_decode((string) base64_decode($argv[2]), true);
        $_SERVER['REQUEST_URI'] = 'https://elsewhere.example/steal';
        foreach ($GLOBALS['hooks']['admin_post_nopriv_wgl_signin'] ?? [] as $hook) { $hook(); }
        PHP;
        $script = $h->tempDir('wgl-nopriv') . '/run.php';
        file_put_contents($script, $stub);

        $visit = static function (array $query) use ($script, $plugin): string {
            $process = proc_open(
                [PHP_BINARY, '-n', $script, $plugin, base64_encode((string) json_encode($query))],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($process);

            return $out;
        };

        $state = str_repeat('Ab3-_', 8);
        $login = 'https://site.example.test/wp-login.php?redirect_to=';
        $back = 'https://site.example.test/wp-admin/admin-post.php?action=wgl_signin';

        $h->assertSame(
            $login . rawurlencode($back . '&state=' . $state),
            $visit(['action' => 'wgl_signin', 'state' => $state, 'redirect_to' => 'https://elsewhere.example/'])
        );

        // Anything that is not the shape of our state is left behind.
        foreach ([[], ['state' => 'short'], ['state' => str_repeat('a', 30) . '&x=1'], ['state' => ['a']]] as $odd) {
            $h->assertSame($login . rawurlencode($back), $visit($odd));
        }
    });
};
