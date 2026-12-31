<?php

declare(strict_types=1);

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\SeoSite;

require_once dirname(__DIR__) . '/FeatureFixture.php';
require_once dirname(__DIR__) . '/SeoSite.php';

/*
 * `wgl seo`: the site is read over the wire as a visitor would, and a report is left behind.
 */
return static function (Harness $h): void {
    $h->run('SEO: the pages the owner checks after a publish are the ones that matter most, and nothing else is asked for', function (Harness $h): void {
        $f = F::make($h, ['site_url' => SeoSite::HOME]);
        $site = new SeoSite();
        $f['handler']->useSeoTransport($site->transport());
        $h->assertSame(null, $f['handler']->lastSeoReport());
        $f['verb']('settings.save', $f['owner']['auth'] + ['check_paths' => "/boilers/\n/contact/"]);
        $made = $f['handler']->runSeo('audit');
        $h->assertSame([SeoSite::HOME . '/', SeoSite::HOME . '/boilers/', SeoSite::HOME . '/contact/'], $made['main']);
        $h->assertSame($made, $f['handler']->lastSeoReport());

        // The monthly check reads the main pages of the report before it, whatever was set since.
        $f['verb']('settings.save', $f['owner']['auth'] + ['check_paths' => '']);
        $again = $f['handler']->runSeo('monitor');
        $h->assertSame('monitor', $again['mode']);
        $h->assertSame($made['main'], $again['main']);

        foreach (['https://elsewhere.test/', '//elsewhere.test/a', '\\\\elsewhere.test', 'file:///etc/passwd', 'http://acme.test:8443/', 'https://acme.test.elsewhere.test/', 'https://acme.test@elsewhere.test/'] as $other) {
            $h->assertContains('is not a page of this website', F::refusalOf(fn () => $f['handler']->runSeo('page', $other)));
        }

        $h->assertContains('address is not set', F::refusalOf(fn () => F::make($h)['handler']->runSeo('audit')));
    });

    $h->run('SEO: the first monthly check, with nothing before it, is an audit', function (Harness $h): void {
        $f = F::make($h, ['site_url' => SeoSite::HOME]);
        $f['handler']->useSeoTransport((new SeoSite())->transport());
        $h->assertSame('audit', $f['handler']->runSeo('monitor')['mode']);
    });

    $h->run('SEO: the command reads a real site over http, saves the report, and says when it cannot', function (Harness $h): void {
        $web = $h->tempDir('wgl-web');
        // Another service on this machine, where a redirect may lead and nobody may follow.
        $other = stream_socket_server('tcp://127.0.0.1:0');
        $page = str_replace(SeoSite::HOME, '', SeoSite::page('Plumber in Leeds | Acme Heating', 'Plumber in Leeds', ''));
        file_put_contents($web . '/router.php', '<?php
            $path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
            file_put_contents(__DIR__ . "/asked", $_SERVER["REQUEST_METHOD"] . " " . $path . " " . ($_SERVER["HTTP_COOKIE"] ?? "-") . " " . $_SERVER["HTTP_USER_AGENT"] . "\n", FILE_APPEND);
            if ($path === "/away") { header("Location: http://' . (string) stream_socket_get_name($other, false) . '/secret", true, 302); return; }
            if ($path === "/half/") { header("Content-Length: 100000"); echo "<html><head><title>Half"; return; }
            if ($path === "/old") { header("Location: /", true, 302); return; }
            if ($path === "/shut/") { header("X-Robots-Tag: noindex"); }
            if (!in_array($path, ["/", "/shut/"], true)) { http_response_code(404); echo "Not here"; return; }
            readfile(__DIR__ . "/page.html");');
        file_put_contents($web . '/page.html', $page);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($free, false);
        fclose($free);
        $server = proc_open([PHP_BINARY, '-S', $address, $web . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $web . '/out', 'w'], 2 => ['file', $web . '/err', 'w']], $pipes, $web);

        try {
            for ($i = 0; $i < 100 && @file_get_contents('http://' . $address . '/', false, stream_context_create(['http' => ['timeout' => 1]])) === false; $i++) {
                usleep(50_000);
            }

            $dir = $h->tempDir('wgl-cli');
            $f = F::make($h, ['site_url' => 'http://' . $address, 'database_path' => $dir . '/wgl.sqlite', 'data_dir' => $dir . '/data']);
            $values = $f['app']->config()->all();
            file_put_contents($dir . '/config.php', '<?php return ' . var_export($values, true) . ';');
            $run = static function (array $args) use ($dir): array {
                $process = proc_open(
                    array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/wgl', 'seo', '--config', $dir . '/config.php'], $args),
                    [0 => ['pipe', 'r'], 1 => ['file', $dir . '/stdout', 'w'], 2 => ['file', $dir . '/stderr', 'w']],
                    $pipes
                );

                return [proc_close($process), (string) file_get_contents($dir . '/stdout'), (string) file_get_contents($dir . '/stderr')];
            };

            [$code, $out] = $run([]);
            $h->assertSame(0, $code);
            $h->assertContains('no SEO report yet', $out);
            $h->assertSame('null', trim($run(['--json'])[1]));

            [$code, $out, $err] = $run(['page', '/shut/']);
            $h->assertSame(0, $code, $err);
            $h->assertContains('tells search engines not to list it (/shut/)', $out);
            $h->assertContains('X-Robots-Tag: noindex', $out);
            $h->assertContains('(your decision)', $out);

            [$code, $out, $err] = $run(['audit', '--main', '/old', '--json']);
            $h->assertSame(0, $code, $err);
            $made = json_decode($out, true);
            $h->assertTrue(in_array('temporary', array_column($made['findings'], 'check'), true), $out);
            $h->assertTrue(is_file($made['folder'] . '/report.md') && is_file($made['folder'] . '/findings.json'));

            [$code, $out] = $run([]);
            $h->assertSame(0, $code);
            $h->assertContains($made['verdict'], $out);
            $h->assertContains(basename($made['folder']), $out);
            [$code, $out] = $run(['--json']);
            $h->assertSame($made, json_decode($out, true), 'The same shape as the run gave.');

            [$code, $out] = $run(['page', '/away']);
            $h->assertSame(2, $code);
            $h->assertContains('It leads to http://', $out);
            $h->assertSame(false, @stream_socket_accept($other, 0), 'The other service was called.');

            [$code, $out] = $run(['page', '/half/']);
            $h->assertSame(2, $code, $out);
            $h->assertContains('stopped half way', $out);

            // Only ever asked for, never sent anything, and as nobody.
            foreach (file($web . '/asked', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $h->assertTrue(preg_match('#^GET /\S* - #', $line) === 1, $line);
            }

            $h->assertContains('Webgentic-Local-SEO', (string) file_get_contents($web . '/asked'));

            foreach ([['page'], ['audit', '/x'], ['fix'], ['audit', '--publish'], ['audit', '--main'], ['--main', '/x'], ['monitor', '--main', '/x'], ['page', '/x', '--main', '/y']] as $wrong) {
                [$code, , $err] = $run($wrong);
                $h->assertSame(2, $code, json_encode($wrong));
                $h->assertContains('Usage: wgl seo', $err);
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        [$code, $out] = $run(['page', '/']);
        $h->assertSame(2, $code, $out);
        $h->assertContains('could not be read', $out);
        $h->assertContains('the connection was refused', $out);
    });
};
