<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * A menu that lists every page by itself is handed to the AI as links, which Publish then writes in
 * its place. A page missing from those links would be taken out of the owner's menu.
 */

return static function (Harness $h): void {
    $listed = static function (Harness $h, int $extra): array {
        $dir = $h->tempDir('wgl-wp-menu');
        $stub = <<<'PHP'
        <?php
        [, $plugin, $extra] = $argv;
        define('ABSPATH', __DIR__ . '/');
        function add_filter() {} function add_action() {}
        function wp_strip_all_tags($s) { return strip_tags($s); }
        function wp_make_link_relative($u) { return $u; }
        function get_permalink($p) { return '/?page_id=' . $p->ID; }
        // [number, under, password]
        $GLOBALS['all'] = [[1, 0, ''], [2, 0, 'secret'], [3, 1, ''], [4, 3, ''], [5, 4, ''], [6, 5, ''], [7, 6, '']];
        for ($n = 0; $n < (int) $extra; $n++) { $GLOBALS['all'][] = [100 + $n, 0, '']; }
        function get_posts($q) {
            $found = [];
            foreach ($GLOBALS['all'] as [$id, $parent, $password]) {
                if (isset($q['post_parent']) && $q['post_parent'] !== $parent) { continue; }
                if (($q['has_password'] ?? null) === false && $password !== '') { continue; }
                $found[] = (object) ['ID' => $id, 'post_parent' => $parent, 'post_title' => 'Page ' . $id];
            }
            return $q['numberposts'] < 0 ? $found : array_slice($found, 0, $q['numberposts']);
        }
        require $plugin;
        echo json_encode(wgl_bridge_menu_listed('<!-- wp:page-list /-->'));
        PHP;
        file_put_contents($dir . '/stub.php', $stub);
        $process = proc_open([PHP_BINARY, $dir . '/stub.php', dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php', (string) $extra], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        $answer = json_decode($out, true);
        $h->assertTrue(is_array($answer), 'the stand-in answered: ' . $out);

        return $answer;
    };

    $h->run('menu list: every page the list shows is written out, a protected one and one six deep too', static function (Harness $h) use ($listed): void {
        preg_match_all('~"id":([0-9]+)~', (string) ($listed($h, 45)['listed'] ?? ''), $m);
        $ids = array_map('intval', $m[1]);
        sort($ids);
        $h->assertSame(array_merge(range(1, 7), range(100, 144)), $ids);
    });

    $h->run('menu list: a list too long to write out whole is not written out in part', static function (Harness $h) use ($listed): void {
        $h->assertSame([], $listed($h, 300));
    });
};
