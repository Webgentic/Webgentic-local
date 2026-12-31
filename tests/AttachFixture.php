<?php

declare(strict_types=1);

namespace Webgentic\Local\Tests;

use Webgentic\Local\App;
use Webgentic\Local\Attach\ConversationFiles;
use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Attach\UploadStore;
use Webgentic\Local\Bridge\Client;
use Webgentic\Local\Tests\FrozenClock;

/**
 * What the attachment tests share: an install with two signed-in people and a folder for
 * attached files, a way to send a file the way the browser does, and a way to attach one without
 * starting a turn (which would need the Claude CLI).
 */
final class AttachFixture
{
    /**
     * @param array<string, mixed> $overrides Config values, as for Harness::makeApp().
     * @return array{
     *     app: App,
     *     client: ScreenClient,
     *     site: string,
     *     data: string,
     *     files: string,
     *     clock: FrozenClock,
     *     ana: array{id: int, auth: array{token: string, csrf: string}},
     *     ben: array{id: int, auth: array{token: string, csrf: string}}
     * } Ana is the owner. Ben is another person on the same install.
     */
    public static function make(Harness $h, array $overrides = [], string $cms = 'plainphp'): array
    {
        $files = $h->tempDir('wgl-files');
        $made = $h->makeApp(array_replace_recursive(['files_root' => $files], $overrides), $cms);
        /** @var App $app */
        $app = $made['app'];
        $client = new ScreenClient($app->handler());

        // The owner claims the install, as a real one does, because the web tier answers 404 to
        // every API route until an install is claimed.
        $claimed = $client->call('auth.claim', [
            'code' => $app->claim()->issue(),
            'email' => 'ana@example.test',
            'password' => 'a long enough password 12',
            'ip' => '203.0.113.9',
            'user_agent' => 'tests',
        ]);
        /** @var array{id: int} $owner */
        $owner = $claimed['user'];
        /** @var array{token: string, csrf: string} $first */
        $first = $claimed['session'];

        $benId = $app->users()->createLocal('ben@example.test', 'a long enough password 12', '', false);
        $second = $app->sessions()->create($benId);

        $people = [
            'ana' => ['id' => (int) $owner['id'], 'auth' => ['token' => $first['token'], 'csrf' => $first['csrf']]],
            'ben' => ['id' => $benId, 'auth' => ['token' => $second['token'], 'csrf' => $second['csrf']]],
        ];

        return [
            'app' => $app,
            'client' => $client,
            'site' => $made['site'],
            'data' => $made['data'],
            'files' => $files,
            'clock' => $made['clock'],
            'ana' => $people['ana'],
            'ben' => $people['ben'],
        ];
    }

    /**
     * Send a file in pieces, as the browser does, and return its upload id and the reply to the
     * last piece.
     *
     * @param array{token: string, csrf: string} $auth
     * @return array{id: string, last: array<string, mixed>}
     */
    public static function send(Client $client, array $auth, string $name, string $bytes, string $type = 'application/octet-stream', int $pieceSize = 4096): array
    {
        $begin = $client->call('upload.begin', $auth + ['name' => $name, 'size' => strlen($bytes), 'type' => $type]);
        $id = (string) $begin['upload_id'];
        $offset = 0;
        $last = [];

        while ($offset < strlen($bytes)) {
            $piece = substr($bytes, $offset, $pieceSize);
            $last = $client->call('upload.piece', $auth + [
                'upload_id' => $id,
                'offset' => $offset,
                'data' => base64_encode($piece),
            ]);
            $offset += strlen($piece);
        }

        return ['id' => $id, 'last' => $last];
    }

    /** A conversation for this person. */
    public static function conversation(Client $client, array $person): int
    {
        return (int) $client->call('conversation.create', $person['auth'] + ['title' => 'files'])['id'];
    }

    /**
     * The upload store for a fixture, built the way the daemon builds its own. The secret is the
     * pepper Harness::makeApp() configures.
     *
     * @param array{data: string, clock: FrozenClock} $f
     */
    public static function store(array $f): UploadStore
    {
        return new UploadStore($f['data'], str_repeat('b', 64), $f['clock'], new FilePolicy());
    }

    /**
     * @param array{app: App, files: string, clock: FrozenClock} $f
     */
    public static function conversationFiles(array $f): ConversationFiles
    {
        return new ConversationFiles($f['app']->database(), $f['clock'], $f['files']);
    }

    /**
     * Attach finished uploads to a conversation without starting a turn.
     *
     * It records a turn row, moves the files in with ConversationFiles::claim() and releases the
     * uploads, which is what turn.start does in one transaction.
     *
     * @param array<string, mixed>   $f
     * @param array{id: int, auth: array{token: string, csrf: string}} $person
     * @param list<string>           $uploadIds
     * @return array{turn_id: int, attachments: list<array{id: int, ref: string, name: string, kind: string, bytes: int}>}
     */
    public static function attach(array $f, array $person, int $conversationId, array $uploadIds): array
    {
        /** @var App $app */
        $app = $f['app'];
        $store = self::store($f);
        $records = [];

        foreach ($uploadIds as $id) {
            $record = $store->find($person['id'], $id);

            if ($record === null) {
                throw new \RuntimeException('No such upload in the fixture: ' . $id);
            }

            $records[] = $record;
        }

        $db = $app->database();
        $db->execute(
            'INSERT INTO turns (conversation_id, phase, prompt, status, started_at) VALUES (?, \'plan\', \'x\', \'complete\', ?)',
            [$conversationId, $f['clock']->now()]
        );
        $turnId = $db->lastInsertId();

        $created = self::conversationFiles($f)->claim($conversationId, $turnId, $person['id'], $store->ownerDir($person['id']), $records);

        foreach ($uploadIds as $id) {
            $store->release($person['id'], $id);
        }

        return ['turn_id' => $turnId, 'attachments' => $created];
    }

    /** A tiny, valid-looking PNG: the header and some zeros. Not a picture a viewer could open. */
    public static function png(string $extra = ''): string
    {
        return "\x89PNG\r\n\x1A\n" . str_repeat("\0", 32) . $extra;
    }
}
