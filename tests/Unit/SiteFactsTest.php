<?php

declare(strict_types=1);

use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Skill\SiteFacts;
use Webgentic\Local\Tests\Harness;

/**
 * The facts an AI reads before it writes a security review: read from a made-up site folder and a
 * stand-in for the web. Each must be true, and none may carry a secret, a user name or an address
 * to write to.
 */

return static function (Harness $h): void {
    $secrets = ['Sup3r-DB-pass!', 'saltsaltsalt-0123456789', 'hunter2-inside-a-define', 'comment-secret-9981', 'root-db-user', 'env-secret-4471'];

    /** A small WordPress folder. $config is the middle of wp-config.php. */
    $wordpress = static function (Harness $h, string $config = "define('WP_DEBUG', false);\ndefine('DISALLOW_FILE_EDIT', true);"): string {
        $root = $h->tempDir('wgl-facts');
        $h->writeFile($root . '/wp-includes/version.php', "<?php\n\$wp_version = '6.8.1';\n");
        $h->writeFile($root . '/wp-config.php', "<?php\n// comment-secret-9981\ndefine('DB_USER', 'root-db-user');\ndefine('DB_PASSWORD', 'Sup3r-DB-pass!');\ndefine('AUTH_KEY', 'saltsaltsalt-0123456789');\n" . $config . "\nrequire_once ABSPATH . 'wp-settings.php';\n");
        $h->writeFile($root . '/wp-content/themes/house/style.css', "/*\nTheme Name: Guest House\nVersion: 1.4\n*/\n");
        $h->writeFile($root . '/wp-content/themes/house-child/style.css', "/*\nTheme Name: Guest House Child\nTemplate: house\nVersion: 0.2\n*/\n");

        foreach (
            [
            'woocommerce' => ['WooCommerce', '9.1.0', '6.8'],
            'wordpress-seo' => ['Yoast SEO', '23.0', '6.8'],
            'contact-form-7' => ['Contact Form 7', '5.9', '6.7'],
            'wp-super-cache' => ['WP Super Cache', '1.12', '6.8'],
            'elementor' => ['Elementor', '3.22', '6.8'],
            'old-gallery' => ['Old Gallery', '0.9', '5.2'],
            ] as $folder => [$name, $version, $tested]
        ) {
            $h->writeFile($root . "/wp-content/plugins/$folder/$folder.php", "<?php\n/**\n * Plugin Name: $name\n * Version: $version\n */\n");
            $h->writeFile($root . "/wp-content/plugins/$folder/readme.txt", "=== $name ===\nTested up to: $tested\n");
        }

        $h->writeFile($root . '/wp-content/mu-plugins/tidy.php', "<?php\n/* Plugin Name: Tidy Up */\n");
        $h->writeFile($root . '/wp-content/uploads/index.php', "<?php\n// Silence is golden.\n");

        return $root;
    };

    /**
     * The web. $routes: the address's path and query => [status, headers, body, extra]. Anything else
     * answers $otherwise. Every address asked is kept in $asked.
     */
    $web = static function (array $routes, array &$asked, array $otherwise = [404, [], 'Not found']): \Closure {
        return static function (string $url, string $agent) use ($routes, &$asked, $otherwise): array {
            $asked[] = $url;
            $parts = parse_url($url);
            $key = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $route = $routes[($parts['scheme'] ?? '') . ':' . $key] ?? $routes[$key] ?? $otherwise;

            return ['status' => $route[0], 'headers' => $route[1], 'body' => $route[2], 'ms' => 5] + ($route[3] ?? []) + ($route[0] === 0 ? ['error' => 'no answer'] : []);
        };
    };

    $facts = static function (string $root, string $site, ?\Closure $http, ?array $bridged = null, $adapter = null, int $most = SiteFacts::MAX_ENTRIES): SiteFacts {
        $bridge = $bridged === null ? null : new ContentBridge($site . 'wp-admin/admin-post.php?action=wgl_content', str_repeat('s', 40), static function () use ($bridged): array {
            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'facts' => $bridged])];
        });

        return new SiteFacts($root, $site, $adapter ?? new WordPress(), $http, $bridge, $most);
    };

    /** @return array<string, array{id: string, state: string, title: string, evidence: string}> */
    $byId = static function (Harness $h, array $list): array {
        $out = [];

        foreach ($list as $fact) {
            $h->assertSame(['id', 'state', 'title', 'evidence'], array_keys($fact));
            $h->assertTrue(in_array($fact['state'], ['ok', 'look', 'bad', 'unknown'], true), $fact['id'] . ' has a known state: ' . $fact['state']);
            $h->assertFalse(isset($out[$fact['id']]), $fact['id'] . ' is told once.');
            $h->assertNotContains("\u{2014}", $fact['title'] . $fact['evidence']);
            $h->assertNotContains("\u{2026}", $fact['title'] . $fact['evidence']);
            $out[$fact['id']] = $fact;
        }

        return $out;
    };

    $bridged = [
        'name' => 'The Harbour Guest House', 'tagline' => 'Rooms by the water, write to owner@harbour.example', 'language' => 'en_GB', 'languages' => ['en_GB', 'fr_FR'],
        'permalinks' => '/%postname%/', 'php' => '8.3.4', 'theme' => 'house-child', 'parent' => 'house',
        'active' => ['woocommerce/woocommerce.php', 'wordpress-seo/wordpress-seo.php', 'contact-form-7/contact-form-7.php', 'old-gallery/old-gallery.php'],
        'counts' => ['pages' => 7, 'posts' => 12, 'products' => 30],
        'menus' => [['name' => 'Main', 'location' => 'primary', 'items' => ['Home', 'Rooms', 'mail bob@harbour.example']]],
        'registration' => true, 'default_role' => 'administrator', 'comments' => true, 'admins' => 5,
        'updates' => ['checked' => time() - 3600, 'core' => ['6.8.3'], 'plugins' => [['file' => 'woocommerce/woocommerce.php', 'version' => '9.2.0']], 'themes' => []],
    ];

    $secure = ['Strict-Transport-Security: max-age=31536000', "Content-Security-Policy: default-src 'self'; frame-ancestors 'self'", 'X-Content-Type-Options: nosniff',
        'Referrer-Policy: strict-origin-when-cross-origin', 'Permissions-Policy: camera=()', 'Content-Type: text/html'];
    $good = [
        'https:/' => [200, $secure, '<html><title>Harbour</title></html>', ['cert_until' => time() + 80 * 86400 + 60]],
        'http:/' => [301, ['Location: https://harbour.example/'], ''],
        '/wp-login.php' => [200, [], '<form id="loginform"><input name="log"></form>'],
    ];

    $h->run('site facts: WordPress, its theme and parent, plugins with what is active, and what the bridge says', function (Harness $h) use ($wordpress, $facts, $web, $bridged, $good): void {
        $asked = [];
        $site = $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked), $bridged)->site();

        $h->assertSame(['id' => 'wordpress', 'name' => 'WordPress', 'version' => '6.8.1'], $site['platform']);
        $h->assertSame('8.3.4', $site['php']);
        $h->assertSame('Guest House Child', $site['theme']['name']);
        $h->assertSame('Guest House', $site['theme']['parent']['name']);
        $h->assertSame('1.4', $site['theme']['parent']['version']);
        $h->assertTrue(preg_match('/^\d{4}-\d\d-\d\d$/', (string) $site['theme']['changed']) === 1);
        $plugins = array_column($site['plugins'], null, 'file');
        $h->assertCount(7, $plugins);
        $h->assertSame(['9.1.0', true], [$plugins['woocommerce/woocommerce.php']['version'], $plugins['woocommerce/woocommerce.php']['active']]);
        $h->assertSame(false, $plugins['elementor/elementor.php']['active']);
        $h->assertSame([true, true], [$plugins['tidy.php']['active'], $plugins['tidy.php']['must_use']], 'A must-use plugin is always on.');
        $h->assertSame('WooCommerce', $site['shop']);
        $h->assertSame(['Contact Form 7'], $site['forms']);
        $h->assertSame(['Yoast SEO'], $site['seo']);
        $h->assertSame([], $site['cache'], 'Installed and off is not in use.');
        $h->assertSame([], $site['builder']);
        $h->assertSame(['pages' => 7, 'posts' => 12, 'products' => 30], $site['counts']);
        $h->assertSame(['en_GB', 'fr_FR'], $site['languages']);
        $h->assertSame(['Home', 'Rooms', 'mail [email address]'], $site['menus'][0]['items']);
        $h->assertNotContains('@harbour', (string) json_encode($site));
    });

    $h->run('site facts: no menu found is not the same as no menu, and waiting updates are told though the check was partial', function (Harness $h) use ($wordpress, $facts, $web, $byId, $bridged, $good): void {
        $asked = [];
        $partial = ['menus' => [], 'updates' => ['checked' => 0, 'core' => [], 'plugins' => [['file' => 'woocommerce/woocommerce.php', 'version' => '9.2.0']], 'themes' => []]] + $bridged;
        $read = $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked), $partial);

        $h->assertNull($read->site()['menus']);
        $fact = $byId($h, $read->security())['updates-waiting'];
        $h->assertSame('look', $fact['state']);
        $h->assertContains('WooCommerce 9.2.0', $fact['evidence']);
    });

    $h->run('site facts: without the bridge, what is active is not known, and says so', function (Harness $h) use ($wordpress, $facts, $web, $good): void {
        $asked = [];
        $site = $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked))->site();

        $h->assertNull($site['theme']);
        $h->assertCount(2, $site['themes']);
        $h->assertNull(array_column($site['plugins'], 'active', 'file')['woocommerce/woocommerce.php']);
        $h->assertNull($site['counts']['pages']);
        $h->assertNull($site['menus']);
        $h->assertNull($site['shop'], 'A shop that may be switched off is not stated.');
        $h->assertTrue($site['notes'] !== []);
    });

    $h->run('site facts: a plain PHP site and one that reports its PHP version', function (Harness $h) use ($facts, $web): void {
        $root = $h->tempDir('wgl-facts-php');
        $h->writeFile($root . '/index.php', '<?php echo 1;');
        $asked = [];
        $read = $facts($root, 'https://plain.example/', $web(['/' => [200, ['X-Powered-By: PHP/8.1.27'], '<html></html>']], $asked), null, new PlainPhp());
        $site = $read->site();

        $h->assertSame(null, $site['platform']['version']);
        $h->assertSame('8.1.27', $site['php']);
        $h->assertSame([], $site['plugins']);
        $ids = array_column($read->security(), 'id');
        $h->assertFalse(in_array('xmlrpc', $ids, true) || in_array('debug-display', $ids, true), 'Nothing about WordPress on a site that is not WordPress.');
    });

    $h->run('security facts: wp-config.php gives up five names as true or false and never another word', function (Harness $h) use ($wordpress, $facts, $web, $byId, $bridged, $good, $secrets): void {
        $root = $wordpress($h, "define('WP_DEBUG', true);\ndefine( \"WP_DEBUG_DISPLAY\" , 'hunter2-inside-a-define' );\ndefine('WP_DEBUG_LOG', '/tmp/hunter2-inside-a-define.log');\ndefine('FORCE_SSL_ADMIN', TRUE);");
        $h->writeFile($root . '/.env', "API_KEY=env-secret-4471\n");
        $asked = [];
        $routes = $good + ['/.env' => [200, [], "API_KEY=env-secret-4471\n"], '/wp-content/debug.log' => [200, [], '[01-Jan-2026] PHP Notice: env-secret-4471 bob@harbour.example'],
            '/wp-json/wp/v2/users' => [200, ['Content-Type: application/json'], '[{"id":1,"name":"Robert Owner","slug":"rowner"},{"id":2,"name":"Editor Ed","slug":"ed"}]']];
        $read = $facts($root, 'https://harbour.example/', $web($routes, $asked), $bridged);
        $all = (string) json_encode([$read->site(), $read->security()], JSON_UNESCAPED_SLASHES);

        foreach (array_merge($secrets, ['Robert Owner', 'rowner', 'Editor Ed', '@harbour', 'DB_PASSWORD', 'AUTH_KEY', 'define(']) as $word) {
            $h->assertNotContains($word, $all);
        }

        $got = $byId($h, $read->security());
        $h->assertSame('unknown', $got['debug-display']['state'], 'A value that is not plainly true or false is not guessed.');
        $h->assertSame('look', $got['file-editor']['state']);
        $h->assertSame('ok', $got['admin-https']['state']);
        $h->assertSame('look', $got['user-list']['state']);
        $h->assertContains('2 users', $got['user-list']['evidence']);
        $h->assertSame('bad', $got['env-served']['state']);
        $h->assertSame('bad', $got['debug-log-served']['state']);
    });

    $h->run('security facts: debug on and shown is bad, off is ok, no wp-config.php is unknown', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $state = static function (string $root) use ($h, $facts, $web, $byId, $good, &$asked): string {
            return $byId($h, $facts($root, 'https://harbour.example/', $web($good, $asked))->security())['debug-display']['state'];
        };

        $h->assertSame('bad', $state($wordpress($h, "define('WP_DEBUG', true);")));
        $h->assertSame('look', $state($wordpress($h, "define('WP_DEBUG', true);\ndefine('WP_DEBUG_DISPLAY', false);")));
        $h->assertSame('ok', $state($wordpress($h, "define('WP_DEBUG', false);")));
        $h->assertSame('ok', $state($wordpress($h, '')), 'WordPress leaves it off.');
        $gone = $wordpress($h);
        unlink($gone . '/wp-config.php');
        $h->assertSame('unknown', $state($gone));
    });

    $h->run('security facts: what lies in the website folder', function (Harness $h) use ($wordpress, $facts, $web, $byId, $bridged, $good): void {
        $asked = [];
        $tidy = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked))->security());

        foreach (['uploads-php', 'database-dumps', 'backup-archives', 'config-copies', 'env-file', 'git-folder'] as $id) {
            $h->assertSame('ok', $tidy[$id]['state'], $id . ': ' . $tidy[$id]['evidence']);
        }

        $h->assertSame('unknown', $tidy['updates-waiting']['state']);
        $h->assertSame('look', $tidy['plugins-untested']['state']);
        $h->assertTrue(array_search('git-served', array_keys($tidy), true) !== false);
        $h->assertContains('Old Gallery', $tidy['plugins-untested']['evidence']);

        $root = $wordpress($h);
        $h->writeFile($root . '/wp-content/uploads/2026/shell.php', '<?php system($_GET["c"]);');
        $h->writeFile($root . '/backup-2026.sql', 'INSERT INTO wp_users');
        $h->writeFile($root . '/wp-content/uploads/site-backup-k3j9x2m8q4w7.zip', 'PK');
        $h->writeFile($root . '/wp-config.php.bak', '<?php');
        $h->writeFile($root . '/.env', 'A=1');
        $h->writeFile($root . '/.git/HEAD', "ref: refs/heads/main\n");
        $read = $facts($root, 'https://harbour.example/', $web($good, $asked), $bridged);
        $got = $byId($h, $read->security());

        foreach (
            ['uploads-php' => 'bad', 'database-dumps' => 'bad', 'backup-archives' => 'bad', 'config-copies' => 'bad', 'env-file' => 'look', 'git-folder' => 'look',
            'updates-waiting' => 'bad', 'registration' => 'bad', 'administrators' => 'look', 'comments' => 'look'] as $id => $state
        ) {
            $h->assertSame($state, $got[$id]['state'], $id . ': ' . $got[$id]['evidence']);
        }

        $h->assertContains('wp-content/uploads/2026/shell.php', $got['uploads-php']['evidence']);
        $h->assertNotContains('k3j9x2m8q4w7', $got['backup-archives']['evidence'], 'A backup\'s hard to guess name is not written out.');
        $h->assertContains('WooCommerce 9.2.0', $got['updates-waiting']['evidence']);
        $h->assertNotContains($root, (string) json_encode($got, JSON_UNESCAPED_SLASHES), 'Paths are from the website folder.');
    });

    $h->run('security facts: a folder walk stops at its cap and says so, and finding nothing by then is not ok', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked), null, null, 5)->security());

        $h->assertSame('unknown', $got['database-dumps']['state']);
        $h->assertContains('stopped after 5 files and folders', $got['database-dumps']['evidence']);
    });

    $h->run('security facts: from outside, a well kept site', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked))->security());

        foreach (
            ['https', 'https-redirect', 'certificate', 'header-hsts', 'header-csp', 'header-nosniff', 'header-frame', 'header-referrer', 'header-permissions',
            'cookies', 'version-disclosure', 'uploads-listing', 'user-list', 'xmlrpc', 'readme-file', 'debug-log-served', 'env-served', 'git-served'] as $id
        ) {
            $h->assertSame('ok', $got[$id]['state'], $id . ': ' . $got[$id]['evidence']);
        }

        $h->assertContains('80 days', $got['certificate']['evidence']);
        $h->assertSame('.git over the web', $got['git-served']['title'], 'A title names the subject, so that it is true beside any state.');
        $h->assertSame('unknown', $got['login-limit']['state']);
        $h->assertTrue(count($asked) <= 20, count($asked) . ' requests');

        foreach ($asked as $url) {
            $h->assertSame('harbour.example', parse_url($url, PHP_URL_HOST));
        }
    });

    $h->run('security facts: from outside, a careless site', function (Harness $h) use ($wordpress, $facts, $web, $byId): void {
        $asked = [];
        $routes = [
            '/' => [200, ['Server: Apache/2.4.58', 'X-Powered-By: PHP/8.0.1', 'Set-Cookie: shop_session=abcdef123456; path=/', 'Set-Cookie: wp-cart=1; Secure; HttpOnly'],
                '<html><meta name="generator" content="WordPress 6.8.1"></html>'],
            '/wp-content/uploads/' => [200, [], '<html><head><title>Index of /wp-content/uploads</title></head></html>'],
            '/wp-json/wp/v2/users' => [404, [], 'Not found'],
            '/?rest_route=/wp/v2/users' => [200, [], '[{"id":1,"name":"Robert Owner","slug":"rowner"}]'],
            '/xmlrpc.php' => [405, [], 'XML-RPC server accepts POST requests only.'],
            '/readme.html' => [200, [], '<title>WordPress &#8250; ReadMe</title>'],
            '/.git/HEAD' => [200, [], "ref: refs/heads/main\n"],
        ];
        $got = $byId($h, $facts($wordpress($h), 'http://harbour.example/', $web($routes, $asked))->security());

        foreach (
            ['https' => 'bad', 'https-redirect' => 'bad', 'certificate' => 'unknown', 'header-csp' => 'look', 'header-nosniff' => 'look', 'header-frame' => 'look',
            'header-referrer' => 'look', 'header-permissions' => 'look', 'cookies' => 'look', 'version-disclosure' => 'look', 'uploads-listing' => 'bad',
            'user-list' => 'look', 'xmlrpc' => 'look', 'readme-file' => 'look', 'git-served' => 'bad', 'env-served' => 'ok'] as $id => $state
        ) {
            $h->assertSame($state, $got[$id]['state'], $id . ': ' . $got[$id]['evidence']);
        }

        $h->assertContains('shop_session', $got['cookies']['evidence']);
        $h->assertNotContains('abcdef123456', $got['cookies']['evidence'], 'A cookie\'s value is never kept.');
        $h->assertContains('Apache/2.4.58', $got['version-disclosure']['evidence']);
    });

    $h->run('security facts: a certificate near its end, past it, or one a browser refuses', function (Harness $h) use ($wordpress, $facts, $web, $byId, $secure): void {
        $root = $wordpress($h);
        $asked = [];
        $state = static function (array $home) use ($h, $root, $facts, $web, $byId, &$asked): array {
            return $byId($h, $facts($root, 'https://harbour.example/', $web(['https:/' => $home], $asked))->security());
        };

        $h->assertSame('look', $state([200, $secure, 'x', ['cert_until' => time() + 20 * 86400]])['certificate']['state']);
        $h->assertSame('bad', $state([200, $secure, 'x', ['cert_until' => time() + 5 * 86400]])['certificate']['state']);
        $h->assertSame('bad', $state([200, $secure, 'x', ['cert_until' => time() - 86400]])['certificate']['state']);
        $refused = $state([0, [], '', ['cert_until' => time() + 80 * 86400, 'error' => 'no secure connection could be made, so look at the certificate']]);
        $h->assertSame('bad', $refused['certificate']['state']);
        $h->assertSame('unknown', $refused['header-hsts']['state']);
    });

    $h->run('security facts: a site that answers 200 to anything is not full of holes', function (Harness $h) use ($wordpress, $facts, $web, $byId): void {
        $asked = [];
        $soft = [200, ['Content-Type: text/html'], '<html><title>Sorry, not found</title><p>WordPress error. ref: none. Index of rooms.</p></html>'];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web([], $asked, $soft))->security());

        foreach (['uploads-listing', 'user-list', 'xmlrpc', 'readme-file', 'debug-log-served', 'env-served', 'git-served'] as $id) {
            $h->assertSame('ok', $got[$id]['state'], $id . ': ' . $got[$id]['evidence']);
        }
    });

    $h->run('security facts: a site that does not answer is unknown, never ok, and is not asked on and on', function (Harness $h) use ($wordpress, $facts, $web, $byId): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web([], $asked, [0, [], '']))->security());

        foreach (['https', 'https-redirect', 'certificate', 'header-hsts', 'header-csp', 'cookies', 'version-disclosure', 'uploads-listing', 'user-list', 'xmlrpc', 'readme-file', 'debug-log-served', 'env-served', 'git-served', 'login-limit'] as $id) {
            $h->assertSame('unknown', $got[$id]['state'], $id . ': ' . $got[$id]['evidence']);
        }

        $h->assertTrue(count($asked) <= 3, count($asked) . ' requests');
    });

    $h->run('security facts: one probe that times out or is refused is unknown', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web($good + ['/.env' => [0, [], ''], '/readme.html' => [503, [], 'busy']], $asked))->security());

        $h->assertSame('unknown', $got['env-served']['state']);
        $h->assertSame('unknown', $got['readme-file']['state']);
        $h->assertSame('ok', $got['git-served']['state']);
    });

    $h->run('security facts: the gravest addresses are asked first, in case the time runs out', function (Harness $h) use ($wordpress, $facts, $web, $good): void {
        $asked = [];
        $facts($wordpress($h), 'https://harbour.example/', $web($good, $asked))->security();
        $at = static fn (string $end): int => (int) array_key_first(array_filter($asked, static fn (string $url): bool => str_ends_with($url, $end)));

        foreach (['/.env', '/.git/HEAD', '/wp-content/debug.log'] as $grave) {
            $h->assertTrue($at($grave) > 0 && $at($grave) < $at('/readme.html') && $at($grave) < $at('/xmlrpc.php'), $grave);
        }
    });

    $h->run('security facts: addresses refused like any made-up one, or redirected for ever, are unknown', function (Harness $h) use ($wordpress, $facts, $web, $byId, $secure): void {
        foreach ([[403, [], 'blocked'], [302, ['Location: /round'], '']] as $otherwise) {
            $asked = [];
            $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web(['https:/' => [200, $secure, 'x']], $asked, $otherwise))->security());

            foreach (['uploads-listing', 'user-list', 'xmlrpc', 'readme-file', 'debug-log-served', 'env-served', 'git-served'] as $id) {
                $h->assertSame('unknown', $got[$id]['state'], $otherwise[0] . ' ' . $id . ': ' . $got[$id]['evidence']);
            }

            $h->assertTrue(count($asked) <= 20, count($asked) . ' requests');
        }
    });

    $h->run('security facts: an http address that sends visitors to https has its certificate read', function (Harness $h) use ($wordpress, $facts, $web, $byId, $secure): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'http://harbour.example/', $web([
            'http:/' => [301, ['Location: https://harbour.example/'], ''],
            'https:/' => [200, $secure, 'x', ['cert_until' => time() + 5 * 86400 + 60]],
        ], $asked))->security());

        $h->assertSame(['ok', 'ok', 'bad'], [$got['https']['state'], $got['https-redirect']['state'], $got['certificate']['state']]);
    });

    $h->run('security facts: a served .env with small-letter keys is still a served .env', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web($good + ['/.env' => [200, [], "# local\nexport db_password = env-secret-4471\n"]], $asked))->security());

        $h->assertSame('bad', $got['env-served']['state']);
        $h->assertNotContains('env-secret-4471', $got['env-served']['evidence']);
    });

    $h->run('security facts: a setting of wp-config.php that may not run is unknown, and a guard of its own name is not a condition', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $read = static function (string $config) use ($h, $wordpress, $facts, $web, $byId, $good, &$asked): array {
            $got = $byId($h, $facts($wordpress($h, $config), 'https://harbour.example/', $web($good, $asked))->security());

            return [$got['debug-display']['state'], $got['file-editor']['state']];
        };
        $off = "define('WP_DEBUG', false);\ndefine('DISALLOW_FILE_EDIT', true);";

        foreach (
            [
            "if (PHP_SAPI === 'cli') {\n$off\n}",
            "if (getenv('X')) define('WP_DEBUG', false);\nif (getenv('X')) {} else define('DISALLOW_FILE_EDIT', true);",
            "if (getenv('X')):\n$off\nendif;",
            "include 'local.php';\nif (!defined('WP_DEBUG')) define('WP_DEBUG', false);\ndefine('DISALLOW_FILE_EDIT', true);",
            ] as $config
        ) {
            $h->assertSame(['unknown', 'unknown'], $read($config), $config);
        }

        foreach (
            [
            "if (!defined('WP_DEBUG')) {\n    define('WP_DEBUG', false);\n}\ndefined('DISALLOW_FILE_EDIT') || define('DISALLOW_FILE_EDIT', true);",
            "\$x = \"a {\$table_prefix} b\";\nif ( ! defined( 'WP_DEBUG' ) ) define( 'WP_DEBUG', false );\n@define('DISALLOW_FILE_EDIT', true);",
            "$off\ninclude 'local.php';",
            ] as $config
        ) {
            $h->assertSame(['ok', 'ok'], $read($config), $config);
        }

        $h->assertSame('unknown', $read("ini_set('display_errors', '1');\n$off")[0]);
        $h->assertSame('ok', $read("@ini_set('display_errors', 0);\n$off")[0]);
    });

    $h->run('security facts: a log setting that is not plainly true is not said to be on', function (Harness $h) use ($wordpress, $facts, $web, $byId, $good): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h, "define('WP_DEBUG', true);\ndefine('WP_DEBUG_LOG', getenv('L'));"), 'https://harbour.example/', $web($good, $asked))->security());

        $h->assertSame('unknown', $got['debug-log']['state']);
        $h->assertNotContains('WP_DEBUG_LOG are on', $got['debug-log']['evidence']);
    });

    $h->run('security facts: a home page that was never read is not called https, and a folder that cannot be listed holds nothing to be ok about', function (Harness $h) use ($wordpress, $facts, $web, $byId): void {
        $asked = [];
        $away = [301, ['Location: http://other.example/'], ''];

        foreach (['https://harbour.example/', 'http://harbour.example/'] as $address) {
            $got = $byId($h, $facts($wordpress($h), $address, $web([], $asked, $away))->security());
            $h->assertSame(['unknown', 'unknown'], [$got['https']['state'], $got['https-redirect']['state'] === 'bad' ? 'bad' : 'unknown'], $address);
        }

        $got = $byId($h, $facts($h->tempDir('wgl-facts-gone') . '/nothing', 'https://harbour.example/', $web([], $asked))->security());
        $h->assertSame(['unknown', 'unknown'], [$got['env-file']['state'], $got['git-folder']['state']]);
    });

    $h->run('site facts: an address to write to in a file or folder name does not come out', function (Harness $h) use ($wordpress, $facts, $web, $bridged, $good): void {
        $root = $wordpress($h);
        $h->writeFile($root . '/wp-content/plugins/john.smith@example.com.php', "<?php\n/* Plugin Name: Mine */\n");
        $h->writeFile($root . '/wp-content/themes/jane@example.org/style.css', "/*\nTheme Name: Hers\n*/\n");
        $asked = [];
        $read = $facts($root, 'https://harbour.example/', $web($good, $asked), ['theme' => 'jane@example.org', 'parent' => 'jane@example.org'] + $bridged);
        $all = (string) json_encode([$read->site(), $read->security()]);

        $h->assertNotContains('@example', $all);
        $h->assertSame('Hers', $read->site()['theme']['name'], 'The theme is still found by its real folder.');
    });

    $h->run('security facts: a redirect to another website is not followed', function (Harness $h) use ($wordpress, $facts, $web, $byId): void {
        $asked = [];
        $got = $byId($h, $facts($wordpress($h), 'https://harbour.example/', $web([], $asked, [302, ['Location: https://elsewhere.example/'], '']))->security());

        foreach ($asked as $url) {
            $h->assertNotContains('elsewhere.example', $url);
        }

        $h->assertSame('unknown', $got['header-csp']['state']);
        $h->assertSame('unknown', $got['env-served']['state']);
    });
};
