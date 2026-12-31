<?php

declare(strict_types=1);

/**
 * The whole test suite.
 *
 *   php tests/run.php              everything
 *   php tests/run.php Security     only files whose path contains "Security"
 *
 * The suite needs no network and no Claude subscription, so a contributor can check the
 * security boundary, the diff, the undo path and the deny-list before trusting the tool with
 * a website. Anything that would call the model is tested by asserting the command line that
 * would be built (see src/Agent/ClaudeInvocation.php), or by running tests/fixtures/slow-echo.php
 * in place of `claude`.
 */

require dirname(__DIR__) . '/src/autoload.php';

// What a test makes by hand (a `git add`, a file) is made as an install makes it, whatever the shell says:
// a person's own account on Ubuntu starts with umask 002, and the product refuses a history others may write.
umask(0022);

require __DIR__ . '/AssertionFailed.php';
require __DIR__ . '/FrozenClock.php';
require __DIR__ . '/Harness.php';
require __DIR__ . '/ScreenClient.php';
require __DIR__ . '/AttachFixture.php';

use Webgentic\Local\Tests\Harness;

$filter = $argv[1] ?? '';
$harness = new Harness();

$files = [];

foreach (['Unit', 'Integration', 'Security', 'Arch'] as $group) {
    $dir = __DIR__ . '/' . $group;

    if (!is_dir($dir)) {
        continue;
    }

    foreach (glob($dir . '/*Test.php') ?: [] as $file) {
        if ($filter === '' || str_contains($file, $filter)) {
            $files[] = $file;
        }
    }
}

if ($files === []) {
    fwrite(STDERR, "No test files matched" . ($filter !== '' ? ' "' . $filter . '"' : '') . ".\n");

    exit(1);
}

echo 'Webgentic Local test suite, PHP ' . PHP_VERSION . ', ' . count($files) . " files\n\n";

foreach ($files as $file) {
    $harness->group(basename(dirname($file)) . '/' . basename($file, '.php'));

    /** @var callable(Harness): void $register */
    $register = require $file;
    $register($harness);
}

exit($harness->report());
