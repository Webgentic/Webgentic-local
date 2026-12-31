<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Database;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/* Accounts from the command line: a flag never takes the address after it, and owner changes hold. */
return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-cli-accounts');
        $app = $h->makeApp(['database_path' => $dir . '/wgl.sqlite'])['app'];
        Migrations::run($app->database());
        $config = $dir . '/config.php';
        file_put_contents($config, '<?php return ' . var_export($app->config()->all(), true) . ';');
        $run = static function (string ...$args) use ($config): array {
            $process = proc_open(
                array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl'], $args, ['--config', $config]),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out];
        };
        $users = $app->users();
        $users->createLocal('owner@example.test', 'a long enough passphrase', 'Owner', true);
        $users->createLocal('editor@example.test', 'a long enough passphrase', 'Editor');
        $key = static function (string $email) use ($app): void {
            $id = (int) $app->users()->findByEmail($email)['id'];
            $app->database()->execute(
                'INSERT INTO mcp_keys (user_id, name, key_hash, hint, can, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, 'app', hash('sha256', $email), 'abcd', 'read', 1]
            );
        };
        $keys = static fn (): int => (int) $app->database()->selectOne('SELECT COUNT(*) AS c FROM mcp_keys')['c'];

        return compact('run', 'app', 'key', 'keys', 'dir');
    };

    $h->run('WGL USER:SIGNOUT-ALL: --sessions-only before an address signs out that account only', function (Harness $h) use ($setUp): void {
        ['run' => $run] = $setUp($h);
        [$code, $said] = $run('user:signout-all', '--sessions-only', 'editor@example.test');

        $h->assertSame(0, $code, $said);
        $h->assertContains('signed out for editor@example.test', $said);
        $h->assertNotContains('every account', $said);
    });

    $h->run('WGL USER:DELETE ends the person\'s AI app keys, and a kept owner keeps theirs', function (Harness $h) use ($setUp): void {
        ['run' => $run, 'key' => $key, 'keys' => $keys] = $setUp($h);
        $key('owner@example.test');
        $key('editor@example.test');

        [$code] = $run('user:delete', 'owner@example.test');
        $h->assertSame(1, $code);
        $h->assertSame(2, $keys(), 'Nothing was ended for an account that stays.');

        [$code, $said] = $run('user:delete', 'editor@example.test');
        $h->assertSame(0, $code, $said);
        $h->assertContains('1 AI app key(s) removed', $said);
        $h->assertSame(1, $keys());
    });

    $h->run('naming the owner and deleting take the write lock before they look', function (Harness $h) use ($setUp): void {
        ['app' => $app, 'dir' => $dir] = $setUp($h);
        $app->database()->execute('PRAGMA busy_timeout = 50');
        $other = Database::open($dir . '/wgl.sqlite');
        $other->execute('BEGIN IMMEDIATE');

        // While somebody else is changing accounts, neither may answer from what it can still read.
        $h->assertThrows(static fn () => $app->users()->makeOwner('nobody@example.test'), 'locked');
        $h->assertThrows(static fn () => $app->users()->remove('nobody@example.test', false), 'locked');
        $other->execute('ROLLBACK');

        $h->assertNull($app->users()->remove('nobody@example.test', false));
        $h->assertThrows(static fn () => $app->users()->makeOwner('nobody@example.test'), 'No account');
    });
};
