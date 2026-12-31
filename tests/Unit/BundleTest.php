<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Bundle;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * `wgl doctor --bundle`: a text file for a bug report. Nothing secret may reach it, whether it
 * sits in the configuration, in the log, or in a doctor message.
 */

return static function (Harness $h): void {
    // Every value below is invented. None is a real secret, host or person.
    $token = 'sk-ant-' . 'oat01-' . 'FAKEFAKEFAKEFAKEFAKEFAKE12345678';
    $hook = 'https://hooks.example.test/' . 'services/T0FAKE00/B0FAKE00/FAKEWEBHOOKSEGMENT99';
    $hash = '$' . 'argon2id$v=19$m=65536,t=4,p=1$RkFLRVNBTFRGQUtFU0FMVA$ZmFrZWhhc2hmYWtlaGFzaGZha2VoYXNo';
    $email = 'jane.doe@mail.example.test';
    $ip = '203.0.113.77';
    $ip6 = '2001:db8::dead:beef';

    /** @return array{config: string, site: string, data: string, log: string} */
    $fixture = static function (Harness $h) use ($token, $hook, $hash, $email, $ip, $ip6): array {
        $root = $h->tempDir('wgl-bundle');
        $site = $root . '/the-secret-site-folder';
        $data = $root . '/the-secret-data-folder';
        mkdir($site, 0700, true);
        mkdir($data . '/logs', 0700, true);

        $db = Database::open($data . '/webgentic.sqlite');
        Migrations::run($db);
        $table = (string) $db->selectOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'")['name'];
        $h->assertSame('users', $table);
        $db->execute('INSERT INTO users (email, source, password_hash, created_at) VALUES (?, ?, ?, ?)', [$email, 'local', $hash, 1]);

        $log = $data . '/logs/webgentic.log';
        $lines = [];

        for ($i = 1; $i <= 150; $i++) {
            $lines[] = '2026-12-10 10:00:' . sprintf('%02d', $i % 60) . ' line ' . $i . ' ok';
        }

        $lines[] = 'token=' . $token . ' password=hunter2fake and ' . $hook;
        $lines[] = 'user ' . $email . ' from ' . $ip . ' and ' . $ip6 . ' opened ' . $site . '/index.php on host shop.example.test';
        $lines[] = 'stored ' . $hash;
        $lines[] = 'ssh key /home/bobsmith/.ssh/id_rsa, mapped ::ffff:203.0.113.9, password: hunter22fake, DB_PASSWORD: hunter33fake {"access_token":"hunter44fake"} --password hunter55fake';
        $lines[] = '\'password\' => \'hunter66fake\' [password] => hunter77fake clientSecret=hunter88fake "accessToken":"hunter99fake" {\\"password\\":\\"hunter11fake\\"}';
        $lines[] = '[HTTP_AUTHORIZATION] => Basic hunter12fake';
        $lines[] = 'fetch failed for hooks.example.test';
        $lines[] = 'QUJDREVGRw==';
        $lines[] = '-----END ' . 'RSA PRIVATE KEY-----';
        file_put_contents($log, implode("\n", $lines) . "\n");

        $config = $root . '/config.php';
        file_put_contents($config, '<?php return ' . var_export([
            'site_doc_root' => $site,
            'site_app_root' => $site,
            'site_url' => '',
            'base_url' => 'https://agent.shop.example.test',
            'cms' => 'plainphp',
            'data_dir' => $data,
            'stage_root' => $root . '/stage',
            'bridge' => ['transport' => 'tcp', 'allow_tcp' => true, 'tcp_port' => 18787, 'secret' => $token],
            'agent' => ['claude_home' => $data . '/claude-home', 'token_file' => $data . '/tok.json'],
            'auth' => ['pepper' => $hash, 'cms_shared_secret' => $hook, 'lockout_threshold' => 5],
            'content' => ['endpoint' => $hook],
            'updates' => ['check_enabled' => false, 'feed_url' => $hook],
            'log' => ['path' => $log],
            'notify' => ['webhook' => $hook, 'email' => $email],
        ], true) . ";\n");

        return ['config' => $config, 'site' => $site, 'data' => $data, 'log' => $log];
    };

    $repo = dirname(__DIR__, 2);

    $h->run('the bundle holds no secret, address or path from the config, the log or a doctor message', function (Harness $h) use ($fixture, $repo, $token, $hook, $hash, $email, $ip, $ip6): void {
        $f = $fixture($h);
        $findings = [
            ['severity' => 'warn', 'check' => 'demo.check', 'detail' => 'See ' . $f['site'] . '/x and mail ' . $email . ' at ' . $ip . ' (' . $ip6 . ')', 'remedy' => 'Ask jane.doe@mail.example.test'],
        ];
        $text = Bundle::build($f['config'], $repo, '9.9.9', $findings);

        foreach (
            [$token, $hook, 'FAKEWEBHOOKSEGMENT99', $hash, 'RkFLRVNBTFRGQUtFU0FMVA', $email, $ip, '2001:db8', 'dead:beef', 'hunter2fake',
            'the-secret-site-folder', 'the-secret-data-folder', 'shop.example.test', 'hooks.example.test', 'hunter22fake', 'hunter33fake', 'hunter44fake', 'hunter55fake', 'hunter66fake', 'hunter77fake', 'hunter88fake', 'hunter99fake', 'hunter11fake', 'hunter12fake', 'bobsmith', '203.0.113', 'QUJDREVG'] as $secret
        ) {
            $h->assertNotContains($secret, $text, 'Leaked: ' . $secret);
        }

        $h->assertContains('[email]', $text);
        $h->assertContains('[ip]', $text);
        $h->assertContains('[path]', $text);
        $h->assertContains('[host]', $text);
    });

    $h->run('a password, key or sign-in on a log line is masked, and the rest of the line is shown', function (Harness $h) use ($fixture, $repo): void {
        $f = $fixture($h);
        $h->writeFile($f['log'], 'connect failed password=hunter2 token=abc123 "secret":"q9" '
            . "Authorization: Bearer short.xyz mysql://root:sup3rsecret@db/shop\n");
        $text = Bundle::build($f['config'], $repo, '9.9.9', []);

        foreach (['hunter2', 'abc123', '"q9"', 'short.xyz', 'sup3rsecret'] as $secret) {
            $h->assertNotContains($secret, $text);
        }

        $h->assertContains('connect failed', $text);
    });

    $h->run('the bundle shows the useful, harmless facts', function (Harness $h) use ($fixture, $repo): void {
        $f = $fixture($h);
        $text = Bundle::build($f['config'], $repo, '9.9.9', [
            ['severity' => 'ok', 'check' => 'php.version', 'detail' => 'PHP fine.', 'remedy' => ''],
        ]);
        $lines = explode("\n", $text);

        $h->assertContains('Read this through before you send it', $lines[0], 'The first line invites a read-through.');
        $h->assertContains('9.9.9', $text);
        $h->assertContains('PHP: ' . PHP_VERSION, $text);
        $h->assertContains('php.version', $text);
        $h->assertContains('cms: plainphp', $text, 'An allow-listed key shows its value.');
        $h->assertContains('auth.lockout_threshold: 5', $text);
        $h->assertContains('auth.pepper: set', $text, 'Any other key says only set.');
        $h->assertContains('notify.webhook: set', $text);
        $h->assertContains('Schema version: ' . Migrations::version(Database::open($f['data'] . '/webgentic.sqlite')), $text);
        $h->assertContains('users: 1', $text, 'Row counts, no rows.');
        $h->assertContains('line 150 ok', $text);
        $h->assertNotContains('line 40 ok', $text, 'Only the last 100 log lines.');
    });

    $h->run('the real doctor results are reused and the whole file stays clean', function (Harness $h) use ($fixture, $repo, $token, $hash, $email): void {
        $f = $fixture($h);
        $text = Bundle::build($f['config'], $repo, '9.9.9');

        $h->assertContains('config.mode', $text, 'Doctor ran.');

        foreach ([$token, $hash, $email, 'the-secret-site-folder'] as $secret) {
            $h->assertNotContains($secret, $text);
        }
    });

    $h->run('writing refuses to overwrite and makes the file private', function (Harness $h) use ($fixture, $repo): void {
        $f = $fixture($h);
        $target = dirname($f['config']) . '/out.txt';
        $path = Bundle::write($f['config'], $repo, '9.9.9', $target, []);

        $h->assertSame($target, $path);
        $h->assertTrue(is_file($target));
        $public = '';

        try {
            Bundle::write($f['config'], $repo, '9.9.9', $f['site'] . '/out.txt', []);
        } catch (\RuntimeException $e) {
            $public = $e->getMessage();
        }

        $h->assertContains('public folder', $public);
        $h->assertFalse(is_file($f['site'] . '/out.txt'));

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0600, fileperms($target) & 0777);
        }

        $h->assertThrows(static fn () => Bundle::write($f['config'], $repo, '9.9.9', $target, []), 'already exists');
    });

    $h->run('the default file name carries the date and time', function (Harness $h): void {
        $h->assertSame('wgl-doctor-20261210-103045.txt', Bundle::defaultName(mktime(10, 30, 45, 12, 10, 2026)));
    });
};
