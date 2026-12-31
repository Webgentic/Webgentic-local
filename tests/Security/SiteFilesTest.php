<?php

declare(strict_types=1);

use Webgentic\Local\Cli\SiteFiles;
use Webgentic\Local\Tests\Harness;

/**
 * Setup and upgrade run as root inside a folder other people can write. The cases that need two
 * users run when the suite runs as root on Linux, with `nobody` as the website's user.
 */

return static function (Harness $h): void {
    if (DIRECTORY_SEPARATOR !== '/') {
        $h->run('on Windows a file is replaced whole or not at all (the rest needs Linux, skipped here)', function (Harness $h): void {
            $dir = $h->tempDir('wgl-site');
            file_put_contents($dir . '/a.php', 'old');
            $files = new SiteFiles('');

            $h->assertTrue($files->write($dir . '/a.php', 'new'));
            $h->assertSame('new', (string) file_get_contents($dir . '/a.php'));
            $h->assertFalse($files->write($dir . '/none/a.php', 'new'));
            mkdir($dir . '/b.php');
            $h->assertFalse($files->write($dir . '/b.php', 'new'), 'A folder is in the way.');
            $h->assertSame(['a.php', 'b.php'], array_values(array_diff((array) scandir($dir), ['.', '..'])), 'No half-made file is left.');
        });

        return;
    }

    $root = posix_geteuid() === 0;

    // The script write() runs, so a test can stop it at the wrong moment.
    preg_match("/<<<'SH'\\n(.*?)\\n\\s*SH;/s", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Cli/SiteFiles.php'), $found);
    $script = (string) ($found[1] ?? '');

    // A website: nobody's when we are root, ours otherwise. /tmp itself is not root-only.
    $site = static function (Harness $h) use ($root): string {
        $dir = $h->tempDir('wgl-site');
        chmod($dir, 0755);
        mkdir($dir . '/site/wp-content', 0755, true);
        file_put_contents($dir . '/site/wp-config.php', 'old');
        chmod($dir . '/site/wp-config.php', 0640);

        if ($root) {
            foreach (['/site', '/site/wp-content', '/site/wp-config.php'] as $path) {
                chown($dir . $path, 'nobody');
                chgrp($dir . $path, (int) posix_getpwnam('nobody')['gid']);
            }
        }

        return $dir;
    };

    $h->run('a file is replaced with its mode kept, and a missing one is made with its folder', function (Harness $h) use ($site): void {
        $dir = $site($h) . '/site';
        $files = new SiteFiles('nobody');

        $h->assertSame('old', $files->read($dir . '/wp-config.php'));
        $h->assertTrue($files->write($dir . '/wp-config.php', 'new'));
        $h->assertSame('new', (string) file_get_contents($dir . '/wp-config.php'));
        clearstatcache();
        $h->assertSame(0640, fileperms($dir . '/wp-config.php') & 0777);

        chmod($dir . '/wp-config.php', 0440);
        $h->assertTrue($files->write($dir . '/wp-config.php', 'newer'), 'Many guides make wp-config.php read-only.');
        clearstatcache();
        $h->assertSame(0440, fileperms($dir . '/wp-config.php') & 0777);
        $h->assertSame('newer', (string) file_get_contents($dir . '/wp-config.php'));

        $h->assertTrue($files->write($dir . '/wp-content/mu-plugins/a.php', 'plugin'));
        $h->assertSame('plugin', (string) file_get_contents($dir . '/wp-content/mu-plugins/a.php'));
        $h->assertSame(['wp-config.php', 'wp-content'], array_values(array_diff((array) scandir($dir), ['.', '..'])), 'No half-made file is left.');
        $h->assertNull($files->read($dir . '/none.php'));
    });

    $h->run('half a file is never put in place', function (Harness $h) use ($site, $script): void {
        $dir = $site($h) . '/site';
        $sh = new ReflectionMethod(SiteFiles::class, 'sh');

        // The script is told to expect one byte more than arrives.
        $short = str_replace('-eq "$2"', '-eq "$(($2 + 1))"', $script);
        $h->assertNotSame($script, $short);
        $h->assertNull($sh->invoke(new SiteFiles('nobody'), $dir . '/wp-config.php', $short, 'new'));
        $h->assertSame('old', (string) file_get_contents($dir . '/wp-config.php'));
        $h->assertSame(['wp-config.php', 'wp-content'], array_values(array_diff((array) scandir($dir), ['.', '..'])));
    });

    $h->run('a write stopped half way puts the old file back, with its mode', function (Harness $h) use ($site, $script, $root): void {
        // A folder the site's user cannot write, so the file has to be written in place.
        $dir = $site($h) . '/site';
        chmod($dir . '/wp-config.php', 0440);
        $root ? chown($dir, 'root') : chmod($dir, 0555);
        $stopped = str_replace('cat "$n" > "$f" && half=', 'echo ha > "$f"; kill -TERM $$; half=', $script);
        $h->assertNotSame($script, $stopped);

        try {
            $sh = new ReflectionMethod(SiteFiles::class, 'sh');
            $h->assertNull($sh->invoke(new SiteFiles('nobody'), $dir . '/wp-config.php', $stopped, 'new'));
            clearstatcache();
            $h->assertSame('old', (string) file_get_contents($dir . '/wp-config.php'));
            $h->assertSame(0440, fileperms($dir . '/wp-config.php') & 0777);
            $h->assertTrue((new SiteFiles('nobody'))->write($dir . '/wp-config.php', 'new'));
            $h->assertSame('new', (string) file_get_contents($dir . '/wp-config.php'));
        } finally {
            chmod($dir, 0755);
        }
    });

    $h->run('a write that can be neither finished nor undone keeps the old content and says where', function (Harness $h) use ($site, $script, $root): void {
        $dir = $site($h) . '/site';
        $old = str_repeat('old ', 2000);
        file_put_contents($dir . '/wp-config.php', $old);
        $root ? chown($dir, 'root') : chmod($dir, 0555);

        // From the first byte written on, no file may be longer than a block: as on a full disk.
        $full = str_replace('half=1', 'half=1; ulimit -f 1', $script);
        $h->assertNotSame($script, $full);
        $said = '';

        try {
            $sh = new ReflectionMethod(SiteFiles::class, 'sh');
            $h->assertNull($sh->invokeArgs(new SiteFiles('nobody'), [$dir . '/wp-config.php', $full, str_repeat('new ', 3000), &$said]));
            $copy = trim((string) $said);
            $h->assertNotSame($old, (string) file_get_contents($dir . '/wp-config.php'), 'The file is broken, or this proves nothing.');
            $h->assertTrue($copy !== '' && is_file($copy), 'The only good copy is still there.');
            $h->assertSame($old, (string) file_get_contents($copy));
            $h->assertSame(0600, fileperms($copy) & 0777);
            unlink($copy);
        } finally {
            chmod($dir, 0755);
        }
    });

    $h->run('WordPress never loads a half-made plugin; a server never sends a half-made wp-config.php', function (Harness $h) use ($site, $script): void {
        $dir = $site($h) . '/site';
        $sh = new ReflectionMethod(SiteFiles::class, 'sh');
        $names = str_replace('cat "$n" > "$t"', 'basename "$t"; cat "$n" > "$t"', $script);

        $h->assertContains('.php', (string) $sh->invoke(new SiteFiles('nobody'), $dir . '/wp-config.php', $names, 'new'));
        $made = (string) $sh->invoke(new SiteFiles('nobody'), $dir . '/wp-content/mu-plugins/a.php', $names, 'new');
        $h->assertContains('.wgl-', $made);
        $h->assertNotContains('.php', $made);
    });

    $h->run('the website folder itself, and an ordinary folder in it, are its own whoever owns them', function (Harness $h) use ($site): void {
        $dir = (string) realpath($site($h) . '/site');
        mkdir($dir . '/.well-known');

        $h->assertSame($dir, SiteFiles::contentFolder($dir, '.', ''), 'A plain PHP site is its whole folder.');
        $h->assertSame($dir . '/wp-content', SiteFiles::contentFolder($dir . '/', './wp-content/', ''));
        $h->assertSame($dir . '/.well-known', SiteFiles::contentFolder($dir, '.well-known', ''));
        $h->assertNull(SiteFiles::contentFolder($dir, 'none', ''));
    });

    $h->run('a link is never written through', function (Harness $h) use ($site): void {
        $dir = $site($h);
        file_put_contents($dir . '/victim', 'keep');
        chmod($dir . '/victim', 0666);
        unlink($dir . '/site/wp-config.php');
        symlink($dir . '/victim', $dir . '/site/wp-config.php');

        $h->assertFalse((new SiteFiles('nobody'))->write($dir . '/site/wp-config.php', 'new'));
        $h->assertSame('keep', (string) file_get_contents($dir . '/victim'));
    });

    $h->run('old copies are moved out; a planted link goes, and what it points at stays', function (Harness $h) use ($site): void {
        $dir = $site($h);
        mkdir($dir . '/kept', 0700);
        mkdir($dir . '/etc', 0755);
        file_put_contents($dir . '/kept/wp-config.php.bak-wgl-1', 'a kept copy');
        file_put_contents($dir . '/site/wp-config.php.bak-wgl-1', 'DB_PASSWORD');
        file_put_contents($dir . '/site/wp-config.php.bak', 'the owner\'s own');
        symlink($dir . '/etc', $dir . '/site/wp-config.php.bak-wgl-2');
        symlink('/dev/zero', $dir . '/site/wp-config.php.bak-wgl-3');
        mkdir($dir . '/site/wp-config.php.bak-wgl-4');

        $result = (new SiteFiles('nobody'))->moveCopiesOut($dir . '/site', $dir . '/kept');

        $h->assertSame([$dir . '/site/wp-config.php.bak-wgl-1'], $result['moved']);
        $h->assertSame([$dir . '/site/wp-config.php.bak-wgl-4'], $result['left'], 'A folder is named, and stops nothing.');
        $h->assertSame('a kept copy', (string) file_get_contents($dir . '/kept/wp-config.php.bak-wgl-1'), 'A planted name never replaces a kept copy.');
        $h->assertSame('DB_PASSWORD', (string) file_get_contents($dir . '/kept/wp-config.php.bak-wgl-1-2'));
        $h->assertSame(0600, fileperms($dir . '/kept/wp-config.php.bak-wgl-1-2') & 0777);
        $h->assertSame(0755, fileperms($dir . '/etc') & 0777, 'Setup runs as root: 0600 here would lock the server out of its own settings.');
        $h->assertTrue(is_file($dir . '/site/wp-config.php.bak'), 'Only copies we made are ours to move.');
        $h->assertFalse(is_link($dir . '/site/wp-config.php.bak-wgl-2'));
    });

    $h->run('sharing the whole site never opens git\'s folder to the group', function (Harness $h) use ($site): void {
        $dir = (string) realpath($site($h));
        mkdir($dir . '/site/.git', 0700);
        file_put_contents($dir . '/site/.git/config', 'x');
        chmod($dir . '/site/.git/config', 0600);

        // Plain PHP: the content folder is the site itself.
        $h->assertSame([], SiteFiles::shareWithGroup($dir . '/site'));
        clearstatcache();
        $h->assertSame(['700', '600'], array_map(static fn (string $path): string => decoct((int) fileperms($dir . $path) & 07777), ['/site/.git', '/site/.git/config']));
    });

    $h->run('the content group may write every file and folder, and nothing a link leads to', function (Harness $h) use ($site): void {
        $dir = (string) realpath($site($h));
        $content = $dir . '/site/wp-content';
        mkdir($content . '/themes/one', 0700, true);
        mkdir($dir . '/out', 0700);

        foreach (['/site/wp-content/themes/one/a.css' => 0644, '/site/wp-content/run.sh' => 0744, '/out/theirs' => 0600] as $file => $mode) {
            file_put_contents($dir . $file, 'x');
            chmod($dir . $file, $mode);
        }

        symlink($dir . '/out', $content . '/folder-link');
        symlink($dir . '/out/theirs', $content . '/file-link');
        posix_mkfifo($content . '/pipe', 0600);

        $h->assertSame([], SiteFiles::shareWithGroup($content));
        clearstatcache();
        $mode = static fn (string $path): string => decoct((int) fileperms($dir . $path) & 07777);
        $h->assertSame(['2775', '2770', '2770', '664', '774'], array_map($mode, ['/site/wp-content', '/site/wp-content/themes', '/site/wp-content/themes/one', '/site/wp-content/themes/one/a.css', '/site/wp-content/run.sh']));
        $h->assertSame(['700', '600'], array_map($mode, ['/out', '/out/theirs']));
        $h->assertSame([$content . '/folder-link'], SiteFiles::shareWithGroup($content . '/folder-link'));

        // A name read from the folder, then swapped for a link before it is changed.
        rename($content . '/themes/one', $content . '/themes/away');
        symlink($dir . '/out', $content . '/themes/one');
        $one = new ReflectionMethod(SiteFiles::class, 'shareOne');

        foreach (['/themes/one', '/themes/one/theirs', '/file-link'] as $path) {
            $h->assertFalse($one->invoke(null, $content . $path), $path);
        }

        clearstatcache();
        $h->assertSame(['700', '600'], array_map($mode, ['/out', '/out/theirs']));
    });

    $h->run('without Linux\'s tools nothing is written in the website', function (Harness $h) use ($site): void {
        $dir = $site($h);
        $files = new SiteFiles('nobody');
        $h->assertFalse($files->write($dir . '/site/wp-config.php', 'new', 'Darwin'));
        $h->assertSame('old', (string) file_get_contents($dir . '/site/wp-config.php'));

        mkdir($dir . '/theirs');
        file_put_contents($dir . '/theirs/a.php', 'keep');
        symlink($dir . '/theirs/a.php', $dir . '/site/a.php');
        symlink($dir . '/theirs', $dir . '/site/linked');
        $h->assertFalse($files->write($dir . '/site/a.php', 'new', 'Darwin'));
        $h->assertFalse($files->write($dir . '/site/linked/a.php', 'new', 'Darwin'), 'A linked folder above the file.');
        $h->assertSame('keep', (string) file_get_contents($dir . '/theirs/a.php'));
    });

    if (!$root) {
        return;
    }

    $h->run('as root: a shared folder goes back exactly, and nothing else is given away', function (Harness $h) use ($site): void {
        $dir = $site($h);
        $content = $dir . '/site/wp-content';
        $nobody = posix_getpwnam('nobody');
        $web = posix_getgrnam('www-data') ?: posix_getgrnam('daemon');
        $shared = posix_getgrnam('games');
        $agent = posix_getpwnam('games');
        $make = static function (string $path, int $mode, int $gid, bool $folder = false) use ($content, $nobody): void {
            $folder ? mkdir($content . $path) : file_put_contents($content . $path, 'x');
            chown($content . $path, $nobody['uid']);
            chgrp($content . $path, $gid);
            chmod($content . $path, $mode);
        };
        $make('/up', 02750, $web['gid'], true);
        $make('/up/a.jpg', 0640, $web['gid']);
        $make('/private.php', 0600, $nobody['gid']);
        $make('/run.sh', 0755, $nobody['gid']);
        $make("/caf\xe9.css", 0600, $nobody['gid']); // from an old Windows upload: not UTF-8, and private
        symlink('/etc/hostname', $content . '/link');
        lchown($content . '/link', $nobody['uid']);
        lchgrp($content . '/link', $web['gid']);
        $look = static function () use ($content): string {
            clearstatcache();
            exec('find ' . escapeshellarg($content) . " -printf '%P %m %u %g %y\\n' | sort", $out);

            return implode("\n", $out);
        };
        $was = json_decode((string) json_encode(SiteFiles::survey($content), JSON_THROW_ON_ERROR), true);
        $before = $look();
        $outside = [fileperms('/etc/hostname'), filegroup('/etc/hostname')];

        exec('chgrp -R games ' . escapeshellarg($content));
        $h->assertSame([], SiteFiles::shareWithGroup($content));
        $h->assertTrue($before !== $look(), 'It was shared.');

        // Published since, by the service. And one the owner has taken back since.
        file_put_contents($content . '/new.css', 'x');
        chown($content . '/new.css', $agent['uid']);
        chgrp($content . '/new.css', $shared['gid']);
        chmod($content . '/new.css', 0664);
        chgrp($content . '/run.sh', $web['gid']);

        $h->assertSame([], SiteFiles::giveBack($content, $was, $nobody['gid'], $shared['gid'], $agent['uid'], $nobody['uid']));
        clearstatcache();
        $h->assertSame([$nobody['uid'], $nobody['gid'], '644'], [fileowner($content . '/new.css'), filegroup($content . '/new.css'), decoct(fileperms($content . '/new.css') & 07777)]);
        $h->assertSame([$web['gid'], '775'], [filegroup($content . '/run.sh'), decoct(fileperms($content . '/run.sh') & 07777)], 'What its owner changed since is left alone.');
        unlink($content . '/new.css');
        chgrp($content . '/run.sh', $nobody['gid']);
        chmod($content . '/run.sh', 0755);
        $h->assertSame($before, $look());
        $h->assertSame($outside, [fileperms('/etc/hostname'), filegroup('/etc/hostname')]);
    });

    $h->run('as root: a file the website\'s user may not write is left whole, with nothing to put back', function (Harness $h) use ($site): void {
        $dir = $site($h) . '/site';
        chown($dir . '/wp-config.php', 'root');
        chmod($dir . '/wp-config.php', 0644);
        $files = new SiteFiles('nobody');

        $h->assertFalse($files->write($dir . '/wp-config.php', 'new'));
        $h->assertSame('old', (string) file_get_contents($dir . '/wp-config.php'));
        $h->assertSame('', $files->putBack, 'The file is not damaged, so nobody is told it is.');
    });

    $h->run('as root: what cannot be opened to the group is named', function (Harness $h) use ($site): void {
        $content = (string) realpath($site($h) . '/site/wp-content');
        mkdir($content . '/in');
        file_put_contents($content . '/in/fixed.php', 'x');
        exec('chattr +i ' . escapeshellarg($content . '/in/fixed.php') . ' 2>/dev/null', $out, $code);

        if ($code !== 0) {
            return; // A disk without that attribute.
        }

        try {
            $h->assertSame([$content . '/in/fixed.php'], SiteFiles::shareWithGroup($content));
        } finally {
            exec('chattr -i ' . escapeshellarg($content . '/in/fixed.php'));
        }
    });

    $h->run('as root: on a full disk the owner gets the command that puts the old content back', function (Harness $h) use ($site): void {
        $dir = $site($h);
        mkdir($dir . '/full', 0755);
        exec('mount -t tmpfs -o size=64k,mode=0755 tmpfs ' . escapeshellarg($dir . '/full') . ' 2>/dev/null', $out, $code);

        if ($code !== 0) {
            return; // A container that may not mount.
        }

        try {
            // Empty blocks take no room until they are written, so putting them back needs some.
            $path = $dir . '/full/wp-config.php';
            $file = fopen($path, 'w');
            ftruncate($file, 20000);
            fclose($file);
            chown($path, 'nobody');
            chmod($path, 0440); // Read-only, as many guides say: the command must work even so.
            exec('cat /dev/zero > ' . escapeshellarg($dir . '/full/filler') . ' 2>/dev/null');

            $files = new SiteFiles('nobody');
            $h->assertFalse($files->write($path, str_repeat('new', 9000)));
            $h->assertSame(1, preg_match("#^sudo -u nobody cp (/tmp/tmp\\.\\w+) '" . preg_quote($path, '#') . "'$#D", $files->putBack, $copy), 'Never as root: ' . $files->putBack);
            unlink($dir . '/full/filler');
            exec($files->putBack, $out, $code);
            $h->assertSame(0, $code);
            $h->assertSame(str_repeat("\0", 20000), (string) file_get_contents($path));
            unlink($copy[1]);

            $h->assertTrue($files->write($path, 'new'));
            $h->assertSame('', $files->putBack, 'Only the last write counts.');
        } finally {
            exec('umount ' . escapeshellarg($dir . '/full'));
        }
    });

    $h->run('as root: a file only root may read is not read or replaced for the website', function (Harness $h) use ($site): void {
        $dir = $site($h);
        file_put_contents($dir . '/neighbour.php', 'their DB_PASSWORD');
        chmod($dir . '/neighbour.php', 0600);
        unlink($dir . '/site/wp-config.php');
        symlink($dir . '/neighbour.php', $dir . '/site/wp-config.php');

        foreach (['nobody', '', 'root', 'no-such-user'] as $user) {
            $files = new SiteFiles($user);
            $h->assertNull($files->read($dir . '/site/wp-config.php'), 'user "' . $user . '"');
            $h->assertFalse($files->write($dir . '/site/wp-config.php', 'new'));
        }

        foreach (['', 'root', 'no-such-user'] as $user) {
            $h->assertFalse((new SiteFiles($user))->write($dir . '/site/wp-content/a.php', 'x'), 'Never as root where others can write.');
        }

        $h->assertSame('their DB_PASSWORD', (string) file_get_contents($dir . '/neighbour.php'));
    });

    $h->run('as root: a content folder swapped for a link to somebody else\'s is left alone', function (Harness $h) use ($site): void {
        $dir = (string) realpath($site($h));
        rmdir($dir . '/site/wp-content');

        foreach (['root' => null, 'daemon' => null, 'nobody' => $dir . '/theirs-nobody'] as $owner => $expected) {
            mkdir($dir . '/theirs-' . $owner);
            chown($dir . '/theirs-' . $owner, $owner);
            symlink($dir . '/theirs-' . $owner, $dir . '/site/wp-content');
            clearstatcache();

            $h->assertSame($expected, SiteFiles::contentFolder($dir . '/site', 'wp-content', 'nobody'), $owner);
            $h->assertNull(SiteFiles::contentFolder($dir . '/site', 'wp-content', ''), 'No site user to compare with: ' . $owner);
            unlink($dir . '/site/wp-content');
        }
    });

    $h->run('as root: a file the website owns in a folder root made is still updated', function (Harness $h) use ($site): void {
        // What earlier versions left behind: mu-plugins made by root, only the plugin given away.
        $dir = $site($h) . '/site/wp-content';
        mkdir($dir . '/mu-plugins', 0755);
        file_put_contents($dir . '/mu-plugins/a.php', 'old and longer');
        chown($dir . '/mu-plugins/a.php', 'nobody');

        $h->assertTrue((new SiteFiles('nobody'))->write($dir . '/mu-plugins/a.php', 'new'));
        $h->assertSame('new', (string) file_get_contents($dir . '/mu-plugins/a.php'));
    });

    $h->run('as root: a folder swapped for a link to one of root\'s own gets nothing written in it', function (Harness $h) use ($site): void {
        $target = '/etc/wgl-test-' . bin2hex(random_bytes(4));
        mkdir($target, 0755);

        try {
            foreach (['/site/wp-content/mu-plugins' => '/a.php', '/site/wp-content' => '/mu-plugins/a.php', '/site' => '/wp-config.php'] as $folder => $file) {
                $dir = $site($h);

                if (is_dir($dir . $folder)) {
                    rename($dir . $folder, $dir . $folder . '-away');
                }

                symlink($target, $dir . $folder);

                foreach (['nobody', ''] as $user) {
                    $h->assertFalse((new SiteFiles($user))->write($dir . $folder . $file, 'the website\'s'), $folder);
                }

                $h->assertSame(['.', '..'], (array) scandir($target), 'The website made the link, so root must not follow it: ' . $folder);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($target));
        }
    });

    $h->run('as root: the website\'s user is not handed root\'s environment', function (Harness $h) use ($site): void {
        $dir = $site($h);
        putenv('WGL_TEST_TOKEN=secret');

        try {
            $sh = new ReflectionMethod(SiteFiles::class, 'sh');
            $h->assertNotContains('WGL_TEST_TOKEN', (string) $sh->invoke(new SiteFiles('nobody'), $dir . '/site/wp-config.php', 'env'));
        } finally {
            putenv('WGL_TEST_TOKEN');
        }
    });

    $h->run('as root: only a folder nobody else can change counts as root\'s own', function (Harness $h) use ($site): void {
        $h->assertTrue(SiteFiles::rootOnly('/etc'));
        $h->assertFalse(SiteFiles::rootOnly('/tmp'));
        $h->assertFalse(SiteFiles::rootOnly($site($h) . '/site/wp-content'));

        $dir = '/etc/wgl-test-' . bin2hex(random_bytes(4));
        mkdir($dir, 0755);

        try {
            file_put_contents($dir . '/wp-config.php', 'old');
            chown($dir . '/wp-config.php', 'nobody');
            $files = new SiteFiles('');
            $h->assertTrue($files->write($dir . '/wp-config.php', 'new'));
            clearstatcache();
            $h->assertSame(posix_getpwnam('nobody')['uid'], fileowner($dir . '/wp-config.php'), 'It keeps its owner.');
            $h->assertSame('new', $files->read($dir . '/wp-config.php'));
        } finally {
            @unlink($dir . '/wp-config.php');
            @rmdir($dir);
        }
    });
};
