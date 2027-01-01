<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/** Each PHP part the code cannot do without is named, checked and added wherever a server is set up. */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    $read = static fn (string $file): string => (string) file_get_contents($root . '/' . $file);

    $h->run('dom, which XML files are checked with, is asked for everywhere', function (Harness $h) use ($read): void {
        $h->assertContains('new \\DOMDocument()', $read('src/Change/SyntaxCheck.php'));
        $h->assertContains('"ext-dom"', $read('composer.json'));
        $h->assertContains("grep -qi '^dom$' || need=\"\$need php\${version}-xml\"", $read('install.sh'));
        $h->assertContains("['pdo_sqlite', 'mbstring', 'posix', 'dom']", $read('src/Cli/commands/start.php'));
        $h->assertContains("'dom' => ", $read('src/Cli/Doctor.php'));
        $h->assertContains('`dom`', $read('README.md'));
        $h->assertContains('`dom`', $read('INSTALL.md'));
    });
};
