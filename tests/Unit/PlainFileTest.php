<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Preview;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * The website can change its files while the service reads them, so what is read is judged once it
 * is open: the service's own secrets are for their owner alone, and a folder has not moved.
 */

return static function (Harness $h): void {
    $link = static function (string $target, string $name): bool {
        if (@symlink($target, $name)) {
            return true;
        }

        // Windows makes a folder link without any privilege this way only.
        if (PHP_OS_FAMILY === 'Windows' && is_dir($target)) {
            exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $name)) . ' '
                . escapeshellarg(str_replace('/', '\\', $target)) . ' >NUL 2>&1');
        }

        clearstatcache(true);

        return file_exists($name);
    };

    $h->run('LIVE FILES: A PREVIEW COPIES NOTHING FROM A FOLDER THAT BECAME A LINK', function (Harness $h) use ($link): void {
        $site = $h->tempDir('wgl-site');
        $secrets = $h->tempDir('wgl-data');
        $copy = $h->tempDir('wgl-preview');
        $h->writeFile($secrets . '/token.json', '{"token":"secret"}');
        mkdir($site . '/themes');
        $h->assertTrue($link($secrets, $site . '/themes/demo'), 'No link could be made.');

        // As if the folder had been looked at, and swapped before it was listed.
        $preview = new Preview($copy, new Stage($h->tempDir('wgl-stage'), $site, new DenyList([$site], [], $site)), new PlainPhp());
        $mirror = new ReflectionMethod(Preview::class, 'mirror');
        $count = 0;

        $h->assertThrows(static function () use ($mirror, $preview, $site, $copy, &$count): void {
            $mirror->invokeArgs($preview, [$site . '/themes/demo', $copy, 'themes/demo', [], &$count]);
        }, 'could not be read');
        $h->assertFalse(file_exists($copy . '/token.json'), 'The secret was copied.');
    });

    $h->run('LIVE FILES: ONE FOR ITS OWNER ALONE IS NOT READ', function (Harness $h): void {
        // Windows has no such modes: every file there is reported as readable by all.
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $site = $h->tempDir('wgl-site');
        $h->writeFile($site . '/mine.json', '{}');
        chmod($site . '/mine.json', 0600);
        $stage = new Stage($h->tempDir('wgl-stage'), $site, new DenyList([$site], [], $site));

        $h->assertThrows(static fn () => $stage->readLive('mine.json'), 'Cannot read');
        $h->assertFalse($stage->add('mine.json')->allowed, 'It was staged for the AI to read.');

        chmod($site . '/mine.json', 0640);
        $h->assertSame('{}', $stage->readLive('mine.json'));
    });
};
