<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Tests\Harness;

/**
 * The heading of the second look and the sentence under it say the same thing. The sentence is the
 * server's; the heading is the drawer's own function, cut out of proof.js and run with Node, when
 * this computer has it.
 */

return static function (Harness $h): void {
    $said = static fn (array $counts): string => (new ReflectionMethod(Handler::class, 'proofCodeSaid'))->invoke(
        null,
        $counts + ['found' => 0, 'part' => 0, 'read' => 0, 'unread' => 0, 'more' => 0, 'here' => false, 'looked' => true, 'unreadable' => false, 'alone' => true]
    );

    $h->run('PROOF WORDS: on how many of how many pages, and what was not read', function (Harness $h) use ($said): void {
        $h->assertSame('The added code was found on all 3 pages read. 2 pages could not be read.', $said(['found' => 3, 'read' => 3, 'unread' => 2]));
        $h->assertSame('The added code was found on 1 of 3 pages read. 2 pages had only part of it.', $said(['found' => 1, 'part' => 2, 'read' => 3]));
        $h->assertSame('The added code was found on 0 of 3 pages read. 2 pages had only part of it.', $said(['part' => 2, 'read' => 3]));
        $h->assertSame('The added code was not found on any of the 3 pages read.', $said(['read' => 3]));
        $h->assertSame('The added code could not be checked: no page could be read.', $said(['unread' => 4]));
        $h->assertSame('The added code could not be checked: it cannot be read whole from the change.', $said(['looked' => false, 'unreadable' => true]));
        $h->assertContains('Some of the added code could not be checked.', $said(['found' => 1, 'read' => 1, 'unreadable' => true]));
    });

    $h->run('PROOF WORDS: "Checked live" only when the added code was on every page read, and no picture failed it', function (Harness $h): void {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/proof.js');

        if (preg_match('~^    function lineOf\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
            throw new RuntimeException('proof.js has no function lineOf');
        }

        $open = ['verdict' => 'unsure', 'delivered' => 'yes', 'safe' => 'ok', 'looks' => 'unsure', 'unseen' => true, 'code' => true, 'everywhere' => true, 'points' => []];
        $cases = [
            $open,
            ['everywhere' => false, 'delivered' => 'unsure'] + $open,
            ['unseen' => false] + $open,
            ['verdict' => 'look', 'everywhere' => false, 'points' => [1]] + $open,
        ];
        $file = $h->tempDir('wgl-heading') . '/line.js';
        file_put_contents($file, $found[0] . "\nprocess.stdout.write(JSON.stringify(" . json_encode($cases) . ".map(function (r) { return lineOf({ state: 'done', result: r }, true).words; })));\n");
        $out = shell_exec('node ' . escapeshellarg($file));

        if (!is_string($out) || $out === '') {
            return; // No Node on this computer.
        }

        $h->assertSame([
            'Checked live: delivered, safe',
            'Looked at live: one part could not be checked',
            'Checked live: one part could not be checked',
            'Looked at live: one thing to look at',
        ], json_decode($out, true));
    });
};
