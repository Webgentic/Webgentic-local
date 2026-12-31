<?php

declare(strict_types=1);

use Webgentic\Local\Agent\ClaudeCheck;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/** `wgl doctor` on what a stranger can reach and what root loads, and which account starts `claude`. */

return static function (Harness $h): void {
    $of = static function (array $findings, string $severity): string {
        $mine = array_filter($findings, static fn (array $f): bool => $f['severity'] === $severity);

        return implode(' | ', array_map(static fn (array $f): string => $f['detail'] . ' ' . $f['remedy'], $mine));
    };
    $site = static function (Harness $h): array {
        $root = str_replace('\\', '/', (string) realpath($h->tempDir('site')));

        return [$root, new Config(['site_doc_root' => $root, 'site_url' => 'https://shop.example', 'base_url' => 'https://shop.example/webgentic'])];
    };
    // Serves our test file, answers $open for the addresses that end so, and refuses the rest.
    $server = static function (string $root, array $open = []): Closure {
        return static function (string $url) use ($root, $open): array {
            foreach ($open as $ending => $answer) {
                if (str_ends_with($url, $ending)) {
                    return [$answer[0], $answer[1], ''];
                }
            }

            if (str_ends_with($url, '.txt')) {
                return [200, (string) @file_get_contents($root . parse_url($url, PHP_URL_PATH)), ''];
            }

            if (str_ends_with($url, '/api/me')) {
                return [401, '{"error":"sign in"}', ''];
            }

            return str_ends_with($url, '/webgentic/') ? [200, '<html></html>', ''] : [404, '<html>Not found</html>', ''];
        };
    };
    $canWrite = PHP_OS_FAMILY !== 'Darwin' && !(function_exists('posix_geteuid') && posix_geteuid() === 0);

    // ------------------------------------------------------------------ what a stranger gets --

    $h->run('the fixed addresses are asked even when no test file can be made', function (Harness $h) use ($server, $of): void {
        $config = new Config(['site_url' => 'https://shop.example']);
        $found = Doctor::checkOutside($config, $server('', ['/.git/HEAD' => [200, "ref: refs/heads/main\n"]]), new SiteFiles(''));

        $h->assertContains('Anyone can read https://shop.example/.git/HEAD', $of($found, Doctor::FAIL));
        $h->assertContains('not checked', $of($found, Doctor::WARN));
        $h->assertSame('', $of($found, Doctor::OK));
    });

    if ($canWrite) {
        $h->run('a private file in the body is a failure whatever the status', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $found = Doctor::checkOutside($config, $server($root, [
                '/.git/config' => [403, "[core]\n\trepositoryformatversion = 0\n"],
                '/web.php' => [404, "<?php return ['bridge' => []];"],
            ]), new SiteFiles(''));

            $h->assertContains('/.git/config', $of($found, Doctor::FAIL));
            $h->assertContains('/webgentic/web.php', $of($found, Doctor::FAIL));
        });

        $h->run('a not found page with words like the file\'s is still a refusal', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $page = '<!doctype html><html><script>x={"required":1,"require_email":1}</script></html>';
            $found = Doctor::checkOutside($config, $server($root, ['/composer.json' => [404, $page]]), new SiteFiles(''));

            $h->assertSame('', $of($found, Doctor::FAIL));
            $h->assertContains('refused', $of($found, Doctor::OK));
        });

        $h->run('a test folder that could not be taken away is named', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $plain = $server($root);
            $fetch = static function (string $url) use ($root, $plain): array {
                if (str_ends_with($url, '-list/')) {
                    file_put_contents($root . parse_url($url, PHP_URL_PATH) . 'left-by-another', 'x');
                }

                return $plain($url);
            };
            $found = Doctor::checkOutside($config, $fetch, new SiteFiles(''));

            $h->assertContains('could not be removed', $of($found, Doctor::WARN));
            $h->assertContains($root . '/wgl-doctor-', $of($found, Doctor::WARN));
        });
    }

    if ($canWrite) {
        $h->run('before the install is claimed, "not found" for the account is as it should be', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $missing = ['/api/me' => [404, '{"error":"not found"}']];
            $claim = ['/webgentic/' => [200, '<html><form id="claim-form"></form></html>']];
            $found = Doctor::checkOutside($config, $server($root, $missing + $claim), new SiteFiles(''));

            $h->assertSame('', $of($found, Doctor::WARN) . $of($found, Doctor::FAIL));

            // With an account made, the same answer is one that cannot be explained.
            $found = Doctor::checkOutside($config, $server($root, $missing), new SiteFiles(''));
            $h->assertContains('/api/me answered 404, not 401', $of($found, Doctor::WARN));
        });

        $h->run('addresses that the same lines would close make one message', function (Harness $h) use ($site, $server): void {
            [$root, $config] = $site($h);
            $plain = $server($root);
            $fetch = static function (string $url) use ($root, $plain): array {
                return preg_match('/\.(sql|md|php\.bak-\d+)$/', $url) === 1
                    ? [200, (string) @file_get_contents($root . parse_url($url, PHP_URL_PATH)), '']
                    : $plain($url);
            };
            $found = Doctor::checkOutside($config, $fetch, new SiteFiles(''));
            $open = array_values(array_filter($found, static fn (array $f): bool => $f['severity'] !== Doctor::OK));

            $h->assertCount(1, $open);

            foreach (['.sql', '.md', '.php.bak-20260101'] as $ending) {
                $h->assertContains($ending, $open[0]['detail']);
            }

            $h->assertSame(1, substr_count($open[0]['remedy'], 'IncludeOptional '));
            $h->assertSame(1, substr_count($open[0]['remedy'], 'RedirectMatch '));
        });
    }

    $h->run('a folder that is made only when it is needed is not missed', function (Harness $h): void {
        $root = str_replace('\\', '/', $h->tempDir('wp'));
        $h->writeFile($root . '/wp-content/themes/index.php', '<?php');
        $paths = ['wp-content/themes', 'wp-content/mu-plugins', 'wp-content/plugins', 'wp-content/languages'];

        $h->assertSame(['wp-content/plugins'], Doctor::missingFolders($root, $paths));
    });

    $h->run('something to do that is not a command is not called one', function (Harness $h): void {
        $h->assertSame("Run: sudo php bin/wgl browser:install", Doctor::todo('sudo php bin/wgl browser:install'));
        $h->assertSame(
            "Install Node.js 20 or newer (with npm), then run:\nsudo php bin/wgl browser:install",
            Doctor::todo('install Node.js 20 or newer (with npm), then sudo php bin/wgl browser:install')
        );
    });

    $h->run('http has to lead to https on the same website', function (Harness $h): void {
        $config = new Config(['site_url' => 'https://shop.example']);
        $to = static fn (string $where): array => Doctor::checkHttps($config, static fn (string $url): array => [301, '', $where]);

        $h->assertSame(Doctor::WARN, $to('https://elsewhere.test/')[0]['severity']);
        $h->assertSame(Doctor::WARN, $to('https://shop.example@elsewhere.test/')[0]['severity']);
        $h->assertSame(Doctor::OK, $to('https://www.shop.example/')[0]['severity']);
        $h->assertSame(Doctor::OK, $to('https://shop.example/en/')[0]['severity']);
    });

    // --------------------------------------------------------------------- settings and owners --

    $h->run('a database moved into the website is found', function (Harness $h): void {
        $root = str_replace('\\', '/', (string) realpath($h->tempDir('site')));
        $found = Doctor::checkDataLocation(new Config(['site_doc_root' => $root, 'data_dir' => $root . '-data', 'database_path' => $root . '/db.sqlite']));

        $h->assertSame(Doctor::FAIL, $found[0]['severity']);
        $h->assertContains('database_path', $found[0]['detail']);
    });

    $h->run('the web user is tried against the database and sign-in that are configured', function (Harness $h): void {
        $secrets = Doctor::secrets('/etc/wgl/config.php', new Config([
            'data_dir' => '/var/lib/wgl', 'database_path' => '/srv/db/wgl.sqlite',
            'agent' => ['claude_home' => '/var/lib/wgl/claude-home', 'claude_config_dir' => '/srv/claude'],
        ]));

        foreach (['/srv/db/wgl.sqlite', '/srv/claude', '/srv/claude/.credentials.json', '/var/lib/wgl/claude-home/.claude/.credentials.json'] as $path) {
            $h->assertTrue(in_array($path, $secrets, true), $path);
        }
    });

    $h->run('files in the settings folder are judged, but not the agent\'s config.php', function (Harness $h) use ($of): void {
        $base = str_replace('\\', '/', $h->tempDir('settings'));
        $h->writeFile($base . '/config.php', '<?php');
        $h->writeFile($base . '/web.php', '<?php');
        $h->writeFile($base . '/generated/apache-path.conf', 'x');
        $h->writeFile($base . '/elsewhere/notes.php', '<?php');
        $odd = static fn (string $path): bool => preg_match('/\.(php|conf)$/', $path) !== 1;
        $said = $of(Doctor::checkCodeOwner([], $odd, true, $base), Doctor::FAIL);

        $h->assertContains('web.php', $said);
        $h->assertContains('apache-path.conf', $said);
        $h->assertNotContains('config.php', $said);
        // Only what is loaded from there: a config.php may sit in a folder as big as /etc.
        $h->assertNotContains('notes.php', $said);
        $h->assertNotContains('own.php', $of(Doctor::checkCodeOwner([], static fn (string $p): bool => !str_ends_with($p, 'own.php'), true, $base, 'own.php'), Doctor::FAIL));
    });

    $h->run('every part of the code that is loaded is judged, and the refusal gives one command', function (Harness $h): void {
        $repo = str_replace('\\', '/', $h->tempDir('repo'));
        $h->writeFile($repo . '/vendor/autoload.php', '<?php');
        $h->writeFile($repo . '/install.sh', '#!/bin/sh');
        $parts = Doctor::codeParts($repo);

        foreach (['bin', 'src', 'public', 'server', 'cms', 'vendor', 'install.sh'] as $part) {
            $h->assertTrue(in_array($repo . '/' . $part, $parts, true), $part);
        }

        $why = Doctor::codeRefusal($repo, static fn (string $path): bool => !str_ends_with($path, 'autoload.php'));
        $h->assertContains('autoload.php can be changed by someone other than root', (string) $why);
        $h->assertContains('sudo chown -R root:root ' . $repo . ' && sudo chmod -R go-w ' . $repo, (string) $why);
        $h->assertNull(Doctor::codeRefusal($repo, static fn (string $path): bool => true));
    });

    $h->run('wgl install and wgl upgrade refuse such code when root runs them', function (Harness $h): void {
        $wgl = implode('', array_map('file_get_contents', [dirname(__DIR__, 2) . '/bin/wgl', ...glob(dirname(__DIR__, 2) . '/src/Cli/commands/*.php')]));

        foreach (['cmdInstall', 'cmdUpgrade'] as $command) {
            $from = (int) strpos($wgl, 'function ' . $command . '(');
            $body = substr($wgl, $from, (int) strpos($wgl, "\nfunction ", $from + 1) - $from);
            $h->assertContains('$system && ($why = Doctor::codeRefusal($repoRoot))', $body, $command);
        }
    });

    // ------------------------------------------------------------------------ who starts claude --

    $h->run('claude is never run as an account that is root or is not there', function (Harness $h): void {
        $program = str_replace('\\', '/', $h->tempDir('bin')) . '/claude';
        $h->writeFile($program, "#!/bin/sh\n");
        @chmod($program, 0755);

        foreach ([['uid' => 0], false] as $account) {
            $ran = 0;
            $found = Doctor::checkBinary($program, 'toor', '/data/claude-home', [
                'root' => true,
                'trusted' => static fn (string $path): bool => true,
                'account' => static fn (string $user): array|false => $account,
                'version' => static function () use (&$ran): array {
                    $ran++;

                    return ['ok' => true, 'version' => '9.9.9', 'detail' => ''];
                },
                'restricted' => static fn (): bool => true,
            ]);

            $h->assertSame(Doctor::FAIL, $found['severity']);
            $h->assertContains('toor', $found['detail']);
            $h->assertSame(0, $ran);
        }
    });

    $h->run('root without a named user still does not run claude as root', function (Harness $h): void {
        $yes = static fn (string $path): bool => true;
        $account = static fn (string $user): array => ['uid' => 65534];

        $h->assertSame([], ClaudeCheck::startAs('/usr/bin/claude', [], false, $yes, $account));
        $h->assertContains('runuser -u nobody --', implode(' ', (array) ClaudeCheck::startAs('/usr/bin/claude', [], true, $yes, $account)));
        $h->assertContains('other than root', (string) ClaudeCheck::startAs('/home/a/claude', [], true, static fn (string $p): bool => false, $account));
        $h->assertSame(['given'], ClaudeCheck::startAs('/usr/bin/claude', ['given'], true, $yes, $account));

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Agent/ClaudeCheck.php');
        $wgl = implode('', array_map('file_get_contents', [dirname(__DIR__, 2) . '/bin/wgl', ...glob(dirname(__DIR__, 2) . '/src/Cli/commands/*.php')]));
        $h->assertContains('ClaudeCheck::notForRoot($claude) === null', $wgl, 'wgl start asks the same.');
        // Every start in the command line, which root runs, is given the start startAs() allows.
        $h->assertSame(substr_count($wgl, 'ClaudeCheck::version('), substr_count($wgl, ', 20, $as)'));
        $h->assertSame(substr_count($wgl, 'ClaudeCheck::version('), substr_count($wgl, 'ClaudeCheck::startAs('));
        $h->assertNotContains('ClaudeCheck::run(', $wgl);
    });
};
