<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The WordPress plugin's preview hook, run for real against a small stand-in for WordPress in a
 * separate PHP process (the plugin defines global functions, which must not leak into the
 * suite). The hook may swap the theme only for a signed-in administrator, on a front-end GET,
 * with a cookie that names an unexpired copy. Every other request sees the live theme.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';

    $scenario = static function (Harness $h, array $options) use ($plugin): array {
        $dir = $h->tempDir('wgl-wp-preview');
        $site = $dir . '/site';
        $root = $dir . '/preview';
        @mkdir($site, 0755, true);
        @mkdir($root, 0750, true);
        $token = $options['token'] ?? str_repeat('ab', 32);
        $folder = $root . '/' . hash('sha256', $options['folder_token'] ?? $token);
        @mkdir($folder . '/themes/demo', 0750, true);
        file_put_contents($folder . '/themes/demo/style.css', "/* Theme Name: Demo */\n");
        file_put_contents($folder . '/manifest.json', json_encode([
            'change' => 7,
            'expires' => $options['expires'] ?? time() + 600,
            'themes' => ['demo'],
        ] + (isset($options['pages']) ? ['pages' => array_keys($options['pages'])] : [])));

        foreach ($options['pages'] ?? [] as $id => $fields) {
            file_put_contents($folder . '/page-' . $id . '.json', json_encode($fields));
        }

        $secret = $dir . '/cms-secret.php';
        file_put_contents($secret, '<?php return ' . var_export([
            'secret' => str_repeat('s', 40),
            'return_url' => 'https://agent.example.test/auth/cms/callback',
            'preview_root' => $root,
        ] + (isset($options['own_git']) ? ['own_git' => $site . '/.git'] : []), true) . ';');
        @mkdir($site . '/wp-content/plugins/theirs', 0755, true);

        if (isset($options['own_git'])) {
            mkdir($site . '/.git');
        }

        if (isset($options['other'])) {
            mkdir($dir . '/' . $options['other'], 0755, true);
        }

        if (isset($options['other_file'])) {
            file_put_contents($dir . '/' . $options['other_file'], 'gitdir: elsewhere');
        }

        $stub = <<<'PHP'
        <?php
        $o = json_decode((string) file_get_contents($argv[1]), true);
        define('ABSPATH', $o['site'] . '/');
        define('WEBGENTIC_LOCAL_SECRET_FILE', $o['secret']);
        $_COOKIE = $o['cookie'] === null ? [] : ['wgl_preview' => $o['cookie']];
        $_SERVER['REQUEST_METHOD'] = $o['method'];
        $_SERVER['REQUEST_URI'] = '/';
        $_GET = $o['get'];
        $GLOBALS['filters'] = [];
        $GLOBALS['dirs'] = [];
        function add_filter($name, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$name][] = $callback; }
        function add_action($name, $callback, $priority = 10, $args = 1) { $GLOBALS['filters'][$name][] = $callback; }
        function is_admin() { return $GLOBALS['o']['admin_area']; }
        function wp_doing_ajax() { return false; }
        function wp_doing_cron() { return false; }
        function is_user_logged_in() { return $GLOBALS['o']['logged_in']; }
        function current_user_can($cap) { return $GLOBALS['o']['administrator'] && $cap === 'manage_options'; }
        function get_option($name) { return ['stylesheet' => 'demo', 'template' => 'demo'][$name] ?? false; }
        function get_theme_root_uri($which = '') { return 'https://site.example.test/wp-content/themes'; }
        function register_theme_directory($dir) { $GLOBALS['dirs'][] = $dir; return true; }
        function content_url($path = '') { return 'https://site.example.test/wp-content/' . $path; }
        function wp_suspend_cache_addition($on) { $GLOBALS['suspended'] = $on; }
        function nocache_headers() {}
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function home_url($path = '') { return 'https://site.example.test' . $path; }
        $GLOBALS['o'] = $o;
        require $o['plugin'];
        wgl_bridge_preview_setup();
        $root = isset($GLOBALS['filters']['pre_option_stylesheet_root']) ? ($GLOBALS['filters']['pre_option_stylesheet_root'][0])() : null;
        $uri = isset($GLOBALS['filters']['theme_root_uri']) ? ($GLOBALS['filters']['theme_root_uri'][0])('x', '', 'demo') : null;
        $posts = [(object) ['ID' => 12, 'post_type' => 'page', 'post_title' => 'Old', 'post_content' => 'Old words'], (object) ['ID' => 13, 'post_type' => 'page', 'post_title' => 'Other', 'post_content' => 'Other words'], (object) ['ID' => 14, 'post_type' => 'shop_order', 'post_title' => 'Order', 'post_content' => 'x'], (object) ['ID' => 15, 'post_type' => 'product', 'post_title' => 'Belt', 'post_content' => 'Leather']];
        $stored = $posts;
        foreach ($GLOBALS['filters']['the_posts'] ?? [] as $f) { $posts = $f($posts); }
        // What WordPress does for an excerpt asked for by number: the post read again, as it is live, then the filters, its own at 10 last.
        $excerpts = array_map(static function ($live) {
            $post = clone $live;
            $text = $post->post_excerpt ?? '';
            foreach ($GLOBALS['filters']['get_the_excerpt'] ?? [] as $f) { $text = $f($text, $post); }
            return trim($text) === '' ? $post->post_content : $text;
        }, [...$stored, (object) ['ID' => 15, 'post_type' => 'product', 'post_title' => 'Belt', 'post_content' => 'Leather', 'post_excerpt' => 'Short.']]);
        echo json_encode(['excerpts' => $excerpts, 'stored' => $stored[0]->post_title, 'no_cache_writes' => $GLOBALS['suspended'] ?? false, 'posts' => array_map(static fn ($p) => $p->post_title . ': ' . $p->post_content, $posts), 'root' => $root, 'dirs' => $GLOBALS['dirs'], 'uri' => $uri, 'cache' => defined('DONOTCACHEPAGE'), 'head' => isset($GLOBALS['filters']['wp_head']), 'vcs' => array_map(static fn ($seen) => array_reduce($GLOBALS['filters']['automatic_updates_is_vcs_checkout'] ?? [], static fn ($v, $f) => $f($v, $GLOBALS['o']['site'] . '/wp-content/plugins/theirs'), $seen), [true, false])]);
        PHP;
        $script = $dir . '/run.php';
        file_put_contents($script, $stub);

        $input = json_encode([
            'site' => $site,
            'secret' => $secret,
            'plugin' => $plugin,
            'cookie' => array_key_exists('cookie', $options) ? $options['cookie'] : $token,
            'method' => $options['method'] ?? 'GET',
            'get' => $options['get'] ?? [],
            'admin_area' => $options['admin_area'] ?? false,
            'logged_in' => $options['logged_in'] ?? true,
            'administrator' => $options['administrator'] ?? true,
        ]);
        // The options go in a file: on Windows escapeshellarg() turns double quotes into spaces.
        file_put_contents($dir . '/input.json', (string) $input);
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($dir . '/input.json'));
        $result = json_decode($output, true);
        $h->assertTrue(is_array($result), 'The stand-in ran: ' . $output);

        return $result + ['folder' => $folder];
    };

    $h->run('a signed-in administrator with a valid cookie gets the copy of the theme, uncached', function (Harness $h) use ($scenario): void {
        $r = $scenario($h, []);

        $h->assertSame($r['folder'] . '/themes', $r['root'], 'The active theme is read from the copy.');
        $h->assertSame([$r['folder'] . '/themes'], $r['dirs']);
        $h->assertSame('https://site.example.test/wp-content/themes', $r['uri'], 'Pictures and stylesheets still load from the live theme.');
        $h->assertTrue($r['cache'], 'DONOTCACHEPAGE is set.');
        $h->assertTrue($r['head'], 'The page says it is a preview.');
    });

    $h->run('anyone who is not a signed-in administrator sees the live theme, cookie or not', function (Harness $h) use ($scenario): void {
        $h->assertNull($scenario($h, ['administrator' => false])['root'], 'Signed in but not an administrator.');
        $h->assertNull($scenario($h, ['logged_in' => false, 'administrator' => false])['root'], 'A visitor holding a copied cookie.');
    });

    $h->run('wp-admin, a POST, an expired copy, a bad or unknown token: the live theme', function (Harness $h) use ($scenario): void {
        $h->assertNull($scenario($h, ['admin_area' => true])['root'], 'wp-admin');
        $h->assertNull($scenario($h, ['method' => 'POST'])['root'], 'POST');
        $h->assertNull($scenario($h, ['get' => ['rest_route' => '/wp/v2/pages']])['root'], 'The REST API asked for without /wp-json/.');
        $h->assertNull($scenario($h, ['expires' => time() - 1])['root'], 'expired');
        $h->assertNull($scenario($h, ['cookie' => '../../etc/passwd'])['root'], 'not a token');
        $h->assertNull($scenario($h, ['cookie' => null])['root'], 'no cookie');
        $h->assertNull($scenario($h, ['folder_token' => str_repeat('cd', 32)])['root'], 'a token with no copy');
    });

    $h->run('waiting page words show to the administrator in preview only, on the page they are for', function (Harness $h) use ($scenario): void {
        $live = ['Old: Old words', 'Other: Other words', 'Order: x', 'Belt: Leather'];
        $pages = [12 => ['title' => 'New', 'content' => 'New words'], 14 => ['content' => 'never'], 15 => ['title' => 'Leather belt']];
        $h->assertSame(['New: New words', 'Other: Other words', 'Order: x', 'Leather belt: Leather'], $scenario($h, ['pages' => $pages])['posts'], 'Not another page, and never an order; a product as a page.');
        $r = $scenario($h, ['pages' => $pages]);
        $h->assertSame(['Old', true], [$r['stored'], $r['no_cache_writes']], 'The waiting words reach no cache that visitors read from.');
        $h->assertSame($live, $scenario($h, ['pages' => $pages, 'administrator' => false])['posts']);
        $h->assertSame($live, $scenario($h, ['pages' => $pages, 'cookie' => null])['posts']);
        $h->assertSame($live, $scenario($h, ['pages' => $pages, 'expires' => time() - 1])['posts']);
    });

    $h->run('an excerpt WordPress makes from the content is made from the waiting words in preview, as it will be live', function (Harness $h) use ($scenario): void {
        $live = ['Old words', 'Other words', 'x', 'Leather', 'Short.'];
        $pages = [12 => ['title' => 'New', 'content' => 'New words'], 14 => ['content' => 'never'], 15 => ['content' => 'Brown leather']];
        $r = $scenario($h, ['pages' => $pages]);
        $h->assertSame(['New words', 'Other words', 'x', 'Brown leather', 'Short.'], $r['excerpts'], 'A product with no short description shows its description there too; one that has its own keeps it.');
        $h->assertSame('Old', $r['stored'], 'And what visitors read is untouched.');
        $h->assertSame($live, $scenario($h, ['pages' => [15 => ['title' => 'Leather belt']]])['excerpts'], 'A new name alone changes no excerpt.');
        $h->assertSame($live, $scenario($h, ['pages' => $pages, 'administrator' => false])['excerpts']);
        $h->assertSame($live, $scenario($h, ['pages' => $pages, 'cookie' => null])['excerpts']);
    });

    $h->run('our own git folder does not switch off WordPress automatic updates; anyone else\'s still does', function (Harness $h) use ($scenario): void {
        $h->assertSame([false, false], $scenario($h, ['own_git' => true])['vcs'], 'Only the installer\'s git folder: WordPress keeps updating itself.');
        $h->assertSame([true, false], $scenario($h, [])['vcs'], 'Nothing recorded: WordPress decides, as before.');

        foreach (['site/wp-content/plugins/theirs/.git', 'site/wp-content/.svn', '.git'] as $other) {
            $h->assertSame([true, false], $scenario($h, ['own_git' => true, 'other' => $other])['vcs'], 'The owner\'s own, in or above the folder being updated: ' . $other);
        }

        $h->assertSame([true, false], $scenario($h, ['own_git' => true, 'other_file' => '.git'])['vcs'], 'A .git file (a worktree or submodule) counts too.');
    });
};
