<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/** `wgl doctor` on the server around the product: every answer it gives is one it could know. */

return static function (Harness $h): void {
    $program = static function (Harness $h): string {
        $path = str_replace('\\', '/', $h->tempDir('bin')) . '/claude';
        $h->writeFile($path, "#!/bin/sh\n");
        @chmod($path, 0755);

        return $path;
    };
    $system = static function (bool $root, bool $trusted, array &$ran): array {
        return [
            'root' => $root,
            'trusted' => static fn (string $path): bool => $trusted,
            'account' => static fn (string $user): array => ['uid' => 998],
            'version' => static function (string $binary, int $timeout, array $as) use (&$ran): array {
                $ran[] = $as;

                return ['ok' => true, 'version' => '9.9.9', 'detail' => ''];
            },
            'restricted' => static function (string $binary, array $as) use (&$ran): bool {
                $ran[] = $as;

                return true;
            },
        ];
    };

    $h->run('as root, a claude that someone else can change is never started', function (Harness $h) use ($program, $system): void {
        $ran = [];
        $found = Doctor::checkBinary($program($h), 'wgl-agent', '/data/claude-home', $system(true, false, $ran));

        $h->assertSame(Doctor::FAIL, $found['severity']);
        $h->assertContains('can be changed by someone other than root', $found['detail']);
        $h->assertSame([], $ran, 'It was not run at all.');
    });

    $h->run('as root, a claude only root can change runs as the agent user', function (Harness $h) use ($program, $system): void {
        $ran = [];
        $found = Doctor::checkBinary($program($h), 'wgl-agent', '/data/claude-home', $system(true, true, $ran));

        $h->assertSame(Doctor::OK, $found['severity'], $found['detail']);
        $h->assertCount(2, $ran);

        foreach ($ran as $as) {
            $said = implode(' ', $as);
            $h->assertContains('runuser -u wgl-agent --', $said);
            $h->assertContains('env -i HOME=/data/claude-home', $said);
        }
    });

    $h->run('as the service itself it is run as it is', function (Harness $h) use ($program, $system): void {
        $ran = [];
        Doctor::checkBinary($program($h), 'wgl-agent', '/data/claude-home', $system(false, false, $ran));

        $h->assertSame([[], []], $ran);
    });

    $h->run('wgl install asks the same before it starts claude', function (Harness $h): void {
        $wgl = implode('', array_map('file_get_contents', [dirname(__DIR__, 2) . '/bin/wgl', ...glob(dirname(__DIR__, 2) . '/src/Cli/commands/*.php')]));
        $from = (int) strpos($wgl, 'function cmdInstall(');
        $install = substr($wgl, $from, (int) strpos($wgl, "\nfunction ", $from + 1) - $from);

        $h->assertContains('ClaudeCheck::notForRoot($claude)', $install);
        $h->assertContains('ClaudeCheck::asAgent(', $install);
        $h->assertNotContains('ClaudeCheck::version($claude);', $install);
    });

    // ------------------------------------------------------------------ what a stranger gets --

    // The test files are written the way a website's are. Root in /tmp has no user to write as.
    $canWrite = PHP_OS_FAMILY !== 'Darwin' && !(function_exists('posix_geteuid') && posix_geteuid() === 0);
    $site = static function (Harness $h): array {
        $root = str_replace('\\', '/', (string) realpath($h->tempDir('site')));

        return [$root, new Config(['site_doc_root' => $root, 'site_url' => 'https://shop.example', 'base_url' => 'https://shop.example/webgentic'])];
    };
    // A web server: our harmless .txt is served from the folder, everything else is refused unless $open says.
    $server = static function (string $root, array $open = [], array &$asked = []): Closure {
        return static function (string $url) use ($root, $open, &$asked): array {
            $asked[] = $url;

            foreach ($open as $ending => $answer) {
                if (str_ends_with($url, $ending)) {
                    return is_string($answer) ? [200, $answer === 'FILE' ? (string) @file_get_contents($root . parse_url($url, PHP_URL_PATH)) : $answer, ''] : $answer;
                }
            }

            $file = $root . parse_url($url, PHP_URL_PATH);

            if (str_ends_with($url, '.txt') && is_file($file)) {
                return [200, (string) file_get_contents($file), ''];
            }

            if (str_ends_with($url, '/webgentic/')) {
                return [200, '<html></html>', ''];
            }

            return str_ends_with($url, '/api/me') ? [401, '', ''] : [403, '', ''];
        };
    };
    $of = static fn (array $findings, string $severity): string => implode("\n", array_map(
        static fn (array $f): string => $f['check'] . ' ' . $f['detail'] . ' ' . $f['remedy'],
        array_filter($findings, static fn (array $f): bool => $f['severity'] === $severity)
    ));
    $left = static fn (string $root): array => array_values(array_diff((array) scandir($root), ['.', '..']));

    $h->run('with no harmless file read back, nothing is called refused', function (Harness $h) use ($site, $of, $left): void {
        [$root, $config] = $site($h);
        $found = Doctor::checkOutside($config, static fn (string $url): array => [null, '', ''], new SiteFiles(''));

        $h->assertSame('', $of($found, Doctor::OK));
        $h->assertContains('Treat this as not checked', $of($found, Doctor::WARN));
        $h->assertSame([], $left($root), 'Nothing is left in the website.');
    });

    $h->run('root with no record of whose the website is writes nothing there, and says what to run', function (Harness $h) use ($site, $server, $of, $left): void {
        [$root, $config] = $site($h);
        $asked = [];
        $found = Doctor::checkOutside($config, $server($root, [], $asked), null);

        $h->assertSame('', $of($found, Doctor::OK));
        $h->assertContains('sudo php bin/wgl upgrade', $of($found, Doctor::WARN));
        $h->assertSame([], array_values(array_filter($asked, static fn (string $url): bool => str_contains($url, 'wgl-doctor-'))));
        $h->assertSame([], $left($root));
    });

    if (!$canWrite) {
        echo "DoctorServerTest: the tests that write into a website need Linux as a plain user, or Windows.\n";
    } else {
        $h->run('everything refused is one ok line that says where it was asked from', function (Harness $h) use ($site, $server, $of, $left): void {
            [$root, $config] = $site($h);
            $asked = [];
            $mode = null;
            $inner = $server($root, [], $asked);
            $look = static function (string $url) use ($inner, $root, &$mode): array {
                if (str_ends_with($url, '.txt')) {
                    clearstatcache();
                    $mode = (int) @fileperms($root . parse_url($url, PHP_URL_PATH)) & 0777;
                }

                return $inner($url);
            };
            $was = umask(0077);

            try {
                $found = Doctor::checkOutside($config, $look, new SiteFiles(''));
            } finally {
                umask($was);
            }

            // Windows has no modes to read.
            if (DIRECTORY_SEPARATOR === '/') {
                $h->assertSame(0644, $mode, 'The web server can read the test file.');
            }

            $h->assertSame('', $of($found, Doctor::FAIL) . $of($found, Doctor::WARN));
            $h->assertContains('Asked from this server', $of($found, Doctor::OK));
            $said = implode("\n", $asked);

            foreach (['/.git/HEAD', '/.git/config', '/.env', '/composer.json', '/wp-config.php.bak', '.sql', '.md', '.php.bak-20260101', '-list/', '/debug.log', '/error_log', '/webgentic/web.php', '/webgentic/api/me'] as $path) {
                $h->assertContains($path, $said);
            }

            $h->assertSame([], $left($root), 'Nothing is left in the website.');
        });

        $h->run('an open address is named, with the line that closes it', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $open = ['/.git/HEAD' => "ref: refs/heads/main\n", '.php.bak-20260101' => 'FILE', '/api/me' => '{"email":"a"}'];
            $found = Doctor::checkOutside($config, $server($root, $open), new SiteFiles(''));
            $fail = $of($found, Doctor::FAIL);

            $h->assertContains('Anyone can read https://shop.example/.git/HEAD', $fail);
            $h->assertContains('server/apache.conf', $fail);
            $h->assertContains('.php.bak-20260101', $fail);
            $h->assertContains('RedirectMatch 404', $fail);
            $h->assertContains('https://shop.example/webgentic/api/me without signing in', $fail);
            $h->assertSame('', $of($found, Doctor::OK));
        });

        $h->run('a folder that lists its files is open', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $listing = static function (string $url) use ($root, $server): array {
                if (str_ends_with($url, '-list/')) {
                    return [200, '<html>' . implode(' ', (array) scandir($root . parse_url($url, PHP_URL_PATH))) . '</html>', ''];
                }

                return $server($root)($url);
            };
            $found = Doctor::checkOutside($config, $listing, new SiteFiles(''));

            $h->assertContains('Options -Indexes', $of($found, Doctor::FAIL));
        });

        $h->run('a page that answers 200 without the file is not a refusal', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $found = Doctor::checkOutside($config, $server($root, ['/.env' => '<!doctype html><html>Home</html>']), new SiteFiles(''));

            $h->assertContains('https://shop.example/.env answered 200', $of($found, Doctor::WARN));
            $h->assertSame('', $of($found, Doctor::OK) . $of($found, Doctor::FAIL));
        });

        $h->run('a not found page that answers 200 is never taken for the file', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $inner = $server($root);
            // It says the address back, as many do, in a page on some paths and in plain words on others.
            $soft = static function (string $url) use ($inner): array {
                foreach (['.sql', '.md', '.php.bak-20260101', '/api/me'] as $ending) {
                    if (str_ends_with($url, $ending)) {
                        return [200, '<html>Nothing at ' . $url . '</html>', ''];
                    }
                }

                return str_ends_with($url, '/error_log') ? [200, 'Page not found', ''] : $inner($url);
            };
            $found = Doctor::checkOutside($config, $soft, new SiteFiles(''));

            $h->assertSame('', $of($found, Doctor::FAIL));
            $h->assertContains('Not checked', $of($found, Doctor::WARN));
        });

        $h->run('a served log is told from a page by its lines', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $found = Doctor::checkOutside($config, $server($root, ['/error_log' => "[30-Dec-2026 10:00:00 UTC] PHP Warning:  x in /a.php\n"]), new SiteFiles(''));

            $h->assertContains('Anyone can read https://shop.example/error_log', $of($found, Doctor::FAIL));
        });

        $h->run('a redirect to the www twin is followed, one to another host is not', function (Harness $h) use ($site, $server, $of): void {
            [$root, $config] = $site($h);
            $inner = $server($root, ['/.git/config' => "[core]\n"]);
            $to = static fn (string $host): Closure => static function (string $url) use ($inner, $host): array {
                return str_starts_with($url, 'https://shop.example/') && !str_contains($url, '/webgentic/')
                    ? [301, '', 'https://' . $host . parse_url($url, PHP_URL_PATH)]
                    : $inner($url);
            };

            $found = Doctor::checkOutside($config, $to('www.shop.example'), new SiteFiles(''));
            $h->assertContains('/.git/config', $of($found, Doctor::FAIL));

            $found = Doctor::checkOutside($config, $to('elsewhere.example'), new SiteFiles(''));
            $h->assertContains('Treat this as not checked', $of($found, Doctor::WARN));
            $h->assertSame('', $of($found, Doctor::OK));
        });
    }

    // ------------------------------------------------------------------------- https, places --

    $h->run('a public http address fails, a local one does not', function (Harness $h) use ($of): void {
        $none = static fn (string $url): array => [null, '', ''];
        $public = Doctor::checkHttps(new Config(['site_url' => 'http://shop.example', 'base_url' => 'http://shop.example/webgentic']), $none);

        $h->assertCount(1, $public);
        $h->assertContains('travel unprotected', $of($public, Doctor::FAIL));

        foreach (['http://localhost:8080', 'http://127.0.0.1', 'http://192.168.1.10', 'http://shop.test'] as $local) {
            $h->assertSame('', $of(Doctor::checkHttps(new Config(['site_url' => $local]), $none), Doctor::FAIL), $local);
        }
    });

    $h->run('https wants http to send visitors on to it', function (Harness $h) use ($of): void {
        $config = new Config(['site_url' => 'https://shop.example']);
        $stays = Doctor::checkHttps($config, static fn (string $url): array => [200, 'hello', '']);
        $moves = Doctor::checkHttps($config, static fn (string $url): array => [301, '', 'https://shop.example/']);

        $h->assertContains('http://shop.example/ does not send visitors to https', $of($stays, Doctor::WARN));
        $h->assertSame(Doctor::OK, $moves[0]['severity']);
    });

    $h->run('private folders inside the website fail, wherever the setting is', function (Harness $h) use ($of): void {
        $base = str_replace('\\', '/', (string) realpath($h->tempDir('place')));
        $h->writeFile($base . '/app/pub/index.php', 'x');
        $values = ['site_doc_root' => $base . '/app/pub', 'site_app_root' => $base . '/app', 'data_dir' => $base . '/data',
            'agent' => ['claude_home' => $base . '/data/claude-home', 'token_file' => ''], 'log' => ['path' => $base . '/data/logs/a.log']];

        $h->assertSame(Doctor::OK, Doctor::checkDataLocation(new Config($values))[0]['severity']);

        $values['log']['path'] = $base . '/app/var/a.log';
        $values['agent']['token_file'] = $base . '/app/pub/token.json';
        $found = Doctor::checkDataLocation(new Config($values));

        $h->assertContains('agent.token_file', $of($found, Doctor::FAIL));
        $h->assertContains('log.path', $of($found, Doctor::FAIL));
        $h->assertNotContains('data_dir', implode(' ', array_column($found, 'detail')));
    });

    // --------------------------------------------------------------------- owners, web user --

    $h->run('code that someone other than root can change fails by name', function (Harness $h) use ($of): void {
        $base = str_replace('\\', '/', $h->tempDir('code'));
        $h->writeFile($base . '/src/Cli/A.php', 'x');
        $odd = static fn (string $path): bool => !str_ends_with(str_replace('\\', '/', $path), '/Cli/A.php');

        $h->assertContains('Cli', $of(Doctor::checkCodeOwner([$base . '/src'], $odd, true), Doctor::FAIL));
        $h->assertSame(Doctor::OK, Doctor::checkCodeOwner([$base . '/src'], static fn (string $p): bool => true, true)[0]['severity']);
        $h->assertContains('not checked', $of(Doctor::checkCodeOwner([$base . '/src'], $odd, false), Doctor::WARN));
    });

    $h->run('the web user cannot read the secrets is said only when it was tried', function (Harness $h) use ($of): void {
        $base = str_replace('\\', '/', $h->tempDir('secrets'));
        $h->writeFile($base . '/token.json', '{}');
        $h->writeFile($base . '/pull-token', 'x');
        $secrets = [$base . '/token.json', $base . '/pull-token', $base . '/absent'];
        $answers = static fn (int $control, int $read): Closure => static fn (string $user, array $argv): int => $argv === ['true'] ? $control : $read;

        // Somebody who cannot even see the files is told the same.
        $h->assertContains('Not checked', $of(Doctor::checkWebCannotRead('wgl-web', [$base . '/unseen'], false, $answers(0, 1)), Doctor::WARN));

        foreach ([Doctor::checkWebCannotRead('wgl-web', $secrets, false, $answers(0, 1)), Doctor::checkWebCannotRead('wgl-web', $secrets, true, $answers(1, 1))] as $found) {
            $h->assertSame('', $of($found, Doctor::OK));
            $h->assertContains('Not checked', $of($found, Doctor::WARN));
        }

        $h->assertCount(2, Doctor::checkWebCannotRead('wgl-web', $secrets, true, $answers(0, 1)));
        $h->assertContains('can read ' . $base . '/token.json', $of(Doctor::checkWebCannotRead('wgl-web', $secrets, true, $answers(0, 0)), Doctor::FAIL));
    });
};
