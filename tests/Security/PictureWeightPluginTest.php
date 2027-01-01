<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The WordPress plugin makes a library picture lighter and puts it back, run against a small
 * stand-in for WordPress in a separate PHP process. The uploaded file is never touched, no file
 * is written over, and Undo leaves the two database values and the folder as they were.
 */

return static function (Harness $h): void {
    $run = static function (Harness $h, string $case): array {
        $dir = $h->tempDir('wgl-wp-weight');
        mkdir($dir . '/uploads', 0755, true);
        $stub = <<<'PHP'
        <?php
        [, $plugin, $dir, $case] = $argv;
        define('ABSPATH', $dir . '/');
        mkdir($dir . '/wp-admin/includes', 0755, true);
        file_put_contents($dir . '/wp-admin/includes/image.php', '<?php');
        $up = $dir . '/uploads';
        function add_filter($tag) { $GLOBALS['filters'][$tag] = true; } function remove_filter($tag) { unset($GLOBALS['filters'][$tag]); } function add_action() {} function clean_post_cache() {} function wp_cache_delete() {} function wp_raise_memory_limit() {}
        function wp_convert_hr_to_bytes($v) { return 0; }
        function wp_slash($v) { return $v; }
        function get_temp_dir() { return $GLOBALS['dir']; }
        function get_post_meta($id, $key) { return $GLOBALS['meta'][$key] ?? ''; }
        function update_post_meta($id, $key, $value) { $GLOBALS['meta'][$key] = $value; }
        function delete_post_meta($id, $key) { unset($GLOBALS['meta'][$key]); }
        function metadata_exists($type, $id, $key) { return isset($GLOBALS['meta'][$key]); }
        function wp_get_attachment_metadata() { return $GLOBALS['meta']['_wp_attachment_metadata'] ?? false; }
        function wp_update_attachment_metadata($id, $data) { $GLOBALS['meta']['_wp_attachment_metadata'] = $data; }
        function get_attached_file() { return $GLOBALS['up'] . '/' . $GLOBALS['meta']['_wp_attached_file']; }
        function wp_get_attachment_url() { return 'https://site.example.test/uploads/' . $GLOBALS['meta']['_wp_attached_file']; }
        function wp_get_upload_dir() { return ['basedir' => $GLOBALS['up']]; }
        function wp_normalize_path($p) { return str_replace('\\', '/', $p); }
        function get_post_mime_type() { return $GLOBALS['case'] === 'moves' ? 'image/webp' : 'image/jpeg'; }
        function wp_image_editor_supports() { return true; }
        function is_wp_error($x) { return $x === false; }
        function wp_delete_file($f) { unlink($f); }
        function get_posts() { return []; }
        function wp_get_registered_image_subsizes() { return ['thumbnail' => ['width' => 150, 'height' => 150, 'crop' => true], 'medium' => ['width' => 300, 'height' => 300, 'crop' => false]]; }
        // A copy weighs a byte for every hundred of its pixels.
        class Editor {
            public $size = ['width' => 1600, 'height' => 1600];
            function get_size() { return $this->size; }
            function resize($w, $h) { $this->size = ['width' => $w, 'height' => $h]; return true; }
            function save($to) { if ($GLOBALS['case'] === 'other format' && empty($GLOBALS['filters']['image_editor_output_format'])) { $to = preg_replace('/jpg$/', 'webp', $to); } file_put_contents($to, str_repeat('x', (int) ($this->size['width'] * $this->size['height'] / 100))); return ['path' => $to, 'mime-type' => 'image/jpeg']; }
        }
        function wp_get_image_editor() { return new Editor(); }
        $GLOBALS['case'] = $case;
        $GLOBALS['held'] = '';
        $GLOBALS['wpdb'] = new class {
            public $posts = 'posts'; public $postmeta = 'postmeta'; public $options = 'options';
            function esc_like($s) { return $s; }
            function prepare($sql, ...$args) { return [$sql, $args]; }
            function get_var($q) { return str_contains($GLOBALS['held'], trim($q[1][0], '%')) ? 1 : null; }
        };
        require $plugin;
        // getimagesize() reads this header; the rest makes the file heavy.
        $heavy = "GIF89a" . pack('vv', 1600, 1600) . "\0\0\0" . str_repeat('h', 200000);
        file_put_contents($up . '/photo.jpg', $heavy);
        file_put_contents($up . '/photo-150x150.jpg', 'somebody else\'s file');
        $GLOBALS['meta'] = ['_wp_attached_file' => 'photo.jpg'];
        if ($case === 'fake sizes') {
            $GLOBALS['meta']['_wp_attachment_metadata'] = ['width' => 1600, 'height' => 1600, 'file' => 'photo.jpg', 'sizes' => ['thumbnail' => ['file' => 'photo.jpg', 'width' => 150, 'height' => 150]]];
        }
        if ($case === 'missing') { unlink($up . '/photo.jpg'); }
        if ($case === 'moves') { file_put_contents($up . '/photo.jpg', 'RIFF' . pack('V', 200000) . 'WEBPVP8X' . pack('V', 10) . "\x02\0\0\0" . str_repeat('h', 200000)); }
        $folder = static function () use ($up) { $all = []; foreach (glob($up . '/*') as $f) { $all[basename($f)] = md5_file($f); } return $all; };
        $post = (object) ['ID' => 5];
        if ($case === 'replaced') {
            wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
            file_put_contents($up . '/new.jpg', $heavy . 'n');
            $GLOBALS['meta']['_wp_attached_file'] = 'new.jpg';
            $light = wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
            $main = $GLOBALS['meta']['_wp_attached_file'];
            wgl_bridge_weight_answer($post, 'write', ['value' => 'as uploaded', 'expect' => hash('sha256', 'lighter')]);
            echo json_encode(['light' => $light, 'main' => $main, 'back' => $GLOBALS['meta']['_wp_attached_file']]);
            exit;
        }
        if ($case === 'used') {
            wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
            $GLOBALS['held'] = '<img src="/uploads/photo-lighter.jpg">';
            $back = wgl_bridge_weight_answer($post, 'write', ['value' => 'as uploaded', 'expect' => hash('sha256', 'lighter')]);
            echo json_encode(['back' => $back[0], 'main' => $GLOBALS['meta']['_wp_attached_file'], 'files' => array_keys($folder())]);
            exit;
        }
        if ($case === 'stopped') {
            // A save that died before it finished, and the owner has chosen another file since.
            file_put_contents($up . '/new.jpg', $heavy . 'n');
            $GLOBALS['meta']['_wgl_lighter'] = ['done' => false, 'file' => 'photo.jpg', 'meta' => null, 'made' => ['photo-lighter.jpg'], 'now' => ''];
            $GLOBALS['meta']['_wp_attached_file'] = 'new.jpg';
            wgl_bridge_unlighten(5);
            echo json_encode(['now' => $GLOBALS['meta']['_wp_attached_file'], 'kept' => isset($GLOBALS['meta']['_wgl_lighter'])]);
            exit;
        }
        if ($case === 'later name') {
            // Copies of a small size are no lighter than this file, so they are thrown away.
            file_put_contents($up . '/photo.jpg', "GIF89a" . pack('vv', 1600, 1600) . "\0\0\0" . str_repeat('h', 900));
            unlink($up . '/photo-150x150.jpg');
            wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
            file_put_contents($up . '/photo-lighter.jpg', 'the owner\'s, added later');
            wgl_bridge_weight_answer($post, 'write', ['value' => 'as uploaded', 'expect' => hash('sha256', 'lighter')]);
            echo json_encode(['files' => array_keys($folder())]);
            exit;
        }
        $before = [$GLOBALS['meta'], $folder()];
        $light = wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
        $between = [$GLOBALS['meta'], $folder()];
        $again = wgl_bridge_weight_answer($post, 'write', ['value' => 'lighter', 'expect' => hash('sha256', 'as uploaded')]);
        $back = wgl_bridge_weight_answer($post, 'write', ['value' => 'as uploaded', 'expect' => hash('sha256', wgl_bridge_weight_now(5))]);
        echo json_encode(['light' => $light, 'again' => $again[0], 'back' => $back[0], 'same' => [$GLOBALS['meta'], $folder()] === $before, 'main' => $between[0]['_wp_attached_file'],
            'sizes' => array_column($between[0]['_wp_attachment_metadata']['sizes'] ?? [], 'file'), 'original' => ($between[1]['photo.jpg'] ?? '') === md5($heavy),
            'other' => $between[1]['photo-150x150.jpg'] ?? '']);
        PHP;
        file_put_contents($dir . '/stub.php', $stub);
        $process = proc_open([PHP_BINARY, $dir . '/stub.php', dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php', $dir, $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        $answer = json_decode($out, true);
        $h->assertTrue(is_array($answer), 'the stand-in answered: ' . $out);

        return $answer;
    };

    foreach (['no metadata', 'fake sizes'] as $case) {
        $h->run('picture weight: a heavy picture is made lighter and put back to the letter: ' . $case, static function (Harness $h) use ($run, $case): void {
            $did = $run($h, $case);
            $h->assertSame(200, $did['light'][0]);
            $h->assertSame('photo-lighter.jpg', $did['main']);
            // A file that was there already is not written over: the copy takes the next name.
            $h->assertSame(['photo-150x150-1.jpg', 'photo-300x300.jpg'], $did['sizes']);
            $h->assertSame(md5('somebody else\'s file'), $did['other']);
            $h->assertTrue($did['original'], 'the uploaded file is not touched');
            // Asked twice, the second is told the picture has changed, and nothing is made again.
            $h->assertSame(409, $did['again']);
            $h->assertSame(200, $did['back']);
            $h->assertTrue($did['same'], 'the two database values and the folder are as they were');
        });
    }

    $h->run('picture weight: a picture replaced since is not overwritten by the one from before', static function (Harness $h) use ($run): void {
        $did = $run($h, 'replaced');
        $h->assertSame(['new-lighter.jpg', 'new.jpg'], [$did['main'], $did['back']]);
    });

    $h->run('picture weight: Undo does not delete a smaller copy that a page has since used', static function (Harness $h) use ($run): void {
        $did = $run($h, 'used');
        $h->assertSame([200, 'photo.jpg'], [$did['back'], $did['main']]);
        $h->assertSame(['photo-150x150.jpg', 'photo-lighter.jpg', 'photo.jpg'], $did['files']);
    });

    $h->run('picture weight: a picture that moves is refused, because a smaller copy would stand still', static function (Harness $h) use ($run): void {
        $did = $run($h, 'moves');
        $h->assertSame(422, $did['light'][0]);
        $h->assertTrue($did['same'], 'nothing changed');
    });

    $h->run('picture weight: a save that stopped half way does not write old values over a file chosen since', static function (Harness $h) use ($run): void {
        $did = $run($h, 'stopped');
        $h->assertSame(['new.jpg', false], [$did['now'], $did['kept']]);
    });

    $h->run('picture weight: Undo leaves a file that took the name of a copy that was thrown away', static function (Harness $h) use ($run): void {
        $h->assertTrue(in_array('photo-lighter.jpg', $run($h, 'later name')['files'], true), 'the owner\'s file is still there');
    });

    $h->run('picture weight: a copy is written under the name that was checked, whatever format the site prefers', static function (Harness $h) use ($run): void {
        $did = $run($h, 'other format');
        $h->assertSame(200, $did['light'][0]);
        $h->assertSame('photo-lighter.jpg', $did['main']);
        $h->assertTrue($did['same'], 'and Undo leaves no other file behind');
    });

    $h->run('picture weight: a picture whose file is missing is refused by name, and nothing is kept', static function (Harness $h) use ($run): void {
        $did = $run($h, 'missing');
        $h->assertSame(422, $did['light'][0]);
        $h->assertSame('its file is missing', $did['light'][1]['error']);
        $h->assertTrue($did['same'], 'nothing changed');
    });
};
