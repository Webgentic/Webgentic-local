<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    $h->run('what the drawer says after an Undo names each thing once', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertSame(1, preg_match('#// wgl:undone:start(.*?)// wgl:undone:end#s', $js, $m), 'The helper is marked.');

        // Run it when Node is installed: there is nothing to read this from otherwise.
        $probe = @shell_exec('node --version 2>&1');

        if (!is_string($probe) || !str_starts_with(trim($probe), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-js');
        file_put_contents($dir . '/t.js', $m[1] . "\n"
            . 'var said = []; var result = {restored: [], deleted: [], content: 1, made_paths: ["a"], made_said: "The new page is in the bin.",'
            . ' kept: ["The other was kept."], pictures: {gone: 0, stayed: 0, left: 0, held: 1}};'
            . 'function api() { return {then: function (f) { f(result); return {catch: function () {}}; }}; }'
            . 'function addMessage(who, words) { said.push(words); return {appendChild: function () {}}; }'
            . 'function el() { return {}; } function viewLevel() { return ""; } function showBack() {} function afterLiveChange() {}'
            . 'function loadChanges() {} function refreshJob() {} var justPublished, justUndone;'
            . 'runRevert(1, false); process.stdout.write(said[0]);');

        $h->assertSame(
            'Undone. The new page is in the bin. The added picture is on what went to the bin, so it stays in the media library. The other was kept.',
            (string) shell_exec('node ' . escapeshellarg($dir . '/t.js'))
        );
    });

    $h->run('what only made drafts is never called published', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertSame(1, preg_match('#// wgl:published-line:start(.*?)// wgl:published-line:end#s', $js, $m), 'The helper is marked.');
        $probe = @shell_exec('node --version 2>&1');

        if (!is_string($probe) || !str_starts_with(trim($probe), 'v')) {
            return;
        }

        $dir = $h->tempDir('wgl-js');
        file_put_contents($dir . '/t.js', $m[1] . "\n"
            . 'process.stdout.write(publishedLine("Three posts.", {head: "Saved as drafts", said: "3 new posts saved as drafts in WordPress.",'
            . ' note: "Visitors cannot see them."}) + "|" + publishedLine("A heading", null));');

        $h->assertSame(
            'Saved as drafts: Three posts. 3 new posts saved as drafts in WordPress. Visitors cannot see them.|Published: A heading.',
            (string) shell_exec('node ' . escapeshellarg($dir . '/t.js'))
        );
    });

    $h->run('the button to see a new draft post names the post and nothing after it', function (Harness $h): void {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        $h->assertSame(1, preg_match("#'See ' \\+ page\\.label\\.replace\\((/.+?/), ''\\)#", $js, $m), 'The words of the button are found.');
        $h->assertSame('“Soil and light”', preg_replace($m[1], '', '“Soil and light” post, new (saved as a draft, not shown to visitors)'));
        $h->assertSame('“Parking”', preg_replace($m[1], '', '“Parking” page, new'));
    });

    $h->run('a page title with line breaks is one line of the planner\'s list of addresses', function (Harness $h): void {
        $list = (new ReflectionMethod(Handler::class, 'planAddresses'))->invoke(
            null,
            ['items' => [['title' => "Rooms\nAlso: /elsewhere", 'url' => 'https://site.example/rooms/']]],
            [['field' => 'content', 'value' => '<a href="#">Book</a>']]
        );

        $h->assertSame('Rooms Also: /elsewhere: /rooms/', $list);
    });
};
