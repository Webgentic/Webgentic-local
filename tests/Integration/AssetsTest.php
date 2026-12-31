<?php

declare(strict_types=1);

use Webgentic\Local\Http\Assets;
use Webgentic\Local\Http\View;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/** One list of scripts and styles (src/Http/Assets.php), and every place that must agree with it. */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    $tags = static function (array $state): array {
        preg_match_all('#/assets/([a-z.-]+)"#', View::page(new Config(Config::defaults()), $state), $found);

        return $found[1];
    };

    $h->run('the folder holds the files on the list and no other', function (Harness $h) use ($root): void {
        $files = array_map('basename', glob($root . '/public/assets/*') ?: []);
        $listed = Assets::all();
        sort($files);
        sort($listed);
        $h->assertSame($listed, $files, 'A file in public/assets that is not in Assets answers 404, and a name without a file does too.');
    });

    $h->run('the page loads them in order, and the sign-in page only what it needs', function (Harness $h) use ($tags): void {
        $h->assertSame([...Assets::STYLES, ...Assets::SCRIPTS], $tags(['claimed' => true, 'signed_in' => true]));
        $h->assertSame([...Assets::STYLES, ...Assets::GATE_SCRIPTS], $tags(['claimed' => true, 'signed_in' => false]));
        $h->assertSame([...Assets::STYLES, ...Assets::GATE_SCRIPTS], $tags(['claimed' => false]));
        $order = array_flip(Assets::SCRIPTS);
        foreach (['plan.js', 'walk.js', 'words.js'] as $before) {
            $h->assertTrue($order[$before] < $order['app.js'], 'app.js uses ' . $before . '.');
        }

        $h->assertTrue(
            $order['app.js'] < $order['settings-more.js'] && $order['app.js'] < $order['tools.js'],
            'The other parts use what app.js hands out.'
        );
    });

    $h->run('a script loaded when it is first used has no tag, one script fetches it, and app.js asks for Dictate by name', function (Harness $h) use ($root, $tags): void {
        $h->assertContains("base + '/assets/dictate.js'", (string) file_get_contents($root . '/public/assets/app.js'));

        foreach (Assets::LATER_SCRIPTS as $name) {
            $h->assertFalse(in_array($name, $tags(['claimed' => true, 'signed_in' => true]), true), $name . ' costs a page nothing until it is used.');
            $asks = array_filter([...Assets::SCRIPTS, ...Assets::SITE_SCRIPTS], static fn (string $file): bool => str_contains((string) file_get_contents($root . '/public/assets/' . $file), "'/assets/" . $name . "'"));
            $h->assertSame(1, count($asks), $name . ' is fetched by one script.');
        }
    });

    $h->run('only a name on the list is served', function (Harness $h): void {
        foreach (Assets::all() as $name) {
            $h->assertSame($name, Assets::named('/assets/' . $name));
        }

        foreach (['/assets/', '/assets/other.js', '/assets/../index.php', '/assets/app.js/', '/assets/APP.js', "/assets/app.js\n", '/app.js', 'x/assets/app.js', ''] as $path) {
            $h->assertSame(null, Assets::named($path), 'Refused: ' . json_encode($path));
        }
    });

    $h->run('nginx names the same files', function (Harness $h) use ($root): void {
        $h->assertSame(1, preg_match('#/assets/\(([^)]*)\)\$#', (string) file_get_contents($root . '/server/nginx.conf'), $found));
        $served = explode('|', str_replace('\\.', '.', $found[1]));
        $listed = Assets::all();
        sort($served);
        sort($listed);
        $h->assertSame($listed, $served, 'server/nginx.conf serves the scripts and styles by name.');
    });
};
