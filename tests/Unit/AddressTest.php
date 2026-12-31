<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cli\AddressMove;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Cli\WebFolder;
use Webgentic\Local\Http\OldAddress;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\Git;

/**
 * The website's own address, /webgentic, as the normal place for the interface: the folder's two
 * files, the move from an address of its own and the way back, a folder that is not ours, what
 * the AI and the history never see, and the redirect from the old address.
 */

return static function (Harness $h): void {
    $repo = dirname(__DIR__, 2);
    $files = static fn (): array => WebFolder::files($repo, '/webgentic', '/run/php/wgl-web.sock', 'https://www.example.test');

    $h->run('the folder is two files: PHP in the web user\'s pool, no other file, the same headers', function (Harness $h) use ($repo, $files): void {
        $made = $files();
        $h->assertSame(['.htaccess', 'index.php'], array_keys($made));
        $rules = $made['.htaccess'];

        foreach (
            [
            'RewriteEngine On', 'DirectoryIndex index.php', 'FallbackResource /webgentic/index.php', 'CGIPassAuth On',
            'Options -Indexes', 'SetHandler "proxy:unix:/run/php/wgl-web.sock|fcgi://localhost"', '<FilesMatch "^index\.php$">',
            'Require all denied', 'X-Content-Type-Options "nosniff"', 'X-Frame-Options "SAMEORIGIN"', 'Cache-Control "no-store, max-age=0"',
            'Permissions-Policy "camera=(), geolocation=(), microphone=(self), usb=(), payment=()"',
            ] as $line
        ) {
            $h->assertContains($line, $rules);
        }

        // One policy, in every place that states it. The website's own must not be added to it: two are both applied.
        preg_match('/Header always set Content-Security-Policy "[^"]+"/', (string) file_get_contents($repo . '/server/apache.conf'), $policy);
        $h->assertContains($policy[0], $rules);
        $h->assertContains("    Header unset Content-Security-Policy\n", $rules);
        $h->assertNotContains('{{', $rules);
        $h->assertContains('ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "' . str_replace('\\', '/', $repo) . '/public/index.php"', $rules);
        $h->assertTrue(substr_count($made['index.php'], "\n") < 8, 'A stub of a few lines.');
    });

    $h->run('a password never travels in the clear: http and the other host name go to the site\'s own address', function (Harness $h) use ($repo, $files): void {
        $rules = $files()['.htaccess'];
        $h->assertContains('RewriteCond %{HTTPS} !=on', $rules);
        $h->assertContains('RewriteRule ^ https://www.example.test%{REQUEST_URI}', $rules);
        $h->assertContains('!^www\.example\.test(:443)?$', $rules);

        $plain = WebFolder::files($repo, '/webgentic', '/s.sock', 'http://127.0.0.1:8080')['.htaccess'];
        $h->assertNotContains('RewriteRule', $plain, 'A test site without https is left alone.');

        $h->assertThrows(static fn () => WebFolder::files($repo, '/webgentic', '/s.sock', 'https://a.test"; Require all granted'), 'address');
        $h->assertThrows(static fn () => WebFolder::files($repo, '/a b', '/s.sock', 'https://a.test'), 'one word');
    });

    $h->run('the folder is written, known as ours, and taken out only while both files are the ones written', function (Harness $h) use ($files): void {
        $site = $h->tempDir('wgl-folder');
        $folder = new WebFolder($site, '/webgentic');
        $h->assertSame('none', $folder->state($files()));

        $written = $folder->write($files());
        $h->assertSame('ours', $folder->state($files(), $written));
        $h->assertSame($files()['.htaccess'], (string) file_get_contents($site . '/webgentic/.htaccess'));
        $folder->write($files());
        $h->assertSame('ours', $folder->state($files()), 'Writing it again changes nothing.');

        file_put_contents($site . '/webgentic/index.php', "<?php\n// mine now\n");
        $h->assertSame('other', $folder->state($files(), $written));
        $h->assertFalse($folder->remove($written));
        $h->assertTrue(is_file($site . '/webgentic/.htaccess'), 'Nothing of it was touched.');

        file_put_contents($site . '/webgentic/index.php', $files()['index.php']);
        $h->assertTrue($folder->remove($written));
        $h->assertFalse(file_exists($site . '/webgentic'));
        $h->assertTrue($folder->remove($written), 'Gone already is taken out.');

        $folder->write($files());
        file_put_contents($site . '/webgentic/index.php', '');
        $h->assertFalse($folder->remove($written), 'An emptied file is a changed file.');
    });

    $h->run('a folder or a file of that name that is not ours stops the set-up, with the way on', function (Harness $h) use ($files): void {
        $site = $h->tempDir('wgl-theirs');
        mkdir($site . '/webgentic');
        file_put_contents($site . '/webgentic/page.html', 'the owner\'s own page');
        $folder = new WebFolder($site, '/webgentic');

        $h->assertSame('other', $folder->state($files()));
        $e = $h->assertThrows(static fn () => $folder->write($files()), 'which Webgentic did not make');
        $h->assertContains('address of its own', $e->getMessage());
        $h->assertSame('the owner\'s own page', (string) file_get_contents($site . '/webgentic/page.html'));

        $second = $h->tempDir('wgl-theirs-file');
        file_put_contents($second . '/webgentic', 'a file');
        $h->assertSame('other', (new WebFolder($second, '/webgentic'))->state($files()));

        // A folder with our two names and one more is not ours either.
        $third = $h->tempDir('wgl-theirs-more');
        $mine = new WebFolder($third, '/webgentic');
        $written = $mine->write($files());
        file_put_contents($third . '/webgentic/extra.php', 'x');
        $h->assertSame('other', $mine->state($files(), $written));
        $h->assertFalse($mine->remove($written));
    });

    $h->run('.htaccess is used only when a probe shows the web server reads it, and the probe is gone after', function (Harness $h): void {
        $site = $h->tempDir('wgl-probe-site');
        $serve = static function (bool $honoured) use ($site): Closure {
            return static function (string $url) use ($site, $honoured): array {
                $path = $site . parse_url($url, PHP_URL_PATH);

                if ($honoured && is_file(dirname($path) . '/.htaccess')) {
                    return [403, 'Forbidden'];
                }

                return is_file($path) ? [200, (string) file_get_contents($path)] : [404, ''];
            };
        };

        $h->assertNull(WebFolder::probe($site, 'https://a.example.test', $serve(true)));
        $h->assertContains('.htaccess', (string) WebFolder::probe($site, 'https://a.example.test', $serve(false)));
        $h->assertContains('could not', (string) WebFolder::probe($site, 'https://a.example.test', static fn (string $url): array => [0, '']));
        $h->assertSame([], array_values(array_diff((array) scandir($site), ['.', '..'])), 'No probe is left behind.');
    });

    $h->run('the probe never writes into the website as root: it takes the writer for the website\'s user', function (Harness $h) use ($repo): void {
        $taken = array_map(static fn (ReflectionParameter $p): string => (string) $p->getType(), (new ReflectionMethod(WebFolder::class, 'probe'))->getParameters());
        $h->assertContains('SiteFiles', implode(' ', $taken), 'PHP drops an argument a function does not declare, without a word.');
        $wgl = implode('', array_map('file_get_contents', [$repo . '/bin/wgl', ...glob($repo . '/src/Cli/commands/*.php')]));
        $h->assertSame(2, substr_count($wgl, 'WebFolder::probe('));
        $h->assertSame(2, preg_match_all('/WebFolder::probe\(.*new SiteFiles\(/', $wgl));
    });

    $h->run('the folder is never the AI\'s to read or change, and never part of the site\'s history', function (Harness $h) use ($files): void {
        $site = $h->tempDir('wgl-deny');
        (new WebFolder($site, '/webgentic'))->write($files());
        $app = $h->makeApp(['site_doc_root' => $site, 'site_app_root' => $site, 'base_path' => '/webgentic', 'site_url' => 'https://a.example.test', 'base_url' => 'https://a.example.test/webgentic'])['app'];

        $h->assertSame($site . '/webgentic', WebFolder::inSite($app->config()));
        $list = DenyList::forInstall($app->adapter(), $site, [WebFolder::inSite($app->config())]);
        $h->assertFalse($list->mayRead($site . '/webgentic/index.php')->allowed);
        $h->assertFalse($list->mayWrite($site . '/webgentic/new.php')->allowed);
        $h->assertTrue($list->mayWrite($site . '/index.php')->allowed);

        $paths = array_merge($app->adapter()->ignorePaths(), WebFolder::ignored($app->config()));
        $h->assertContains('webgentic/', implode("\n", $paths));
        $git = new Git($site);
        file_put_contents($site . '/index.php', "<?php\n");
        $git->initialise($paths, 'T', 't@example.test');
        $h->assertTrue($git->isIgnored('webgentic/index.php'));
        $h->assertFalse($git->isIgnored('index.php'));

        $own = $h->makeApp(['site_doc_root' => $site, 'site_app_root' => $site, 'base_path' => '', 'site_url' => 'https://a.example.test', 'base_url' => 'https://agent.example.test'])['app'];
        $h->assertSame('', WebFolder::inSite($own->config()), 'An address of its own puts nothing in the website.');
        $h->assertSame([], WebFolder::ignored($own->config()));
    });

    $h->run('the daemon keeps the folder from the AI', function (Harness $h) use ($repo): void {
        $handler = (string) file_get_contents($repo . '/src/Bridge/Handler.php');
        $own = substr($handler, (int) strpos($handler, 'private function ownPaths()'), 1500);
        $h->assertContains('WebFolder::inSite($this->config)', $own);
    });

    $install = static function (Harness $h): array {
        $dir = $h->tempDir('wgl-move');
        mkdir($dir . '/etc/generated', 0755, true);
        mkdir($dir . '/site');
        $values = Installer::buildConfig([
            'doc_root' => $dir . '/site', 'cms' => 'plainphp', 'site_url' => 'https://www.example.test', 'data_dir' => $dir . '/data',
            'base_path' => '', 'base_url' => 'https://agent.example.test',
        ])['config'];
        $values['cms'] = 'wordpress';
        file_put_contents($dir . '/etc/config.php', Installer::render($values));
        file_put_contents($dir . '/etc/web.php', Installer::renderWeb($values));
        file_put_contents($dir . '/etc/cms-secret.php', Installer::renderCmsSecret('s3cret', 'https://agent.example.test/auth/cms/callback', '/var/preview', '/srv/.git'));
        file_put_contents($dir . '/etc/generated/apache-dock-tag.conf', Installer::dockTag(dirname(__DIR__, 2), 'apache', 'https://agent.example.test', 'https://www.example.test'));

        return [$dir . '/etc', $values];
    };
    $contents = static function (string $etc): array {
        $all = [];

        foreach (['config.php', 'web.php', 'cms-secret.php', 'generated/apache-dock-tag.conf'] as $file) {
            $all[$file] = (string) file_get_contents($etc . '/' . $file);
        }

        return $all;
    };

    $h->run('moving to /webgentic rewrites the settings, the sign-in return address and the drawer\'s script', function (Harness $h) use ($repo, $install, $contents): void {
        [$etc, $was] = $install($h);
        $before = $contents($etc);

        AddressMove::apply($etc . '/config.php', '/webgentic', $repo);

        $config = require $etc . '/config.php';
        $h->assertSame('/webgentic', $config['base_path']);
        $h->assertSame('https://www.example.test/webgentic', $config['base_url']);
        $h->assertSame('https://agent.example.test', $config['old_base_url']);
        $h->assertSame($was['auth']['pepper'], $config['auth']['pepper'], 'No secret changes.');

        $web = require $etc . '/web.php';
        $h->assertSame('https://agent.example.test', $web['old_base_url'] ?? '');
        $h->assertSame('/webgentic', $web['base_path'] ?? '');

        $secret = require $etc . '/cms-secret.php';
        $h->assertSame('https://www.example.test/webgentic/auth/cms/callback', $secret['return_url']);
        $h->assertSame(['s3cret', '/var/preview', '/srv/.git'], [$secret['secret'], $secret['preview_root'], $secret['own_git']]);

        $tag = (string) file_get_contents($etc . '/generated/apache-dock-tag.conf');
        $h->assertContains('https://www.example.test/webgentic/assets/dock.js', $tag);
        $h->assertNotContains('Permissions-Policy', $tag, 'microphone=(self) covers the site\'s own address.');

        $h->assertThrows(static fn () => AddressMove::apply($etc . '/config.php', '/webgentic', $repo), 'already');

        AddressMove::back($etc . '/config.php', $repo);
        $h->assertSame($before, $contents($etc), 'The way back is byte for byte.');
        // A service that would not restart must leave the way back there to run again.
        AddressMove::back($etc . '/config.php', $repo);
        $h->assertSame($before, $contents($etc));
        AddressMove::forget($etc . '/config.php');
        $h->assertThrows(static fn () => AddressMove::back($etc . '/config.php', $repo), 'nothing to undo');
    });

    $h->run('what was set after the move stays when the address goes back', function (Harness $h) use ($repo, $install, $contents): void {
        [$etc, $was] = $install($h);
        $before = $contents($etc);
        AddressMove::apply($etc . '/config.php', '/webgentic', $repo);
        $later = require $etc . '/config.php';
        $later['attachments']['keep_days'] = 7;
        file_put_contents($etc . '/config.php', Installer::render($later));

        AddressMove::back($etc . '/config.php', $repo);
        $config = require $etc . '/config.php';
        $h->assertSame(7, $config['attachments']['keep_days']);
        $h->assertSame([$was['base_path'], $was['base_url'], $was['old_base_url'] ?? null], [$config['base_path'], $config['base_url'], $config['old_base_url'] ?? null]);
        $after = $contents($etc);
        unset($before['config.php'], $after['config.php']);
        $h->assertSame($before, $after, 'The files that follow from it are those of the old address.');
        AddressMove::back($etc . '/config.php', $repo);
        $h->assertSame(7, (require $etc . '/config.php')['attachments']['keep_days'], 'It can run again.');
    });

    $h->run('root takes the values of a settings file its owner reads, exactly', function (Harness $h) use ($install): void {
        [$etc, $was] = $install($h);
        $was['some'] = ['half' => 1.0, 'none' => null, 'empty' => [], 'word' => "caf\u{e9} \"a\" /b\n"];
        file_put_contents($etc . '/config.php', Installer::render($was));
        $command = Config::readCommand('wgl-agent', $etc . '/config.php');
        $split = (int) array_search('--', $command, true);
        $h->assertSame(['setsid', '-w', 'timeout', '-k', '5', '20', 'runuser', '-u', 'wgl-agent'], array_slice($command, 0, $split));
        $process = proc_open(array_slice($command, $split + 1), [1 => ['pipe', 'w']], $pipes);
        $said = stream_get_contents($pipes[1]);
        $h->assertSame(0, proc_close($process));
        $h->assertSame(require $etc . '/config.php', json_decode((string) $said, true));
        $h->assertSame(require $etc . '/config.php', Config::values($etc . '/config.php'));
    });

    $h->run('what the owner of a settings file prints is read from its start, not from where it ended', function (Harness $h): void {
        $said = new ReflectionMethod(Config::class, 'said');
        $h->assertSame('{"a":1}', $said->invoke(null, [PHP_BINARY, '-r', 'echo json_encode(["a" => 1]);']));
        $h->assertSame(null, $said->invoke(null, [PHP_BINARY, '-r', 'echo "{}"; exit(3);']), 'A command that fails gives no settings.');
    });

    $h->run('the old address redirects the interface page to the new one, and nothing else', function (Harness $h): void {
        $base = 'https://www.example.test/webgentic';
        $old = 'https://agent.example.test';
        $to = static fn (string $method, string $uri, string $was = 'https://agent.example.test'): ?string => OldAddress::redirect($method, $uri, '/webgentic', $base, $was);

        $h->assertSame($base . '/', $to('GET', '/'));
        $h->assertSame($base . '/?dock=1', $to('GET', '/?dock=1'));
        $h->assertSame($base . '/', $to('HEAD', '/index.php'));
        $h->assertNull($to('POST', '/mcp'), 'An AI app goes on working at the old address.');
        $h->assertNull($to('GET', '/assets/dock.js'));
        $h->assertNull($to('GET', '/share/abc'));
        $h->assertNull($to('GET', '/webgentic/'), 'The new address never redirects to itself.');
        $h->assertNull($to('GET', '/', ''), 'An install that never moved has no old address.');
        $h->assertNull($to('GET', '//evil.example/'), 'Two slashes are not the interface page.');
        $h->assertSame($base . '/', $to('GET', '/?next=//evil.example/x'), 'Only plain words are carried along.');
        $h->assertSame($base . '/', $to('GET', '/', $old));
    });

    $h->run('the drawer on an install with an address of its own may use the microphone', function (Harness $h) use ($repo): void {
        $own = Installer::dockTag($repo, 'apache', 'https://agent.example.test', 'https://www.example.test');
        $h->assertContains('Header append Permissions-Policy "microphone=(self \"https://agent.example.test\")"', $own);
        $same = Installer::dockTag($repo, 'apache', 'https://www.example.test/webgentic', 'https://www.example.test');
        $h->assertNotContains('Permissions-Policy', $same);
        $h->assertNotContains('{{', $own . $same . Installer::dockTag($repo, 'nginx', 'https://agent.example.test', 'https://www.example.test'));
    });

    $h->run('/webgentic is the default place', function (Harness $h): void {
        $site = $h->tempDir('wgl-default');
        $config = Installer::buildConfig(['doc_root' => $site, 'cms' => 'plainphp', 'data_dir' => $h->tempDir('wgl-default-data')])['config'];
        $h->assertSame('/webgentic', $config['base_path']);
    });

    $h->run('the pool runs the installed copy and opens nothing in the website', function (Harness $h) use ($repo): void {
        $pool = Installer::fpmPool($repo, 'www-data', '/run/php/wgl-web.sock', '/run/webgentic-local');
        $h->assertSame(1, preg_match('#^php_admin_value\[open_basedir\] = \S+$#m', $pool, $m));
        $h->assertNotContains('/var/www', $m[0]);
        $files = WebFolder::files($repo, '/webgentic', '/run/php/wgl-web.sock', 'https://www.example.test');
        $h->assertContains('SCRIPT_FILENAME "' . str_replace('\\', '/', $repo) . '/public/index.php"', $files['.htaccess']);
        $h->assertNotContains('require', $files['index.php']);

        foreach (['/opt/a"b', '/opt/%{HTTP_HOST}', "/opt/a\nb"] as $bad) {
            $h->assertThrows(static fn () => WebFolder::files($bad, '/webgentic', '/run/php/wgl-web.sock', 'https://www.example.test'), 'Apache cannot be given');
        }
    });
};
