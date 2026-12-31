<?php

declare(strict_types=1);

// A small stand-in for WordPress and WooCommerce, for PlanReachPluginTest: one request, one process.
$o = json_decode((string) file_get_contents($argv[1]), true);
@mkdir($o['dir'] . '/site');
define('ABSPATH', $o['dir'] . '/site/');
define('WEBGENTIC_LOCAL_SECRET_FILE', $o['dir'] . '/cms-secret.php');

$post = fn (int $id, string $type, string $title, array $more = []) => $more + ['ID' => $id, 'post_type' => $type, 'post_status' => 'publish', 'post_password' => '',
    'post_parent' => 0, 'post_title' => $title, 'post_content' => '<p>Words.</p>', 'post_excerpt' => ''];
$saved = $o['dir'] . '/state.json';
$GLOBALS['state'] = is_file($saved) ? json_decode((string) file_get_contents($saved), true) : [
    'posts' => [
        5 => $post(5, 'page', 'About'), 6 => $post(6, 'post', 'News'), 7 => $post(7, 'page', 'Draft', ['post_status' => 'draft']),
        8 => $post(8, 'page', 'Secret', ['post_password' => 'x']), 9 => $post(9, 'page', 'Checkout'),
        44 => $post(44, 'attachment', 'belt', ['post_status' => 'inherit']), 45 => $post(45, 'attachment', 'proof', ['post_status' => 'inherit', 'post_parent' => 60]),
        58 => $post(58, 'product', 'Belt', ['post_content' => '<!-- wp:p --><h2>Real leather.</h2> <p><a href="/care">See care</a></p> <h4>Size</h4>', 'post_excerpt' => 'Short.']),
        60 => $post(60, 'shop_order', 'Order'),
    ],
    'meta' => [58 => ['_thumbnail_id' => '44', '_price' => '55.00'], 44 => [], 45 => []],
    'filed' => [15],
];
// Many more pages, for the paging.
for ($i = 0; $i < ($o['extra'] ?? 0); $i++) {
    $GLOBALS['state']['posts'] = [100 + $i => $post(100 + $i, 'page', 'Extra ' . $i)] + $GLOBALS['state']['posts'];
}
// Uploads kept with an order, and one picture of the library after them all.
for ($i = 0; $i < ($o['orders'] ?? 0); $i++) {
    $GLOBALS['state']['posts'][100 + $i] = $post(100 + $i, 'attachment', 'upload', ['post_status' => 'inherit', 'post_parent' => 60]);
}
if (isset($o['orders'])) {
    $GLOBALS['state']['posts'][900] = $post(900, 'attachment', 'last', ['post_status' => 'inherit']);
}
if ($o['orphan'] ?? false) {
    $GLOBALS['state']['posts'][46] = $post(46, 'attachment', 'left', ['post_status' => 'inherit', 'post_parent' => 999]);
}
foreach ($o['content'] ?? [] as $id => $content) {
    $GLOBALS['state']['posts'][$id]['post_content'] = $content;
}
if (isset($o['old_slug'])) {
    $GLOBALS['state']['meta'][5]['_wp_old_slug'] = $o['old_slug'];
}
ksort($GLOBALS['state']['posts']);
register_shutdown_function(static function () use ($saved): void {
    file_put_contents($saved, json_encode($GLOBALS['state']));
});

