<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Cli\Bundle;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\RootFacts;
use Webgentic\Local\Support\Logger;
use Webgentic\Local\Support\Random;
use Webgentic\Local\Support\SystemClock;
use Webgentic\Local\Tests\Harness;

/**
 * What runs as root. The service's user can write config.php, so nothing in it may choose whom
 * root becomes, what root changes or what root starts. There is no Unix here, so who we are and
 * which accounts exist are handed in.
 */

return static function (Harness $h): void {
    $repo = dirname(__DIR__, 2);
    $hostile = [
        'instance' => 'other', 'agent_user' => 'root', 'web_user' => 'www-data', 'content_group' => 'root',
        'data_dir' => '/etc', 'stage_root' => '/etc', 'files_root' => '/etc', 'preview_root' => "/etc\nUser=root",
        'site_app_root' => '/root', 'site_doc_root' => '/etc', 'site_user' => 'root', 'database_path' => '/etc/shadow',
        'log' => ['path' => '/etc/shadow'], 'bridge' => ['socket_group' => 'root', 'socket' => '/run/x.sock'],
        'cms' => 'magento2', 'base_url' => 'https://example.com/webgentic',
    ];
    $record = ['instance' => 'shop', 'data' => '/srv/wgl', 'app_root' => '/home/shop/public_html', 'site_user' => 'shop', 'cms' => 'wordpress'];

    $h->run('root takes every user, group and folder from its own record and the install\'s names', function (Harness $h) use ($hostile, $record): void {
        $v = RootFacts::apply($hostile, '/etc/webgentic-local-shop', $record);

        $h->assertSame(['shop', 'wgl-shop-agent', 'wgl-shop-web', 'wgl-shop-content'], [$v['instance'], $v['agent_user'], $v['web_user'], $v['content_group']]);
        $h->assertSame(['/srv/wgl', '/srv/wgl-stage', '/srv/wgl-files', '/srv/wgl-preview'], [$v['data_dir'], $v['stage_root'], $v['files_root'], $v['preview_root']]);
        $h->assertSame(['/home/shop/public_html', '/home/shop/public_html', 'shop', 'wordpress'], [$v['site_app_root'], $v['site_doc_root'], $v['site_user'], $v['cms']]);
        $h->assertSame(['', '/srv/wgl/logs/webgentic.log', 'wgl-shop-bridge'], [$v['database_path'], $v['log']['path'], $v['bridge']['socket_group']]);
        $h->assertSame('https://example.com/webgentic', $v['base_url'], 'An address is not a path, a user or a group.');
        $h->assertSame('/home/shop/public_html/pub', RootFacts::apply(['site_doc_root' => '/home/shop/public_html/pub'], '/x', $record)['site_doc_root']);
    });

    $h->run('with no record root knows no website, and takes the name from where the settings are', function (Harness $h) use ($hostile): void {
        $v = RootFacts::apply($hostile, '/etc/webgentic-local', null);

        $h->assertSame(['wgl-agent', '/var/lib/webgentic-local', '', '', ''], [$v['agent_user'], $v['data_dir'], $v['site_app_root'], $v['site_doc_root'], $v['site_user']]);
        $h->assertSame('shop', RootFacts::instance('/etc/webgentic-local-shop', null));
    });

    $h->run('root becomes only the install\'s own user, and stops when there is none or it is root', function (Harness $h) use ($repo): void {
        $accounts = static fn (string $name): array|false => $name === 'wgl-shop-agent' ? ['uid' => 990] : false;

        $h->assertSame('wgl-shop-agent', RootFacts::agent('/etc/webgentic-local-shop', null, $accounts));
        $h->assertSame('wgl-shop-agent', RootFacts::agent('/srv/settings', ['instance' => 'shop'], $accounts));
        $h->assertThrows(static fn () => RootFacts::agent('/etc/webgentic-local', null, $accounts), 'was not found');
        $h->assertThrows(static fn () => RootFacts::agent('/etc/webgentic-local', null, static fn (): array => ['uid' => 0]), 'is root');

        $wgl = (string) file_get_contents($repo . '/bin/wgl');
        $h->assertContains('RootFacts::agent(', $wgl);
        $h->assertNotContains("get('agent_user'", $wgl);

        foreach (['upgrade', 'setup', 'address'] as $command) {
            $h->assertContains('RootFacts::apply(', (string) file_get_contents($repo . '/src/Cli/commands/' . $command . '.php'), $command);
        }

        $upgrade = (string) file_get_contents($repo . '/src/Cli/commands/upgrade.php');
        $h->assertContains("['doc_root' => ''] + InstallRecord::facts(", $upgrade, 'A record written later does not take the doc root from config.php.');

        $h->assertContains('RootFacts::instance(', (string) file_get_contents($repo . '/src/Cli/Doctor.php'), 'The doctor becomes these users too.');
        $h->assertContains('is_file($configPath) && RootFacts::isRoot()', $wgl, 'With no settings the command says so itself.');
    });

    $h->run('root leaves a preview folder alone when it is not the service\'s', function (Harness $h): void {
        $there = $h->tempDir('wgl-preview');
        $account = static fn (): array => ['uid' => 990];

        $h->assertContains('does not belong', (string) RootFacts::previewRefusal($there, 'wgl-agent', $account, static fn (): int => 0));
        $h->assertNull(RootFacts::previewRefusal($there, 'wgl-agent', $account, static fn (): int => 990));
        $h->assertNull(RootFacts::previewRefusal($there . '/not-yet', 'wgl-agent', $account));
    });

    $h->run('a line break cannot add a line to a file for systemd, sudo or the web server', function (Harness $h) use ($repo): void {
        $bad = "/srv/x\nUser=root";
        $h->assertThrows(static fn () => Installer::fpmPool($repo, $bad, '/s.sock', '/run/w'), 'control character');
        $h->assertThrows(static fn () => Installer::systemdUnit(['preview_root' => $bad], $repo, '/etc/c.php'), 'control character');
        $h->assertThrows(static fn () => Installer::sudoers('shop', [['/bin/x', $bad]]), 'control character');
        $h->assertThrows(static fn () => Installer::previewDropIn($bad), 'control character');
        $h->assertContains("ReadWritePaths=/srv/wgl-preview\n", Installer::previewDropIn('/srv/wgl-preview'));
        $h->assertThrows(static fn () => Installer::dockTag($repo, 'apache', "https://a.example/webgentic\n"), 'plain http(s) address');
        $h->assertThrows(static fn () => Installer::names("shop\nx"), 'instance name');
        $h->assertThrows(static fn () => Installer::apachePath($repo, "/webgentic\n", '/s.sock'), 'one word');
        $h->assertThrows(static fn () => Installer::apachePath($repo, '/webgentic', "/s.sock\nx"), 'control character');
    });

    $h->run('a yes or no check of a whole value does not let a line break past its end', function (Harness $h) use ($repo): void {
        $loose = [];

        foreach (['src/Agent', 'src/Attach', 'src/Auth', 'src/Bridge', 'src/Cli', 'src/Cms', 'src/Http', 'src/Support', 'src/Vcs', 'cms', 'bin'] as $folder) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/' . $folder, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                foreach (file($file->getPathname()) ?: [] as $n => $line) {
                    preg_match_all('~preg_match\(\s*\'([#/\~])\^.*?\$\1([a-zA-Z]*)\'~', $line, $found, PREG_SET_ORDER);

                    foreach ($found as $one) {
                        // A check that hands back its parts is reading text, not passing a value on.
                        if (!str_contains($one[2], 'D') && !str_contains($one[2], 'm') && preg_match('/,\s*\$(m|match|found|inner|pair|part|short)\b\s*[,)]/', $line) !== 1) {
                            $loose[] = $file->getFilename() . ':' . ($n + 1);
                        }
                    }
                }
            }
        }

        $h->assertSame([], $loose);
    });

    $h->run('root does not start a program named in the settings', function (Harness $h): void {
        $h->assertFalse(ClaudeCheck::version(PHP_BINARY, 20, [], true)['ok']);
        $h->assertContains('root', ClaudeCheck::version(PHP_BINARY, 20, [], true)['detail']);
        $h->assertFalse(ClaudeCheck::supportsRestricted(PHP_BINARY, [], true));
        $h->assertNull((new SyntaxCheck('/some/other/php', 20, true))->version());
        $h->assertNotNull((new SyntaxCheck(PHP_BINARY, 20, true))->version(), 'The PHP already running is not named by a file.');
    });

    $h->run('as root the report has the service\'s user read the log and the database', function (Harness $h) use ($repo): void {
        $folder = $h->tempDir('wgl-kept');
        file_put_contents($folder . '/secret', "only root may read this\n");
        file_put_contents($folder . '/config.php', '<?php return ' . var_export(['log' => ['path' => $folder . '/secret'], 'database_path' => $folder . '/secret'], true) . ';');
        $text = Bundle::build($folder . '/config.php', $repo, '1.0.0', [], 0, static fn (): array => ['database' => ['users: 3'], 'log' => ['a line the service read']]);

        $h->assertContains('users: 3', $text);
        $h->assertContains('a line the service read', $text);
        $h->assertNotContains('only root may read this', $text);
        $h->assertContains('doctor:kept', implode(' ', Bundle::keptCommand('wgl-agent', $repo, '/etc/c.php', static fn (): array => ['uid' => 990])));
    });

    $h->run('each character of a claim code has random bits of its own', function (Harness $h): void {
        $code = Random::claimCode(32, static fn (int $n): string => "\x1F" . str_repeat("\x00", $n - 1));

        $h->assertSame(52, strlen(Random::normaliseClaimCode($code)));
        $h->assertSame(1, 52 - substr_count($code, '0'), $code);
    });

    $h->run('a line the log cannot keep goes to the PHP error log', function (Harness $h): void {
        $folder = $h->tempDir('wgl-log');
        $before = (string) ini_set('error_log', $folder . '/php.log');

        try {
            (new Logger($folder, new SystemClock()))->security('A path was refused.');
        } finally {
            ini_set('error_log', $before);
        }

        $h->assertContains('A path was refused.', (string) @file_get_contents($folder . '/php.log'));
    });
};
