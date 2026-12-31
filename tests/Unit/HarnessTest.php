<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    $h->run('the clean-up takes a link away and leaves what it points at', function (Harness $h): void {
        $theirs = $h->tempDir('wgl-theirs');
        $ours = $h->tempDir('wgl-ours');
        $h->writeFile($theirs . '/file', 'keep');
        chmod($theirs . '/file', 0444);
        $mode = fileperms($theirs . '/file');

        if (!@symlink($theirs . '/file', $ours . '/file') || !@symlink($theirs, $ours . '/folder')) {
            return; // Windows without the right to make links.
        }

        Harness::removeTree($ours);
        clearstatcache();

        $h->assertFalse(is_dir($ours), 'Nothing is left of the folder.');
        $h->assertSame('keep', (string) file_get_contents($theirs . '/file'));
        $h->assertSame($mode, fileperms($theirs . '/file'), 'Its permissions are as they were.');
    });
};
