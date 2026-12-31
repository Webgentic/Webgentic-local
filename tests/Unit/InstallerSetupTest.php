<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Tests\Harness;

/**
 * The files `bin/wgl install` and `bin/wgl setup` write for the web server and WordPress:
 * the interface at a path on the site's address, the drawer's tag for sites with no plugin,
 * and the one line added to wp-config.php.
 */

return static function (Harness $h): void {
    $repo = dirname(__DIR__, 2);

    $h->run('path mode serves only public/ at the chosen path, through the interface pool', function (Harness $h) use ($repo): void {
        $conf = Installer::apachePath($repo, '/webgentic', '/run/php-fpm/wgl-web.sock');

        $h->assertContains('Alias /webgentic ' . $repo . '/public', $conf);
        $h->assertContains('proxy:unix:/run/php-fpm/wgl-web.sock|fcgi://localhost', $conf);
        $h->assertContains('Require all denied', $conf, 'Everything outside public/ is refused.');
        $h->assertContains('X-Frame-Options "SAMEORIGIN"', $conf);
        $h->assertNotContains('{{', $conf, 'Every placeholder is filled.');
    });

    $h->run('a path that is not one plain word is refused', function (Harness $h) use ($repo): void {
        foreach (['/', '/a b', '/x"; Require all granted', '/../etc', str_repeat('/a', 30)] as $bad) {
            $h->assertThrows(static fn () => Installer::apachePath($repo, $bad, '/s.sock'), 'one word');
        }
    });

    $h->run('the drawer tag names the interface, for Apache and for nginx', function (Harness $h) use ($repo): void {
        $apache = Installer::dockTag($repo, 'apache', 'https://agent.example.com/');
        $nginx = Installer::dockTag($repo, 'nginx', 'https://example.com/webgentic');

        $h->assertContains('src=\"https://agent.example.com/assets/dock.js\"', $apache);
        $h->assertContains('AddOutputFilterByType SUBSTITUTE text/html', $apache);
        $h->assertContains("sub_filter '</body>' '<script src=\"https://example.com/webgentic/assets/dock.js\"", $nginx);
        $h->assertNotContains('data-show', $apache . $nginx, 'For visitors it draws nothing unless the browser opted in.');
    });

    $h->run('an address that could break out of the quoted directive is refused', function (Harness $h) use ($repo): void {
        foreach (['https://a.example/x"y', "https://a.example/'x", 'javascript:alert(1)', 'https://a.example/x|y', ''] as $bad) {
            $h->assertThrows(static fn () => Installer::dockTag($repo, 'apache', $bad), 'plain http(s) address');
        }
    });

    $h->run('wp-config.php gets one define above "stop editing", once', function (Harness $h): void {
        $config = "<?php\ndefine('DB_NAME', 'wp');\n\n/* That's all, stop editing! Happy publishing. */\n\nrequire_once ABSPATH . 'wp-settings.php';\n";
        $after = (string) Installer::wpConfigWithDefine($config, '/etc/webgentic-local/cms-secret.php');

        $h->assertContains("define('WEBGENTIC_LOCAL_SECRET_FILE', '/etc/webgentic-local/cms-secret.php');", $after);
        $h->assertTrue(strpos($after, 'WEBGENTIC_LOCAL_SECRET_FILE') < strpos($after, "That's all, stop editing"), 'Above the line WordPress says to stop at.');
        $h->assertSame($after, Installer::wpConfigWithDefine($after, '/elsewhere.php'), 'A second run changes nothing.');
        $h->assertTrue(str_starts_with($after, "<?php\ndefine('DB_NAME', 'wp');"), 'Nothing above it moves.');
    });

    $h->run('wp-config.php without the comment: above the wp-settings.php require; without either: left alone', function (Harness $h): void {
        $bare = "<?php\nrequire_once(ABSPATH . \"wp-settings.php\");\n";
        $after = (string) Installer::wpConfigWithDefine($bare, '/etc/x.php');

        $h->assertTrue(strpos($after, 'WEBGENTIC_LOCAL_SECRET_FILE') < strpos($after, 'wp-settings.php'));
        $h->assertNull(Installer::wpConfigWithDefine("<?php\n// a custom loader\n", '/etc/x.php'));
    });

    $h->run('the PHP-FPM pool file is one PHP-FPM can read: comments start with a semicolon', function (Harness $h) use ($repo): void {
        $pool = Installer::fpmPool($repo, 'www-data', '/run/php/wgl-web.sock', '/run/webgentic-local');

        foreach (explode("\n", $pool) as $i => $line) {
            $h->assertFalse(str_starts_with(ltrim($line), '#'), 'PHP-FPM refuses the whole file for a # line: line ' . ($i + 1) . ', ' . $line);
        }

        $h->assertSame(0, preg_match('#\{\{[a-z_]+\}\}#', $pool), 'Every placeholder is filled.');
    });

    $h->run('the pool socket and Apache logs go where each family of Linux keeps them', function (Harness $h): void {
        $h->assertSame('/run/php/wgl-web.sock', Installer::fpmSocket('wgl-web', true));
        $h->assertSame('/run/php-fpm/wgl-web.sock', Installer::fpmSocket('wgl-web', false));
        $h->assertSame('/var/log/apache2', Installer::apacheLogDir(true));
        $h->assertSame('/var/log/httpd', Installer::apacheLogDir(false));
    });

    $h->run('a pool file PHP-FPM refuses is taken out again, so the website survives the next restart', function (Harness $h): void {
        $dir = $h->tempDir('wgl-pool');
        file_put_contents($dir . '/new.conf', 'new');
        $refuse = static function (): void {
            throw new RuntimeException('php-fpm -t failed');
        };

        $h->assertThrows(static fn () => Installer::installChecked($dir . '/new.conf', $dir . '/pool.conf', $refuse), 'php-fpm -t failed');
        $h->assertFalse(is_file($dir . '/pool.conf'), 'There was none before, so there is none after.');

        file_put_contents($dir . '/pool.conf', 'old');
        $h->assertThrows(static fn () => Installer::installChecked($dir . '/new.conf', $dir . '/pool.conf', $refuse), 'php-fpm -t failed');
        $h->assertSame('old', (string) file_get_contents($dir . '/pool.conf'), 'The working file is back.');

        Installer::installChecked($dir . '/new.conf', $dir . '/pool.conf', static function (): void {
        });
        $h->assertSame('new', (string) file_get_contents($dir . '/pool.conf'), 'An accepted file stays.');
    });

    $h->run('the WordPress plugin is told which git folder is ours, by its path', function (Harness $h): void {
        $secret = str_repeat('s', 40);
        $h->assertNotContains('own_git', Installer::renderCmsSecret($secret, 'https://a.example.test/cb', '/p'));
        $h->assertContains("'own_git' => '/srv/site/.git'", Installer::renderCmsSecret($secret, 'https://a.example.test/cb', '/p', '/srv/site/.git'));
    });

    $h->run('a pool file an earlier version wrote is put right, and a right one is left alone', function (Harness $h) use ($repo): void {
        $good = Installer::fpmPool($repo, 'www-data', '/run/php/wgl-web.sock', '/run/webgentic-local');
        $bad = str_replace(['; An attached file', '; room for one', '/run/php/wgl'], ['# An attached file', '# room for one', '/run/php-fpm/wgl'], $good);

        $h->assertNotSame($good, $bad);
        $h->assertSame($good, Installer::repairPool($bad, true));
        $h->assertSame($good, Installer::repairPool($good, true));
        $h->assertContains('/run/php-fpm/wgl-web.sock', Installer::repairPool($bad, false), 'RHEL and AlmaLinux keep their folder.');
    });

    $h->run('an Apache file an earlier version wrote on Debian gets the log folder Debian has', function (Harness $h) use ($repo): void {
        $good = Installer::apacheUiVhost($repo, 'agent.example.test', '/run/php/wgl-web.sock', '/var/log/apache2');
        $bad = Installer::apacheUiVhost($repo, 'agent.example.test', '/run/php-fpm/wgl-web.sock', '/var/log/httpd');

        $h->assertSame($good, Installer::repairApache($bad, true, true));
        $h->assertSame($bad, Installer::repairApache($bad, false, false));
    });

    $h->run('a copy of wp-config.php never lands in the website', function (Harness $h): void {
        $dir = $h->tempDir('wgl-backup');
        $site = $dir . '/site';
        $kept = $dir . '/etc/backups';
        mkdir($site);
        file_put_contents($site . '/wp-config.php', 'DB_PASSWORD');

        $copy = Installer::backup($site . '/wp-config.php', $kept);

        $h->assertSame(['wp-config.php'], array_values(array_diff((array) scandir($site), ['.', '..'])), 'A web server sends a .bak file to anyone who asks.');
        $h->assertTrue($copy !== null && str_starts_with($copy, $kept . '/') && file_get_contents($copy) === 'DB_PASSWORD');
        $h->assertNull(Installer::backup($site . '/none.php', $kept), 'Nothing to copy.');

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0600, fileperms((string) $copy) & 0777);
            $h->assertSame(0700, fileperms($kept) & 0777);
        }

        $again = Installer::keep('one', 'first', $kept);
        $h->assertTrue(Installer::keep('one', 'second', $kept) !== $again && file_get_contents($again) === 'first', 'A kept copy is never overwritten.');
    });
};
