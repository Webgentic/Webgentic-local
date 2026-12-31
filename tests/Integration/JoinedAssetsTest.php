<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/** app.js and dock.js are made from the parts in resources/: what is served must be what the parts make. */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    $check = static function (string $script): int {
        $process = proc_open([PHP_BINARY, $script, '--check'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        return proc_close($process);
    };

    $h->run('app.js and dock.js are what their parts make', function (Harness $h) use ($root, $check): void {
        $h->assertSame(0, $check($root . '/resources/join.php'), 'Edit the parts in resources/, then run: php resources/join.php');
    });

    $h->run('the check fails when a joined file was edited by hand', function (Harness $h) use ($root, $check): void {
        $copy = sys_get_temp_dir() . '/wgl-join-' . bin2hex(random_bytes(6));
        $folders = [$copy, "$copy/resources", "$copy/resources/app", "$copy/resources/dock", "$copy/public", "$copy/public/assets"];
        array_map('mkdir', $folders);
        copy($root . '/resources/join.php', "$copy/resources/join.php");

        foreach (['app', 'dock'] as $name) {
            file_put_contents("$copy/resources/$name/010-start.js", "one();\n");
            file_put_contents("$copy/public/assets/$name.js", "edited();\n");
        }

        $status = $check("$copy/resources/join.php");

        array_map('unlink', [...glob("$copy/resources/*/*.js") ?: [], ...glob("$copy/public/assets/*.js") ?: [], "$copy/resources/join.php"]);
        array_map('rmdir', array_reverse($folders));
        $h->assertSame(1, $status);
    });
};
