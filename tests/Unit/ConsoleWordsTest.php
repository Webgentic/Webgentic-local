<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Console;
use Webgentic\Local\Tests\Harness;

/** What the command line prints on a terminal: whole words, and commands that still copy. */

return static function (Harness $h): void {
    $h->run('a long line is broken between words and keeps its indent', function (Harness $h): void {
        $h->assertSame("  one two\n  three four\n  five", Console::wrap('  one two three four five', 12));
        $h->assertContains("three", Console::wrap("  one two\tthree four five", 12), 'A tab does not lose the words after it.');
    });

    $h->run('a line that starts with a label hangs under its words', function (Harness $h): void {
        $h->assertSame("[ok] one two\n     three", Console::wrap('[ok] one two three', 12, 5));
    });

    $h->run('commands, settings lines and addresses are not broken', function (Harness $h): void {
        foreach (
            [
                '  sudo php /opt/webgentic-local/bin/wgl doctor --instance shop',
                '       + IncludeOptional /opt/webgentic-local/server/apache.conf',
                '  https://shop.example/webgentic/#claim=ABCD-EFGH-JKLM-NPQR-STVW',
                'RedirectMatch 404 "\.php[._~-][^/]*$"',
            ] as $line
        ) {
            $h->assertSame($line, Console::wrap($line, 30));
        }
    });

    $h->run('JSON is not broken, so it can still be read by a program', function (Harness $h): void {
        $json = (string) json_encode(['title' => str_repeat('a long heading ', 8), 'files' => [['path' => 'a b']]], JSON_PRETTY_PRINT);

        $h->assertSame($json, Console::wrap($json, 40));
        $h->assertSame((string) json_encode(json_decode($json)), Console::wrap((string) json_encode(json_decode($json)), 40));
    });

    $h->run('a command inside a sentence stays in one piece', function (Harness $h): void {
        $wrapped = Console::wrap('To take it out later: sudo php /opt/w/bin/wgl uninstall', 30);

        $h->assertSame("To take it out later:\nsudo php /opt/w/bin/wgl uninstall", $wrapped);
    });

    $h->run('output to a pipe is left as it is, however narrow the terminal is said to be', function (Harness $h): void {
        $was = getenv('COLUMNS');
        putenv('COLUMNS=40');
        $said = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/wgl') . ' help');
        putenv($was === false ? 'COLUMNS' : 'COLUMNS=' . $was);

        $h->assertContains('Compare this version against the release feed.', $said);
    });
};
