<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Agent\ClaudeLogin;
use Webgentic\Local\Agent\ServerSignIn;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/*
 * Signing in to Claude happens on the server with Claude Code's own command. The sign-in from the
 * browser is off unless the configuration turns it on: Anthropic's terms keep Claude sign-in and
 * its credentials inside Anthropic's own program.
 */
return static function (Harness $h): void {
    // A stand-in for `claude`: notes how it was run, and signs in unless told not to.
    $standIn = static function (Harness $h, bool $signsIn): array {
        $dir = $h->tempDir('wgl-signin');
        $h->writeFile($dir . '/fake.php', '<?php
            file_put_contents(' . var_export($dir . '/ran.json', true) . ', json_encode([
                "args" => array_slice($argv, 1),
                "home" => getenv("HOME"),
                "key" => getenv("ANTHROPIC_API_KEY"),
            ]));
            echo "stand-in: open the link\n";
            if (' . var_export($signsIn, true) . ') {
                @mkdir(getenv("HOME") . "/.claude", 0700, true);
                file_put_contents(getenv("HOME") . "/.claude/.credentials.json", "{}");
            }
            exit(' . ($signsIn ? 0 : 1) . ');');
        $ini = php_ini_loaded_file();
        $php = '"' . PHP_BINARY . '"' . ($ini === false ? '' : ' -c "' . $ini . '"');

        if (DIRECTORY_SEPARATOR === '\\') {
            $binary = $dir . '/claude.bat';
            $h->writeFile($binary, "@echo off\r\n" . $php . ' "' . $dir . "/fake.php\" %*\r\n");
        } else {
            $binary = $dir . '/claude';
            $h->writeFile($binary, "#!/bin/sh\nexec " . $php . ' "' . $dir . "/fake.php\" \"\$@\"\n");
            chmod($binary, 0700);
        }

        mkdir($dir . '/home', 0700);
        $config = $dir . '/config.php';
        $values = ['data_dir' => $dir . '/data', 'agent' => ['claude_binary' => $binary, 'claude_home' => $dir . '/home']];
        file_put_contents($config, '<?php return ' . var_export($values, true) . ';');

        $run = static function (string ...$args) use ($config): array {
            $process = proc_open(
                array_merge([PHP_BINARY], php_ini_loaded_file() === false ? [] : ['-c', (string) php_ini_loaded_file()], [dirname(__DIR__, 2) . '/bin/wgl'], $args, ['--config', $config]),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                array_merge(getenv(), ['ANTHROPIC_API_KEY' => 'from-the-caller'])
            );
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out];
        };
        $ran = static fn (): ?array => is_file($dir . '/ran.json') ? json_decode((string) file_get_contents($dir . '/ran.json'), true) : null;

        return compact('run', 'ran', 'dir');
    };

    $h->run('WGL CLAUDE:LOGIN runs the server\'s own claude with the agent\'s HOME and says it is signed in', function (Harness $h) use ($standIn): void {
        ['run' => $run, 'ran' => $ran, 'dir' => $dir] = $standIn($h, true);

        [$code, $said] = $run('claude:status');
        $h->assertSame(1, $code, $said);
        $h->assertContains('not signed in', $said);
        $h->assertContains('claude:login', $said);
        $h->assertNull($ran(), 'Asking about the sign-in starts nothing.');

        [$code, $said] = $run('claude:login');
        $h->assertSame(0, $code, $said);
        $h->assertContains('stand-in: open the link', $said, 'What claude prints reaches the terminal.');
        $h->assertContains('Claude is signed in', $said);
        $h->assertSame(['auth', 'login'], $ran()['args']);
        $h->assertSame($dir . '/home', $ran()['home']);
        $h->assertSame(false, $ran()['key'], 'Nothing of the caller\'s environment decides the account.');

        [$code, $said] = $run('claude:status');
        $h->assertSame(0, $code, $said);
        $h->assertContains('Claude is signed in', $said);
    });

    $h->run('WGL CLAUDE:LOGIN passes --console on for an API key, refuses other words and reports a failure', function (Harness $h) use ($standIn): void {
        ['run' => $run, 'ran' => $ran] = $standIn($h, false);

        [$code, $said] = $run('claude:login', '--token', 'x');
        $h->assertSame(2, $code, $said);
        $h->assertNull($ran());

        [$code, $said] = $run('claude:login', '--console');
        $h->assertSame(1, $code, $said);
        $h->assertContains('not signed in', $said);
        $h->assertSame(['auth', 'login', '--console'], $ran()['args']);

        [, $help] = $run('help');
        $h->assertContains('claude:login', $help);
        $h->assertContains('claude:status', $help);
    });

    $h->run('AS ROOT the sign-in runs as the agent user, on a terminal of its own', function (Harness $h): void {
        $argv = ServerSignIn::asUser('wgl-shop-agent', ['HOME' => '/var/lib/x/claude-home'], static fn (string $name): array => ['uid' => 990]);
        $h->assertSame(['runuser', '--pty', '-u', 'wgl-shop-agent', '--', 'env', '-i', 'HOME=/var/lib/x/claude-home'], $argv);

        foreach ([['uid' => 0], false] as $account) {
            $h->assertThrows(static fn () => ServerSignIn::asUser('wgl-agent', [], static fn (string $name): array|false => $account), 'claude is not run as it');
        }

        $h->assertSame('wgl-shop-agent', ServerSignIn::agentUser(['instance' => 'shop'], null));
        $h->assertSame('wgl-shop-agent', ServerSignIn::agentUser(null, 'shop'));
        $h->assertSame('wgl-agent', ServerSignIn::agentUser(null, null));
    });

    $h->run('THE COMMAND shown to the owner names the install it acts on', function (Harness $h): void {
        $code = '/opt/webgentic-local';
        $h->assertSame('sudo php /opt/webgentic-local/bin/wgl claude:login', ServerSignIn::command(['instance' => ''], $code, false));
        $h->assertSame('sudo php /opt/webgentic-local/bin/wgl claude:login --instance shop', ServerSignIn::command(['instance' => 'shop'], $code, false));
        // A demo: the service is this person's own, and its file is where they put it.
        $h->assertSame(
            "php /opt/webgentic-local/bin/wgl claude:login --config '/home/me/my demo/conf/config.php'",
            ServerSignIn::command(['config' => '/home/me/my demo/conf/config.php', 'sudo' => false], $code, false)
        );
        $h->assertNull(ServerSignIn::command([], $code, false), 'No command is better than one that acts on another install.');
    });

    $h->run('A KEY from the Anthropic Console counts as signed in', function (Harness $h): void {
        $home = $h->tempDir('wgl-console');
        $h->writeFile($home . '/.claude.json', '{"numStartups": 3}');
        $h->assertFalse(ClaudeCheck::signedIn($home, $home . '/none'));
        $h->writeFile($home . '/.claude.json', '{"numStartups": 3, "primaryApiKey": "made-up"}');
        $h->assertTrue(ClaudeCheck::signedIn($home, $home . '/none'));

        // That file may lie inside the website, where an account's home holds its site.
        $deny = DenyList::forInstall(new PlainPhp(), $home, []);
        $h->assertFalse($deny->mayRead($home . '/.claude.json')->allowed, 'No turn reads the key.');
    });

    $h->run('THE BROWSER SIGN-IN is off unless the configuration says so', function (Harness $h): void {
        $h->assertSame(false, Config::defaults()['agent']['browser_sign_in']);
        $base = $h->tempDir('wgl-off');
        $started = false;
        $login = new ClaudeLogin($base . '/state', $base . '/token.json', $base, '/bin/true', function () use (&$started): bool {
            return $started = true;
        }, ['helper']);

        $status = $login->status();
        $h->assertSame([false, false, null], [$status['browser_sign_in'], $status['pending'], $status['url']]);
        $h->assertThrows(static fn () => $login->start(), 'claude:login');
        $h->assertThrows(static fn () => $login->finish('abc'), 'claude:login');
        $h->assertFalse($started);

        // A sign-in made before it was turned off goes on working, and can be signed out of.
        $h->writeFile($base . '/token.json', '{"token": "made-up", "created_at": 1}');
        $h->assertSame('made-up', $login->token());
        $h->assertSame('browser', $login->status()['method']);
        $h->assertFalse($login->signOut()['signed_in']);
    });

    $h->run('CLAUDE STATUS: the command goes to the owner alone, and the verbs refuse while the browser sign-in is off', function (Harness $h): void {
        $f = F::make($h);
        $owner = $f['verb']('claude.status', $f['owner']['auth']);
        $h->assertContains('bin/wgl', (string) $owner['command']);
        $h->assertContains('claude:login', (string) $owner['command']);
        $h->assertSame(false, $owner['browser_sign_in']);

        $editor = $f['verb']('claude.status', $f['editor']['auth']);
        $h->assertNull($editor['command'] ?? null);

        // Signing out redraws the panel from the answer, so the command has to be in it.
        $h->assertSame($owner['command'], $f['verb']('claude.logout', $f['owner']['auth'])['command']);

        foreach (['claude.login_start', 'claude.login_finish'] as $verb) {
            $h->assertThrows(static fn () => $f['verb']($verb, $f['owner']['auth'] + ['code' => 'abc']), 'claude:login');
        }
    });
};
