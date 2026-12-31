<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Where the window stands on the website. The place is kept in the website's own storage, where
 * any script of the site can write: whatever is read there, the window is whole on the screen.
 */

return static function (Harness $h): void {
    $dock = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/dock.js'));

    $h->run('the window is moved by a message only to one of the four places that have a button', static function (Harness $h) use ($dock): void {
        $h->assertContains("if (['left', 'right', 'corner', 'small'].indexOf(to) === -1) {\n            return;", $dock);
    });

    $h->run('the part of its head it is held by is numbers within bounds', static function (Harness $h) use ($dock): void {
        $h->assertContains("['left', 'top', 'width', 'height'].map(function (name) { return within(data[name], 0, 9999, 0); });", $dock);
    });

    $h->run('whatever is kept as its place, the window is whole on the screen', static function (Harness $h) use ($dock): void {
        $h->assertSame(1, preg_match('#// wgl:place:start(.*?)// wgl:place:end#s', $dock, $part), 'The helper is marked.');

        // Run the helper when Node is installed. The checks above run without it.
        $probe = @shell_exec('node --version 2>&1');

        if (!is_string($probe) || !str_starts_with(trim($probe), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-js');
        file_put_contents($dir . '/t.js', 'var GAP = 12, WIDTH = 440, MOST_TALL = 820;' . $part[1] . <<<'JS'

            var kept = ['', '{', 'null', '[]', '7', '"left"', '{"at":"side","side":"left"}', '{"at":"side","side":{"a":1},"wide":"900"}',
                '{"at":"free","side":"left","end":"top","x":-9e9,"y":1e99,"wide":-1,"high":1e9}', '{"at":["free"],"end":"<img>"}',
                '{"at":"free","side":"left","end":"top","x":300,"y":80,"wide":560,"high":420}', '{"at":"free","x":9999,"y":9999}',
                '{"at":"corner","small":true}', '{"at":"corner","small":1,"wide":900,"high":9999}', '{"__proto__":{"at":"side"}}'];
            var rooms = [[1440, 900], [1024, 768], [2560, 1300], [701, 480], [800, 300]];
            var outside = [];
            kept.forEach(function (text) {
                rooms.forEach(function (room) {
                    [76, 480, 5000].forEach(function (tall) {
                        var at = boxFor(readPlace(text), tall, room[0], room[1]);
                        var whole = [at.x, at.y, at.wide, at.high].every(isFinite) && at.x >= GAP && at.y >= GAP
                            && at.x + at.wide <= room[0] - GAP && at.y + at.high <= room[1] - GAP && at.wide >= 360;
                        if (!whole) { outside.push([text, room, tall, at]); }
                    });
                });
            });
            function box(text, tall) { var at = boxFor(readPlace(text), tall || 700, 1440, 900); return [at.x, at.y, at.wide, at.high]; }
            process.stdout.write(JSON.stringify([outside, readPlace('{'), box(''), box(kept[6]), box(kept[10]), box(kept[12]), box(kept[12], 200), boxFor(readPlace('{"at":"side","wide":900}'), 700, 1100, 900).wide]));
            JS);
        [$outside, $broken, $corner, $left, $free, $small, $drawnIn, $wide] = json_decode((string) shell_exec('node ' . escapeshellarg($dir . '/t.js')), true);

        $h->assertSame([], $outside);
        $h->assertSame(['at' => 'corner', 'side' => 'right', 'end' => 'bottom', 'x' => 12, 'y' => 12, 'wide' => 440, 'high' => 0, 'small' => false], $broken, 'What cannot be read is the corner.');
        $h->assertSame([988, 188, 440, 700], $corner, 'In the corner it is as tall as what is in it.');
        $h->assertSame([12, 12, 440, 876], $left, 'At a side it is as tall as the browser window.');
        $h->assertSame([300, 80, 560, 420], $free, 'Let go of in the page, it is where and as big as it was left.');
        $h->assertSame([1056, 388, 372, 500], $small);
        $h->assertSame([1056, 688, 372, 200], $drawnIn, 'Small, it is still no taller than what is in it.');
        $h->assertSame(756, $wide, 'At a side the page keeps 320 pixels.');
    });
};
