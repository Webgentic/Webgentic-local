<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/*
 * Notifications and the monthly report from the server's command line. A notification address is
 * set only here, never from the browser, and is not printed back in full, since its path is the
 * secret part of a Slack or Teams webhook.
 */
return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-cli-notify');
        $made = $h->makeApp(['database_path' => $dir . '/wgl.sqlite', 'base_url' => 'https://agent.example.test'], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        Migrations::run($app->database());
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($app->config()->all(), true) . ';');

        $run = static function (string $command, array $args) use ($config): array {
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', $command, '--config', $config], $args),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out, $err];
        };

        return compact('run', 'dir', 'app');
    };

    $h->run('WGL NOTIFY: off by default; an unsafe address is refused; a good one is kept without printing its secret path; off stops it', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];

        [$code, $out] = $run('notify', []);
        $h->assertSame(0, $code);
        $h->assertContains('Notifications are off', $out);

        [$code, , $err] = $run('notify', ['http://hooks.example.test/plain']);
        $h->assertSame(1, $code, 'Plain http to another machine is refused.');
        $h->assertNotSame('', trim($err));

        $secretPath = '/services/T000/B000/abcdefghijklmnop';
        [$code, $out] = $run('notify', ['https://hooks.example.test' . $secretPath]);
        $h->assertSame(0, $code);
        $h->assertContains('hooks.example.test', $out);
        $h->assertNotContains('abcdefghijklmnop', $out, 'The secret part of the address is not printed.');

        [$code, $out] = $run('notify', []);
        $h->assertSame(0, $code);
        $h->assertContains('Notifications go to', $out);
        $h->assertNotContains('abcdefghijklmnop', $out);

        [$code, $out] = $run('notify', ['off']);
        $h->assertSame(0, $code);
        $h->assertContains('Notifications stopped', $out);
        [, $out] = $run('notify', []);
        $h->assertContains('Notifications are off', $out);
    });

    $h->run('WGL REPORT: a month saved as a page; a badly written month is refused', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $run = $s['run'];
        $out = $s['dir'] . '/report.html';

        [$code, $printed] = $run('report', ['--month', '2026-11', '--out', $out]);
        $h->assertSame(0, $code);
        $h->assertContains('in 2026-11', $printed);
        $h->assertTrue(is_file($out));
        $h->assertContains('<html', (string) file_get_contents($out));

        [$code, , $err] = $run('report', ['--month', '26-11']);
        $h->assertSame(1, $code);
        $h->assertContains('--month takes a year and month', $err);
    });
};
