<?php

declare(strict_types=1);

use Webgentic\Local\Notify\Webhook;
use Webgentic\Local\Tests\Harness;

return static function (Harness $h): void {
    $slack = 'https://hooks.slack.com/services/T000/B000/XXXX';

    $h->run('validUrl accepts a Slack style https address', function (Harness $h) use ($slack): void {
        $h->assertNull(Webhook::validUrl($slack));
        $h->assertNull(Webhook::validUrl('https://example.webhook.office.com/webhookb2/abc'));
    });

    $h->run('validUrl allows plain http only for this machine', function (Harness $h): void {
        $h->assertNull(Webhook::validUrl('http://localhost:8080/hook'));
        $h->assertNull(Webhook::validUrl('http://127.0.0.1/hook'));
        $h->assertNotNull(Webhook::validUrl('http://example.com/hook'));
    });

    $h->run('validUrl refuses credentials, spaces, control characters and other schemes', function (Harness $h): void {
        $h->assertNotNull(Webhook::validUrl('https://user:pass@example.com/hook'));
        $h->assertNotNull(Webhook::validUrl('https://user@example.com/hook'));
        $h->assertNotNull(Webhook::validUrl('https://example.com/a hook'));
        $h->assertNotNull(Webhook::validUrl("https://example.com/hook\n"));
        $h->assertNotNull(Webhook::validUrl("https://example.com/\x01"));
        $h->assertNotNull(Webhook::validUrl('ftp://example.com/hook'));
        $h->assertNotNull(Webhook::validUrl('https://'));
        $h->assertNotNull(Webhook::validUrl('example.com/hook'));
        $h->assertNotNull(Webhook::validUrl(''));
    });

    $h->run('validUrl refuses an address over 500 characters', function (Harness $h): void {
        $h->assertNull(Webhook::validUrl('https://example.com/' . str_repeat('a', 400)));
        $h->assertNotNull(Webhook::validUrl('https://example.com/' . str_repeat('a', 500)));
    });

    $h->run('payload carries text, content, event, site and data', function (Harness $h): void {
        $p = Webhook::payload('change.published', 'Change 4 is live', ['id' => 4], 'Example Shop');

        $h->assertSame('[Example Shop] Change 4 is live', $p['text']);
        $h->assertSame($p['text'], $p['content']);
        $h->assertSame('change.published', $p['event']);
        $h->assertSame('Example Shop', $p['site']);
        $h->assertSame(['id' => 4], $p['data']);
    });

    $h->run('payload cuts a long message to 1500 characters', function (Harness $h): void {
        $p = Webhook::payload('test', str_repeat('é', 5000), [], 'S');

        $h->assertSame(1500, mb_strlen($p['text']));
        $h->assertSame($p['text'], $p['content']);
    });

    $h->run('send posts the JSON body through the transport and is ok for 204', function (Harness $h) use ($slack): void {
        $seen = [];
        $hook = new Webhook(static function (string $url, string $body, array $headers) use (&$seen): array {
            $seen = ['url' => $url, 'body' => $body, 'headers' => $headers];

            return ['status' => 204, 'error' => ''];
        });

        $payload = Webhook::payload('test', 'Hello', [], 'Shop');
        $result = $hook->send($slack, $payload);

        $h->assertSame(['ok' => true, 'status' => 204, 'error' => ''], $result);
        $h->assertSame($slack, $seen['url']);
        $h->assertSame($payload, json_decode($seen['body'], true));
        $h->assertContains('Content-Type: application/json', implode("\n", $seen['headers']));
        $h->assertContains('User-Agent: Webgentic-Local', implode("\n", $seen['headers']));
    });

    $h->run('send is not ok for a 500 and keeps the error', function (Harness $h) use ($slack): void {
        $hook = new Webhook(static fn (): array => ['status' => 500, 'error' => 'boom']);
        $result = $hook->send($slack, ['text' => 'x']);

        $h->assertFalse($result['ok']);
        $h->assertSame(500, $result['status']);
        $h->assertSame('boom', $result['error']);
    });

    $h->run('send reports status 0 when the transport could not connect', function (Harness $h) use ($slack): void {
        $hook = new Webhook(static fn (): array => ['status' => 0, 'error' => 'timed out']);
        $result = $hook->send($slack, ['text' => 'x']);

        $h->assertFalse($result['ok']);
        $h->assertSame('timed out', $result['error']);
    });

    $h->run('send refuses a bad address without calling the transport', function (Harness $h): void {
        $calls = 0;
        $hook = new Webhook(static function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'error' => ''];
        });

        $result = $hook->send('http://example.com/hook', ['text' => 'x']);

        $h->assertFalse($result['ok']);
        $h->assertSame(0, $result['status']);
        $h->assertNotSame('', $result['error']);
        $h->assertSame(0, $calls);
    });

    $h->run('describe gives plain words and falls back to the id', function (Harness $h): void {
        $h->assertSame('A change is waiting for review', Webhook::describe('change.waiting'));
        $h->assertSame('A change was published', Webhook::describe('change.published'));
        $h->assertSame('A change was undone', Webhook::describe('change.undone'));
        $h->assertSame('A scheduled publish or undo did not run', Webhook::describe('schedule.failed'));
        $h->assertSame('Someone answered a shared change', Webhook::describe('share.answered'));
        $h->assertSame('A page on the site stopped loading', Webhook::describe('watch.failing'));
        $h->assertSame('The site loads again', Webhook::describe('watch.recovered'));
        $h->assertSame('A test message', Webhook::describe('test'));
        $h->assertSame('something.else', Webhook::describe('something.else'));
    });

    $h->run('an address that does not answer is not repeated in the error', function (Harness $h): void {
        // The real request this time, to a port on this machine that nothing listens on.
        $result = (new Webhook(null, 2))->send('http://127.0.0.1:1/services/T000/private-part', Webhook::payload('test', 'Hello', [], 'Site'));

        $h->assertFalse($result['ok']);
        $h->assertNotContains('private-part', $result['error']);
        $h->assertContains('did not answer', $result['error']);
    });
};
