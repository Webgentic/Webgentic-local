<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeLogin;
use Webgentic\Local\Tests\Harness;

/**
 * The browser sign-in end to end, with a stand-in for `claude setup-token` on a real
 * pseudo-terminal (bin/wgl-claude-login runs it under `script`). Linux and macOS only.
 *
 * The stand-in reads the terminal the way the real CLI does: characters that arrive together
 * are a paste, and a carriage return inside a paste is text, not Enter. So the code and Enter
 * have to be sent as two writes.
 */

return static function (Harness $h): void {
    $fake = <<<'PHP'
        <?php
        system('stty raw -echo 2>/dev/null');
        echo "Welcome\r\nBrowser didn't open? Use the url below to sign in\r\n";
        echo "https://claude.com/cai/oauth/authorize?code=true&state=abc\r\nPaste code here if prompted > ";
        stream_set_read_buffer(STDIN, 0);
        $typed = '';
        $none = null;

        while (true) {
            $read = [STDIN];

            if (stream_select($read, $none, $none, 30) !== 1) {
                exit(1);
            }

            $burst = '';

            do {
                $burst .= (string) fread(STDIN, 1);
                $read = [STDIN];
            } while (stream_select($read, $none, $none, 0, 80000) === 1);

            if ($burst !== "\r") {
                $typed .= $burst;

                continue;
            }

            if ($typed === 'GOOD#abc') {
                echo "\r\nLong-lived authentication token created successfully!\r\n";
                echo 'sk-ant-oat01-' . str_repeat('t', 40) . "\r\n";

                exit(0);
            }

            echo "\r\nOAuth error: Request failed with status code 400\r\nPress Enter to retry.\r\n";
            $typed = '';
        }
        PHP;

    /** @return array{login: ClaudeLogin, token: string}|null Null where the sign-in cannot run. */
    $makeLogin = static function (Harness $h) use ($fake): ?array {
        if (!ClaudeLogin::supported()) {
            return null;
        }

        $base = $h->tempDir('login');
        $h->writeFile($base . '/fake.php', $fake);
        $h->writeFile(
            $base . '/claude',
            "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($base . '/fake.php') . " \"\$@\"\n"
        );
        chmod($base . '/claude', 0700);
        mkdir($base . '/home', 0700);

        $launch = static function (array $argv) use ($base): bool {
            // Kept until the run ends: dropping a process handle waits for the process.
            static $keep = [];

            $process = proc_open(
                $argv,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $base . '/helper.out', 'w'], 2 => ['file', $base . '/helper.err', 'w']],
                $pipes
            );
            $keep[] = $process;

            return is_resource($process);
        };

        $login = new ClaudeLogin(
            $base . '/state',
            $base . '/token.json',
            $base . '/home',
            $base . '/claude',
            $launch,
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl-claude-login'],
            true
        );

        return ['login' => $login, 'token' => $base . '/token.json'];
    };

    /** Polls status until $done says so, or 20 seconds pass. */
    $waitFor = static function (ClaudeLogin $login, callable $done): array {
        $deadline = microtime(true) + 20;

        do {
            $status = $login->status();

            if ($done($status)) {
                return $status;
            }

            usleep(100000);
        } while (microtime(true) < $deadline);

        return $status;
    };

    $h->run('the code is typed, then Enter on its own, and the token is saved', function (Harness $h) use ($makeLogin, $waitFor): void {
        $f = $makeLogin($h);

        if ($f === null) {
            $h->assertTrue(true, 'no script command here (Windows); skipped');

            return;
        }

        $f['login']->start();
        $status = $waitFor($f['login'], static fn (array $s): bool => !empty($s['url']));
        $h->assertContains('oauth/authorize', (string) $status['url'], 'The sign-in link is shown.');

        $f['login']->finish('GOOD#abc');
        $status = $waitFor($f['login'], static fn (array $s): bool => !$s['pending']);

        $h->assertTrue($status['signed_in'], 'Signed in. Last error: ' . (string) $status['last_error']);
        $h->assertSame('browser', $status['method']);
        $h->assertSame(0600, fileperms($f['token']) & 0777, 'The token file is private.');
        $h->assertContains('sk-ant-oat01-', (string) file_get_contents($f['token']));
        $h->assertNotContains('sk-ant-oat01-', json_encode($status) ?: '', 'Status never carries the token.');
    });

    $h->run('a refused code is reported at once, not after the wait', function (Harness $h) use ($makeLogin, $waitFor): void {
        $f = $makeLogin($h);

        if ($f === null) {
            $h->assertTrue(true, 'no script command here (Windows); skipped');

            return;
        }

        $f['login']->start();
        $waitFor($f['login'], static fn (array $s): bool => !empty($s['url']));
        $sent = microtime(true);
        $f['login']->finish('WRONG#abc');
        $status = $waitFor($f['login'], static fn (array $s): bool => !$s['pending']);

        $h->assertFalse($status['signed_in']);
        $h->assertContains('did not accept that code', (string) $status['last_error']);
        $h->assertTrue(microtime(true) - $sent < 15, 'Reported within seconds of the code.');
        $h->assertFalse(is_file($f['token']), 'No token file.');
    });

    $h->run('the first press counts, even before the helper has had time to start', function (Harness $h): void {
        if (!ClaudeLogin::supported()) {
            $h->assertTrue(true, 'no script command here (Windows); skipped');

            return;
        }

        $base = $h->tempDir('login-slow');
        $launched = 0;
        // Started, and nothing written yet: what a busy or slow server looks like.
        $launch = static function (array $argv) use (&$launched): bool {
            $launched++;

            return true;
        };
        $login = new ClaudeLogin($base . '/state', $base . '/token.json', $base, '/bin/true', $launch, ['helper'], true);

        $h->assertTrue($login->start()['pending'], 'The page keeps checking only while a sign-in is under way.');
        $h->assertTrue($login->status()['pending'], 'And on its next check.');
        $login->start();
        $h->assertSame(1, $launched, 'A second press does not start a second sign-in.');

        touch($base . '/state/started', time() - 120);
        $h->assertFalse($login->status()['pending'], 'A helper that never came up does not hold the page for ever.');
        $login->start();
        $login->cancel();
        $h->assertFalse($login->status()['pending'], 'Cancel ends it.');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/wgl-claude-login') . ' --state ' . escapeshellarg($base . '/state') . ' --token-file ' . escapeshellarg($base . '/token.json') . ' --home ' . escapeshellarg($base) . ' --binary /bin/true');
        $h->assertFalse($login->status()['pending'], 'A helper that comes up after Cancel stops by itself.');
        $h->assertFalse(is_file($base . '/state/pid'));
    });
};
