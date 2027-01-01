<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/** The doctor names a package that exists: on Debian pdo_sqlite is in php8.3-sqlite3, not in a package of its own name. */

return static function (Harness $h): void {
    $h->run('a missing PHP part is answered with the package that carries it', function (Harness $h): void {
        $doctor = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Cli/Doctor.php');
        $h->assertContains("'pdo_sqlite' => ['sqlite3', 'php-pdo']", $doctor);
        $h->assertTrue(!str_contains($doctor, "package or a php-' . \$extension"), 'No package is named after the extension.');
    });
};
