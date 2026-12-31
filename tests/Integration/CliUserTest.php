<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/*
 * Who owns the install, from the server's command line: the claim happens once, so an owner who
 * is lost has to be got back without it.
 */
return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-cli-user');
        $made = $h->makeApp(['database_path' => $dir . '/wgl.sqlite']);
        $app = $made['app'];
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
        $owners = static fn (): array => array_column(
            array_filter($app->users()->all(), static fn (array $u): bool => (int) $u['is_owner'] === 1),
            'email'
        );

        return compact('run', 'app', 'owners');
    };

    $h->run('WGL USER:DELETE: the last owner is kept unless --force says otherwise', function (Harness $h) use ($setUp): void {
        ['run' => $run, 'app' => $app, 'owners' => $owners] = $setUp($h);
        $app->users()->createLocal('owner@example.test', 'a long enough passphrase', 'Owner', true);
        $app->users()->createLocal('editor@example.test', 'a long enough passphrase', 'Editor');

        [$code, $said] = $run('user:delete', 'owner@example.test');
        $h->assertSame(1, $code, $said);
        $h->assertContains('user:owner', $said);
        $h->assertSame(['owner@example.test'], array_values($owners()));

        [$code] = $run('user:delete', 'editor@example.test');
        $h->assertSame(0, $code);

        [$code, $said] = $run('user:delete', '--force', 'owner@example.test');
        $h->assertSame(0, $code, $said);
        $h->assertNull($app->users()->findByEmail('owner@example.test'));
    });

    $h->run('WGL USER:ADD: says what the new person will be able to do', function (Harness $h) use ($setUp): void {
        ['run' => $run] = $setUp($h);

        [$code, $said] = $run('user:add', '--cms', 'admin@example.test');
        $h->assertSame(0, $code, $said);
        $h->assertContains('This person can publish changes, code included. Give an account only to someone you would give the site\'s files.', $said);
    });

    $h->run('WGL USER:OWNER: an account with a password becomes the one owner; a website sign-in cannot', function (Harness $h) use ($setUp): void {
        ['run' => $run, 'app' => $app, 'owners' => $owners] = $setUp($h);
        $app->users()->createLocal('owner@example.test', 'a long enough passphrase', 'Owner', true);
        $app->users()->createLocal('next@example.test', 'a long enough passphrase', 'Next');
        $app->users()->inviteCms('wordpress@example.test');

        [$code, $said] = $run('user:owner', 'next@example.test');
        $h->assertSame(0, $code, $said);
        $h->assertContains('owner@example.test is no longer the owner', $said);
        $h->assertSame(['next@example.test'], array_values($owners()));

        // Code on the website can sign a ticket for such an address, so it must not be the owner.
        [$code, $said] = $run('user:owner', 'wordpress@example.test');
        $h->assertSame(1, $code, $said);
        $h->assertContains('user:reset wordpress@example.test', $said);

        [$code, $said] = $run('user:owner', 'nobody@example.test');
        $h->assertSame(1, $code, $said);
        $h->assertContains('No account for', $said);
        $h->assertSame(['next@example.test'], array_values($owners()));
    });

    $h->run('WGL CLAIM:NEW on a claimed install gives advice that works', function (Harness $h) use ($setUp): void {
        ['run' => $run, 'app' => $app] = $setUp($h);
        $code = $app->claim()->issue();
        $app->claim()->verify($code, '203.0.113.9');
        $app->claim()->consume(static fn (): int => $app->users()->createLocal('owner@example.test', 'a long enough passphrase', '', true));

        [$status, $said] = $run('claim:new');
        $h->assertSame(1, $status);
        $h->assertContains('user:reset', $said);
        $h->assertContains('user:owner', $said);
        $h->assertNotContains('delete the accounts', $said);
    });
};
