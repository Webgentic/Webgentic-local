<?php

declare(strict_types=1);

use Webgentic\Local\Cli\ApacheSite;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\InstallRecord;
use Webgentic\Local\Tests\Harness;

/** What `wgl start` and `wgl uninstall` decide from: Apache's own list, the site's virtual host, and the record. */

return static function (Harness $h): void {
    $vhost = "<VirtualHost *:80>\n    ServerName www.a.test\n    Redirect permanent / https://www.a.test/\n</VirtualHost>\n"
        . "<VirtualHost *:443>\n    ServerName www.a.test\n    ServerAlias a.test shop.a.test\n    DocumentRoot \"/home/a/public_html/\"\n    SSLEngine on\n</VirtualHost>\n\n# the owner's own note\n";

    $h->run('install.sh waits for apt when the server is busy with its own updates', function (Harness $h): void {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/install.sh');
        $h->assertContains('apt-get -o DPkg::Lock::Timeout=600 -qqy install $need', $script);
    });

    $h->run('Apache\'s list of sites is read in both of the forms it prints', function (Harness $h): void {
        $sites = ApacheSite::fromDump(<<<'DUMP'
            VirtualHost configuration:
            10.0.0.5:443           is a NameVirtualHost
                     default server a.test (/etc/apache2/sites-enabled/a.conf:5)
                     port 443 namevhost a.test (/etc/apache2/sites-enabled/a.conf:5)
                             alias www.a.test
                     port 443 namevhost b.test (/etc/apache2/sites-enabled/b.conf:12)
                             wild alias *.b.test
            *:80                   c.test (/etc/apache2/sites-enabled/c.conf:1)
            Loaded Modules:
             core_module (static)
            DUMP);

        $h->assertSame(3, count($sites), 'The "default server" line repeats a site, so it is not counted.');
        $h->assertSame(['a.test', ['www.a.test'], '10.0.0.5', 443, '/etc/apache2/sites-enabled/a.conf', 5], array_values($sites[0]));
        $h->assertSame(['*.b.test'], $sites[1]['aliases']);
        $h->assertSame(['c.test', [], '*', 80, '/etc/apache2/sites-enabled/c.conf', 1], array_values($sites[2]));
    });

    $h->run('the lines go just before </VirtualHost> of that one site, and come out byte for byte', function (Harness $h) use ($vhost): void {
        foreach (['', 'shop'] as $instance) {
            foreach ([$vhost, str_replace("\n", "\r\n", $vhost)] as $conf) {
                $with = (string) ApacheSite::with($conf, 5, ['/opt/w/server/apache.conf', '/etc/w/generated/apache-path.conf'], $instance);
                $h->assertContains("    IncludeOptional /opt/w/server/apache.conf", $with);
                $h->assertTrue(strpos($with, 'IncludeOptional') > strpos($with, 'SSLEngine on'), 'In the https site, not the one on port 80.');
                $h->assertTrue(strpos($with, '# END Webgentic Local') < strrpos($with, '</VirtualHost>'), 'Inside it.');
                $h->assertSame($conf, ApacheSite::without($with, ['/opt/w/server/apache.conf', '/etc/w/generated/apache-path.conf'], $instance));
            }
        }
    });

    $h->run('what the owner changed since stays when the lines are taken out', function (Harness $h) use ($vhost): void {
        $with = (string) ApacheSite::with($vhost, 5, ['/opt/w/server/apache.conf']);
        $later = str_replace("SSLEngine on\n", "SSLEngine on\n    Header set X-New 1\n", $with);

        $files = ['/opt/w/server/apache.conf'];

        $h->assertSame(str_replace("SSLEngine on\n", "SSLEngine on\n    Header set X-New 1\n", $vhost), ApacheSite::without($later, $files));
        $h->assertSame(null, ApacheSite::without(str_replace('IncludeOptional /opt', 'Header set X-Mine 1 #', $with), $files), 'Changed between the markers: a person looks.');
        $h->assertSame(null, ApacheSite::without(str_replace('    # END', "    IncludeOptional /etc/mine.conf\n    # END", $with), $files), 'An include of their own in there: a person looks.');
        $h->assertSame(null, ApacheSite::without(str_replace('# END Webgentic Local', '', $with), $files), 'A marker is missing: a person looks.');
        $h->assertSame($vhost, ApacheSite::without($vhost, $files), 'Nothing there, nothing done.');
        $h->assertSame($with, ApacheSite::without($with, $files, 'shop'), 'Another install\'s lines are not ours.');
    });

    $h->run('a virtual host a program should not edit is refused', function (Harness $h) use ($vhost): void {
        $https = (string) (ApacheSite::block($vhost, 5)['text'] ?? '');

        $h->assertSame('/home/a/public_html', ApacheSite::documentRoot($https));
        $h->assertSame(null, ApacheSite::problem($https));
        $h->assertContains('macro', (string) ApacheSite::problem(str_replace('SSLEngine on', 'Use Site a.test', $https)));
        $h->assertContains('DocumentRoot', (string) ApacheSite::problem(str_replace('/home/a', '/home/${WHO}', $https)));
        $h->assertContains('DocumentRoot', (string) ApacheSite::problem(str_replace('SSLEngine on', 'DocumentRoot /srv/b', $https)));
        $h->assertContains('already', (string) ApacheSite::problem(str_replace('SSLEngine on', 'IncludeOptional /etc/webgentic-local/x', $https)));
        $h->assertSame(null, ApacheSite::problem(str_replace(['www.a.test', '/home/a'], ['www.webgentic.example', '/home/webgentic'], $https)), 'A site may have the word in its name.');
        $h->assertSame(null, ApacheSite::block($vhost, 6), 'The line Apache named must start a virtual host.');
        $h->assertSame(null, ApacheSite::block("<VirtualHost *:443>\nServerName a\n", 1), 'It never ends.');
        $h->assertTrue(ApacheSite::answers('www.a.test', $https, 'SHOP.a.test'));
        $h->assertFalse(ApacheSite::answers('www.a.test', $https, 'other.test'));
    });

    $h->run('the define comes out of wp-config.php byte for byte', function (Harness $h): void {
        foreach (["<?php\ndefine('DB_NAME', 'wp');\n\n/* That's all, stop editing! Happy publishing. */\n\nrequire_once ABSPATH . 'wp-settings.php';\n", "<?php\nrequire_once(ABSPATH . \"wp-settings.php\");\n"] as $before) {
            $h->assertSame($before, Installer::wpConfigWithoutDefine((string) Installer::wpConfigWithDefine($before, '/etc/webgentic-local/cms-secret.php')));
            $h->assertSame($before, Installer::wpConfigWithoutDefine($before));
        }

        $h->assertSame("<?php\n\$a = 1;\n", Installer::wpConfigWithoutDefine("<?php\ndefine( \"WEBGENTIC_LOCAL_SECRET_FILE\", '/etc/x.php' );\n\$a = 1;\n"), 'Added by hand, as INSTALL.md says.');

        $h->assertSame("<?php\n", Installer::wpConfigWithoutDefine("<?php\ndefine('WEBGENTIC_LOCAL_SECRET_FILE',\n  '/etc/x.php');\n"), 'Over two lines: the whole statement or nothing.');

        foreach (["<?php\ndefine('WEBGENTIC_LOCAL_SECRET_FILE', '/etc/x.php'); define('DB_NAME', 'wp');\n", "<?php\nif (!defined('X')) define('WEBGENTIC_LOCAL_SECRET_FILE', '/etc/x.php');\n"] as $mixed) {
            $h->assertSame($mixed, Installer::wpConfigWithoutDefine($mixed), 'With other code round it, a person looks.');
        }
    });

    $h->run('only a folder of Webgentic\'s own is ever deleted', function (Harness $h): void {
        $app = '/home/a/public_html';
        $data = '/var/lib/webgentic-local-shop';

        foreach (InstallRecord::folders($data) as $folder) {
            $h->assertTrue(InstallRecord::mayDelete($folder, $data, $app), $folder);
        }

        foreach (['', '/', '/var/lib', $app, '/var/lib/webgentic-local', '/var/lib/webgentic-local-shop/link/apache2', $data . '/', '/var/lib//webgentic-local-shop', $data . '/../mysql'] as $folder) {
            $h->assertFalse(InstallRecord::mayDelete($folder, $data, $app), $folder . ' is not.');
        }

        foreach (['/srv/webgentic-local', '/srv//webgentic-local', '/', '/var', '/srv/webgentic-local/site/data'] as $wrong) {
            $h->assertFalse(InstallRecord::mayDelete($wrong, $wrong, '/srv/webgentic-local/site/'), $wrong . ' holds the website, or is in it.');
        }
    });

    $h->run('a second install cannot take a name whose folder the first one uses', function (Harness $h): void {
        foreach (['files', 'stage', 'preview'] as $name) {
            $h->assertTrue(InstallRecord::clashes($name), $name);
        }

        $h->assertFalse(InstallRecord::clashes('shop'));
        $h->assertFalse(InstallRecord::clashes(''));
    });

    $h->run('the record adds up over several steps and keeps what was there', function (Harness $h): void {
        $dir = sys_get_temp_dir() . '/wgl-record-' . bin2hex(random_bytes(4));
        InstallRecord::add($dir, ['cms' => 'wordpress', 'data' => '/var/lib/webgentic-local']);
        InstallRecord::add($dir, ['vhost' => '/etc/apache2/sites-available/a.conf']);

        $h->assertSame(['cms' => 'wordpress', 'data' => '/var/lib/webgentic-local', 'vhost' => '/etc/apache2/sites-available/a.conf'], InstallRecord::read($dir));
        $h->assertSame([InstallRecord::FILE], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])), 'No half-written file stays behind.');
        unlink($dir . '/' . InstallRecord::FILE);
        rmdir($dir);
    });

    $h->run('two installs, or an install and an uninstall, never run at the same time', function (Harness $h): void {
        $file = sys_get_temp_dir() . '/wgl-lock-' . bin2hex(random_bytes(4));
        $first = Installer::oneAtATime($file);
        $h->assertTrue(is_resource($first));
        $h->assertSame(null, Installer::oneAtATime($file), 'The first is still running.');
        fclose($first);
        $again = Installer::oneAtATime($file);
        $h->assertTrue(is_resource($again), 'A finished or stopped run holds nobody up.');
        fclose($again);
        unlink($file);
    });

    $h->run('the list of permissions is only used whole: one that lost entries is refused', function (Harness $h): void {
        $dir = sys_get_temp_dir() . '/wgl-list-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $list = (string) json_encode(['' => [0755, 5], 'a.css' => [0640, 7]]);
        $shared = ['path' => '/home/a/wp-content', 'was' => 'shared-0.json', 'was_sha256' => hash('sha256', $list)];
        $refused = static function (array $other = []) use ($dir, $shared): string {
            try {
                InstallRecord::permissions($dir, $other + $shared);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            return '';
        };

        file_put_contents($dir . '/shared-0.json', $list);
        $h->assertSame(['' => [0755, 5], 'a.css' => [0640, 7]], InstallRecord::permissions($dir, $shared));

        foreach (['only the folder itself' => '{"":[493,5]}', 'one entry changed' => str_replace('416', '420', $list), 'cut short' => substr($list, 0, -4), 'empty' => ''] as $what => $bad) {
            file_put_contents($dir . '/shared-0.json', $bad);
            $h->assertContains('missing or damaged', $refused(), $what);
        }

        file_put_contents($dir . '/shared-0.json', '[]');
        $h->assertContains('missing or damaged', $refused(['was_sha256' => hash('sha256', '[]')]), 'Whole, but the folder was gone when it was made.');
        unlink($dir . '/shared-0.json');
        $h->assertContains('missing or damaged', $refused(), 'gone');
        $h->assertSame([], InstallRecord::permissions($dir, ['path' => '/home/a/wp-content', 'group' => 5]), 'Shared by an earlier version: there never was a list.');
        rmdir($dir);
    });

    $h->run('a server file that cannot be read in full is never taken for an empty one', function (Harness $h): void {
        $file = sys_get_temp_dir() . '/wgl-server-' . bin2hex(random_bytes(4));
        file_put_contents($file, "Listen 80\n");
        chmod($file, 0640);
        $found = Installer::serverFile($file);
        $h->assertSame(["Listen 80\n", fileperms($file) & 07777, fileowner($file), filegroup($file)], [$found['content'], $found['mode'], $found['uid'], $found['gid']]);
        unlink($file);

        // The second says it holds 0 bytes and gives more: what was read is not what is there.
        foreach (PHP_OS_FAMILY === 'Linux' ? [$file, '/proc/self/status'] : [$file] as $wrong) {
            $said = 'It was accepted.';

            try {
                Installer::serverFile($wrong);
            } catch (RuntimeException $e) {
                $said = $e->getMessage();
            }

            $h->assertContains('could not read ' . $wrong, $said);
        }
    });
};
