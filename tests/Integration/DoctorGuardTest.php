<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Tests\Harness;

/** `wgl doctor` runs the guard on the folders the installer names, and names the one it refuses. */

return static function (Harness $h): void {
    foreach (['', 'wp'] as $instance) {
        $h->run('doctor passes the folders the installer names, instance "' . $instance . '"', function (Harness $h) use ($instance): void {
            $base = str_replace('\\', '/', (string) realpath($h->tempDir('box')));
            $h->writeFile($base . '/www/index.php', 'x');
            $c = Installer::buildConfig(['doc_root' => $base . '/www', 'cms' => 'plainphp', 'instance' => $instance,
                'data_dir' => $base . Installer::names($instance)['data_dir']])['config'];
            $check = static fn (string $files): array => Doctor::checkGuardFolders($base . '/www', $c['stage_root'], $files, [$c['data_dir']], [$base . '/www']);

            $good = $check($c['files_root']);
            $h->assertSame(Doctor::OK, $good['severity'], $good['detail']);

            $bad = $check($c['data_dir'] . '/files');
            $h->assertSame(Doctor::FAIL, $bad['severity']);
            $h->assertContains($c['data_dir'] . '/files/c-1', $bad['detail']);
        });
    }
};
