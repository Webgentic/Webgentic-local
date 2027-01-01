<?php

declare(strict_types=1);

use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Tests\Harness;

/**
 * What a plan can see and change on WordPress: the plugin run for real in a separate PHP process
 * against a small stand-in for WordPress, asked through ContentBridge.
 */

return static function (Harness $h): void {
    $plugin = dirname(__DIR__, 2) . '/cms/wordpress-mu-plugin/webgentic-local-bridge.php';
    $secret = str_repeat('s', 40);

    // A bridge whose transport is one PHP process for each request; the shop is kept in a file between them.
    // The stand-in runs with no settings file, which on most Linux servers leaves mbstring and dom out too.
    $load = [];

    foreach (['mbstring', 'dom'] as $extension) {
        $bare = proc_open([PHP_BINARY, '-n', '-r', 'exit(extension_loaded("' . $extension . '") ? 0 : 1);'], [], $pipes);

        if ($bare === false || proc_close($bare) !== 0) {
            array_push($load, '-d', 'extension=' . $extension);
        }
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $load = ['-d', 'extension_dir=' . ini_get('extension_dir'), ...$load];
    }

    $site = static function (Harness $h, array $more = []) use ($plugin, $secret, $load): array {
        $dir = $h->tempDir('wgl-wp-reach');
        file_put_contents($dir . '/cms-secret.php', '<?php return ' . var_export([
            'secret' => $secret, 'return_url' => 'https://agent.example.test/auth/cms/callback', 'preview_root' => $dir,
        ], true) . ';');
        file_put_contents($dir . '/stub.php', file_get_contents(__DIR__ . '/../fixtures/reach-wordpress.php'));
        $options = $dir . '/options.json';
        $transport = static function (string $url, string $body, array $headers) use ($dir, $plugin, $options, $more, $load): array {
            file_put_contents($options, (string) json_encode($more + ['dir' => $dir, 'plugin' => $plugin, 'body' => $body, 'signature' => $headers['X-Webgentic-Signature']]));
            $out = shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-n', ...$load, $dir . '/stub.php', $options])));
            $answer = json_decode((string) $out, true);

            if (!is_array($answer)) {
                throw new \RuntimeException('stand-in: ' . $out);
            }

            // A save slower than the wait: it is done, and its answer never arrives.
            $slow = ($more['slow'] ?? false) && str_contains($body, '"op":"write"');

            return $slow ? ['status' => 0, 'body' => ''] : ['status' => $answer[0], 'body' => (string) json_encode($answer[1])];
        };

        return [new ContentBridge('https://site.example.test/wp-admin/admin-post.php?action=wgl_content', $secret, $transport), $dir];
    };
    $state = static fn (string $dir): array => json_decode((string) file_get_contents($dir . '/state.json'), true);

    $h->run('things gives every published thing and picture, and no price, draft or checkout', function (Harness $h) use ($site): void {
        [$bridge] = $site($h);
        $things = $bridge->things();
        $byRef = array_column($things['items'], null, 'ref');

        $h->assertSame(['page/5', 'post/6', 'product/58'], array_keys($byRef));
        $belt = $byRef['product/58'];
        $h->assertSame('Belt', $belt['title']);
        $h->assertSame('Real leather. See care Size', $belt['words']);
        $h->assertSame(mb_strlen($belt['words']), $belt['length']);
        $h->assertSame('Short.', $belt['excerpt']);
        $h->assertSame(['Uncategorised'], $belt['categories']);
        $h->assertTrue($belt['uncategorised']);
        $h->assertSame(44, $belt['picture']);
        $h->assertSame(['/care'], $belt['links']);
        $h->assertSame([2, 4], $belt['headings']);
        $h->assertSame(['ref', 'type', 'id', 'title', 'url', 'words', 'length', 'hash', 'excerpt', 'search_title', 'search_description', 'categories', 'uncategorised', 'picture', 'builder', 'links', 'headings', 'shows'], array_keys($belt));
        $h->assertFalse(str_contains((string) json_encode($things), '55.00'));
        $h->assertSame(['attachment/44'], array_column($things['pictures'], 'ref'));
        $h->assertSame(['product/58'], $things['pictures'][0]['used']);
        $h->assertSame('', $things['pictures'][0]['alt']);
        $h->assertSame(0, $things['more']);
    });

    $h->run('things names the pictures a page shows with no description, as an HTML parser reads the page', function (Harness $h) use ($site): void {
        [$bridge] = $site($h, ['content' => [5 => '<p><img src="/up/a-300x200.jpg" alt="" class="x wp-image-44"/><img src="/up/b.jpg">'
            . '<img src="/up/c.jpg" alt="A boat"><!-- <img src="/up/d.jpg"> --></p><script>var a = \'<img src="/up/e.jpg">\';</script>']]);
        $byRef = array_column($bridge->things()['items'], null, 'ref');

        $h->assertSame([['src' => '/up/a-300x200.jpg', 'id' => 44], ['src' => '/up/b.jpg', 'id' => 0]], $byRef['page/5']['bare'] ?? null);
        $h->assertTrue(!isset($byRef['post/6']['bare']));
    });

    $h->run('things come 200 to an answer and are put together, a picture named by a later one included', function (Harness $h) use ($site): void {
        [$bridge] = $site($h, ['extra' => 450]);
        $things = $bridge->things();
        $h->assertCount(453, $things['items']);
        $h->assertSame(453, count(array_unique(array_column($things['items'], 'ref'))));
        $h->assertSame(['product/58'], $things['pictures'][0]['used']);
        $h->assertSame(0, $things['more']);
    });

    $h->run('a full answer of files that are no pictures of ours hides none that come after it', function (Harness $h) use ($site): void {
        [$bridge] = $site($h, ['orders' => 500]);
        $things = $bridge->things();
        $h->assertSame(['attachment/44', 'attachment/900'], array_column($things['pictures'], 'ref'));
        $h->assertSame(0, $things['more']);
    });

    $h->run('a picture whose owner is gone is neither listed nor read', function (Harness $h) use ($site): void {
        [$bridge] = $site($h, ['orphan' => true]);
        $h->assertSame(['attachment/44'], array_column($bridge->things()['pictures'], 'ref'));
        $h->assertThrows(fn () => $bridge->read('attachment/46/alt'));
    });

    $h->run('a page of blocks shows something, every link is told once, an empty one and an old address too', function (Harness $h) use ($site): void {
        $many = implode('', array_map(static fn (int $i): string => '<a href="/care">c</a> <a href="/n' . $i . '">n</a> ', range(1, 60)));
        [$bridge] = $site($h, ['content' => ['5' => '<!-- wp:block {"ref":12} /-->', '6' => $many . '<a href="">nowhere</a>'], 'old_slug' => 'was-called']);
        $things = $bridge->things();
        $byRef = array_column($things['items'], null, 'ref');
        $h->assertTrue($byRef['page/5']['shows']);
        $h->assertFalse($byRef['post/6']['shows']);
        $h->assertCount(62, $byRef['post/6']['links']);
        $h->assertTrue(in_array('', $byRef['post/6']['links'], true));
        $h->assertSame('https://site.example.test/', $things['home']);
        $h->assertTrue($things['left_out']);
        $h->assertTrue(in_array('https://site.example.test/was-called/', $things['others'], true));
    });

    $h->run('a product\'s short description, search words and a picture\'s description are written, and put back', function (Harness $h) use ($site, $state): void {
        [$bridge, $dir] = $site($h);
        $bridge->things();
        $before = $state($dir);
        $undo = [];

        foreach (['product/58/excerpt' => 'A brown belt.', 'product/58/search_title' => 'Leather belt', 'product/58/search_description' => 'A belt that lasts.', 'attachment/44/alt' => 'A brown leather belt'] as $ref => $new) {
            $was = $bridge->read($ref);
            $h->assertSame(hash('sha256', $new), $bridge->write($ref, $was['sha'], $new));
            $h->assertSame($new, $bridge->read($ref)['value']);
            $undo[$ref] = [hash('sha256', $new), $was['value']];
        }

        foreach ($undo as $ref => [$sha, $old]) {
            $bridge->write($ref, $sha, $old);
        }

        // Every column and meta as before, and a meta that was not there is gone again.
        $h->assertSame($before, $state($dir));
    });

    $h->run('a short description whose save would change more is refused as that one thing', function (Harness $h) use ($site, $state): void {
        [$bridge, $dir] = $site($h, ['also' => ['stock_status' => 'outofstock']]);
        $was = $bridge->read('product/58/excerpt');
        $e = $h->assertThrows(fn () => $bridge->write('product/58/excerpt', $was['sha'], 'New.'));
        $h->assertSame(ContentBridge::ITEM, $e->getCode());
        $h->assertSame('Short.', $state($dir)['posts']['58']['post_excerpt']);
    });

    $h->run('what may not be changed is refused', function (Harness $h) use ($site): void {
        [$bridge] = $site($h);

        foreach (['page/5/excerpt', 'product/60/excerpt', 'attachment/45/alt', 'attachment/58/alt', 'attachment/44/content'] as $ref) {
            $e = $h->assertThrows(fn () => $bridge->read($ref));
            $h->assertSame(ContentBridge::ITEM, $e->getCode());
        }
    });

    $h->run('a category is read with what to choose from, written and put back', function (Harness $h) use ($site, $state): void {
        [$bridge, $dir] = $site($h);
        $was = $bridge->read('product/58/category');
        $h->assertSame(['15: Uncategorised', '17: Belts'], $was['choose']);
        $h->assertSame('15', $was['value']);
        $bridge->write('product/58/category', $was['sha'], '17');
        $h->assertSame([17], $state($dir)['filed']);
        $bridge->write('product/58/category', hash('sha256', '17'), '15');
        $h->assertSame([15], $state($dir)['filed']);
    });

    $h->run('a save that answers after the wait is read back, not called a failure', function (Harness $h) use ($site): void {
        foreach (['product/58/excerpt', 'product/58/search_description', 'attachment/44/alt'] as $ref) {
            [$bridge] = $site($h, ['slow' => true]);
            $was = $bridge->read($ref);
            $h->assertSame(hash('sha256', 'Slow words'), $bridge->write($ref, $was['sha'], 'Slow words'));
        }
    });
};
