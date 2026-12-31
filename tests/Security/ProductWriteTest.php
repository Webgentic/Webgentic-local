<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The WordPress plugin's write to a WooCommerce product, run for real in a separate PHP process
 * against a small stand-in for WooCommerce. Only the name and the description can be written,
 * through the product's own setters and save(); every other field, and a save that would change
 * anything more, is refused with nothing written.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
    $secret = str_repeat('s', 40);

    $run = static function (Harness $h, array $requests, array $more = []) use ($plugin, $secret): array {
        $dir = $h->tempDir('wgl-wp-product');
        file_put_contents($dir . '/cms-secret.php', '<?php return ' . var_export([
            'secret' => $secret, 'return_url' => 'https://agent.example.test/auth/cms/callback', 'preview_root' => $dir,
        ], true) . ';');
        $stub = <<<'PHP'
        <?php
        $o = json_decode((string) file_get_contents($argv[1]), true);
        @mkdir($o['dir'] . '/site');
        define('ABSPATH', $o['dir'] . '/site/');
        define('WEBGENTIC_LOCAL_SECRET_FILE', $o['dir'] . '/cms-secret.php');
        $post = fn ($id, $type, $title) => (object) ['ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_password' => '', 'post_title' => $title, 'post_content' => '<p>Real leather.</p>', 'post_excerpt' => $GLOBALS['o']['excerpt'] ?? 'Short.'];
        $GLOBALS['posts'] = [58 => $post(58, 'product', 'Belt'), 59 => $post(59, 'product_variation', 'Belt - Red'), 60 => $post(60, 'shop_order', 'Order')];
        $GLOBALS['props'] = ['price' => '55', 'sale_price' => '', 'stock_status' => 'instock', 'sku' => 'belt'];
        $GLOBALS['calls'] = [];
        $GLOBALS['hooks'] = [];
        $GLOBALS['transients'] = [];
        function add_filter($n, $c, $p = 10, $a = 1) {}
        function wp_cache_delete($id, $group) { if ($group === 'post_meta') { $GLOBALS['cached'] = null; } return true; }
        // As WordPress: it tells its listeners right before the statement, each kind with its own arguments.
        function write_picture($id, $v) {
            if ($GLOBALS['image'] === '') {
                if ($v === '') { return; }
                do_action('add_post_meta', $id, '_thumbnail_id', $v);
            } else {
                do_action($v === '' ? 'delete_post_meta' : 'update_post_meta', $v === '' ? [7] : 7, $id, '_thumbnail_id', $v);
            }
            $GLOBALS['image'] = (string) ($GLOBALS['o']['plugin_gives'] ?? $v);
            $GLOBALS['cached'] = null;
        }
        function add_action($n, $c, $p = 10, $a = 1) { $GLOBALS['hooks'][$n][$p][] = $c; }
        function remove_action($n, $c, $p = 10) { $GLOBALS['hooks'][$n][$p] = array_filter($GLOBALS['hooks'][$n][$p] ?? [], fn ($x) => $x !== $c); }
        function do_action($n, ...$args) { $all = $GLOBALS['hooks'][$n] ?? []; ksort($all); foreach ($all as $some) { foreach ($some as $c) { $c(...$args); } } }
        function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
        function home_url($path = '') { return 'https://site.example.test' . $path; }
        function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
        function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; return true; }
        function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
        // The product's picture, and the media library: 19 and 20 are pictures, 21 waits in a draft, 22 is on a draft
        // page, 23 has lost its file, 24 is a PDF, 58 is no attachment at all.
        $GLOBALS['image'] = $GLOBALS['o']['image'] ?? '';
        $GLOBALS['library'] = [19 => ['publish', true, true], 20 => ['publish', true, true], 21 => ['private', true, true], 22 => ['draft', true, true], 23 => ['publish', true, false], 24 => ['publish', false, true]];
        $GLOBALS['looked'] = 0;
        $GLOBALS['cached'] = null;
        function get_post_meta($id, $key, $single) {
            if ($key === '_thumbnail_id') { return ++$GLOBALS['looked'] >= ($GLOBALS['o']['picture_unreadable_from'] ?? PHP_INT_MAX) ? ['?'] : ($GLOBALS['o']['meta_says'] ?? ($GLOBALS['cached'] ??= $GLOBALS['image'])); }
            return $key === '_wgl_kept' && in_array($id, $GLOBALS['o']['kept'] ?? [21], true) ? '7/kept.jpg' : '';
        }
        function wp_attachment_is_image($id) { return ($GLOBALS['library'][$id] ?? [0, false])[1]; }
        function get_post_status($id) { return ($GLOBALS['library'][$id] ?? [false])[0]; }
        function get_attached_file($id) { return ($GLOBALS['library'][$id] ?? [0, 0, false])[2] ? __FILE__ : __DIR__ . '/gone.jpg'; }
        function get_permalink($post) { return 'https://site.example.test/?p=' . $post->ID; }
        function wp_strip_all_tags($t) { return strip_tags($t); }
        function wp_slash($v) { return $v; }
        function kses_remove_filters() { $GLOBALS['calls'][] = 'kses off'; }
        function kses_init() { $GLOBALS['calls'][] = 'kses on'; }
        class WP_Error {}
        function is_wp_error($x) { return $x instanceof WP_Error; }
        function clean_post_cache($id) { $GLOBALS['cached'] = null; }
        function clean_object_term_cache($id, $type) {}
        // The shop's categories: 15 is where WooCommerce files a product that has none. 9 is a tag.
        $GLOBALS['terms'] = array_map(fn ($t) => (object) $t, [15 => ['term_id' => 15, 'name' => 'Uncategorised', 'parent' => 0, 'taxonomy' => 'product_cat'],
            17 => ['term_id' => 17, 'name' => 'Belts &amp; braces', 'parent' => 18, 'taxonomy' => 'product_cat'], 18 => ['term_id' => 18, 'name' => 'Clothing', 'parent' => 0, 'taxonomy' => 'product_cat'],
            9 => ['term_id' => 9, 'name' => 'Leather', 'parent' => 0, 'taxonomy' => 'product_tag']]);
        $GLOBALS['filed'] = $GLOBALS['o']['filed'] ?? [];
        function get_term($id, $tax) { $t = $GLOBALS['terms'][$id] ?? null; return $t && $t->taxonomy === $tax ? $t : null; }
        function get_terms($q) { return array_values(array_filter($GLOBALS['terms'], fn ($t) => $t->taxonomy === $q['taxonomy'])); }
        function get_option($n, $d = false) { return $n === 'default_product_cat' ? 15 : $d; }
        // WordPress cannot say from the n-th time on, or says something else than WooCommerce.
        $GLOBALS['asked'] = 0;
        function wp_get_object_terms($id, $tax, $q) {
            if (++$GLOBALS['asked'] >= ($GLOBALS['o']['unreadable_from'] ?? PHP_INT_MAX)) { return new WP_Error(); }
            return $GLOBALS['o']['wordpress_says'] ?? $GLOBALS['filed'];
        }
        function wp_remove_object_terms($id, $ids, $tax) { $GLOBALS['calls'][] = 'remove terms'; $GLOBALS['filed'] = array_values(array_diff($GLOBALS['filed'], $ids)); return true; }
        function wp_add_object_terms($id, $ids, $tax) { $GLOBALS['calls'][] = 'add terms'; $GLOBALS['filed'] = array_values(array_unique(array_merge($GLOBALS['filed'], $ids))); return []; }
        function wc_delete_product_transients($id) {}
        function wp_update_post($data, $wpError) { $GLOBALS['calls'][] = 'wp_update_post'; return $data['ID']; }
        // As WC_Product: a setter notes a change, save() lines the stock up first, then tells its listeners.
        class StubProduct {
            private array $changes = [];
            public function __construct(private int $id) {}
            public function get_id() { return $this->id; }
            public function get_type() { return $GLOBALS['o']['loaded'] ?? 'simple'; }
            public function get_manage_stock($context = 'view') { return $GLOBALS['o']['stock_on_parent'] ?? false; }
            public function get_changes() { return $this->changes; }
            public function set_name($v) { $this->changes['name'] = $v; }
            public function set_description($v) { $this->changes['description'] = $v; }
            public function set_category_ids($v) { $this->changes['category_ids'] = $v; }
            public function set_image_id($v = '') { $this->changes['image_id'] = $v; }
            public function get_image_id($context = 'view') { return $GLOBALS['cached'] ??= $GLOBALS['image']; }
            // As WooCommerce: "none" also when WordPress could not say.
            public function get_category_ids($context = 'view') { return $GLOBALS['asked'] + 1 >= ($GLOBALS['o']['unreadable_from'] ?? PHP_INT_MAX) ? [] : $GLOBALS['filed']; }
            public function save() {
                $nth = $GLOBALS['saves'] = ($GLOBALS['saves'] ?? 0) + 1;
                if (in_array($nth, $GLOBALS['o']['throws_before'] ?? [], true)) { throw new RuntimeException('another plugin'); }
                $this->changes += $GLOBALS['o']['also'] ?? [];
                do_action('woocommerce_before_product_object_save', $this, null);
                // Somebody gives the product another picture in WordPress, inside this save.
                if (isset($GLOBALS['o']['manager_gives'])) { $GLOBALS['image'] = $GLOBALS['o']['manager_gives']; }
                foreach ($this->changes as $k => $v) {
                    if ($k === 'name') { $GLOBALS['posts'][$this->id]->post_title = $v; }
                    elseif ($k === 'description') { $GLOBALS['posts'][$this->id]->post_content = $v; }
                    // As WooCommerce: a product saved with no category goes in the default one.
                    elseif ($k === 'category_ids') {
                        // A plugin that adds the category above the one chosen (18 above 17), or one of its own every time.
                        $GLOBALS['filed'] = array_values(array_unique(array_merge($v ?: [15], in_array(17, $v, true) ? $GLOBALS['o']['adds_category'] ?? [] : [], $GLOBALS['o']['adds_always'] ?? [])));
                    }
                    elseif ($k === 'image_id') { write_picture($this->id, $v); }
                    else { $GLOBALS['props'][$k] = $v; }
                }
                $GLOBALS['calls'][] = 'save ' . implode(',', array_keys($this->changes));
                // Somebody files the product elsewhere in WordPress, inside this save.
                if (isset($GLOBALS['o']['manager_files'])) { $GLOBALS['filed'] = $GLOBALS['o']['manager_files']; }
                if (in_array($nth, $GLOBALS['o']['throws_after'] ?? [], true)) { throw new RuntimeException('another plugin'); }
                return $this->id;
            }
        }
        class WC_Product_Variable extends StubProduct {
            public function get_type() { return 'variable'; }
            // As the real one: after the save the stock status of its variations is lined up with its own.
            public function save() { $id = parent::save(); if ($this->get_manage_stock()) { $GLOBALS['props']['variation_stock_status'] = 'instock'; } return $id; }
        }
        // The type the shop has on record, whether or not the extension that made it is running.
        final class WC_Product_Factory { public static function get_product_type($id) { return $GLOBALS['o']['recorded'] ?? 'simple'; } }
        if ($o['shop'] ?? true) { eval('function wc_get_product($id) { return ($GLOBALS["o"]["recorded"] ?? "") === "variable" ? new WC_Product_Variable($id) : new StubProduct($id); }'); }
        // Answers the plugin's search as the database would: kinds, the word, order of number, the limit.
        final class StubDb {
            public string $posts = 'wp_posts';
            public function esc_like($t) { return $t; }
            public function prepare($q, $args) { return [$q, $args]; }
            public string $options = 'wp_options';
            // Only a request's single-use number is written this way, and each here is new.
            public function query($asked) { return 1; }
            public function get_col($asked) {
                [$q, $args] = $asked;
                $word = trim((string) end($args), '%');
                $ids = array_keys(array_filter($GLOBALS['posts'], fn ($p) => in_array($p->post_type, $args, true) && str_contains($p->post_title . $p->post_content, $word)));
                sort($ids);
                return array_slice($ids, 0, preg_match('/LIMIT (\\d+)/', $q, $m) ? (int) $m[1] : null);
            }
        }
        $GLOBALS['wpdb'] = new StubDb();
        foreach ($o['more_posts'] ?? [] as [$id, $type, $title]) { $GLOBALS['posts'][$id] = $post($id, $type, $title); }
        require $o['plugin'];
        $answers = [];
        foreach ($o['requests'] as $r) { $answers[] = wgl_bridge_content_answer($r['body'], $r['signature']); }
        echo json_encode(['answers' => $answers, 'posts' => $GLOBALS['posts'], 'props' => $GLOBALS['props'], 'filed' => $GLOBALS['filed'], 'image' => $GLOBALS['image'], 'calls' => $GLOBALS['calls'],
            'left' => count(array_merge(...array_values($GLOBALS['hooks']['woocommerce_before_product_object_save'] ?? [[]])))
                + array_sum(array_map(fn ($n) => count($GLOBALS['hooks'][$n][PHP_INT_MAX] ?? []), ['add_post_meta', 'update_post_meta', 'delete_post_meta']))]);
        PHP;
        file_put_contents($dir . '/run.php', $stub);
        file_put_contents($dir . '/input.json', (string) json_encode(['dir' => $dir, 'plugin' => $plugin, 'requests' => $requests] + $more));
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php') . ' ' . escapeshellarg($dir . '/input.json'));
        $result = json_decode($output, true);
        $h->assertTrue(is_array($result), 'The stand-in ran: ' . $output);

        return $result;
    };

    $write = static function (string $ref, string $old, string $new) use ($secret): array {
        $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'write', 'ref' => $ref, 'expect' => hash('sha256', $old), 'value' => $new]);

        return ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)];
    };
    $words = '<p>Real leather.</p>';
    $props = ['price' => '55', 'sale_price' => '', 'stock_status' => 'instock', 'sku' => 'belt'];

    $h->run('product write: the name and the description are saved by WooCommerce, and put back the same way', function (Harness $h) use ($run, $write, $words, $props): void {
        $r = $run($h, [
            $write('product/58/title', 'Belt', "Rider's belt"), $write('product/58/content', $words, '<p>New.</p>'),
            $write('product/58/title', 'Belt', 'Late'), $write('product/58/title', "Rider's belt", 'Belt'), $write('product/58/content', '<p>New.</p>', $words),
        ]);
        $h->assertSame([200, 200, 409, 200, 200], array_column($r['answers'], 0));
        $h->assertSame(hash('sha256', "Rider's belt"), $r['answers'][0][1]['sha']);
        $h->assertSame(['Belt', $words, $props, 0], [$r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['props'], $r['left']]);
        $h->assertSame(['save name', 'save description', 'save name', 'save description'], array_values(array_diff($r['calls'], ['kses off', 'kses on'])), 'Never wp_update_post().');
    });

    $h->run('product write: every other field, a variation, an order and a shop without WooCommerce are refused', function (Harness $h) use ($run, $write, $words, $props): void {
        $fields = ['price', 'regular_price', 'sale_price', 'stock', 'stock_quantity', 'stock_status', 'manage_stock', 'backorders', 'sku', 'tax_status',
            'tax_class', 'shipping_class', 'weight', 'type', 'status', 'slug', 'short_description', 'catalog_visibility', 'purchase_note', 'meta', 'name', 'anything', 'alt'];
        // excerpt, search_title and search_description are a plan's to write: see PlanReachPluginTest.
        $refs = array_merge(
            array_map(static fn (string $f): string => 'product/58/' . $f, $fields),
            ['product_variation/59/title', 'product/59/title', 'shop_order/60/title', 'shop_order/60/content', 'product/60/content', 'page/58/title', 'shop_coupon/58/title', 'customer/58/title']
        );
        $r = $run($h, array_map(static fn (string $ref): array => $write($ref, 'Belt', '1'), $refs));

        foreach ($refs as $i => $ref) {
            $h->assertSame([404, 'no such page content'], [$r['answers'][$i][0], $r['answers'][$i][1]['error']], $ref);
        }

        $h->assertSame([[], $props, 'Belt'], [$r['calls'], $r['props'], $r['posts']['58']['post_title']]);
        $h->assertSame([404, 404], array_column($run($h, [$write('product/58/title', 'Belt', 'x'), $write('product/58/content', $words, 'x')], ['shop' => false])['answers'], 0));
    });

    $h->run('product read: a name, a description and a category each give their own value, and nothing else is read', function (Harness $h) use ($run, $words, $secret): void {
        $read = static function (string $field) use ($secret): array {
            $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'read', 'ref' => 'product/58/' . $field]);

            return ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)];
        };
        $r = $run($h, array_map($read, ['title', 'content', 'category', 'status', 'search_title', 'search_description', 'price']), ['filed' => [18, 17]]);
        $h->assertSame(['Belt', $words, '17,18'], array_map(static fn (array $a): string => $a[1]['item']['value'], array_slice($r['answers'], 0, 3)));
        $h->assertSame([404, 404], [$r['answers'][3][0], $r['answers'][6][0]], 'A product has no status or price here.');
        // A plan writes a product's search title and description: it has none of its own yet.
        $h->assertSame(['', ''], [$r['answers'][4][1]['item']['value'], $r['answers'][5][1]['item']['value']]);
    });

    $h->run('product write: a category the shop has is set by WooCommerce, and Undo puts back what was there', function (Harness $h) use ($run, $write, $words, $props): void {
        foreach (['simple', 'variable', 'grouped', 'external'] as $kind) {
            foreach ([['15', [15]], ['18', [18]], ['17,18', [18, 17]]] as [$was, $filed]) {
                $r = $run($h, [$write('product/58/category', $was, '17'), $write('product/58/category', '17', $was)], ['filed' => $filed, 'recorded' => $kind, 'loaded' => $kind]);
                sort($filed);
                sort($r['filed']);
                $h->assertSame([200, 200], array_column($r['answers'], 0), $kind . ' from "' . $was . '": ' . json_encode($r['answers']));
                $h->assertSame([hash('sha256', '17'), hash('sha256', $was)], [$r['answers'][0][1]['sha'], $r['answers'][1][1]['sha']]);
                $h->assertSame([$filed, 'Belt', $words, $props, 0], [$r['filed'], $r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['props'], $r['left']]);
                $h->assertSame(['save category_ids', 'save category_ids'], $r['calls'], 'Both ways by WooCommerce, never by WordPress alone.');
            }
        }
    });

    // Every case: the answer is what the shop holds, and price, stock and code are as they were.
    $by = static function (Harness $h, array $more) use ($run, $write, $words, $props): array {
        $r = $run($h, [$write('product/58/category', '15', '17')], $more + ['filed' => [15]]);
        $h->assertSame([$props, 'Belt', $words, 0], [$r['props'], $r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['left']], json_encode($more));
        $h->assertSame([], array_intersect($r['calls'], ['add terms', 'remove terms', 'wp_update_post']), 'Only by WooCommerce.');

        $h->assertTrue(count(array_keys($r['calls'], 'save category_ids', true)) <= 1, 'Never a second write: ' . json_encode($more));

        return [$r['answers'][0][0], $r['filed'], ($r['answers'][0][1]['unsure'] ?? false) === true, (string) ($r['answers'][0][1]['error'] ?? 'saved')];
    };

    $h->run('product write: no category at all is neither written nor written over, as WooCommerce cannot put it back', function (Harness $h) use ($run, $write, $props): void {
        foreach ([['', '17', []], ['15', '', [15]], ['17,18', '', [17, 18]]] as [$was, $to, $filed]) {
            $r = $run($h, [$write('product/58/category', $was, $to)], ['filed' => $filed]);
            $h->assertSame([422, $filed, $props, []], [$r['answers'][0][0], $r['filed'], $r['props'], $r['calls']], '"' . $was . '" to "' . $to . '"');
            $h->assertTrue(str_contains($r['answers'][0][1]['error'], 'nothing was saved'), $r['answers'][0][1]['error']);
        }
    });

    $h->run('product write: a category save that fails after it saved is told by what the shop holds', function (Harness $h) use ($by): void {
        $h->assertSame([200, [17], false, 'saved'], $by($h, ['throws_after' => [1]]), 'It was saved.');
        $h->assertSame([500, [15], false, 'not saved'], $by($h, ['throws_before' => [1]]), 'It was not.');
    });

    $h->run('product write: a category that is neither the old one nor the one asked for may be somebody else\'s, and is left alone', function (Harness $h) use ($by): void {
        foreach (
            [[['manager_files' => [18]], [18]], [['manager_files' => [15, 18]], [15, 18]], [['adds_category' => [18]], [17, 18]], [['adds_always' => [18]], [17, 18]],
            [['throws_after' => [1], 'adds_category' => [18]], [17, 18]], [['unreadable_from' => 2], [17]], [['unreadable_from' => 2, 'throws_before' => [1]], [15]]] as [$more, $left]
        ) {
            [$status, $filed, $unsure, $said] = $by($h, $more);
            $h->assertSame([500, $left, true, 'WooCommerce did not confirm the category of this product: look at the product'], [$status, $filed, $unsure, $said], json_encode($more));
        }
    });

    $h->run('product read: a category that cannot be read is never "none", and nothing is written', function (Harness $h) use ($run, $write, $secret, $props): void {
        $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'read', 'ref' => 'product/58/category']);
        $read = ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)];

        foreach ([['unreadable_from' => 1], ['wordpress_says' => []], ['wordpress_says' => [15, 18]]] as $more) {
            $r = $run($h, [$read, $write('product/58/category', '15', '17'), $write('product/58/category', '', '17')], $more + ['filed' => [15]]);
            $h->assertSame([[500, 500, 500], [15], $props, []], [array_column($r['answers'], 0), $r['filed'], $r['props'], $r['calls']], json_encode($more));
            $h->assertTrue(str_contains($r['answers'][0][1]['error'], 'could not say') && !isset($r['answers'][0][1]['item']), json_encode($r['answers'][0]));
        }
    });

    $h->run('product write: a category the shop does not have, and anything that is not a category, is refused', function (Harness $h) use ($run, $write, $props): void {
        foreach (['99', '9', '0', '-1', '17 ', '17,', ',17', '18,17', '17,17', '17,99', '1e1', "17\n", 'Belts', '[17]', '017'] as $value) {
            $r = $run($h, [$write('product/58/category', '15', $value)], ['filed' => [15]]);
            $h->assertSame([422, [15], $props], [$r['answers'][0][0], $r['filed'], $r['props']], json_encode($value));
        }

        $r = $run($h, [$write('product/58/category', '', '17'), $write('page/58/category', '15', '17'), $write('product/59/category', '15', '17')], ['filed' => [15]]);
        $h->assertSame([409, 404, 404], array_column($r['answers'], 0), 'Changed since, not a product, a variation.');
        $r = $run($h, [$write('product/58/category', '15', '17')], ['filed' => [15], 'also' => ['stock_status' => 'outofstock']]);
        $h->assertSame([422, [15], $props], [$r['answers'][0][0], $r['filed'], $r['props']], 'A save that would change the stock too.');
        $r = $run($h, [$write('product/58/category', '15', '17')], ['filed' => [15], 'recorded' => 'variable', 'loaded' => 'variable', 'stock_on_parent' => true]);
        $h->assertSame([422, [15], $props], [$r['answers'][0][0], $r['filed'], $r['props']], 'Stock counted for all its options together.');
        $r = $run($h, [$write('product/58/category', '15', '17')], ['filed' => [15], 'adds_category' => [18]]);
        $h->assertSame([500, [17, 18], $props], [$r['answers'][0][0], $r['filed'], $r['props']], 'Another plugin added a category of its own: not confirmed, and left.');
    });

    $h->run('product write: a picture from the library is given by WooCommerce, and Undo takes it off again', function (Harness $h) use ($run, $write, $words, $props, $secret): void {
        $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'read', 'ref' => 'product/58/picture']);
        $read = ['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)];

        foreach (['simple', 'variable', 'grouped', 'external'] as $kind) {
            // WooCommerce and WordPress write "none" as nothing or as 0.
            foreach (['', '0'] as $none) {
                $more = ['image' => $none, 'recorded' => $kind, 'loaded' => $kind];
                $r = $run($h, [$read, $write('product/58/picture', '', '19')], $more);
                $h->assertSame([200, '', 'product/58/picture'], [$r['answers'][0][0], $r['answers'][0][1]['item']['value'], $r['answers'][0][1]['item']['ref']], $kind);
                $h->assertSame([200, hash('sha256', '19'), '19', $props], [$r['answers'][1][0], $r['answers'][1][1]['sha'] ?? $r['answers'][1][1]['error'], $r['image'], $r['props']], $kind);
                $r = $run($h, [$write('product/58/picture', '', '19'), $write('product/58/picture', '19', '')], $more);
                $h->assertSame([200, 200], array_column($r['answers'], 0), json_encode($r['answers']));
                $h->assertSame(['', 'Belt', $words, $props, 0], [$r['image'], $r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['props'], $r['left']]);
                $h->assertSame(['save image_id', 'save image_id'], $r['calls'], 'Both ways by WooCommerce, and nothing else is saved.');
            }
        }
    });

    $h->run('product write: a product that has a picture keeps it, and what is no published picture is refused', function (Harness $h) use ($run, $write, $props): void {
        $r = $run($h, [$write('product/58/picture', '', '19'), $write('product/58/picture', '20', '19')], ['image' => '20']);
        $h->assertSame([[409, 422], '20', $props, []], [array_column($r['answers'], 0), $r['image'], $r['props'], $r['calls']], 'One it got since, and a swap.');

        foreach (['21', '22', '23', '24', '58', '99', '0', '-1', '019', '19 ', "19\n", '1e1', '19,20', 'beanie.jpg', '99999999999999999999', ''] as $value) {
            $r = $run($h, [$write('product/58/picture', '', $value)]);
            $h->assertSame([422, '', $props, []], [$r['answers'][0][0], $r['image'], $r['props'], $r['calls']], json_encode($value));
            $h->assertTrue(str_contains($r['answers'][0][1]['error'], 'nothing was saved'), $r['answers'][0][1]['error']);
        }

        $r = $run($h, [$write('product/58/picture', '', '19')], ['kept' => [19]]);
        $h->assertSame([422, ''], [$r['answers'][0][0], $r['image']], 'One a waiting draft holds back.');
        $r = $run($h, [$write('page/58/picture', '', '19'), $write('product/59/picture', '', '19'), $write('product/60/picture', '', '19')]);
        $h->assertSame([[404, 404, 404], []], [array_column($r['answers'], 0), $r['calls']], 'Not a product, a variation, an order.');
    });

    $h->run('product write: a picture somebody gives the product while it is being saved is never written over or taken off', function (Harness $h) use ($run, $write, $props): void {
        foreach (
            [
            // Publish and Undo, and somebody chose 20 after it was compared: 409, and theirs stays.
            ['', '', '19', '20', 409, '20'], ['0', '', '19', '20', 409, '20'], ['19', '19', '', '20', 409, '20'],
            // Undo, and somebody took it off themselves. Publish, and somebody chose the same one. Nothing is lost.
            ['19', '19', '', '', 200, ''], ['', '', '19', '19', 200, '19'],
            ] as [$image, $old, $new, $theirs, $status, $left]
        ) {
            $r = $run($h, [$write('product/58/picture', $old, $new)], ['image' => $image, 'manager_gives' => $theirs]);
            $h->assertSame([$status, $left, $props, 0], [$r['answers'][0][0], $r['image'], $r['props'], $r['left']], json_encode([$image, $new, $theirs]));
            $h->assertSame($status === 409 ? 'changed' : 'saved', $r['answers'][0][1]['error'] ?? 'saved');
        }
    });

    $h->run('product write: a picture save that holds more is stopped, and what the shop holds after it is what is said', function (Harness $h) use ($run, $write, $props): void {
        $unsure = 'WooCommerce did not confirm the picture of this product: look at the product';

        foreach (
            [
            [['also' => ['stock_status' => 'outofstock']], 422, '', 'saving this product would also change its stock or another setting, so nothing was saved'],
            [['also' => ['price' => '1']], 422, '', 'saving this product would also change its stock or another setting, so nothing was saved'],
            [['throws_before' => [1]], 500, '', 'not saved'], [['throws_after' => [1]], 200, '19', 'saved'],
            [['plugin_gives' => '20'], 500, '20', $unsure], [['picture_unreadable_from' => 3], 500, '19', $unsure],
            // It could be read before the save and not at the write itself: nothing is written.
            [['picture_unreadable_from' => 2], 500, '', 'WooCommerce could not say which picture this product has, so nothing was changed'],
            [['picture_unreadable_from' => 1], 500, '', 'WooCommerce could not say which picture this product has, so nothing was changed'],
            [['meta_says' => '20'], 500, '', 'WooCommerce could not say which picture this product has, so nothing was changed'],
            ] as [$more, $status, $left, $said]
        ) {
            $r = $run($h, [$write('product/58/picture', '', '19')], $more);
            $h->assertSame([$status, $left, $said, $props, 0], [$r['answers'][0][0], $r['image'], $r['answers'][0][1]['error'] ?? 'saved', $r['props'], $r['left']], json_encode($more));
            $h->assertTrue(count($r['calls']) <= 1, 'Never a second write: ' . json_encode($more));
        }

        foreach ([['recorded' => 'variable', 'loaded' => 'variable', 'stock_on_parent' => true], ['recorded' => 'subscription']] as $more) {
            $r = $run($h, [$write('product/58/picture', '', '19')], $more);
            $h->assertSame([422, '', $props, []], [$r['answers'][0][0], $r['image'], $r['props'], $r['calls']], json_encode($more));
        }
    });

    $h->run('product write: a save that would change anything more is stopped, and nothing is written', function (Harness $h) use ($run, $write, $props): void {
        foreach ([['stock_status' => 'outofstock'], ['price' => '1'], ['sale_price' => '1'], ['sku' => 'x'], ['tax_class' => 'zero'], ['status' => 'draft'], ['description' => 'x']] as $also) {
            $r = $run($h, [$write('product/58/title', 'Belt', 'Leather belt')], ['also' => $also]);
            $h->assertSame([422, 'Belt', $props, ['kses off', 'kses on'], 0], [$r['answers'][0][0], $r['posts']['58']['post_title'], $r['props'], $r['calls'], $r['left']], (string) key($also));
        }

        $r = $run($h, [$write('product/58/title', 'Belt', 'Leather belt')], ['excerpt' => 'A \\ B']);
        $h->assertSame([422, 'Belt', []], [$r['answers'][0][0], $r['posts']['58']['post_title'], $r['calls']], 'WooCommerce would drop the backslash of the short description.');
    });

    $h->run('product write: a product whose stock is counted for all its options together is refused, nothing written', function (Harness $h) use ($run, $write, $words, $props): void {
        $asked = [$write('product/58/title', 'Belt', 'Leather belt'), $write('product/58/content', $words, '<p>New.</p>')];
        $r = $run($h, $asked, ['recorded' => 'variable', 'stock_on_parent' => true]);
        $h->assertSame([[422, 422], 'Belt', $words, $props, [], 0], [array_column($r['answers'], 0), $r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['props'], $r['calls'], $r['left']]);
        $h->assertTrue(str_contains($r['answers'][0][1]['error'], 'stock'), 'The refusal says why.');
        $r = $run($h, $asked, ['recorded' => 'variable']);
        $h->assertSame([[200, 200], $props], [array_column($r['answers'], 0), $r['props']], 'Options that count their own stock are not touched by a save.');
        $h->assertSame([200, 200], array_column($run($h, $asked, ['stock_on_parent' => true])['answers'], 0), 'A simple product that counts its stock has no options to change.');
    });

    $h->run('product write: a product whose kind is not running is refused, or WooCommerce would save it as a simple one', function (Harness $h) use ($run, $write, $words, $props): void {
        foreach (['subscription', 'bundle', 'booking', false] as $recorded) {
            $r = $run($h, [$write('product/58/title', 'Belt', 'Leather belt'), $write('product/58/content', $words, '<p>New.</p>')], ['recorded' => $recorded]);
            $h->assertSame([[422, 422], 'Belt', $words, $props, [], 0], [array_column($r['answers'], 0), $r['posts']['58']['post_title'], $r['posts']['58']['post_content'], $r['props'], $r['calls'], $r['left']], (string) $recorded);
        }

        $r = $run($h, [$write('product/58/title', 'Belt', 'Leather belt')], ['recorded' => 'bundle', 'loaded' => 'bundle']);
        $h->assertSame(200, $r['answers'][0][0], 'The same product while its extension runs.');
    });

    $h->run('product find: a search for words finds the page that holds them, and never a product', function (Harness $h) use ($run, $secret): void {
        $body = (string) json_encode(['ts' => time(), 'nonce' => bin2hex(random_bytes(16)), 'op' => 'find', 'word' => 'delivery']);
        $asked = [['body' => $body, 'signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)]];
        $posts = array_map(static fn (int $id): array => [$id, 'product', 'Free delivery ' . $id], range(100, 169));
        $posts[] = [900, 'page', 'Free delivery on all orders'];
        $refs = array_column($run($h, $asked, ['more_posts' => $posts])['answers'][0][1]['items'], 'ref');
        $h->assertSame(['page/900/title'], $refs, 'With 70 products that hold the word: the page, and none of them.');
        $h->assertSame(['page/900/title'], array_column($run($h, $asked, ['more_posts' => $posts, 'shop' => false])['answers'][0][1]['items'], 'ref'), 'Without WooCommerce, no products.');
    });
};
