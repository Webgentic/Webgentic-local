<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Another plugin can fail after WooCommerce has written a product's words: they are live then.
 * The plugin's answer has to say what the shop holds, or no Undo is offered for a live change.
 * Run for real in a separate PHP process, against a stand-in as in ProductWriteTest.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
    $secret = str_repeat('s', 40);

    $run = static function (Harness $h, string $field, string $old, string $new, string $fails, string $with = 'RuntimeException') use ($plugin, $secret): array {
        $dir = $h->tempDir('wgl-wp-late');
        file_put_contents($dir . '/cms-secret.php', '<?php return ' . var_export([
            'secret' => $secret, 'return_url' => 'https://agent.example.test/auth/cms/callback', 'preview_root' => $dir,
        ], true) . ';');
        $stub = <<<'PHP'
        <?php
        $o = json_decode((string) file_get_contents($argv[1]), true);
        @mkdir($o['dir'] . '/site');
        define('ABSPATH', $o['dir'] . '/site/');
        define('WEBGENTIC_LOCAL_SECRET_FILE', $o['dir'] . '/cms-secret.php');
        // The database, and WordPress's own copy of it, which is out of date until it is cleared.
        $GLOBALS['stored'] = ['ID' => 58, 'post_type' => 'product', 'post_status' => 'publish', 'post_password' => '', 'post_title' => 'Belt', 'post_content' => '<p>Real leather.</p>', 'post_excerpt' => ''];
        $GLOBALS['cached'] = $GLOBALS['stored'];
        $GLOBALS['hooks'] = [];
        $GLOBALS['kses'] = 'on';
        function add_filter($n, $c, $p = 10, $a = 1) {}
        function add_action($n, $c, $p = 10, $a = 1) { $GLOBALS['hooks'][$n][] = $c; }
        function remove_action($n, $c, $p = 10) { $GLOBALS['hooks'][$n] = array_filter($GLOBALS['hooks'][$n] ?? [], fn ($x) => $x !== $c); }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function home_url($path = '') { return 'https://site.example.test' . $path; }
        function get_transient($k) { return false; }
        function set_transient($k, $v, $t) { return true; }
        function get_post($id) { return (object) $GLOBALS['cached']; }
        function clean_post_cache($id) { $GLOBALS['cached'] = $GLOBALS['stored']; }
        function get_post_meta($id, $key, $single) { return ''; }
        function get_permalink($post) { return 'https://site.example.test/?p=' . $post->ID; }
        function kses_remove_filters() { $GLOBALS['kses'] = 'off'; }
        function kses_init() { $GLOBALS['kses'] = 'on'; }
        final class StubProduct {
            private array $changes = [];
            public function get_id() { return 58; }
            public function get_type() { return 'simple'; }
            public function get_manage_stock($context = 'view') { return false; }
            public function get_changes() { return $this->changes; }
            public function set_name($v) { $this->changes['name'] = $v; }
            public function set_description($v) { $this->changes['description'] = $v; }
            public function save() {
                foreach ($GLOBALS['hooks']['woocommerce_before_product_object_save'] ?? [] as $c) { $c($this, null); }
                $fail = fn () => throw new ($GLOBALS['o']['with'])('another plugin');
                if ($GLOBALS['o']['fails'] === 'before') { $fail(); }
                foreach (['name' => 'post_title', 'description' => 'post_content'] as $k => $column) {
                    if (isset($this->changes[$k])) { $GLOBALS['stored'][$column] = $this->changes[$k]; }
                }
                if ($GLOBALS['o']['fails'] === 'after') { $fail(); }
                return 58;
            }
        }
        final class WC_Product_Factory { public static function get_product_type($id) { return 'simple'; } }
        function wc_get_product($id) { return new StubProduct(); }
        // Only a request's single-use number is written through this, and each here is new.
        $GLOBALS['wpdb'] = new class { public $options = 'wp_options'; public function esc_like($t) { return $t; } public function prepare($q, ...$args) { return $q; } public function query($q) { return 1; } };
        require $o['plugin'];
        $answer = wgl_bridge_content_answer($o['body'], $o['signature']);
        echo json_encode(['answer' => $answer, 'stored' => $GLOBALS['stored'], 'kses' => $GLOBALS['kses'], 'left' => count($GLOBALS['hooks']['woocommerce_before_product_object_save'] ?? [])]);
        PHP;
        $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'write', 'ref' => 'product/58/' . $field, 'expect' => hash('sha256', $old), 'value' => $new]);
        file_put_contents($dir . '/run.php', $stub);
        file_put_contents($dir . '/input.json', (string) json_encode(['dir' => $dir, 'plugin' => $plugin, 'body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret), 'fails' => $fails, 'with' => $with]));
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php') . ' ' . escapeshellarg($dir . '/input.json'));
        $result = json_decode($output, true);
        $h->assertTrue(is_array($result), 'The stand-in ran: ' . $output);

        return $result;
    };

    $h->run('product write: when another plugin fails after the words were saved, the answer is saved', function (Harness $h) use ($run): void {
        foreach (['RuntimeException', 'TypeError', 'DomainException'] as $with) {
            $r = $run($h, 'title', 'Belt', 'Leather belt', 'after', $with);
            $h->assertSame([200, hash('sha256', 'Leather belt'), 'Leather belt', 'on', 0], [$r['answer'][0], $r['answer'][1]['sha'] ?? '', $r['stored']['post_title'], $r['kses'], $r['left']], $with);
            $r = $run($h, 'content', '<p>Real leather.</p>', '<p>New.</p>', 'after', $with);
            $h->assertSame([200, hash('sha256', '<p>New.</p>'), '<p>New.</p>'], [$r['answer'][0], $r['answer'][1]['sha'] ?? '', $r['stored']['post_content']], $with);
        }
    });

    $h->run('product write: when another plugin fails before the words were saved, the answer is not saved', function (Harness $h) use ($run): void {
        foreach (['RuntimeException' => 500, 'TypeError' => 500, 'DomainException' => 422] as $with => $status) {
            $r = $run($h, 'title', 'Belt', 'Leather belt', 'before', $with);
            $h->assertSame([$status, 'Belt', 'on', 0], [$r['answer'][0], $r['stored']['post_title'], $r['kses'], $r['left']], $with);
        }
    });
};
