<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * A draft that is only large has no box to tick: the Publish button says the size, and pressing it
 * is the yes. Anything else that needs a yes keeps its tick. The server's own check is unchanged.
 */

return static function (Harness $h): void {
    $ask = static function (array $checks, int $files): ?array {
        $script = (string) file_get_contents(__DIR__ . '/../../public/assets/app.js');

        if (preg_match('~^    function sizeOnly\(.*?^    \}\r?$~ms', $script, $found) !== 1) {
            throw new RuntimeException('app.js has no function sizeOnly');
        }

        $code = $found[0] . "\nprocess.stdout.write(JSON.stringify(sizeOnly(" . json_encode($checks) . ', ' . $files . ')));';
        if (!Harness::hasNode()) {
            return null;
        }

        $process = @proc_open(['node', '-'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return null;
        }

        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException('node: ' . $error);
        }

        return (array) json_decode($out, true);
    };
    $many = ['kind' => 'ask-many', 'path' => '', 'message' => 'This writes new words on many pages at once. New words on 8 pages or page files: a.php.'];
    $size = static fn (string $message): array => ['kind' => 'size', 'path' => 'a.php', 'message' => $message];

    $h->run('publish size: many pages or many lines are named on the button', function (Harness $h) use ($ask, $many, $size): void {
        $answer = $ask([$many], 9);

        if ($answer === null) {
            return;
        }

        $h->assertSame('Publish to 8 pages', $answer['words']);
        $h->assertSame(['ask-many'], $answer['kinds']);
        $shared = ['message' => 'This writes new words on many pages at once. New words in 8 files, parts that pages share among them: includes/footer.php.'] + $many;
        $h->assertSame('Publish 9 files', $ask([$shared], 9)['words']);
        $h->assertSame('Publish 12 files', $ask([$size('This change touches 12 files.')], 12)['words']);
        $h->assertSame('Publish this large change', $ask([$size('Changes 400 lines.')], 1)['words']);
    });

    $h->run('publish size: what takes something away keeps its tick', function (Harness $h) use ($ask, $many, $size): void {
        if ($ask([], 1) === null) {
            return;
        }

        $h->assertSame('', $ask([], 3)['words']);
        $h->assertSame('', $ask([['kind' => 'ask-facts', 'path' => '', 'message' => 'x']], 1)['words']);
        $h->assertSame('', $ask([$size('Deletes this file (80 lines).')], 1)['words']);
        $h->assertSame('', $ask([$many, $size('Removes 60 of its 90 lines.')], 9)['words']);
    });
};
