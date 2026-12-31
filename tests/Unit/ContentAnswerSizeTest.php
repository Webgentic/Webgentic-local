<?php

declare(strict_types=1);

use Webgentic\Local\Cms\ContentBridge;
use Webgentic\Local\Tests\Harness;

/** A website that sends without end must not run the service out of memory. */

return static function (Harness $h): void {
    $h->run('content: an answer longer than any real one is not kept', function (Harness $h): void {
        $folder = $h->tempDir();
        $bridge = new ContentBridge('https://site.example/x', str_repeat('s', 40));
        $post = new ReflectionMethod(ContentBridge::class, 'post');

        // A file stands in for the website, so that nothing is asked over a network.
        $h->writeFile($folder . '/short', '{"ok":true}');
        $h->assertSame('{"ok":true}', $post->invoke($bridge, $folder . '/short', '', [])['body']);
        $h->writeFile($folder . '/long', str_repeat(' ', ContentBridge::MAX_ANSWER_BYTES + 1));
        $h->assertSame('', $post->invoke($bridge, $folder . '/long', '', [])['body']);
    });
};
