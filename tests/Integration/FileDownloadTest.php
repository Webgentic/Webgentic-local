<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * One file of a change downloads whole, as it reads after the change, for a waiting change and for
 * a published one; nothing outside the change's own files can be fetched, and nobody else can
 * fetch it.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h, array $files): array {
        $made = $h->makeApp([], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];

        foreach ($files as $path => $bytes) {
            $h->writeFile($site . '/' . $path, $bytes);
        }

        Migrations::run($app->database());
        $app->git()->initialise($app->adapter()->ignorePaths(), 'Test', 'test@localhost', $app->adapter()->contentPaths());

        $client = new \Webgentic\Local\Tests\ScreenClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];
        $conversation = (int) $client->call('conversation.create', $auth + ['title' => 'words'])['id'];

        return compact('app', 'client', 'auth', 'otherAuth', 'conversation', 'site');
    };

    $h->run('A FILE OF A CHANGE DOWNLOADS AS IT READS AFTER THE CHANGE, WAITING AND PUBLISHED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<?php \$x = 1; ?>\n<h1>Harbour View Guest House</h1>\n",
            'rooms.php' => "<h1>Rooms</h1>\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View Guest House', 'replace' => 'Harbour View Rooms',
        ]);
        $h->assertSame('made', $made['status']);
        $changeId = (int) $made['change_id'];

        $waiting = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']);
        $h->assertSame('index.php', $waiting['name'], 'Named after the file.');
        $h->assertSame("<?php \$x = 1; ?>\n<h1>Harbour View Rooms</h1>\n", base64_decode($waiting['content']), 'The waiting change\'s new words, whole file.');
        $h->assertContains('Guest House', (string) file_get_contents($s['site'] . '/index.php'), 'Downloading changes nothing on the site.');

        $s['client']->call('change.approve', $s['auth'] + ['change_id' => $changeId]);
        $published = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']);
        $h->assertSame("<?php \$x = 1; ?>\n<h1>Harbour View Rooms</h1>\n", base64_decode($published['content']), 'A published change reads its commit.');

        // Edit the live file afterwards: the download still shows the change, not the site now.
        file_put_contents($s['site'] . '/index.php', "<h1>Edited by hand</h1>\n");
        $later = $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']);
        $h->assertContains('Harbour View Rooms', base64_decode($later['content']), 'The file as the change left it.');
    });

    $h->run('ONLY THE CHANGE\'S OWN FILES, AND ONLY FOR ITS OWNER', function (Harness $h) use ($setUp): void {
        $s = $setUp($h, [
            'index.php' => "<h1>Harbour View Guest House</h1>\n",
            'secret-notes.php' => "<?php // not part of any change\n",
        ]);

        $made = $s['client']->call('change.text_fix', $s['auth'] + [
            'conversation_id' => $s['conversation'], 'find' => 'Harbour View Guest House', 'replace' => 'Harbour View Rooms',
        ]);
        $changeId = (int) $made['change_id'];

        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'secret-notes.php']),
            'not part of this change',
            'Another site file cannot be fetched through a change.'
        );
        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => '../index.php']),
            'not part of this change',
            'A path that climbs out is refused.'
        );
        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['otherAuth'] + ['change_id' => $changeId, 'path' => 'index.php']),
            'No such change',
            'Someone else cannot download it.'
        );

        // A rejected change keeps no copy, and says so.
        $s['client']->call('change.reject', $s['auth'] + ['change_id' => $changeId]);
        $h->assertThrows(
            static fn () => $s['client']->call('change.file', $s['auth'] + ['change_id' => $changeId, 'path' => 'index.php']),
            'cannot be downloaded now'
        );
    });

    $h->run('THE DOWNLOAD ROUTE NEEDS A SIGN-IN AND SENDS AN ATTACHMENT, NEVER A PAGE', function (Harness $h): void {
        $kernel = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Kernel.php');
        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Router.php');
        $h->assertContains("self::route('GET', '/api/changes/{id}/file', 'changeFile', self::AUTH_REQUIRED)", $router);
        $start = strpos($kernel, 'private function changeFile(');
        $h->assertTrue($start !== false);
        $body = substr($kernel, (int) $start, 1200);
        $h->assertContains("'Content-Type' => 'application/octet-stream'", $body, 'Never served as a type the browser would run.');
        $h->assertContains("'X-Content-Type-Options' => 'nosniff'", $body);
        $h->assertContains("'Content-Disposition' => 'attachment; filename=\"' . \$name . '\"'", $body);
    });
};
