<?php

declare(strict_types=1);

use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Cms\ContentUnsure;
use Webgentic\Local\Tests\Harness;

/**
 * The WordPress plugin's page-content endpoint, run for real against a small stand-in for
 * WordPress in a separate PHP process (the plugin defines global functions). Only a request
 * signed with the shared secret, recent, and seen once is answered; only published or private
 * pages, posts, blocks, templates and menus without a password are read or written; a write must
 * name the value it replaces; a page builder's page is never written; kses is put back after.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
    $secret = str_repeat('s', 40);

    // $rows: what else the site's database holds, as [table, column, value]; a table named in 'drop' is missing.
    $run = static function (Harness $h, array $requests, array $rows = [], array $more = []) use ($plugin, $secret): array {
        $dir = $h->tempDir('wgl-wp-content');
        $site = $dir . '/site';
        @mkdir($site, 0755, true);
        $secretFile = $dir . '/cms-secret.php';
        file_put_contents($secretFile, '<?php return ' . var_export([
            'secret' => $secret,
            'return_url' => 'https://agent.example.test/auth/cms/callback',
            'preview_root' => $dir . '/preview',
        ], true) . ';');
        @mkdir($dir . '/preview/pictures', 0755, true);
        file_put_contents($dir . '/preview/pictures/' . str_repeat('a', 32), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true));
        file_put_contents($dir . '/preview/pictures/' . str_repeat('b', 32), 'another picture');

        $stub = <<<'PHP'
        <?php
        $o = json_decode((string) file_get_contents($argv[1]), true);
        define('ABSPATH', $o['site'] . '/');
        define('WEBGENTIC_LOCAL_SECRET_FILE', $o['secret']);
        if (isset($o['nobin'])) { define('EMPTY_TRASH_DAYS', 0); }
        $GLOBALS['posts'] = [
            12 => (object) ['ID' => 12, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Home', 'post_content' => '<p>Welcome to the harbour.</p>'],
            13 => (object) ['ID' => 13, 'post_type' => 'page', 'post_status' => 'draft', 'post_password' => '', 'post_title' => 'Draft', 'post_content' => '<p>A draft about the harbour.</p>'],
            14 => (object) ['ID' => 14, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Offers', 'post_content' => '<p>Harbour offers.</p>'],
            17 => (object) ['ID' => 17, 'post_type' => 'page', 'post_status' => 'private', 'post_password' => '', 'post_title' => 'Staff', 'post_content' => 'staff only'],
            15 => (object) ['ID' => 15, 'post_type' => 'shop_order', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Order', 'post_content' => 'harbour customer'],
            16 => (object) ['ID' => 16, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'x', 'post_title' => 'Secret', 'post_content' => 'harbour secret'],
        ];
        $GLOBALS['meta'] = [14 => ['_elementor_edit_mode' => 'builder']];
        $GLOBALS['transients'] = [];
        $GLOBALS['calls'] = [];
        foreach ($o['posts'] ?? [] as $id => $one) { $GLOBALS['posts'][$id] = (object) $one; }
        function add_filter($n, $c, $p = 10, $a = 1) { if ($n === 'wp_insert_post_data') { $GLOBALS['saving'] = $c; } }
        function remove_filter($n, $c, $p = 10) { if ($n === 'wp_insert_post_data') { unset($GLOBALS['saving']); } }
        function add_action($n, $c, $p = 10, $a = 1) {}
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function home_url($path = '') { return 'https://site.example.test' . $path; }
        function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
        // "forgets" is an object cache that drops what it was given.
        function set_transient($k, $v, $t) { if (empty($GLOBALS['o']['forgets'])) { $GLOBALS['transients'][$k] = $v; } return true; }
        function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
        function get_option($name, $default = false) { return $GLOBALS['o']['options'][$name] ?? $default; }
        function apply_filters($name, $value) { return $GLOBALS['o']['filters'][$name] ?? $value; }
        foreach ($o['files'] as $made) { @mkdir(dirname(ABSPATH . $made), 0755, true); file_put_contents(ABSPATH . $made, $o['sources'][$made] ?? 'x'); }
        if ($o['theme'] !== null) {
            // WordPress's own choice of the template for an address, as the theme in $o['theme'] would have it.
            function current_theme_supports($what) { return $what === 'block-templates' && $GLOBALS['o']['theme']['block']; }
            // As WordPress: a block template is the answer only while the order still has its name in it.
            function resolve_block_template($type, $hierarchy, $fallback) { $GLOBALS['asked'][] = [$type, $hierarchy, basename($fallback)]; $t = $GLOBALS['o']['theme']['template']; return $t !== null && in_array($t['slug'] . '.php', $hierarchy, true) ? (object) $t : null; }
            function get_theme_root($stylesheet = '') { return ABSPATH . 'wp-content/themes'; }
            function get_stylesheet_directory() { return ABSPATH . 'wp-content/themes/' . ($GLOBALS['o']['theme']['child'] ?? 'demo'); }
            function get_template_directory() { return ABSPATH . 'wp-content/themes/demo'; }
            function locate_template($names) { foreach ($names as $name) { foreach ([get_stylesheet_directory(), get_template_directory()] as $theme) { if (is_file($theme . '/' . $name)) { return $theme . '/' . $name; } } } return ''; }
        }
        function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
        function get_permalink($post) { return 'https://site.example.test/?p=' . $post->ID; }
        function wp_strip_all_tags($t) { return strip_tags($t); }
        function wp_get_original_image_path($id) { return get_attached_file($id); }
        function wp_suspend_cache_addition($on) {}
        function wp_slash($v) { $GLOBALS['calls'][] = 'slash'; return is_array($v) ? array_map(fn ($x) => is_string($x) ? addslashes($x) : $x, $v) : addslashes($v); }
        function kses_remove_filters() { $GLOBALS['calls'][] = 'kses off'; }
        function kses_init() { $GLOBALS['calls'][] = 'kses on'; }
        function is_wp_error($x) { return false; }
        function clean_post_cache($id) {}
        $GLOBALS['terms'] = [
            7 => (object) ['term_id' => 7, 'name' => 'Odds &amp; ends', 'slug' => 'odds-ends', 'parent' => 0, 'taxonomy' => 'product_cat'],
            8 => (object) ['term_id' => 8, 'name' => 'Lighting', 'slug' => 'lighting', 'parent' => 0, 'taxonomy' => 'product_cat'],
            9 => (object) ['term_id' => 9, 'name' => 'News', 'slug' => 'news', 'parent' => 0, 'taxonomy' => 'category'],
            10 => (object) ['term_id' => 10, 'name' => 'Two  spaces', 'slug' => 'two-spaces', 'parent' => 0, 'taxonomy' => 'product_cat'],
        ];
        function get_term($id, $tax) { $t = $GLOBALS['terms'][$id] ?? null; return $t && $t->taxonomy === $tax ? clone $t : null; }
        function get_terms($q) { return array_values(array_filter($GLOBALS['terms'], fn ($t) => $t->taxonomy === $q['taxonomy'] && (!isset($q['parent']) || $t->parent === $q['parent']))); }
        function get_term_link($t) { return 'https://site.example.test/category/' . $t->slug . '/'; }
        function clean_term_cache($id, $tax) {}
        function sanitize_text_field($v) { return trim(preg_replace('/\s+/', ' ', strip_tags($v))); }
        function wp_update_term($id, $tax, $args) {
            $GLOBALS['terms'][$id]->name = htmlspecialchars(stripslashes($args['name']), ENT_NOQUOTES);
            $GLOBALS['terms'][$id]->slug = $args['slug'];
            $GLOBALS['calls'][] = 'term ' . $id;
            return ['term_id' => $id];
        }
        function wp_cache_delete($id, $group) {}
        function wp_update_post($data, $wpError) {
            $id = $data['ID'];
            if (isset($data['post_status'])) { $GLOBALS['posts'][$id]->post_status = $data['post_status']; }
            foreach (['post_content', 'post_title'] as $c) {
                if (isset($data[$c])) { $GLOBALS['posts'][$id]->$c = stripslashes($data[$c]); }
            }
            $GLOBALS['posts'][$id]->post_modified = tick();
            if (isset($GLOBALS['saving'])) { foreach (($GLOBALS['saving'])((array) $GLOBALS['posts'][$id], $data) as $c => $v) { $GLOBALS['posts'][$id]->$c = $v; } }
            $GLOBALS['calls'][] = 'update ' . $id;
            return $id;
        }
        function tick() { static $second = 0; return sprintf('2026-01-01 00:00:%02d', ++$second); }
        function wp_delete_post($id, $force) { $GLOBALS['calls'][] = 'delete ' . $id; unset($GLOBALS['posts'][$id]); return true; }
        function get_preview_post_link($post) { return 'https://site.example.test/?p=' . $post->ID . '&preview=true'; }
        function kses_init_filters() { $GLOBALS['calls'][] = 'kses on'; }
        function wp_insert_post($data, $wpError) {
            $id = 100 + count($GLOBALS['posts']);
            $GLOBALS['calls'][] = 'insert ' . $data['post_status'];
            $GLOBALS['posts'][$id] = (object) ['ID' => $id, 'post_type' => $data['post_type'], 'post_status' => $data['post_status'], 'post_password' => '',
                'post_title' => stripslashes($data['post_title']), 'post_content' => str_replace(['<script>', '</script>'], '', stripslashes($data['post_content'])), 'post_author' => $data['post_author'], 'menu_order' => $data['menu_order'] ?? 0];
            $GLOBALS['meta'][$id] = $data['meta_input'];
            $GLOBALS['posts'][$id]->post_modified = tick();
            return $id;
        }
        function wp_insert_attachment($data, $file, $parent, $wpError) { $GLOBALS['files'][100 + count($GLOBALS['posts'])] = $file; return wp_insert_post(['post_type' => 'attachment', 'post_content' => ''] + $data, true); }
        function wp_trash_post($id) { $GLOBALS['posts'][$id]->post_status = 'trash'; return true; }
        function wp_delete_attachment($id, $force) { $GLOBALS['calls'][] = 'delete ' . $id; unset($GLOBALS['posts'][$id]); return true; }
        function get_user_by($by, $value) { return $value === 'ed@site.example' ? (object) ['ID' => 8, 'admin' => false] : ($value === 'boss@site.example' ? (object) ['ID' => 7, 'admin' => true] : false); }
        function user_can($user, $what) { return $user->admin; }
        function get_users($q) { return [1]; }
        function get_post_status($id) { return $GLOBALS['posts'][$id]->post_status === 'inherit' ? ($GLOBALS['o']['parent'] ?? 'publish') : $GLOBALS['posts'][$id]->post_status; }
        function wp_get_attachment_metadata($id) { return ['width' => 900, 'height' => 600, 'sizes' => ['thumbnail' => ['file' => '../../' . substr(basename(get_attached_file($id)), 0, -4) . '-300x200.png']]]; }
        function get_posts($q) { $q['post_type'] = (array) $q['post_type']; $q['post_status'] = (array) $q['post_status']; return array_values(array_filter($GLOBALS['posts'], fn ($p) => in_array($p->post_type, $q['post_type'], true) && in_array($p->post_status, $q['post_status'], true) && $p->post_password === '')); }
        function wp_generate_password($length, $special) { return $GLOBALS['o']['letters']; }
        function wp_mkdir_p($d) { return is_dir($d); }
        function delete_post_meta($id, $k) { if (isset($GLOBALS['o']['stuck'])) { return false; } unset($GLOBALS['meta'][$id][$k]); }
        function is_user_logged_in() { return $GLOBALS['o']['who'] !== ''; }
        function current_user_can($what) { return $GLOBALS['o']['who'] === 'editor' && $what === 'upload_files'; }
        function esc_url($u) { return $u; }
        function get_temp_dir() { return ABSPATH; }
        function wp_upload_bits($name, $x, $bytes) { $f = ABSPATH . $name; file_put_contents($f, $bytes); return ['file' => $f, 'error' => false]; }
        function wp_generate_attachment_metadata($id, $file) { copy($file, substr($file, 0, -4) . '-300x200.png'); return []; }
        function wp_update_attachment_metadata($id, $m) {}
        // An old database (utf8, not utf8mb4) refuses an emoji, and only what comes back says so.
        function update_post_meta($id, $k, $v) { if (isset($GLOBALS['o']['utf8']) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $v) === 1) { return false; } $GLOBALS['meta'][$id][$k] = stripslashes($v); }
        function wp_get_attachment_url($id) { return 'https://site.example.test/' . basename($GLOBALS['files'][$id]); }
        function get_attached_file($id) { return $GLOBALS['files'][$id] ?? ''; }
        // The plugin's own SQL, run on SQLite. MySQL's LIKE knows \ without being told.
        final class StubDb {
            public $posts = 'wp_posts';
            public $postmeta = 'wp_postmeta';
            public $options = 'wp_options';
            public $termmeta = 'wp_termmeta';
            public $last_error = '';
            public $last_result = [];
            public function esc_like($t) { return addcslashes($t, '_%\\'); }
            public function prepare($q, ...$args) {
                $args = is_array($args[0]) ? $args[0] : $args;
                return preg_replace_callback('/(LIKE )?%([sd])/', function ($m) use (&$args) {
                    $a = array_shift($args);
                    return $m[1] . ($m[2] === 'd' ? (string) (int) $a : "'" . str_replace("'", "''", (string) $a) . "'" . ($m[1] === '' ? '' : " ESCAPE '\\'"));
                }, $q);
            }
            public function query($q) {
                // A request's single-use number: the options table holds each name once.
                if (str_contains($q, 'nonce')) {
                    if (preg_match("/^INSERT IGNORE .*'(wgl_nonce_[0-9a-f]+)'/", $q, $m) !== 1) { return 0; }
                    $new = !isset($GLOBALS['nonces'][$m[1]]);
                    $GLOBALS['nonces'][$m[1]] = true;
                    return (int) $new;
                }
                $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_content TEXT, post_excerpt TEXT DEFAULT '');
                    CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INT DEFAULT 12, meta_key TEXT, meta_value TEXT);
                    CREATE TABLE wp_termmeta (meta_id INTEGER PRIMARY KEY, term_id INT DEFAULT 1, meta_key TEXT, meta_value TEXT);
                    CREATE TABLE wp_options (option_id INTEGER PRIMARY KEY, option_name TEXT DEFAULT 'theme_mods_x', option_value TEXT);");
                foreach ($GLOBALS['posts'] as $p) {
                    $db->prepare('INSERT INTO wp_posts (ID, post_type, post_status, post_content) VALUES (?, ?, ?, ?)')->execute([$p->ID, $p->post_type, $p->post_status, $p->post_content]);
                }
                foreach ($GLOBALS['o']['rows'] as [$table, $column, $value]) {
                    if ($column === 'drop') { $db->exec("DROP TABLE $table"); continue; }
                    $db->prepare($table === 'wp_posts' ? "UPDATE wp_posts SET $column = ? WHERE ID = 12" : "INSERT INTO $table ($column) VALUES (?)")->execute([$value]);
                }
                try {
                    $this->last_error = '';
                    $this->last_result = $db->query($q)->fetchAll(PDO::FETCH_OBJ);
                    return count($this->last_result);
                } catch (PDOException $e) {
                    $this->last_result = [];
                    $this->last_error = $e->getMessage();
                    return false;
                }
            }
            public function get_results($q) { return array_values(array_filter(array_map(fn ($id) => isset($GLOBALS['meta'][$id]['_wgl_kept']) ? (object) ['post_id' => $id, 'meta_value' => $GLOBALS['meta'][$id]['_wgl_kept']] : null, array_keys($GLOBALS['meta'])))); }
            public function get_var($q) { return $this->query($q) ? array_values(get_object_vars($this->last_result[0]))[0] : null; }
            public function get_col($q) { return array_keys($GLOBALS['posts']); }
        }
        $GLOBALS['wpdb'] = new StubDb();
        if ($o['shop'] !== null) {
            // WooCommerce's shop page is page 12; a search of its products is the shop too, as WooCommerce says it.
            function is_shop() { return true; }
            function is_search() { return $GLOBALS['o']['shop'] === 'search'; }
            function wc_get_page_id($which) { return 12; }
        }
        if ($o['seo'] !== '') { define($o['seo'], '1'); }
        // WordPress's own HTML parser, when WGL_WORDPRESS names a WordPress folder; without it there is none.
        if ($o['wordpress'] !== '') {
            function _doing_it_wrong(...$a) {}
            foreach (['class-wp-token-map', 'html-api/html5-named-character-references', 'html-api/class-wp-html-attribute-token', 'html-api/class-wp-html-span', 'html-api/class-wp-html-doctype-info',
                'html-api/class-wp-html-text-replacement', 'html-api/class-wp-html-decoder', 'html-api/class-wp-html-tag-processor'] as $file) {
                if (is_file($o['wordpress'] . "/wp-includes/$file.php")) { require $o['wordpress'] . "/wp-includes/$file.php"; }
            }
        }
        if ($o['site_facts']) {
            $GLOBALS['wp_version'] = '6.8.1';
            if ($o['site_facts'] === 'shop') { function wc_get_product($id) { return null; } }
            $GLOBALS['posts'][30] = (object) ['ID' => 30, 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Header menu',
                'post_content' => $o['site_facts'] === 'page list' ? '<!-- wp:page-list /-->' : '<!-- wp:navigation-link {"label":"Rooms","url":"/rooms"} /--><!-- wp:navigation-link {"label":"Ask sam@site.example"} /-->'];
            function wp_count_posts($type) { return (object) ['publish' => ['page' => 4, 'post' => 9, 'product' => 2][$type], 'draft' => 50]; }
            function get_locale() { return 'en_GB'; }
            function wp_get_nav_menus() { return [(object) ['term_id' => 5, 'name' => 'Main']]; }
            function get_nav_menu_locations() { return ['primary' => 5]; }
            function wp_get_nav_menu_items($id) { return [(object) ['menu_item_parent' => '0', 'title' => 'Home &amp; rooms'], (object) ['menu_item_parent' => '7', 'title' => 'Under another']]; }
            function get_site_transient($name) {
                $lists = [
                    'update_core' => ['updates' => [(object) ['response' => 'upgrade', 'current' => '6.9'], (object) ['response' => 'autoupdate', 'current' => '6.8.3'], (object) ['response' => 'latest', 'current' => '6.8.1']]],
                    'update_plugins' => ['response' => ['akismet/akismet.php' => (object) ['new_version' => '5.4', 'package' => 'https://downloads.example/a.zip?licence=LICENCE-KEY-123']]],
                    'update_themes' => ['response' => ['house' => ['new_version' => '2.0']]],
                ];
                // A WordPress that cannot reach wordpress.org keeps only the time it tried.
                if ($GLOBALS['o']['site_facts'] === 'unanswered') { return (object) (($name === 'update_core' ? ['updates' => []] : []) + ['last_checked' => 3000]); }
                return (object) ($lists[$name] + ['last_checked' => $name === 'update_core' ? 1000 : 2000]);
            }
        }
        require $o['plugin'];
        // One head in the four states of what is kept: what a draft of each field is told, and what the page then prints.
        function head_row($theme) {
            $rows = [];
            foreach ([['', ''], ['Kept', ''], ['', 'Words'], ['Kept', 'Words']] as [$title, $description]) {
                $page = wgl_bridge_search_head($theme, $title, $description); // As a visitor gets it now.
                foreach (['search_title', 'search_description'] as $field) {
                    $next = $field === 'search_title' ? wgl_bridge_search_head($theme, 'Fresh', $description) : wgl_bridge_search_head($theme, $title, 'Fresh');
                    $was = wgl_bridge_search_places($theme);
                    $is = wgl_bridge_search_places($next);
                    $rows[] = [
                        'go' => wgl_bridge_search_why($page, $field) === '',
                        'printed' => substr_count($next, $field === 'search_title' ? '<title>Fresh</title>' : 'content="Fresh"'),
                        'whole' => $next === $theme,
                        'titles' => [$was['titles'] ?? null, $is['titles'] ?? null],
                        'descriptions' => [$was['theirs'] ?? null, $is['theirs'] ?? null, $is['ours'] ?? null, $was['ours'] ?? null],
                    ];
                }
            }
            return $rows;
        }
        $held = $o['locked'] ? wgl_bridge_search_lock(12) : null;
        @mkdir(ABSPATH . 'wp-admin/includes', 0755, true);
        file_put_contents(ABSPATH . 'wp-admin/includes/image.php', '<?php');
        $answers = [];
        $there = [];
        foreach ($o['requests'] as $r) {
            // A person saves it in WordPress: the words as they were, something else about it not.
            if (isset($r['person'])) { foreach ($r['set'] ?? [] as $k => $v) { $GLOBALS['posts'][$r['person']]->$k = $v; } $GLOBALS['posts'][$r['person']]->post_modified = tick(); continue; }
            // A page made by a version that did not note when it saved.
            if (isset($r['unmark'])) { unset($GLOBALS['meta'][$r['unmark']]['_wgl_saved']); continue; }
            $answers[] = wgl_bridge_content_answer($r['body'], $r['signature']);
            $there[] = array_map('basename', glob(ABSPATH . '*.png'));
        }
        echo json_encode(['answers' => $answers, 'files' => $there, 'html' => wgl_bridge_show_kept($o['html']), 'table' => array_map('head_row', $o['table']), 'heads' => array_map(fn ($a) => wgl_bridge_search_head(...$a), $o['head']), 'shown' => $o['shop'] === null ? null : wgl_bridge_search_page(), 'posts' => $GLOBALS['posts'], 'terms' => $GLOBALS['terms'], 'asked' => $GLOBALS['asked'] ?? [], 'calls' => $GLOBALS['calls'], 'meta' => $GLOBALS['meta']]);
        PHP;
        file_put_contents($dir . '/run.php', $stub);
        file_put_contents($dir . '/input.json', (string) json_encode([
            'site' => $site, 'secret' => $secretFile, 'plugin' => $plugin, 'requests' => $requests, 'rows' => $rows,
        ] + $more + ['letters' => '7K2', 'who' => 'editor', 'html' => '', 'seo' => '', 'head' => [], 'locked' => false, 'wordpress' => '', 'shop' => null, 'table' => [], 'options' => [], 'theme' => null, 'files' => [], 'filters' => [], 'sources' => [], 'site_facts' => false]));
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php') . ' ' . escapeshellarg($dir . '/input.json'));
        $result = json_decode($output, true);
        $h->assertTrue(is_array($result), 'The stand-in ran: ' . $output);

        return $result;
    };

    $signed = static function (array $data, ?string $key = null, ?int $ts = null) use ($secret): array {
        $body = (string) json_encode(['ts' => $ts ?? time(), 'nonce' => bin2hex(random_bytes(16))] + $data);

        return ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $key ?? $secret)];
    };

    $h->run('content plugin: a category is renamed, its address stays, and the old name comes back to the letter', function (Harness $h) use ($run, $signed): void {
        $write = static fn (string $from, string $to): array => $signed(['op' => 'write', 'ref' => 'product_cat/7/name', 'expect' => hash('sha256', $from), 'value' => $to]);
        $r = $run($h, [
            $signed(['op' => 'read', 'ref' => 'product_cat/7/name']),
            $write('Odds & ends', 'Gifts & more'),
            $write('Odds & ends', 'Too late'),
        ], [], ['site_facts' => 'shop']);
        $h->assertSame([200, 200, 409], array_column($r['answers'], 0));
        $h->assertSame(['product_cat/7/name', 'Odds & ends', 'Odds & ends'], [$r['answers'][0][1]['item']['ref'], $r['answers'][0][1]['item']['value'], $r['answers'][0][1]['item']['title']]);
        $h->assertSame(hash('sha256', 'Gifts & more'), $r['answers'][1][1]['sha']);
        $h->assertSame(['Gifts &amp; more', 'odds-ends'], [$r['terms']['7']['name'], $r['terms']['7']['slug']]);

        $r = $run($h, [$write('Odds & ends', 'Gifts'), $write('Gifts', 'Odds & ends')], [], ['site_facts' => 'shop']);
        $h->assertSame([200, 200], array_column($r['answers'], 0));
        $h->assertSame(['Odds &amp; ends', 'odds-ends'], [$r['terms']['7']['name'], $r['terms']['7']['slug']]);
    });

    $h->run('content plugin: of a category only the name, only of a shop or a blog, and only a plain one of its own', function (Harness $h) use ($run, $signed): void {
        $read = static fn (string $ref): array => $signed(['op' => 'read', 'ref' => $ref]);
        $write = static fn (string $to): array => $signed(['op' => 'write', 'ref' => 'product_cat/7/name', 'expect' => hash('sha256', 'Odds & ends'), 'value' => $to]);
        $r = $run($h, [
            $read('post_tag/7/name'), $read('product_cat/7/slug'), $read('shop_order_status/7/name'), $read('category/7/name'), $read('category/9/name'),
            $write(''), $write('<b>Gifts</b>'), $write('lighting'), $write(str_repeat('a', 201)),
        ], [], ['site_facts' => 'shop']);
        $h->assertSame([404, 404, 404, 404, 200, 422, 422, 422, 422], array_column($r['answers'], 0));
        $h->assertSame([], array_values(array_filter($r['calls'], static fn (string $c): bool => str_starts_with($c, 'term '))), 'Nothing was written.');

        $r = $run($h, [$read('product_cat/7/name')]);
        $h->assertSame([404], array_column($r['answers'], 0), 'No shop, no shop categories.');
    });

    $h->run('content plugin: a category whose name could not be written back is not renamed', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [$signed(['op' => 'write', 'ref' => 'product_cat/10/name', 'expect' => hash('sha256', 'Two  spaces'), 'value' => 'Gifts'])], [], ['site_facts' => 'shop']);
        $h->assertSame([422], array_column($r['answers'], 0), 'Undo could never put it back.');
        $h->assertSame('Two  spaces', $r['terms']['10']['name']);
    });

    $h->run('content plugin: a category name whose save is not answered is not said to be saved or not saved', function (Harness $h) use ($secret): void {
        $name = 'Odds & ends';
        $bridge = new ContentBridge('https://site.example.test/x', $secret, static function (string $url, string $body) use (&$name): array {
            if (json_decode($body, true)['op'] === 'write') {
                return ['status' => 502, 'body' => '<html>gateway</html>'];
            }

            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'item' => ['ref' => 'product_cat/7/name', 'title' => $name, 'url' => '', 'value' => $name, 'builder' => '']])];
        });

        // Still the old name when read again: the website may be saving yet.
        try {
            $bridge->write('product_cat/7/name', hash('sha256', $name), 'Gifts');
            $h->assertTrue(false, 'Nothing was thrown.');
        } catch (ContentUnsure $e) {
            $h->assertContains('did not confirm', $e->getMessage());
        }
    });

    $h->run('content plugin: several saves are each read back as one save is, and none saved past a doubtful one is lost', function (Harness $h) use ($secret): void {
        $refs = ['product/1/excerpt', 'product/2/excerpt', 'product/3/excerpt'];
        $bridge = new ContentBridge('https://site.example.test/x', $secret, static function (string $url, string $body) use ($refs): array {
            $data = json_decode($body, true);

            if ($data['op'] === 'writes') {
                // The second product reads as something other than what was sent.
                return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'items' => array_map(static fn (int $n): array => [
                    'ref' => $refs[$n], 'status' => 200, 'ok' => true, 'sha' => hash('sha256', $n === 1 ? 'Altered' : 'New'),
                ], [0, 1, 2])])];
            }

            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'item' => ['ref' => $data['ref'], 'title' => '', 'url' => '', 'value' => 'Altered', 'builder' => '']])];
        });

        $answer = $bridge->writeMany(array_map(static fn (string $ref): array => ['ref' => $ref, 'expect' => hash('sha256', 'Old'), 'value' => 'New'], $refs));

        $h->assertSame([0, 2], $answer['saved'] ?? null, 'What was saved is listed, so that it can be put back.');
        $h->assertSame(1, $answer['failed'][0] ?? null);
        $h->assertTrue(($answer['failed'][1] ?? null) instanceof ContentUnsure);
    });

    $h->run('content plugin: making a picture lighter is waited for longer than words are', function (Harness $h) use ($secret): void {
        $waits = [];
        $bridge = null;
        $bridge = new ContentBridge('https://site.example.test/x', $secret, static function (string $url, string $body) use (&$bridge, &$waits): array {
            $waits[] = (new ReflectionProperty(ContentBridge::class, 'wait'))->getValue($bridge);

            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'sha' => hash('sha256', (string) json_decode($body, true)['value'])])];
        });

        $bridge->write('attachment/5/weight', hash('sha256', 'as uploaded'), 'lighter');
        $bridge->write('post/1/content', hash('sha256', 'Old'), 'New');

        $h->assertSame([90, null], $waits);
    });

    $h->run('content plugin: a lost answer that proves saved does not end the saving before the rest is sent', function (Harness $h) use ($secret): void {
        $sent = [];
        $bridge = new ContentBridge('https://site.example.test/x', $secret, static function (string $url, string $body) use (&$sent): array {
            $data = json_decode($body, true);

            if ($data['op'] === 'writes') {
                $sent[] = count($data['writes']);

                return count($sent) === 1 ? ['status' => 0, 'body' => ''] : ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'items' => array_map(
                    static fn (array $w): array => ['ref' => $w['ref'], 'status' => 200, 'ok' => true, 'sha' => hash('sha256', 'New')],
                    $data['writes']
                )])];
            }

            return ['status' => 200, 'body' => (string) json_encode(['ok' => true, 'items' => array_map(
                static fn (string $ref): array => ['ref' => $ref, 'title' => '', 'url' => '', 'value' => 'New', 'builder' => ''],
                $data['refs']
            )])];
        });

        $answer = $bridge->writeMany(array_map(static fn (int $n): array => ['ref' => "post/$n/content", 'expect' => hash('sha256', 'Old'), 'value' => 'New'], range(1, 20)));

        $h->assertSame([15, 5], $sent);
        $h->assertSame([range(0, 19), null], [$answer['saved'] ?? null, $answer['failed'] ?? null]);
    });

    $h->run('content plugin: a website that stops answering is not asked for every saved thing in turn', function (Harness $h) use ($secret): void {
        $asked = [];
        $bridge = new ContentBridge('https://site.example.test/x', $secret, static function (string $url, string $body) use (&$asked): array {
            $asked[] = json_decode($body, true)['op'];

            return ['status' => 0, 'body' => ''];
        });

        $answer = $bridge->writeMany(array_map(static fn (int $n): array => ['ref' => "post/$n/content", 'expect' => hash('sha256', 'Old'), 'value' => 'New'], range(1, 15)));

        $h->assertSame(['writes', 'reads', 'read'], $asked);
        $h->assertSame([[], 0], [$answer['saved'] ?? null, $answer['failed'][0] ?? null]);
        $h->assertTrue(($answer['failed'][1] ?? null) instanceof ContentUnsure);
    });

    $h->run('content plugin: a signed request works once, whatever a cache forgets', function (Harness $h) use ($run, $signed): void {
        $once = $signed(['op' => 'pages']);
        $r = $run($h, [$once, $once], [], ['forgets' => true]);
        $h->assertSame([200, 403], array_column($r['answers'], 0));
        $h->assertSame('used', $r['answers'][1][1]['error']);
    });

    $h->run('content plugin: facts says what the files cannot, reads only, and gives no name of a person, address or key', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [$signed(['op' => 'facts']), $signed(['op' => 'facts'], str_repeat('x', 40))], [], ['site_facts' => true, 'options' => [
            'active_plugins' => ['akismet/akismet.php'], 'blogname' => 'Harbour House', 'blogdescription' => 'Rooms: book@site.example', 'permalink_structure' => '/%postname%/',
            'stylesheet' => 'house-child', 'template' => 'house', 'users_can_register' => '1', 'default_role' => 'subscriber', 'default_comment_status' => 'open',
            'admin_email' => 'boss@site.example', 'auth_key' => 'AUTH-KEY-VALUE',
        ]]);
        $h->assertSame([200, 403], array_column($r['answers'], 0));
        $facts = $r['answers'][0][1]['facts'];
        $h->assertSame(['name', 'tagline', 'language', 'languages', 'permalinks', 'php', 'theme', 'parent', 'active', 'counts', 'menus', 'registration', 'default_role', 'comments', 'admins', 'updates'], array_keys($facts));
        $h->assertSame(['pages' => 4, 'posts' => 9, 'products' => null], $facts['counts'], 'No products without a shop.');
        $h->assertSame(['akismet/akismet.php'], $facts['active']);
        $h->assertSame(['name' => 'Main', 'location' => 'primary', 'items' => ['Home & rooms']], $facts['menus'][0], 'The top level only.');
        $h->assertSame(['Rooms', 'Ask [email address]'], $facts['menus'][1]['items']);
        $h->assertSame([true, 'subscriber', true, 1], [$facts['registration'], $facts['default_role'], $facts['comments'], $facts['admins']]);
        $h->assertSame(['checked' => 1000, 'core' => ['6.9', '6.8.3'], 'plugins' => [['file' => 'akismet/akismet.php', 'version' => '5.4']], 'themes' => [['folder' => 'house', 'version' => '2.0']]], $facts['updates']);
        $all = (string) json_encode($r['answers'][0][1]);

        foreach (['@site.example', 'AUTH-KEY-VALUE', 'LICENCE-KEY-123', 'downloads.example'] as $never) {
            $h->assertNotContains($never, $all);
        }

        $h->assertSame([], $r['calls'], 'Nothing was written.');
    });

    $h->run('content plugin: facts counts no update check that got no answer, and reads a menu that lists the pages by itself', function (Harness $h) use ($run, $signed): void {
        $facts = $run($h, [$signed(['op' => 'facts'])], [], ['site_facts' => 'unanswered'])['answers'][0][1]['facts'];
        $h->assertSame(['checked' => 0, 'core' => [], 'plugins' => [], 'themes' => []], $facts['updates']);

        $facts = $run($h, [$signed(['op' => 'facts'])], [], ['site_facts' => 'page list'])['answers'][0][1]['facts'];
        $h->assertSame(['name' => 'Header menu', 'location' => 'navigation block', 'items' => ['Home', 'Offers']], $facts['menus'][1], 'Published pages without a password, as the block shows them.');
    });

    $h->run('content plugin: facts knows a shop lets visitors make accounts though WordPress does not', function (Harness $h) use ($run, $signed): void {
        $options = ['users_can_register' => '0', 'default_role' => 'administrator', 'woocommerce_enable_myaccount_registration' => 'yes'];
        $ask = static function (string $mode) use ($run, $signed, $h, $options): array {
            $facts = $run($h, [$signed(['op' => 'facts'])], [], ['site_facts' => $mode, 'options' => $options])['answers'][0][1]['facts'];

            return [$facts['registration'], $facts['default_role']];
        };

        $h->assertSame([true, 'customer'], $ask('shop'));
        $h->assertSame([false, 'administrator'], $ask('no shop'), 'An option a removed shop left behind opens nothing.');
    });

    $h->run('content plugin: unsigned, wrongly signed, old or replayed requests get nothing', function (Harness $h) use ($run, $signed): void {
        $good = $signed(['op' => 'find', 'word' => 'harbour']);
        $r = $run($h, [
            ['body' => $good['body'], 'signature' => ''],
            $signed(['op' => 'find', 'word' => 'harbour'], str_repeat('x', 40)),
            $signed(['op' => 'find', 'word' => 'harbour'], null, time() - 600),
            $good,
            $good,
        ]);
        $h->assertSame([403, 403, 403, 200, 403], array_column($r['answers'], 0));
        $h->assertSame('used', $r['answers'][4][1]['error'], 'The same signed request works once.');
    });

    $h->run('content plugin: find returns only published or private pages without a password, never other kinds of post', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [$signed(['op' => 'find', 'word' => 'arbour'])]);
        $refs = array_column($r['answers'][0][1]['items'], 'ref');
        $h->assertSame(['page/12/content', 'page/14/content'], $refs, 'Not the draft, the order or the page with a password.');
        $h->assertSame('Elementor', $r['answers'][0][1]['items'][1]['builder'], 'A page builder page is marked.');
    });

    $h->run('content plugin: several writes in one request are each checked as one is, in order, and the first not saved stops the rest', function (Harness $h) use ($run, $signed): void {
        $old = hash('sha256', '<p>Welcome to the harbour.</p>');
        $one = static fn (string $ref, string $expect, string $value): array => ['ref' => $ref, 'expect' => $expect, 'value' => $value];
        $r = $run($h, [
            $signed(['op' => 'writes', 'writes' => [
                $one('page/12/content', $old, '<p>First.</p>'),
                $one('shop_order/15/content', hash('sha256', 'harbour customer'), 'x'),
                $one('page/12/content', hash('sha256', '<p>First.</p>'), '<p>Never reached.</p>'),
            ]]),
        ]);
        $h->assertSame(200, $r['answers'][0][0]);
        $h->assertSame([200, 404], array_column($r['answers'][0][1]['items'], 'status'));
        $h->assertSame(hash('sha256', '<p>First.</p>'), $r['answers'][0][1]['items'][0]['sha']);
        $h->assertSame('<p>First.</p>', $r['posts']['12']['post_content']);
        $h->assertSame(['kses off', 'slash', 'update 12', 'kses on'], $r['calls'], 'One write reached WordPress.');
    });

    $h->run('content plugin: a write names the value it replaces, is refused for a page builder page or another kind of post, and puts kses back', function (Harness $h) use ($run, $signed): void {
        $old = hash('sha256', '<p>Welcome to the harbour.</p>');
        $r = $run($h, [
            $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => str_repeat('0', 64), 'value' => 'x']),
            $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => $old, 'value' => "<p>Welcome to the quay's end.</p>"]),
            $signed(['op' => 'write', 'ref' => 'page/14/content', 'expect' => hash('sha256', '<p>Harbour offers.</p>'), 'value' => 'x']),
            $signed(['op' => 'write', 'ref' => 'shop_order/15/content', 'expect' => hash('sha256', 'harbour customer'), 'value' => 'x']),
            $signed(['op' => 'write', 'ref' => 'post/12/content', 'expect' => $old, 'value' => 'x']),
            $signed(['op' => 'read', 'ref' => 'page/13/content']),
        ]);
        $h->assertSame([409, 200, 403, 404, 404, 404], array_column($r['answers'], 0));
        $h->assertSame("<p>Welcome to the quay's end.</p>", $r['posts']['12']['post_content'], 'Written exactly, quote and all.');
        $h->assertSame(hash('sha256', "<p>Welcome to the quay's end.</p>"), $r['answers'][1][1]['sha']);
        $h->assertSame('Harbour offers.', strip_tags($r['posts']['14']['post_content']), 'The page builder page is untouched.');
        $h->assertSame(['kses off', 'slash', 'update 12', 'kses on'], $r['calls'], 'kses is off only for the one write, and the value is slashed as WordPress expects.');
    });

    $h->run('content plugin: a page keeps its own search title and description, as plain text, and nothing else is writable', function (Harness $h) use ($run, $signed): void {
        $write = static fn (string $ref, string $from, string $to): array => ['op' => 'write', 'ref' => $ref, 'expect' => hash('sha256', $from), 'value' => $to];
        $r = $run($h, [
            $signed(['op' => 'read', 'ref' => 'page/12/search_title']),
            $signed($write('page/12/search_title', '', "The harbour's rooms & boats")),
            $signed(['op' => 'read', 'ref' => 'page/12/search_title']),
            $signed($write('page/12/search_title', 'something else', 'x')),
            $signed($write('page/12/search_title', "The harbour's rooms & boats", '<b>x</b>')),
            $signed($write('page/12/search_title', "The harbour's rooms & boats", str_repeat('x', 201))),
            $signed($write('page/12/search_title', "The harbour's rooms & boats", "two\nlines")),
            $signed($write('page/12/search_description', '', 'Rooms by the water.')),
            $signed($write('page/12/search_title', "The harbour's rooms & boats", '')),
            $signed($write('page/12/_wgl_made', '', '1')),
            $signed($write('shop_order/15/search_title', '', 'x')),
            $signed($write('page/13/search_title', '', 'x')),
            $signed($write('page/16/search_title', '', 'x')),
        ]);
        $h->assertSame([200, 200, 200, 409, 400, 400, 400, 200, 200, 404, 404, 404, 404], array_column($r['answers'], 0));
        $h->assertSame('', $r['answers'][0][1]['item']['value'], 'A page starts with none of its own.');
        $h->assertSame("The harbour's rooms & boats", $r['answers'][2][1]['item']['value'], 'Read back exactly, quote and all.');
        $h->assertSame(['_wgl_search_description' => 'Rooms by the water.'], $r['meta']['12'], 'An emptied one is taken away, and nothing else was written.');
        $h->assertSame('Home', $r['posts']['12']['post_title'], 'The heading is not touched.');
        $h->assertSame('<p>Welcome to the harbour.</p>', $r['posts']['12']['post_content'], 'Nor are the words.');
    });

    $h->run('content plugin: with an SEO plugin on the site its search titles are left alone, and the refusal names it', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [
            $signed(['op' => 'read', 'ref' => 'page/12/search_title']),
            $signed(['op' => 'write', 'ref' => 'page/12/search_title', 'expect' => hash('sha256', ''), 'value' => 'x']),
            $signed(['op' => 'read', 'ref' => 'page/12/title']),
        ], [], ['seo' => 'WPSEO_VERSION']);
        $h->assertSame([403, 403, 200], array_column($r['answers'], 0));
        $h->assertTrue(str_starts_with($r['answers'][1][1]['error'], 'Yoast SEO looks after'), $r['answers'][1][1]['error']);
        $h->assertTrue(!isset($r['meta']['12']), 'Nothing was written.');
    });

    $h->run('content plugin: without WordPress\'s own HTML parser no head is touched, and that is said before a draft', function (Harness $h) use ($run, $signed): void {
        $page = '<html><head><title>Old</title></head><body></body></html>';
        $r = $run($h, [
            $signed(['op' => 'read', 'ref' => 'page/12/search_title', 'page' => $page]),
            $signed(['op' => 'read', 'ref' => 'page/12/search_title']),
            $signed(['op' => 'pages']),
        ], [], ['head' => [[$page, 'New', 'Words'], [$page, '', '']]]);
        $h->assertSame([$page, $page], $r['heads']);
        $h->assertContains('older than 6.5', $r['answers'][0][1]['left']);
        $h->assertTrue(!array_key_exists('left', $r['answers'][1][1]), 'Nothing is said of a page that was not sent.');
        $h->assertSame(false, $r['answers'][2][1]['search'], 'So the AI is never told of search titles here.');
    });

    $h->run('content plugin: a search title is compared and written in one step: while another write holds the page nothing is written', function (Harness $h) use ($run, $signed): void {
        $write = $signed(['op' => 'write', 'ref' => 'page/12/search_title', 'expect' => hash('sha256', ''), 'value' => 'Rooms']);
        $r = $run($h, [$write], [], ['locked' => true]);
        $h->assertSame([503], array_column($r['answers'], 0));
        $h->assertTrue(!isset($r['meta']['12']['_wgl_search_title']), 'Nothing was written.');
        $second = $signed(['op' => 'write', 'ref' => 'page/12/search_title', 'expect' => hash('sha256', ''), 'value' => 'Boats']);
        $r = $run($h, [$write, $second]);
        $h->assertSame([200, 409], array_column($r['answers'], 0), 'The lock is let go, and the second of two finds the page changed.');
        $h->assertSame('Rooms', $r['meta']['12']['_wgl_search_title']);
    });

    $h->run('content plugin: the shop page\'s own search title is not put on a search of its products', function (Harness $h) use ($run): void {
        $h->assertSame(12, $run($h, [], [], ['shop' => 'page'])['shown'], 'The shop itself is its page.');
        $h->assertSame(0, $run($h, [], [], ['shop' => 'search'])['shown'], 'A search is no page with a title of its own.');
    });

    // The rest needs WordPress's own parser: WGL_WORDPRESS=/path/to/wordpress php tests/run.php ContentPlugin
    $wordpress = rtrim((string) getenv('WGL_WORDPRESS'), '/\\');

    if (is_file($wordpress . '/wp-includes/html-api/class-wp-html-tag-processor.php')) {
        $h->run('content plugin: with WordPress\'s own parser a head is changed where it is sure and left whole where it is not', function (Harness $h) use ($run, $signed, $wordpress): void {
            $title = '<title>New</title>';
            $words = "\n" . '<meta name="description" content="Words" data-wgl-search>';
            $old = '<title>Old</title>';
            $own = '<meta name="description" content="old">';
            // What stands before and after the title in a head that is changed.
            $sure = [
                'a comment' => ['<!-- <title>c</title> -->', '<!-- ' . $own . ' -->'],
                'an empty comment' => ['<!-->', '<!-- x -->'],
                'a script that says title' => ['<script>var a="<title>js</title></head>";</script>', ''],
                'a comment that ends the head' => ['<!-- </head> -->', ''],
                'words that look like a description' => ['<meta property="og:title" content="Using name=description today">', ''],
                'a script inside an attribute' => ['<meta property="og:title" content="Use <script> safely">', '<script>x()</script>'],
                'a drawing inside an attribute' => ['<link rel="icon" href="data:image/svg+xml,<svg xmlns=\'x\'/>">', ''],
                'a comment inside an attribute' => ['<meta property="og:description" content="<!-- wp:par">', ''],
                'a pixel after the title' => ['', '<noscript><img src="p.gif"></noscript>'],
            ];
            // A description with our mark that the theme's own head holds: one is replaced, more are left and said.
            $mark = static fn (string $words): string => '<meta name="description" content="' . $words . '" data-wgl-search>';
            $marked = [
                'our mark after the title' => ['', $mark('Earlier')],
                'our mark before the title' => [$mark('Earlier'), '<meta name="x">'],
                'our mark on the kept words' => ['', $mark('Words')],
                'our mark in a noscript' => ['', '<noscript>' . $mark('Earlier') . '</noscript>'],
            ];
            $left = [
                'only a comment' => '<head><!-- ' . $old . ' --></head>',
                'a drawing with a title' => "<head><svg><title>Boat</title></svg>{$old}</head>",
                'nested templates' => "<head><template><template></template><title>Example</title></template>{$old}</head>",
                'two titles' => "<head>{$old}{$old}</head>",
                'a comment nobody closed' => "<head><!-- {$old}</head><body></body>",
                'a script nobody closed' => "<head>{$old}<script>x()</head><body></body>",
                'a pixel before the title' => "<head><noscript><img src=\"p.gif\"></noscript>{$old}</head>",
                'loose words' => "<head>Warning: x{$old}</head>",
                'no head' => '{"no":"head"}',
            ];
            // The theme's own description stays, ours is not printed beside it, and the title still goes in.
            $theirs = [
                'the theme\'s own description' => $own,
                'the theme prints the kept words itself' => "\n" . '<meta name="description" content="Words">',
                'an encoded name' => '<meta name="descr&#105;ption" content="x">',
                'a name with spaces' => '<meta name=" Description " content="x">',
                'a name without quotes' => '<meta content="a > b" name=description>',
                'two descriptions of the theme' => $own . $own,
                'two with our mark' => $mark('Words') . $mark('Words'),
                'one with our mark beside the theme\'s own' => $mark('Words') . $own,
            ];
            $heads = array_map(static fn (array $one): string => "<head>{$one[0]}{$old}{$one[1]}</head><body><title>B</title></body>", $sure + $marked) + array_map(static fn (string $tag): string => "<head>{$old}{$tag}</head>", $theirs) + $left;
            $want = array_map(static fn (array $one): string => "<head>{$one[0]}{$title}{$words}{$one[1]}</head><body><title>B</title></body>", $sure + array_map(static fn (array $one): array => preg_replace('/<meta name="description"[^>]*>/', '', $one), $marked)) + array_map(static fn (string $tag): string => "<head>{$title}{$tag}</head>", $theirs) + $left;
            $read = static fn (string $field, string $page): array => $signed(['op' => 'read', 'ref' => 'page/12/' . $field, 'page' => $page]);
            $r = $run($h, [
                $read('search_title', $heads['the theme\'s own description']),
                $read('search_description', $heads['the theme\'s own description']),
                $read('search_title', $left['two titles']),
                $read('search_title', $left['nested templates']),
                $read('search_description', "<head>{$old}</head>"),
                $read('search_description', $heads['two with our mark']),
            ], [], ['wordpress' => $wordpress, 'table' => array_values($heads), 'head' => array_merge(
                array_map(static fn (string $page): array => [$page, 'New', 'Words'], array_values($heads)),
                [["<head>{$old}{$own}</head>", 'Rooms & "boats" &amp;', '']],
                array_map(static fn (string $open): array => ['<head>' . str_repeat($open, 60000) . '</head>', 'New', 'Words'], ['<!-- ', '<script>', '<title>'])
            )]);
            $h->assertSame($want, array_combine(array_keys($heads), array_slice($r['heads'], 0, count($heads))));
            // The rule: what a draft is told and what the page prints are the same, for every head and every state.
            $checked = 0;
            foreach (array_combine(array_keys($heads), $r['table']) as $name => $rows) {
                foreach ($rows as $n => $row) {
                    $where = $name . ', row ' . $n . ': ' . json_encode($row);
                    $h->assertSame($row['go'] ? 1 : 0, $row['printed'], 'Told and printed agree: ' . $where);
                    $h->assertSame($row['titles'][0], $row['titles'][1], 'No second title: ' . $where);
                    $h->assertSame($row['descriptions'][0], $row['descriptions'][1], 'The theme\'s own stays: ' . $where);
                    $h->assertTrue($row['descriptions'][0] === null ? $row['whole'] : $row['descriptions'][2] <= max($row['descriptions'][3], $row['descriptions'][0] === 0 ? 1 : 0), 'No second description: ' . $where);
                    $checked++;
                }
            }
            $h->assertSame(count($heads) * 8, $checked, 'Every head, four states, two fields.');
            $h->assertSame('<head><title>Rooms &amp; &quot;boats&quot; &amp;amp;</title>' . $own . '</head>', $r['heads'][count($heads)], 'Escaped once, and read back by a browser as it was typed.');
            $h->assertSame(['', "this site's theme writes its own search description", "this site's theme writes its own search title beside the page's",
                'the top of this page could not be read for certain', '', 'this page holds more than one search description already'], array_map(static fn (array $a): string => $a[1]['left'], $r['answers']));
        });
    }

    $h->run('content plugin: a search title the database did not take is never called saved', function (Harness $h) use ($run, $signed): void {
        $write = static fn (string $from, string $to): array => $signed(['op' => 'write', 'ref' => 'page/12/search_title', 'expect' => hash('sha256', $from), 'value' => $to]);
        $r = $run($h, [$write('', 'Rooms'), $write('Rooms', "Rooms \u{1F6A4}"), $write('Rooms', '')], [], ['utf8' => true, 'stuck' => true]);
        $h->assertSame([200, 500, 500], array_column($r['answers'], 0));
        $h->assertSame('not saved', $r['answers'][1][1]['error']);
        $h->assertSame(['_wgl_search_title' => 'Rooms'], $r['meta']['12'], 'What was there before is there still.');
        $r = $run($h, [$write('', "Rooms \u{1F6A4}")]);
        $h->assertSame([200], array_column($r['answers'], 0), 'A database that takes it says so.');
    });

    $h->run('content plugin: a new page is only ever a draft, filtered, by an administrator; it is published only as it was reviewed', function (Harness $h) use ($run, $signed): void {
        $new = ['op' => 'create', 'type' => 'page', 'title' => 'Parking <b>here</b>', 'content' => "<p>It's free.</p><script>x()</script>", 'status' => 'publish'];
        $hold = static fn (string $content): array => ['title' => hash('sha256', 'Parking here'), 'content' => hash('sha256', $content)];
        $words = "<p>It's free.</p>x()";
        $set = static fn (string $to, string $from, array $more, int $id = 106): array => ['op' => 'write', 'ref' => 'page/' . $id . '/status', 'value' => $to, 'expect' => hash('sha256', $from)] + $more;
        $r = $run($h, [
            $signed($new + ['author' => 'ed@site.example']),
            $signed(['op' => 'create', 'type' => 'shop_order', 'title' => 'x', 'content' => 'x']),
            $signed(['op' => 'create', 'type' => 'page', 'title' => ' ', 'content' => 'x']),
            $signed($set('publish', 'draft', [])),
            $signed($set('publish', 'draft', ['hold' => $hold('something else')])),
            $signed($set('trash', 'draft', ['hold' => $hold($words)])),
            $signed($set('publish', 'draft', ['hold' => $hold($words)])),
            $signed($set('draft', 'publish', ['hold' => $hold($words)])),
            $signed($set('draft', 'publish', ['hold' => []], 12)),
            $signed(['op' => 'discard', 'ref' => 'page/12/status', 'hold' => $hold($words)]),
            $signed(['op' => 'discard', 'ref' => 'page/106/status', 'hold' => $hold('something else')]),
            $signed(['op' => 'discard', 'ref' => 'page/106/status', 'hold' => $hold($words)]),
            $signed(['op' => 'create', 'type' => 'post', 'title' => 'News', 'content' => 'x', 'author' => 'boss@site.example']),
        ]);
        $h->assertSame([200, 400, 400, 400, 409, 400, 200, 200, 404, 404, 409, 200, 200], array_column($r['answers'], 0));
        $h->assertSame(['kses on', 'insert draft'], array_values(array_slice(array_diff($r['calls'], ['slash']), 0, 2)), 'A draft whatever was asked for, with the filter on.');
        $h->assertSame([1, 7], [$r['posts']['106']['post_author'], $r['posts']['107']['post_author']], 'An editor is not made the author.');
        $h->assertSame($words, $r['answers'][0][1]['content'], 'The answer says what was saved.');
        $h->assertSame(['publish', 'trash'], [$r['posts']['12']['post_status'], $r['posts']['106']['post_status']], 'A page of the site is never taken off or binned.');
    });

    $h->run('content plugin: a published post is taken off to a draft and put back as it was; nothing else is', function (Harness $h) use ($run, $signed): void {
        $old = static fn (int $id, string $type, string $status, string $password = ''): array => ['ID' => $id, 'post_type' => $type, 'post_status' => $status,
            'post_password' => $password, 'post_title' => 'News ' . $id, 'post_content' => '<p>Old news.</p>', 'post_name' => 'news-' . $id,
            'post_date' => '2019-03-04 09:00:00', 'post_date_gmt' => '2019-03-04 09:00:00', 'post_modified' => '2019-05-06 10:11:12', 'post_modified_gmt' => '2019-05-06 10:11:12'];
        $posts = [40 => $old(40, 'post', 'publish'), 41 => $old(41, 'post', 'future'), 42 => $old(42, 'post', 'private'),
            43 => $old(43, 'post', 'publish', 'x'), 44 => $old(44, 'post', 'draft'), 45 => $old(45, 'page', 'publish'),
            46 => $old(46, 'post', 'publish'), 47 => $old(47, 'post', 'publish'), 48 => $old(48, 'post', 'pending')];
        $set = static fn (int $id, string $from, string $to, string $type = 'post'): array => $signed(['op' => 'write', 'ref' => $type . '/' . $id . '/status', 'value' => $to, 'expect' => hash('sha256', $from)]);

        $r = $run($h, [$set(40, 'publish', 'draft'), $set(40, 'draft', 'publish')], [], ['posts' => $posts]);
        $h->assertSame([200, 200], array_column($r['answers'], 0));
        $h->assertSame(array_map(strval(...), $posts[40]), array_map(strval(...), array_replace($posts[40], $r['posts']['40'])), 'Status, address and both dates as they were.');
        $h->assertTrue(!isset($r['meta']['40']['_wgl_off']), 'No mark is left on it.');

        $refused = $run($h, [$set(41, 'future', 'draft'), $set(42, 'private', 'draft'), $set(43, 'publish', 'draft'), $set(44, 'draft', 'publish'),
            $set(45, 'publish', 'draft', 'page'), $set(48, 'pending', 'draft'), $set(46, 'publish', 'trash'), $set(46, 'draft', 'publish'), $set(40, 'draft', 'draft')], [], ['posts' => $posts]);
        $h->assertSame([404, 404, 404, 404, 404, 404, 400, 409, 409], array_column($refused['answers'], 0));
        $h->assertNotContains('update ', (string) json_encode($refused['calls']), 'Nothing was written.');

        // "Taken off" again on a draft somebody has since saved would mark their words as ours.
        $again = $run($h, [$set(46, 'publish', 'draft'), ['person' => 46], $set(46, 'draft', 'draft'), $set(46, 'draft', 'publish')], [], ['posts' => $posts]);
        $h->assertSame([200, 409, 409], array_column($again['answers'], 0));
        $h->assertSame('draft', $again['posts']['46']['post_status']);

        // A person saved it, or published it, while it was off: neither is undone over them.
        $r = $run($h, [
            $set(46, 'publish', 'draft'), ['person' => 46], $set(46, 'draft', 'publish'),
            $set(47, 'publish', 'draft'), ['person' => 47, 'set' => ['post_status' => 'publish']], $set(47, 'draft', 'publish'),
        ], [], ['posts' => $posts]);
        $h->assertSame([200, 409, 200, 409], array_column($r['answers'], 0));
        $h->assertSame(['draft', 'publish'], [$r['posts']['46']['post_status'], $r['posts']['47']['post_status']]);
        $h->assertNotContains('delete ', (string) json_encode($r['calls']), 'Nothing is deleted.');
    });

    $h->run('content plugin: a new page goes after the pages a menu lists, never before the first', function (Harness $h) use ($run, $signed): void {
        $make = static fn (string $title): array => $signed(['op' => 'create', 'type' => 'page', 'title' => $title, 'content' => 'x']);
        $hold = ['title' => hash('sha256', 'First'), 'content' => hash('sha256', 'x')];
        $r = $run($h, [
            $make('First'),
            $signed(['op' => 'write', 'ref' => 'page/106/status', 'value' => 'publish', 'expect' => hash('sha256', 'draft'), 'hold' => $hold]),
            $make('Another'),
        ]);
        $h->assertSame([200, 200, 200], array_column($r['answers'], 0));
        $h->assertSame([1, 2], [$r['posts']['106']['menu_order'], $r['posts']['107']['menu_order']]);
    });

    $h->run('content plugin: Undo puts what Webgentic made in the bin, only while nobody has saved it since, and deletes nothing', function (Harness $h) use ($run, $signed): void {
        $make = static fn (string $type): array => $signed(['op' => 'create', 'type' => $type, 'title' => 'Parking', 'content' => 'Free.']);
        $hold = ['title' => hash('sha256', 'Parking'), 'content' => hash('sha256', 'Free.')];
        $set = static fn (int $id, string $from, string $to): array => $signed(['op' => 'write', 'ref' => 'page/' . $id . '/status', 'value' => $to, 'expect' => hash('sha256', $from), 'hold' => $to === 'publish' ? $hold : []]);
        $remove = static fn (int $id): array => $signed(['op' => 'remove', 'ref' => 'page/' . $id . '/status', 'hold' => $hold]);
        $r = $run($h, [
            $make('page'), $make('page'), $make('page'), $make('page'),
            $remove(106),
            ['person' => 107], $remove(107),
            $set(108, 'draft', 'publish'), $remove(108), $set(108, 'publish', 'draft'), $remove(108),
            // Saved by a person while it was live: our own taking it off does not hide that.
            $set(109, 'draft', 'publish'), ['person' => 109], $set(109, 'publish', 'draft'), $remove(109),
        ]);
        $h->assertSame([200, 200, 200, 200, 200, 409, 200, 409, 200, 200, 200, 200, 409], array_column($r['answers'], 0));
        $h->assertSame(['trash', 'draft', 'trash', 'draft'], array_map(static fn (string $id): string => (string) ($r['posts'][$id]['post_status'] ?? 'deleted'), ['106', '107', '108', '109']));
        $h->assertNotContains('delete ', (string) json_encode($r['calls']), 'Nothing is deleted for good.');

        // A page the owner has since made the front page does not move its saved time.
        $front = $run($h, [$make('page'), $remove(106)], [], ['options' => ['page_on_front' => 106]]);
        $h->assertSame([200, 409], array_column($front['answers'], 0));
        $h->assertSame('draft', $front['posts']['106']['post_status']);

        // A WordPress whose bin is switched off would delete: then it is left.
        $none = $run($h, [$make('page'), $remove(106)], [], ['nobin' => true]);
        // Not 409: that says a person changed it, and nobody has.
        $h->assertSame([200, 422], array_column($none['answers'], 0));
        $h->assertSame('draft', $none['posts']['106']['post_status']);
    });

    $h->run('content plugin: a new page the owner has since made the home page is not taken off the site', function (Harness $h) use ($run, $signed): void {
        $hold = ['title' => hash('sha256', 'Parking'), 'content' => hash('sha256', 'Free.')];
        $set = static fn (string $from, string $to): array => $signed(['op' => 'write', 'ref' => 'page/106/status', 'value' => $to, 'expect' => hash('sha256', $from), 'hold' => $to === 'publish' ? $hold : []]);
        $asked = [$signed(['op' => 'create', 'type' => 'page', 'title' => 'Parking', 'content' => 'Free.']), $set('draft', 'publish'), $set('publish', 'draft')];

        foreach (['page_on_front', 'page_for_posts'] as $which) {
            $r = $run($h, $asked, [], ['options' => ['show_on_front' => 'page', $which => 106]]);
            $h->assertSame([200, 200, 422], array_column($r['answers'], 0));
            $h->assertSame('publish', $r['posts']['106']['post_status']);
        }

        // The front is the latest posts: a page number left in the setting shows nowhere.
        $r = $run($h, $asked, [], ['options' => ['show_on_front' => 'posts', 'page_on_front' => 106]]);
        $h->assertSame([200, 200, 200], array_column($r['answers'], 0));
    });

    $h->run('content plugin: a page Webgentic made that is scheduled, private, pending or passworded since is changed, not gone', function (Harness $h) use ($run, $signed): void {
        $read = static fn (int $id): array => $signed(['op' => 'read', 'ref' => 'page/' . $id . '/status']);
        $requests = [];

        foreach ([['post_status' => 'future'], ['post_status' => 'private'], ['post_status' => 'pending'], ['post_password' => 'x'], ['post_status' => 'trash']] as $set) {
            $requests = [...$requests, $signed(['op' => 'create', 'type' => 'page', 'title' => 'Parking', 'content' => 'Free.'])];
        }

        $r = $run($h, [
            ...$requests,
            ['person' => 106, 'set' => ['post_status' => 'future']], ['person' => 107, 'set' => ['post_status' => 'private']],
            ['person' => 108, 'set' => ['post_status' => 'pending']], ['person' => 109, 'set' => ['post_password' => 'x']],
            ['person' => 110, 'set' => ['post_status' => 'trash']],
            $read(106), $read(107), $read(108), $read(109), $read(110), $read(999),
            // A private page Webgentic did not make stays unknown to it.
            $read(17),
        ]);
        $h->assertSame([200, 200, 200, 200, 200, 409, 409, 409, 409, 404, 404, 404], array_column($r['answers'], 0));
        $h->assertSame('changed', $r['answers'][5][1]['error']);
    });

    $h->run('content plugin: a new page edited through Webgentic can still go to the bin; one with no saved mark says so', function (Harness $h) use ($run, $signed): void {
        $make = static fn (): array => $signed(['op' => 'create', 'type' => 'page', 'title' => 'Parking', 'content' => 'Free.']);
        $hold = ['title' => hash('sha256', 'Parking'), 'content' => hash('sha256', 'Free.')];
        $write = static fn (int $id, string $field, string $was, string $value): array => $signed(['op' => 'write', 'ref' => 'page/' . $id . '/' . $field, 'value' => $value, 'expect' => hash('sha256', $was)]);
        $status = static fn (int $id, string $from, string $to): array => $signed(['op' => 'write', 'ref' => 'page/' . $id . '/status', 'value' => $to, 'expect' => hash('sha256', $from), 'hold' => $to === 'publish' ? $hold : []]);
        $remove = static fn (int $id): array => $signed(['op' => 'remove', 'ref' => 'page/' . $id . '/status', 'hold' => $hold]);
        // Edited and the edit undone, both by Webgentic.
        $edit = static fn (int $id): array => [$write($id, 'content', 'Free.', 'Free at night.'), $write($id, 'content', 'Free at night.', 'Free.'),
            $write($id, 'title', 'Parking', 'Cars'), $write($id, 'title', 'Cars', 'Parking')];
        $r = $run($h, [
            $make(), $make(), $make(),
            $status(106, 'draft', 'publish'), ...$edit(106), $status(106, 'publish', 'draft'), $remove(106),
            // A person's save before our write stays seen.
            $status(107, 'draft', 'publish'), ['person' => 107], ...[...$edit(107), $status(107, 'publish', 'draft'), $remove(107)],
            ['unmark' => 108], $remove(108),
        ]);
        $h->assertSame([200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 200, 409, 422], array_column($r['answers'], 0));
        $h->assertSame(['trash', 'draft', 'draft'], array_map(static fn (string $id): string => (string) $r['posts'][$id]['post_status'], ['106', '107', '108']));
        $h->assertSame('made before pages could be removed', $r['answers'][17][1]['error']);
    });

    $h->run('content plugin: the list of pages holds no draft, private page, order or page with a password', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [$signed(['op' => 'pages'])]);
        $h->assertSame(['page/12/content', 'page/14/content'], array_column($r['answers'][0][1]['items'], 'ref'));
    });

    $h->run('content plugin: the page that lists the latest posts says its own words are never shown, and what draws its address', function (Harness $h) use ($run, $signed): void {
        // Settings > Reading: a static front page, and page 12 as the posts page. A block theme whose own file draws it.
        $posts = ['options' => ['show_on_front' => 'page', 'page_for_posts' => '12']];
        $file = ['block' => true, 'template' => ['slug' => 'index', 'theme' => 'demo', 'source' => 'theme', 'wp_id' => null]];
        $ask = static fn (): array => [$signed(['op' => 'pages']), $signed(['op' => 'read', 'ref' => 'page/12/content']), $signed(['op' => 'find', 'word' => 'arbour'])];
        $r = $run($h, $ask(), [], $posts + ['theme' => $file, 'files' => ['wp-content/themes/demo/templates/index.html']]);
        $items = array_column($r['answers'][0][1]['items'], null, 'ref');
        $h->assertSame(['posts', 'wp-content/themes/demo/templates/index.html'], [$items['page/12/content']['shows'] ?? null, $items['page/12/content']['by'] ?? null], 'The list says so.');
        $h->assertSame(['', ''], [$items['page/14/content']['shows'] ?? null, $items['page/14/content']['by'] ?? null], 'Any other page shows its own words.');
        $h->assertSame('posts', $r['answers'][1][1]['item']['shows'] ?? null, 'One page read by itself says so too.');
        $h->assertSame(['page/14/content'], array_column($r['answers'][2][1]['items'], 'ref'), 'Words nobody is shown are not where a word on the site is.');
        $h->assertSame([['home', ['home.php', 'index.php'], '']], array_values(array_unique($r['asked'], SORT_REGULAR)), 'WordPress is asked for the template of the list of posts, by its own order.');

        // The same template changed in the Site Editor is kept in the database, and the theme's file is no longer used.
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => ['block' => true, 'template' => ['slug' => 'index', 'theme' => 'demo', 'source' => 'custom', 'wp_id' => 31]], 'files' => ['wp-content/themes/demo/templates/index.html']]);
        $h->assertSame('wp_template/31/content', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content']);

        // A block theme that has a home.php too: WordPress draws the list with it, because index.html is the less exact match.
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => $file, 'files' => ['wp-content/themes/demo/templates/index.html', 'wp-content/themes/demo/home.php', 'wp-content/themes/demo/index.php']]);
        $h->assertSame('wp-content/themes/demo/home.php', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content']);
        $h->assertSame([['home', ['home.php'], 'home.php']], array_values(array_unique($r['asked'], SORT_REGULAR)), 'Only a block template as exact as the PHP file is asked for.');
        // With an index.php only, as block themes often carry: the block template is as exact, and takes its place.
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => $file, 'files' => ['wp-content/themes/demo/templates/index.html', 'wp-content/themes/demo/index.php']]);
        $h->assertSame('wp-content/themes/demo/templates/index.html', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content']);

        // A child theme that has no such template of its own: the file is the one of the theme it is a child of.
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => ['block' => true, 'child' => 'kid', 'template' => ['slug' => 'index', 'theme' => 'kid', 'source' => 'theme', 'wp_id' => null]],
            'files' => ['wp-content/themes/demo/templates/index.html', 'wp-content/themes/kid/style.css']]);
        $h->assertSame('wp-content/themes/demo/templates/index.html', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content']);
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => ['block' => true, 'child' => 'kid', 'template' => ['slug' => 'index', 'theme' => 'kid', 'source' => 'theme', 'wp_id' => null]],
            'files' => ['wp-content/themes/demo/templates/index.html', 'wp-content/themes/kid/templates/index.html']]);
        $h->assertSame('wp-content/themes/kid/templates/index.html', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content'], 'Its own comes first.');

        // A theme of PHP files: home.php before index.php, as WordPress chooses. One WordPress cannot find is not guessed.
        $classic = ['block' => false, 'template' => null];
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => $classic, 'files' => ['wp-content/themes/demo/index.php', 'wp-content/themes/demo/home.php']]);
        $h->assertSame('wp-content/themes/demo/home.php', array_column($r['answers'][0][1]['items'], 'by', 'ref')['page/12/content']);
        $r = $run($h, [$signed(['op' => 'pages'])], [], $posts + ['theme' => $classic]);
        $h->assertSame(['posts', ''], [$r['answers'][0][1]['items'][0]['shows'], $r['answers'][0][1]['items'][0]['by']]);

        // A PHP template that reads which page lists the posts may print that page's words itself: nothing is claimed
        // of it, and the page is found and read as any other. A theme that prints them by another road says so itself.
        $r = $run($h, $ask(), [], $posts + ['theme' => $classic, 'files' => ['wp-content/themes/demo/index.php']]);
        $h->assertSame('posts', $r['answers'][0][1]['items'][0]['shows'], 'A PHP template that does not read it prints the posts only.');
        $own = static fn (Harness $h, array $more): array => $run($h, $ask(), [], $more + $posts + ['theme' => $classic]);
        $r = $own($h, ['files' => ['wp-content/themes/demo/home.php'], 'sources' => ['wp-content/themes/demo/home.php' => '<?php echo get_post_field("post_content", get_option("page_for_posts"));']]);
        $h->assertSame(['', ''], [$r['answers'][0][1]['items'][0]['shows'], $r['answers'][0][1]['items'][0]['by']]);
        $h->assertSame(['page/12/content', 'page/14/content'], array_column($r['answers'][2][1]['items'], 'ref'));
        // At that address the page is WordPress's "queried object": a template that reads it may print its words too.
        $r = $own($h, ['files' => ['wp-content/themes/demo/index.php'], 'sources' => ['wp-content/themes/demo/index.php' => '<?php echo apply_filters("the_content", get_queried_object()->post_content);']]);
        $h->assertSame('', $r['answers'][0][1]['items'][0]['shows']);
        // Its ID is enough to print its words, and PHP reads a function's name in any case: both are a template that reads it.
        foreach (['<?php echo get_post_field("post_content", get_queried_object_id());', '<?php echo Get_Queried_Object()->post_content;'] as $reads) {
            $r = $own($h, ['files' => ['wp-content/themes/demo/index.php'], 'sources' => ['wp-content/themes/demo/index.php' => $reads]]);
            $h->assertSame('', $r['answers'][0][1]['items'][0]['shows'], $reads);
        }
        // Named only in a comment, or in the page's own words outside the PHP: the template reads nothing, and prints the posts only.
        foreach (["<?php\n// Not get_queried_object(): page_for_posts is not shown here.\n/* get_queried_object_id() */\n# page_for_posts\nget_header();", "<p>page_for_posts get_queried_object()</p>\n<?php get_header(); ?>\n<!-- get_queried_object -->"] as $names) {
            $r = $own($h, ['files' => ['wp-content/themes/demo/index.php'], 'sources' => ['wp-content/themes/demo/index.php' => $names]]);
            $h->assertSame(['posts', 'wp-content/themes/demo/index.php'], [$r['answers'][0][1]['items'][0]['shows'], $r['answers'][0][1]['items'][0]['by']], $names);
        }
        // A name inside a string can be called: that is code.
        $r = $own($h, ['files' => ['wp-content/themes/demo/index.php'], 'sources' => ['wp-content/themes/demo/index.php' => '<?php echo call_user_func("get_queried_object")->post_content;']]);
        $h->assertSame('', $r['answers'][0][1]['items'][0]['shows']);
        $r = $own($h, ['files' => ['wp-content/themes/demo/index.php'], 'filters' => ['webgentic_local_posts_page_content_shown' => true]]);
        $h->assertSame('', $r['answers'][0][1]['items'][0]['shows']);
        // A block template's file is not PHP that could print anything: the same words in it change nothing.
        $r = $own($h, ['theme' => $file, 'files' => ['wp-content/themes/demo/templates/index.html'], 'sources' => ['wp-content/themes/demo/templates/index.html' => '<!-- page_for_posts get_queried_object -->']]);
        $h->assertSame(['posts', 'wp-content/themes/demo/templates/index.html'], [$r['answers'][0][1]['items'][0]['shows'], $r['answers'][0][1]['items'][0]['by']]);

        // The front page lists the posts, and a posts page chosen earlier is an ordinary page again.
        $r = $run($h, $ask(), [], ['options' => ['show_on_front' => 'posts', 'page_for_posts' => '12'], 'theme' => $file]);
        $h->assertSame('', $r['answers'][0][1]['items'][0]['shows']);
        $h->assertSame(['page/12/content', 'page/14/content'], array_column($r['answers'][2][1]['items'], 'ref'));

        // The theme the site uses, as WordPress has it: the folder, and the one it is a child of. Never one outside the site.
        $r = $run($h, [$signed(['op' => 'site'])], [], ['theme' => $file, 'files' => ['wp-content/themes/demo/style.css']]);
        $h->assertSame([200, ['wp-content/themes/demo']], [$r['answers'][0][0], $r['answers'][0][1]['themes']]);
        $r = $run($h, [$signed(['op' => 'site'])], [], ['theme' => $file + ['child' => 'kid'], 'files' => ['wp-content/themes/demo/style.css', 'wp-content/themes/kid/style.css']]);
        $h->assertSame(['wp-content/themes/kid', 'wp-content/themes/demo'], $r['answers'][0][1]['themes']);
        $r = $run($h, [$signed(['op' => 'site'])], [], ['theme' => $file + ['child' => '../../..'], 'files' => ['wp-content/themes/demo/style.css']]);
        $h->assertSame([], $r['answers'][0][1]['themes'], 'A theme outside the site is not named, and the theme it is a child of is not named in its place.');
        $r = $run($h, [$signed(['op' => 'site'])], [], ['theme' => $file + ['child' => 'gone'], 'files' => ['wp-content/themes/demo/style.css']]);
        $h->assertSame([], $r['answers'][0][1]['themes'], 'Nor when its folder is not there.');

        // What an earlier change put there can still be taken back: Undo writes the words it found.
        $r = $run($h, [$signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<p>Welcome to the harbour.</p>'), 'value' => ''])], [], $posts + ['theme' => $file]);
        $h->assertSame([200, ''], [$r['answers'][0][0], $r['posts']['12']['post_content']]);
    });

    $h->run('content plugin: a picture is known by its bytes; only its own, unused pictures are taken out', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $r = $run($h, [
            $signed(['op' => 'media', 'name' => 'shell.php', 'data' => base64_encode('<?php x();')]),
            $signed(['op' => 'media', 'name' => '../../The Quay.php', 'alt' => 'The quay', 'data' => $png]),
            $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<p>Welcome to the harbour.</p>'), 'value' => '<img src="https://site.example.test/the-quay-7k2.png" alt="">']),
            $signed(['op' => 'media_discard', 'id' => 106]),
            $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<img src="https://site.example.test/the-quay-7k2.png" alt="">'), 'value' => '<p>x</p>']),
            $signed(['op' => 'media_discard', 'id' => 106]),
            $signed(['op' => 'media_discard', 'id' => 12]),
        ]);
        $h->assertSame([400, 200, 200, 409, 200, 200, 404], array_column($r['answers'], 0));
        $h->assertSame('https://site.example.test/the-quay-7k2.png', $r['answers'][1][1]['url'], 'The name is made plain, nobody can guess the rest, and the ending comes from the picture.');
        $h->assertSame('The quay', $r['meta']['106']['_wp_attachment_image_alt']);
    });

    $h->run('content plugin: a picture is private until its page is published, and only its own are shown', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $r = $run($h, [$signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png])]);
        $h->assertSame('private', $r['posts']['106']['post_status'], 'WordPress lists it to nobody who is not signed in.');
        $r = $run($h, [$signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png]), $signed(['op' => 'media_show', 'id' => 106])]);
        $h->assertSame('private', $r['posts']['106']['post_status'], 'Taken out of the page before Publish: never published.');
        $use = $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<p>Welcome to the harbour.</p>'), 'value' => '[box image="106"]']);
        $r = $run($h, [$signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png]), $use, $signed(['op' => 'media_show', 'id' => 106]), $signed(['op' => 'media_show', 'id' => 106]), $signed(['op' => 'media_show', 'id' => 12])]);
        $h->assertSame([200, 200, 200, 200, 404], array_column($r['answers'], 0));
        $h->assertSame('inherit', $r['posts']['106']['post_status']);
    });

    $h->run('content plugin: a waiting picture is at no address, editors see it, and Publish puts it there', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $keep = str_repeat('a', 32);
        $media = static fn (string $keep): array => $signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png, 'keep' => $keep]);
        $html = '<img src="https://site.example.test/up/quay-abcdefgh12345678.png" srcset="/up/quay-abcdefgh12345678-300x200.png 300w, /up/quay-abcdefgh12345678.png 900w"><img src="/up/old.png">';
        $with = ['letters' => 'ABCDefgh12345678', 'html' => $html];
        $all = ['quay-abcdefgh12345678-300x200.png', 'quay-abcdefgh12345678.png'];

        $r = $run($h, [
            $media($keep), $signed(['op' => 'media_place', 'id' => 106, 'if_used' => true]), $signed(['op' => 'media_place', 'id' => 106]),
            $signed(['op' => 'media_hide', 'id' => 106, 'keep' => $keep]), $signed(['op' => 'media_hide', 'id' => 106, 'keep' => str_repeat('c', 32)]),
            $signed(['op' => 'media_hide', 'id' => 12, 'keep' => $keep]), $signed(['op' => 'media_place', 'id' => 12]),
        ], [], $with);
        $h->assertSame([200, 200, 200, 200, 500, 404, 404], array_column($r['answers'], 0));
        $h->assertSame([[], [], $all, [], []], array_slice($r['files'], 0, 5), 'No size of it is left where visitors can ask for it.');
        $h->assertSame([true, 'https://site.example.test/quay-abcdefgh12345678.png'], [$r['answers'][0][1]['kept'], $r['answers'][0][1]['url']]);
        $h->assertSame([false, true], [$r['answers'][1][1]['placed'], $r['answers'][2][1]['placed']], 'A draft that does not show it does not put it there.');
        $own = 'https://site.example.test/?wgl_picture=106';
        $h->assertSame('<img src="' . $own . '" srcset="' . $own . ' 300w, ' . $own . ' 900w"><img src="/up/old.png">', $r['html']);

        foreach (['', 'reader'] as $who) {
            $h->assertSame($html, $run($h, [$media($keep)], [], ['who' => $who] + $with)['html'], 'Only somebody who may add pictures is told where.');
        }

        // Published: an ordinary picture, and nothing is kept.
        $use = $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<p>Welcome to the harbour.</p>'), 'value' => $html]);
        $r = $run($h, [$media($keep), $signed(['op' => 'media_place', 'id' => 106]), $use, $signed(['op' => 'media_show', 'id' => 106]), $signed(['op' => 'media_hide', 'id' => 106, 'keep' => $keep])], [], $with);
        $h->assertSame([200, 200, 200, 200, 404], array_column($r['answers'], 0), 'One that is published is not taken away again.');
        $h->assertSame([$all, $html, 'inherit'], [$r['files'][4], $r['html'], $r['posts']['106']['post_status']]);

        // Rejected: a setting that happens to hold the same number does not show a picture that was
        // never on the website. A page that names it does.
        $throw = $signed(['op' => 'media_discard', 'id' => 106]);

        foreach ([['wp_options', 'option_value', '106', 200], ['wp_postmeta', 'meta_value', '104,106', 200], ['wp_options', 'option_value', '/up/quay-abcdefgh12345678.png', 409], ['wp_posts', 'post_content', '[box image="106"]', 409]] as [$table, $column, $value, $code]) {
            $h->assertSame($code, $run($h, [$media($keep), $throw], [[$table, $column, $value]], $with)['answers'][1][0], $table . ' ' . $value);
        }

        // A file this site cannot read, or that holds something else: as before, at an address nobody can guess.
        foreach ([str_repeat('b', 32), str_repeat('c', 32), '../pictures/' . $keep, ''] as $other) {
            $r = $run($h, [$media($other)], [], $with);
            $h->assertSame([false, $all, $html], [$r['answers'][0][1]['kept'], $r['files'][0], $r['html']], $other);
        }
    });

    $h->run('content plugin: the pictures to choose from are the published ones, each with a small copy', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $media = $signed(['op' => 'media', 'name' => 'quay.png', 'alt' => 'The quay', 'data' => $png]);
        $use = $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', '<p>Welcome to the harbour.</p>'), 'value' => '[box image="106"]']);
        $list = static fn (): array => $signed(['op' => 'media_list', 'word' => '', 'from' => 0]);
        $all = static fn (array $more = []): array => $run($h, [$media, $list(), $use, $signed(['op' => 'media_show', 'id' => 106]), $list()], [], $more)['answers'];
        $r = $all();
        $h->assertSame([], $r[1][1]['items'], 'Not one that waits for Publish.');
        $h->assertSame([[106, 'https://site.example.test/quay-7k2.png', 'quay-7k2.png', 'The quay', 900, 'data:image/png;base64,' . $png]], array_map(
            static fn (array $one): array => [$one['id'], $one['url'], $one['name'], $one['alt'], $one['width'], $one['small']],
            $r[4][1]['items']
        ));
        $draft = $all(['parent' => 'draft'])[4][1];
        $h->assertSame([[], 1], [$draft['items'], $draft['next']], 'Nor one that belongs to a page nobody can see yet; the next look goes on past it.');
    });

    $h->run('content plugin: a picture used by its number only, or by a smaller size, is not taken out', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $was = '<p>Welcome to the harbour.</p>';

        foreach (['[box image="106"]' => 409, '[gallery ids="4,106,9"]' => 409, '<!-- wp:acme/slide {"pic":106} /-->' => 409, '<img src="/up/quay-7k2-300x200.png">' => 409, '<p>Room 106, by the quay</p>' => 200] as $use => $code) {
            $r = $run($h, [
                $signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png]),
                $signed(['op' => 'write', 'ref' => 'page/12/content', 'expect' => hash('sha256', $was), 'value' => $use]),
                $signed(['op' => 'media_discard', 'id' => 106]),
            ]);
            $h->assertSame([200, 200, $code], array_column($r['answers'], 0), (string) $use);
        }
    });

    $h->run('the mu-plugin names the registered shortcodes to a signed request only', function (Harness $h) use ($run, $signed): void {
        $r = $run($h, [$signed(['op' => 'codes']), $signed(['op' => 'codes'], str_repeat('x', 64))]);
        $h->assertSame([200, ['ok' => true, 'codes' => []]], $r['answers'][0]);
        $h->assertSame(403, $r['answers'][1][0]);
    });

    $h->run('content plugin: a picture used in a list, an excerpt, a field or a setting is not taken out; a longer number or name is not a use', function (Harness $h) use ($run, $signed): void {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $page = ['wp_posts', 'post_content'];
        $field = ['wp_postmeta', 'meta_value'];
        $option = ['wp_options', 'option_value'];
        $used = [
            [...$page, '[gallery ids="4, 106, 9"]'], [...$page, '[gallery ids="106, 4"]'], [...$page, "[gallery ids='4, 106']"],
            [...$page, "[gallery ids='106,4']"], [...$page, '[gallery ids=4,106 columns=2]'], [...$page, '<!-- wp:acme/slide {"pic": 106} /-->'],
            [...$page, "{\"pics\": [ 4, 106 ]}"], [...$page, '<div data-pic="&quot;106&quot;">'], [...$page, '[vc items="%7B%22pic%22%3A%22106%22%7D"]'],
            [...$page, '<img class="wp-image-106" src="x">'], [...$page, '<a href="/?attachment_id=106">x</a>'],
            [...$page, 'https:\/\/site.example.test\/up\/quay-7k2.png'], [...$page, '<img src="/up/quay-7k2-e1766800000-300x200.png">'],
            [...$page, '<img src="/up/quay-7k2-scaled.png">'], [...$page, '<img src="/up/quay-7k2-300x200.webp">'], [...$page, '<img src="/up/quay-7k2.png.webp">'],
            ['wp_posts', 'post_excerpt', '<img src="/up/quay-7k2.png" alt="">'], ['wp_posts', 'post_excerpt', '[gallery ids="4, 106"]'],
            [...$field, '106'], [...$field, '104,106'], [...$field, '106,104'], [...$field, '104, 106, 9'], [...$field, '104|106'],
            [...$field, 'a:1:{s:3:"ids";s:7:"104;106";}'], [...$page, '<div data-ids="104 106">'], [...$page, '[slide pic="image:106|size:full"]'],
            [...$field, 'a:2:{i:0;i:4;i:1;i:106;}'], [...$field, 'a:1:{i:0;s:3:"106";}'], [...$field, '{\"id\":\"106\"}'], [...$field, '2026/12/quay-7k2.png'],
            ['wp_termmeta', 'meta_value', '106'], [...$option, 'a:1:{s:11:"custom_logo";i:106;}'],
            ['wp_termmeta', 'drop', ''],
        ];
        $free = [
            [...$page, '<img class="wp-image-1060" src="x">'], [...$page, '<img src="/up/quay-7k2side.png">'], [...$page, '<img src="/up/old-quay-7k2.png">'],
            [...$page, '<img src="/up/quay-7k2-2.png">'], [...$page, '<a href="/quay/">The quay</a>'],
            [...$page, '<a href="/up/quay-7k2.pdf">x</a>'], [...$page, '<link href="/up/quay-7k2.css">'], [...$page, '<img src="/up/old.quay-7k2.png">'],
            [...$page, '<p style="z-index:106;">x</p>'], [...$page, '<p style="z-index: 106; color: red">x</p>'], [...$page, '[gallery ids="1060, 2106, 9"]'],
            [...$page, '{"pic": 1060}'], [...$page, '<p>Room 106, by the quay.</p>'], [...$page, ''],
            [...$field, '1060,2106'], [...$field, '1061'], [...$option, 'a:1:{s:11:"custom_logo";i:1060;}'],
        ];

        foreach ([409 => $used, 200 => $free] as $code => $cases) {
            foreach ($cases as $row) {
                $r = $run($h, [$signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png]), $signed(['op' => 'media_discard', 'id' => 106])], [$row]);
                $h->assertSame([200, $code], array_column($r['answers'], 0), implode(' ', $row));
            }
        }

        // More rows that only look alike than are read at once, and the use after them.
        $rows = array_fill(0, 60, [...$field, '1060']);
        $ask = static fn (): array => [$signed(['op' => 'media', 'name' => 'quay.png', 'data' => $png]), $signed(['op' => 'media_discard', 'id' => 106])];
        $h->assertSame([200, 200], array_column($run($h, $ask(), $rows)['answers'], 0));
        $h->assertSame([200, 409], array_column($run($h, $ask(), [...$rows, [...$field, '104,106']])['answers'], 0));
    });
};
