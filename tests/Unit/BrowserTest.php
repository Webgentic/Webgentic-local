<?php

declare(strict_types=1);

use Webgentic\Local\Browser\Browser;
use Webgentic\Local\Browser\Installation;
use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Tests\Harness;

/**
 * The browser that looks at the site's pages, with a stand-in for the process: no Node, no
 * Chrome and no network. What matters here is who it runs as, what it is given, and that
 * nothing it says is taken on trust.
 */

return static function (Harness $h): void {
    $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=') . "\xFF\xD9";

    // An install folder as `wgl browser:install` leaves it, and a stand-in for node.
    $bed = static function (Harness $h, array $options = []): array {
        $options += ['installed' => '1.66.1', 'shell' => true, 'node' => true, 'version' => 'v22.1.0', 'rule' => 'yes', 'mode' => 'say',
            'lines' => [], 'windows' => false, 'uid' => 990, 'site_user' => 'www-data', 'instance' => '', 'trusted' => true, 'browser' => []];
        $dir = $h->tempDir('wgl-browser');
        $folder = $dir . '/browser';
        $h->writeFile($folder . '/look.mjs', '// stand-in');
        $h->writeFile($folder . '/package.json', '{"dependencies":{"playwright-core":"1.66.1"}}');
        $h->writeFile($folder . '/package-lock.json', '{"packages":{"node_modules/playwright-core":{"engines":{"node":">=20"}}}}');

        if ($options['installed'] !== '') {
            $h->writeFile($folder . '/node_modules/playwright-core/package.json', '{"version":"' . $options['installed'] . '"}');
            $h->writeFile($folder . '/node_modules/playwright-core/browsers.json', '{"browsers":[{"name":"chromium-headless-shell","revision":"7","browserVersion":"161.0"}]}');
        }

        if ($options['shell']) {
            $h->writeFile($folder . '/browsers/chromium_headless_shell-7/INSTALLATION_COMPLETE', '');
        }

        $node = $dir . '/node';

        if ($options['node']) {
            $h->writeFile($node, '');
        }

        $h->writeFile($dir . '/stand-in.php', <<<'PHP'
            <?php
            [, $mode, $dir] = $argv;
            if ($mode === 'version') { echo file_get_contents("$dir/version"); exit(0); }
            if ($mode === 'yes') { exit(0); }
            if ($mode === 'no') { fwrite(STDERR, "sudo: a password is required\n"); exit(1); }
            file_put_contents("$dir/job.json", fgets(STDIN));
            foreach (json_decode(file_get_contents("$dir/lines.json"), true) as $line) { echo is_string($line) ? $line : json_encode($line), "\n"; }
            fflush(STDOUT);
            if ($mode === 'hang') { sleep(30); }
            if ($mode === 'left') { stream_get_contents(STDIN); }
            PHP);
        $h->writeFile($dir . '/version', $options['version'] . "\n");
        $h->writeFile($dir . '/lines.json', (string) json_encode($options['lines']));

        $seen = new ArrayObject();
        $start = static function (array $argv, array $env) use ($dir, $options, $seen): array {
            $seen[] = ['argv' => $argv, 'env' => $env, 'home' => is_dir((string) ($env['HOME'] ?? ''))];
            $mode = in_array('--version', $argv, true) ? 'version' : (in_array('-l', $argv, true) ? $options['rule'] : $options['mode']);
            $out = $dir . '/out-' . count($seen);
            $process = proc_open([PHP_BINARY, $dir . '/stand-in.php', $mode, $dir], [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out . '.err', 'w']], $pipes);

            return [$process, [0 => $pipes[0], 1 => fopen($out, 'rb'), 2 => fopen($out . '.err', 'rb')]];
        };

        $config = new Config(array_replace_recursive(Config::defaults(), [
            'site_user' => $options['site_user'], 'instance' => $options['instance'], 'browser' => ['node' => $node] + $options['browser'],
        ]));
        $browser = new Browser($config, $start, [
            'windows' => $options['windows'], 'uid' => $options['uid'], 'folder' => $folder,
            // Whether only root can change a path: these files have no owners to read on Windows.
            'trusted' => static fn (string $path): bool => $options['trusted'],
        ]);

        return ['browser' => $browser, 'seen' => $seen, 'dir' => $dir, 'folder' => $folder, 'node' => $node, 'config' => $config];
    };

    $job = ['site' => 'https://example.com', 'pages' => [['id' => 'home', 'url' => 'https://www.example.com/', 'views' => ['desktop', 'phone'], 'full' => true]]];

    $h->run('ready when the program, the library, Chrome and the sudo rule are all there', function (Harness $h) use ($bed): void {
        $state = $bed($h)['browser']->state();

        $h->assertTrue($state['ready'], $state['why']);
        $h->assertSame(['', ''], [$state['why'], $state['command']]);
        $h->assertSame('Chromium 161.0, Playwright 1.66.1', $state['version']);
    });

    $h->run('each thing that is missing is said, with what to run', function (Harness $h) use ($bed): void {
        foreach (
            [
            'site_user' => ['site_user' => ''],
            'not an ordinary user' => ['site_user' => 'root'],
            'Node.js is not on this server' => ['node' => false],
            'not installed' => ['installed' => ''],
            'another version' => ['installed' => '1.50.0'],
            'Chrome is not downloaded' => ['shell' => false],
            'too old' => ['version' => 'v18.19.1'],
            'sudo rule' => ['rule' => 'no'],
            ] as $said => $options
        ) {
            $state = $bed($h, $options)['browser']->state();

            $h->assertFalse($state['ready'], $said);
            $h->assertContains($said, $state['why']);
            $h->assertContains('php ', $state['command'], $said);
            $h->assertContains('browser:install', $state['command'], $said);
        }

        $h->assertContains('--instance shop', $bed($h, ['instance' => 'shop', 'shell' => false])['browser']->state()['command']);
    });

    $h->run('on a server it runs as the website\'s user, with a closed environment and a home that is removed', function (Harness $h) use ($bed, $job): void {
        $s = $bed($h);
        $s['browser']->look($job, $h->tempDir());
        $run = $s['seen'][count($s['seen']) - 1];

        $h->assertSame(['sudo', '-n', '-u', 'www-data', '--', $s['node'], $s['folder'] . '/look.mjs'], $run['argv']);
        $h->assertSame(['PATH', 'LANG', 'HOME', 'PLAYWRIGHT_BROWSERS_PATH'], array_keys($run['env']));
        $h->assertSame($s['folder'] . '/browsers', $run['env']['PLAYWRIGHT_BROWSERS_PATH']);
        $h->assertTrue($run['home'], 'The home is there while it runs.');
        $h->assertFalse(is_dir($run['env']['HOME']), 'And gone afterwards.');

        $sent = json_decode((string) file_get_contents($s['dir'] . '/job.json'), true);
        $h->assertSame(145, $sent['seconds'], 'It is told to stop before it would be stopped.');
        $h->assertSame('home', $sent['pages'][0]['id']);
    });

    $h->run('as root it still runs as the website\'s user, never as root', function (Harness $h) use ($bed, $job): void {
        $s = $bed($h, ['uid' => 0]);
        $s['browser']->look($job, $h->tempDir());

        $h->assertTrue(count($s['seen']) >= 3, 'The version, the rule and the look.');

        foreach ($s['seen'] as $run) {
            // Asking sudo for its rules starts nothing; a program is started away from root's terminal.
            $h->assertSame(in_array('-l', $run['argv'], true) ? ['sudo', '-n'] : ['setsid', '-w', 'sudo', '-n'], array_slice($run['argv'], 0, in_array('-l', $run['argv'], true) ? 2 : 4), implode(' ', $run['argv']));
            $h->assertContains('www-data', implode(' ', $run['argv']));
        }

        $none = $bed($h, ['uid' => 0, 'site_user' => '']);
        $result = $none['browser']->look($job, $h->tempDir());
        $h->assertCount(0, $none['seen']->getArrayCopy(), 'With no user to run as, nothing is started.');
        $h->assertContains('site_user', $result['error']);
        $h->assertSame(false, $result['pages'][0]['ok']);
    });

    $h->run('on a development machine it runs as the person at it', function (Harness $h) use ($bed, $job): void {
        $s = $bed($h, ['windows' => true, 'site_user' => '']);
        $s['browser']->look($job, $h->tempDir());

        $h->assertSame([$s['node'], $s['folder'] . '/look.mjs'], $s['seen'][count($s['seen']) - 1]['argv']);
    });

    $h->run('a job that is not this website, or has a name of the wrong shape, starts nothing', function (Harness $h) use ($bed, $job): void {
        $s = $bed($h);

        foreach (
            [
            ['id' => '../home'], ['id' => 'Home'], ['url' => 'https://elsewhere.test/'], ['url' => 'file:///etc/passwd'],
            ['url' => 'https://example.com:8443/'], ['views' => ['tablet']], ['views' => []],
            ['cookies' => [['name' => 'a b', 'value' => 'x']]], ['serve' => ['https://elsewhere.test/a.css' => ['type' => 'text/css', 'base64' => 'YQ==']]],
            ] as $wrong
        ) {
            $bad = ['site' => $job['site'], 'pages' => [array_replace($job['pages'][0], $wrong)]];
            $result = $s['browser']->look($bad, $h->tempDir());

            $h->assertNotSame('', $result['error'], (string) json_encode($wrong));
            $h->assertSame([], $result['pages']);
        }

        $h->assertCount(0, $s['seen']->getArrayCopy());
    });

    $h->run('what the browser says is checked before any of it is kept', function (Harness $h) use ($bed, $job, $jpeg): void {
        $shot = static fn (string $page, string $view, string $bytes, bool $full = false): array => ['kind' => 'shot', 'page' => $page, 'view' => $view, 'full' => $full, 'data' => base64_encode($bytes)];
        $s = $bed($h, ['lines' => [
            'not json at all',
            ['kind' => 'open', 'page' => 'home', 'view' => 'desktop'],
            $shot('home', 'desktop', $jpeg),
            $shot('home', 'desktop', $jpeg, true),
            $shot('other', 'desktop', $jpeg),
            $shot('../../home', 'desktop', $jpeg),
            $shot('home', 'tablet', $jpeg),
            $shot('home', 'phone', '<?php echo 1;'),
            $shot('home', 'phone', substr($jpeg, 0, -2) . str_repeat("\0", 3 * 1048576) . "\xFF\xD9", true),
            ['kind' => 'facts', 'page' => 'home', 'view' => 'desktop', 'facts' => ['title' => 'Home', 'status' => 200]],
            ['kind' => 'facts', 'page' => 'home', 'view' => 'phone', 'facts' => ['text' => str_repeat('a', 401 * 1024)]],
            ['kind' => 'page', 'page' => 'home', 'view' => 'desktop', 'ok' => true, 'error' => ''],
            ['kind' => 'page', 'page' => 'other', 'view' => 'desktop', 'ok' => true, 'error' => ''],
        ]]);
        $folder = $h->tempDir();
        $h->writeFile($folder . '/home-phone.json', '{"title":"from last time"}');
        $events = [];
        $result = $s['browser']->look($job, $folder, static function (array $event) use (&$events): void {
            $events[] = $event;
        });

        $files = array_values(array_diff((array) scandir($folder), ['.', '..']));
        $h->assertSame(['home-desktop-full.jpg', 'home-desktop.jpg', 'home-desktop.json'], $files);
        $h->assertSame([
            ['kind' => 'open', 'page' => 'home', 'view' => 'desktop'],
            ['kind' => 'shot', 'page' => 'home', 'view' => 'desktop', 'name' => 'home-desktop.jpg'],
            ['kind' => 'shot', 'page' => 'home', 'view' => 'desktop', 'name' => 'home-desktop-full.jpg'],
            ['kind' => 'page', 'page' => 'home', 'view' => 'desktop', 'ok' => true, 'error' => ''],
        ], $events);
        $h->assertCount(2, $result['pages']);
        [$desktop, $phone] = $result['pages'];
        $h->assertSame([true, ['home-desktop.jpg', 'home-desktop-full.jpg'], 'Home'], [$desktop['ok'], $desktop['pictures'], $desktop['facts']['title']]);
        $h->assertSame([false, [], []], [$phone['ok'], $phone['pictures'], $phone['facts']]);
        $h->assertContains('stopped before', $phone['error']);
    });

    $h->run('one that takes too long is stopped, and what had arrived is kept', function (Harness $h) use ($bed, $job, $jpeg): void {
        $s = $bed($h, ['mode' => 'hang', 'lines' => [['kind' => 'shot', 'page' => 'home', 'view' => 'desktop', 'full' => false, 'data' => base64_encode($jpeg)]]]);
        $s['browser']->state();
        $folder = $h->tempDir();
        $from = microtime(true);
        $result = $s['browser']->look($job, $folder, null, 2);

        $h->assertTrue(microtime(true) - $from < 15, 'It was not waited for.');
        $h->assertContains('in time', $result['error']);
        $h->assertSame(['home-desktop.jpg'], $result['pages'][0]['pictures']);
    });

    $h->run('it ends when the one who waited for it does not any more', function (Harness $h) use ($bed, $job): void {
        $s = $bed($h, ['mode' => 'left', 'lines' => [['kind' => 'open', 'page' => 'home', 'view' => 'desktop']]]);
        $h->assertThrows(static fn () => $s['browser']->look($job, $h->tempDir(), static fn () => throw new RuntimeException('It was stopped.')), 'It was stopped.');
        $h->assertFalse(is_dir($s['seen'][count($s['seen']) - 1]['env']['HOME']), 'Its home is gone too.');

        // The real script: the pipe closes, and so does Chrome.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/browser/look.mjs');
        $h->assertContains("process.stdin.on('end', () => (read ? left() : take()))", $source);
        $h->assertContains('process.stdin.destroy();', $source, 'And it ends by itself while the pipe is open.');
    });

    $h->run('no name in the script stands for two things, and no request of a public website goes unasked', function (Harness $h): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/browser/look.mjs');
        preg_match_all('/^(?:async )?function (\w+)\(/m', $source, $made);
        $h->assertTrue(count($made[1]) > 10);

        // A const of the same name further down hides the function, and the browser stops with an error.
        foreach ($made[1] as $name) {
            $h->assertSame(0, preg_match('/\b(?:const|let|var) ' . $name . '\b/', $source), $name);
        }

        // One gate for every website, frame and socket, told to Chrome where it starts, with no way round it for this computer or over UDP.
        $h->assertContains("  options.proxy = { server: 'http://127.0.0.1:' + await startGate(site), bypass: '<-loopback>' };", $source);
        $h->assertContains("'--disable-quic', '--force-webrtc-ip-handling-policy=disable_non_proxied_udp'", $source);
        $h->assertSame(1, substr_count($source, 'chromium.launch({ ...options'), 'And Chrome is started with it.');
        $h->assertSame(1, substr_count($source, 'chromiumSandbox: sandbox'), 'Chrome starts in one place, with its sandbox unless the job says otherwise.');
    });

    $h->run('Chrome goes without its own sandbox only when the owner says so', function (Harness $h) use ($bed, $job): void {
        foreach ([[[], false], [['without_sandbox' => 'yes'], false], [['without_sandbox' => true], true]] as [$set, $told]) {
            $s = $bed($h, ['browser' => $set]);
            $s['browser']->look($job, $h->tempDir());
            $sent = json_decode((string) file_get_contents($s['dir'] . '/job.json'), true);
            $h->assertSame($told, ($sent['sandbox'] ?? true) === false);
        }

        $h->assertContains('without_sandbox', implode(' ', Installation::librariesHelp('Chrome was not started: this system does not allow its sandbox to this user.')));
    });

    $h->run('the service\'s own users are never the one it runs as', function (Harness $h) use ($bed): void {
        foreach (['wgl-agent', 'wgl-web', 'wgl-shop-agent', 'wgl-shop-web'] as $user) {
            $s = $bed($h, ['site_user' => $user]);
            $h->assertContains('not an ordinary user', $s['browser']->state()['why'], $user);
            $h->assertCount(0, $s['seen']->getArrayCopy(), $user);
            $h->assertNull(Installer::browserSudoLine($user, '/usr/bin/node', '/opt/w/browser/look.mjs', 'wgl-agent'), $user);
        }
    });

    $h->run('root runs nothing that somebody else could change, and only a program called node', function (Harness $h) use ($bed): void {
        $s = $bed($h, ['uid' => 0, 'trusted' => false]);
        $h->assertContains('other than root', $s['browser']->state()['why']);
        $h->assertCount(0, $s['seen']->getArrayCopy());

        $h->writeFile($s['dir'] . '/sh', '');
        $other = new Config(array_replace_recursive(Config::defaults(), ['browser' => ['node' => $s['dir'] . '/sh']]));
        $h->assertNull((new Browser($other))->node());
    });

    $h->run('a path is root\'s only when every folder and link on the way is', function (Harness $h): void {
        $dir = ['mode' => 0040755, 'uid' => 0];
        $file = ['mode' => 0100755, 'uid' => 0];
        $link = static fn (string $to, int $uid = 0): array => ['mode' => 0120777, 'uid' => $uid, 'target' => $to];
        $disk = [
            '/' => $dir, '/usr' => $dir, '/usr/bin' => $dir, '/usr/lib' => $dir, '/usr/lib/n' => $dir,
            '/usr/lib/n/node' => $file, '/usr/bin/node' => $link('../lib/n/node'),
            '/usr/bin/shared' => ['mode' => 0100775, 'uid' => 0],
            '/usr/bin/away' => $link('/tmp/node'),
            '/tmp' => ['mode' => 0041777, 'uid' => 0], '/tmp/node' => $file,
            '/home' => $dir, '/home/a' => ['mode' => 0040755, 'uid' => 990], '/home/a/node' => $link('/usr/lib/n/node', 990),
            '/opt' => $dir, '/opt/node' => ['mode' => 0100755, 'uid' => 33],
        ];
        $look = static fn (string $at): array|false => $disk[$at] ?? false;

        $h->assertTrue(Installation::rootOnly('/usr/bin/node', $look));

        foreach (['/usr/bin/shared', '/usr/bin/away', '/tmp/node', '/home/a/node', '/opt/node', '/usr/bin/none', 'usr/bin/node'] as $bad) {
            $h->assertTrue(!Installation::rootOnly($bad, $look), $bad);
        }
    });

    $h->run('the sudo rule names node and the script and nothing else', function (Harness $h) use ($bed): void {
        $line = (string) Installer::browserSudoLine('www-data', '/usr/bin/node', '/opt/webgentic-local/browser/look.mjs', 'wgl-agent');

        $h->assertSame('wgl-agent ALL=(www-data) NOPASSWD: /usr/bin/node /opt/webgentic-local/browser/look.mjs', $line);

        foreach (['/opt/w*/browser/look.mjs', '/opt/w?/browser/look.mjs', "/opt/w\n/browser/look.mjs", '/opt/w#/browser/look.mjs', 'look.mjs'] as $bad) {
            $h->assertNull(Installer::browserSudoLine('www-data', '/usr/bin/node', $bad, 'wgl-agent'), $bad);
        }

        $h->assertNull(Installer::browserSudoLine('root', '/usr/bin/node', '/opt/w/browser/look.mjs', 'wgl-agent'));

        $cache = Installer::sudoers('www-data', [['/usr/local/bin/wp', 'cache', 'flush']], 'wgl-agent');
        $once = Installer::withSudoLine($cache, $line);
        $h->assertContains('/usr/local/bin/wp cache flush', $once);
        $h->assertSame($once, Installer::withSudoLine($once, $line), 'Added once.');
        $moved = Installer::withSudoLine($once, str_replace('/usr/bin/node', '/usr/local/bin/node', $line));
        $h->assertSame(1, substr_count($moved, '/browser/look.mjs'), 'An earlier one is replaced.');
        $h->assertContains($line . "\n", Installer::withSudoLine('', $line));
    });

    $h->run('installing runs npm without scripts, then fetches the headless shell into the product\'s folder', function (Harness $h): void {
        $steps = Installation::steps('/usr/bin/node', ['/usr/bin/npm'], '/opt/w/browser');

        $h->assertSame(['/usr/bin/npm', 'ci', '--omit=dev', '--ignore-scripts', '--no-audit', '--no-fund'], $steps[0]['argv']);
        $h->assertSame(['/usr/bin/node', '/opt/w/browser/node_modules/playwright-core/cli.js', 'install', 'chromium-headless-shell'], $steps[1]['argv']);
        $h->assertSame('/opt/w/browser/browsers', $steps[1]['env']['PLAYWRIGHT_BROWSERS_PATH']);

        $said = 'browserType.launch: chrome-headless-shell: error while loading shared libraries: libnss3.so: cannot open shared object file';
        $help = implode("\n", Installation::librariesHelp($said));
        $h->assertContains('libnss3.so', $help);
        $h->assertContains('dnf install', $help);
        $h->assertContains('apt install', $help);
        $h->assertSame([], Installation::librariesHelp('net::ERR_CONNECTION_REFUSED'));
    });
};