$GLOBALS['hooks'] = [];
function get_temp_dir()
{
    return $GLOBALS['o']['dir'] . '/';
}
function add_filter($n, $c, $p = 10, $a = 1)
{
}
function add_action($n, $c, $p = 10, $a = 1)
{
    $GLOBALS['hooks'][$n][$p][] = $c;
}
function remove_action($n, $c, $p = 10)
{
    $GLOBALS['hooks'][$n][$p] = array_filter($GLOBALS['hooks'][$n][$p] ?? [], fn ($x) => $x !== $c);
}
function do_action($n, ...$args)
{
    $all = $GLOBALS['hooks'][$n] ?? [];
    ksort($all);
    foreach ($all as $some) {
        foreach ($some as $c) {
            $c(...$args);
        }
    }
}
function wp_parse_url($url, $part = -1)
{
    return parse_url($url, $part);
}
function home_url($path = '')
{
    return 'https://site.example.test' . $path;
}
function get_transient($k)
{
    return false;
}
function set_transient($k, $v, $t)
{
    return true;
}
// Only a request's single-use number is written through this, and each here is new.
$GLOBALS['wpdb'] = new class { public $options = 'wp_options';
    public function esc_like($t)
    {
        return $t;
    }

    public function prepare($q, ...$args)
    {
        return $q;
    }

    public function query($q)
    {
        return 1;
    }
};
function get_post($id)
{
    $p = $GLOBALS['state']['posts'][$id] ?? null;
    return $p ? (object) $p : null;
}
function get_posts($q)
{
    $found = [];
    foreach ($GLOBALS['state']['posts'] as $p) {
        if (
            !in_array($p['post_type'], (array) $q['post_type'], true) || !in_array($p['post_status'], (array) $q['post_status'], true)
            || (isset($q['has_password']) && $q['has_password'] !== ($p['post_password'] !== '')) || (isset($q['post__in']) && !in_array($p['ID'], $q['post__in'], true))
            || in_array($p['ID'], $q['post__not_in'] ?? [], true)
            || (isset($q['meta_key']) && !isset($GLOBALS['state']['meta'][$p['ID']][$q['meta_key']]))
        ) {
            continue;
        }
        $found[] = ($q['fields'] ?? '') === 'ids' ? $p['ID'] : (object) $p;
    }
    return $found;
}
function get_post_meta($id, $key, $single)
{
    $v = $GLOBALS['state']['meta'][$id][$key] ?? null;
    return $single ? ($v ?? '') : ($v === null ? [] : [$v]);
}
function update_post_meta($id, $key, $v)
{
    $GLOBALS['state']['meta'][$id][$key] = $v;
    return true;
}
function delete_post_meta($id, $key)
{
    unset($GLOBALS['state']['meta'][$id][$key]);
    return true;
}
function wp_cache_delete($id, $group)
{
    return true;
}
function clean_post_cache($id)
{
}
function clean_object_term_cache($id, $type)
{
}
function get_option($n, $d = false)
{
    return $n === 'default_product_cat' ? 15 : $d;
}
function get_permalink($post)
{
    $id = is_object($post) ? $post->ID : $post;
    return isset($GLOBALS['state']['meta'][$id]['_wp_old_slug']) ? 'https://site.example.test/now-called/' : 'https://site.example.test/?p=' . $id;
}
function get_post_types($q)
{
    return ['page' => 'page', 'post' => 'post', 'product' => 'product', 'attachment' => 'attachment'];
}
function get_post_type_archive_link($kind)
{
    return false;
}
function wp_strip_all_tags($t)
{
    return trim(strip_tags($t));
}
function wp_slash($v)
{
    return $v;
}
function kses_remove_filters()
{
}
function kses_init()
{
}
class WP_Error
{
}
function is_wp_error($x)
{
    return $x instanceof WP_Error;
}
function wp_attachment_is_image($id)
{
    return ($GLOBALS['state']['posts'][$id]['post_type'] ?? '') === 'attachment';
}
function wp_get_attachment_url($id)
{
    return 'https://site.example.test/wp-content/uploads/belt.jpg';
}
function get_attached_file($id)
{
    return __FILE__;
}
$terms = [15 => ['term_id' => 15, 'name' => 'Uncategorised', 'parent' => 0, 'taxonomy' => 'product_cat'], 17 => ['term_id' => 17, 'name' => 'Belts', 'parent' => 0, 'taxonomy' => 'product_cat']];
$GLOBALS['terms'] = array_map(fn ($t) => (object) $t, $terms);
function get_the_terms($id, $tax)
{
    return $tax === 'product_cat' && $id === 58 ? array_values(array_map(fn ($t) => $GLOBALS['terms'][$t], $GLOBALS['state']['filed'])) : false;
}
function get_term($id, $tax)
{
    return $GLOBALS['terms'][$id] ?? null;
}
function get_terms($q)
{
    return array_values($GLOBALS['terms']);
}
function wp_get_object_terms($id, $tax, $q)
{
    return $GLOBALS['state']['filed'];
}
function wc_get_page_id($which)
{
    return $which === 'checkout' ? 9 : -1;
}
class StubProduct
{
    private array $changes = [];
    public function __construct(private int $id)
    {
    }
    public function get_id()
    {
        return $this->id;
    }
    public function get_type()
    {
        return 'simple';
    }
    public function get_manage_stock($context = 'view')
    {
        return false;
    }
    public function get_changes()
    {
        return $this->changes;
    }
    public function set_short_description($v)
    {
        $this->changes['short_description'] = $v;
    }
    public function set_category_ids($v)
    {
        $this->changes['category_ids'] = $v;
    }
    public function get_category_ids($context = 'view')
    {
        return $GLOBALS['state']['filed'];
    }
    public function save()
    {
        $this->changes += $GLOBALS['o']['also'] ?? [];
        do_action('woocommerce_before_product_object_save', $this, null);
        if (isset($this->changes['short_description'])) {
            $GLOBALS['state']['posts'][$this->id]['post_excerpt'] = $this->changes['short_description'];
        }
        if (isset($this->changes['category_ids'])) {
            $GLOBALS['state']['filed'] = $this->changes['category_ids'];
        }
        return $this->id;
    }
}
class WC_Product_Factory
{
    public static function get_product_type($id)
    {
        return 'simple';
    }
}
function wc_get_product($id)
{
    return ($GLOBALS['state']['posts'][$id]['post_type'] ?? '') === 'product' ? new StubProduct($id) : false;
}

require $o['plugin'];
echo json_encode(wgl_bridge_content_answer($o['body'], $o['signature']));
